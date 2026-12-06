<?php
/**
 * 艇の印(race_lane_status)と、公式の払戻金での清算(2026-12-06〜)。
 * 影運用の比較で、本番と影の両方の払戻を公式の払戻金(race_payouts の 3連単)から同じ式で計算する
 * (docs の影運用メモ §5 追記3)。本番の清算の表には使わない・書かない。
 *
 *   払戻 = 的中した組の公式払戻金 × 賭け金 ÷ 100(1円未満切り捨て)。同着で公式の払戻が複数の組にあれば、それぞれ払う。
 *   返還 = 欠場(K)・フライング(F)・出遅れ(L)の艇を含む組は賭け金をそのまま返す(払戻に含め、的中には数えない)。失格(S)は返還しない。
 */

const LANE_STATUS_REFUND_RE = '/^[KFL]/';

function lane_status_ensure_tables(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS race_lane_status (
        race_id   INT NOT NULL,
        lane      TINYINT NOT NULL,
        player_id INT NULL,
        code      VARCHAR(4) NOT NULL,
        PRIMARY KEY (race_id, lane)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS lane_status_days (
        date        DATE NOT NULL PRIMARY KEY,
        n_statuses  INT NOT NULL,
        imported_at DATETIME NOT NULL
    )');
}

/** 1日分を保存する。レースが無い行は skip */
function lane_status_save(PDO $pdo, string $date, array $statuses, ?string $now = null): array {
    lane_status_ensure_tables($pdo);
    $sel = $pdo->prepare('SELECT id FROM races WHERE date = ? AND venue = ? AND race_no = ?');
    $up = $pdo->prepare('INSERT INTO race_lane_status (race_id, lane, player_id, code) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE player_id = VALUES(player_id), code = VALUES(code)');
    $ok = 0; $skip = 0;
    foreach ($statuses as $s) {
        $code = (string)($s['code'] ?? '');
        $lane = (int)($s['lane'] ?? 0);
        if (!preg_match('/^[A-Z]\d?$/', $code) || $lane < 1 || $lane > 6) { $skip++; continue; }
        $sel->execute([(string)($s['date'] ?? $date), (string)($s['venue'] ?? ''), (int)($s['race_no'] ?? 0)]);
        $rid = $sel->fetchColumn();
        if (!$rid) { $skip++; continue; }
        $up->execute([(int)$rid, $lane, isset($s['player_id']) ? (int)$s['player_id'] : null, $code]);
        $ok++;
    }
    $now = $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO lane_status_days (date, n_statuses, imported_at) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE n_statuses = VALUES(n_statuses), imported_at = VALUES(imported_at)')
        ->execute([$date, $ok, $now]);
    return ['ok' => $ok, 'skip' => $skip, 'date' => $date];
}

/**
 * 公式の払戻金で1つの買い目を清算する(純粋関数)。
 * @param array      $combos       ['1-2-3', ...]
 * @param array|null $stakes       買い目ごとの賭け金(null = 1点100円)
 * @param array      $official     3連単の公式払戻金 combo => 100円あたりの金額(同着なら複数)
 * @param array      $refund_lanes 返還になる艇(K・F・L)の枠番
 * @return array ['is_hit'=>0|1, 'cost'=>, 'payout'=>(返還を含む), 'refund'=>返還額]
 */
function official_settle(array $combos, ?array $stakes, array $official, array $refund_lanes): array {
    $cost = 0; $payout = 0; $refund = 0; $hit = 0;
    $refund_lanes = array_map('intval', $refund_lanes);
    foreach (array_values($combos) as $i => $c) {
        $st = $stakes !== null ? (int)($stakes[$i] ?? 0) : 100;
        $cost += $st;
        if ($st <= 0) continue;
        $lanes = array_map('intval', explode('-', (string)$c));
        if (array_intersect($lanes, $refund_lanes)) { $refund += $st; continue; }
        if (isset($official[$c])) {
            $payout += (int)floor((int)$official[$c] * $st / 100);
            $hit = 1;
        }
    }
    return ['is_hit' => $hit, 'cost' => $cost, 'payout' => $payout + $refund, 'refund' => $refund];
}

/**
 * レースごとの公式払戻金(3連単)・返還の艇・印の取り込み済みの日を読む。
 * @return array ['official'=>race_id=>[combo=>amount], 'refund'=>race_id=>[lane,...], 'days'=>[date=>true], 'live'=>[race_id=>true]]
 */
function official_payout_data(PDO $pdo, array $race_ids): array {
    $out = ['official' => [], 'refund' => [], 'days' => [], 'live' => []];
    if (!$race_ids) return $out;
    foreach (array_chunk(array_values(array_unique(array_map('intval', $race_ids))), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT race_id, combo, amount FROM race_payouts WHERE race_id IN ($ph) AND bet_type = '3連単'");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $out['official'][(int)$p['race_id']][$p['combo']] = (int)$p['amount'];
        try {
            $st = $pdo->prepare("SELECT race_id, lane, code FROM race_lane_status WHERE race_id IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
                if (preg_match(LANE_STATUS_REFUND_RE, $s['code'])) $out['refund'][(int)$s['race_id']][] = (int)$s['lane'];
            }
        } catch (PDOException $e) { /* 表が無い(印は未取込み) */ }
    }
    try {
        foreach ($pdo->query('SELECT date FROM lane_status_days')->fetchAll(PDO::FETCH_COLUMN) as $d) $out['days'][substr($d, 0, 10)] = true;
    } catch (PDOException $e) {}
    // 日中の結果取り込み(live_results_lib.php)で、公式ページの「返還」と印がそろって取り込めたレース(2026-12-06〜)。
    // その日の成績ファイルがまだでも、このレースの返還は分かっているので清算できる
    $out['live'] = [];
    try {
        foreach (array_chunk(array_values(array_unique(array_map('intval', $race_ids))), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare("SELECT race_id FROM live_result_log WHERE race_id IN ($ph) AND status = 'imported'");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out['live'][(int)$id] = true;
        }
    } catch (PDOException $e) { /* 表が無い */ }
    return $out;
}
