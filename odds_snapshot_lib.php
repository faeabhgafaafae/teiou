<?php
/**
 * 締切前オッズの保存(2026-12-05〜。docs/predict_experiment_20261205.md の次の課題「締切前オッズの保存」)。
 *
 * odds_3t は取得のたびに上書きされ、締切後の取得や確定オッズで置き換わるため、買い目を作った時点のオッズが
 * 後から分からなかった。そこで1レースにつき次の2種類だけを odds_snapshots に残す(15分ごとの取得を全部は残さない):
 *   kind='pred' … 買い目(strategies)を保存した時点で、買い目生成が読んだ3連単オッズ(generate_and_save_strategies)。
 *                  締切前は生成のたびに上書きし、締切後は買い目と同じく凍結される(最後に保存された買い目と対応)。
 *   kind='last' … 締切前に最後に取れた3連単オッズ(import_odds.php が締切前に受け取るたびに上書き。締切後は書かない)。
 * 券種は、買い目生成が使っている3連単(bet_type='3t')だけ。
 *
 * 1行 = 1レース × 種類 × 券種。オッズは {"1-2-3":12.3, ...} の JSON(120通りで約1.7KB)。
 * DDL は MySQL / SQLite 共通の構文のみ(テストは SQLite)。本番の DB に手作業のマイグレーションは不要
 * (初回の保存時に CREATE TABLE IF NOT EXISTS)。保存の失敗は呼び出し側で握りつぶし、買い目生成・オッズ取込みを止めない。
 */
require_once __DIR__ . '/prediction_guard_lib.php';

const ODDS_SNAPSHOT_KINDS = ['pred', 'last'];

function odds_snapshot_ensure_table(PDO $pdo): void {
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS odds_snapshots (
        race_id         INT NOT NULL,
        kind            VARCHAR(8) NOT NULL,
        bet_type        VARCHAR(10) NOT NULL,
        odds_fetched_at DATETIME NULL,
        saved_at        DATETIME NOT NULL,
        n_combos        SMALLINT NOT NULL,
        odds_json       TEXT NOT NULL,
        PRIMARY KEY (race_id, kind, bet_type)
    )');
    $done[$key] = true;
}

/** 'a-b-c' => オッズ のマップを、組番順・数値に正規化する(不正な組番・値は捨てる) */
function odds_snapshot_normalize(array $odds): array {
    $out = [];
    foreach ($odds as $combo => $v) {
        if (!is_string($combo) || !preg_match('/^[1-6]-[1-6]-[1-6]$/', $combo)) continue;
        if ($v === null || $v === '' || !is_numeric($v)) continue;
        $out[$combo] = round((float)$v, 1);
    }
    ksort($out, SORT_STRING);
    return $out;
}

/** 現在時刻(JST、'Y-m-d H:i:s')。race_deadline_passed と同じ時計 */
function odds_snapshot_now(): string {
    return (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}

/**
 * 1レース・1種類のスナップショットを上書き保存する。
 * @param string      $kind       'pred' | 'last'
 * @param array       $odds       'a-b-c' => オッズ(空でも行は残す: 「生成時にオッズ無し」の記録)
 * @param string|null $fetched_at オッズを取得した時刻
 */
function odds_snapshot_save(PDO $pdo, int $race_id, string $kind, array $odds, ?string $fetched_at,
                            ?string $now = null): void {
    if (!in_array($kind, ODDS_SNAPSHOT_KINDS, true)) throw new InvalidArgumentException("kind: $kind");
    odds_snapshot_ensure_table($pdo);
    $odds = odds_snapshot_normalize($odds);
    $stmt = $pdo->prepare('INSERT INTO odds_snapshots (race_id, kind, bet_type, odds_fetched_at, saved_at, n_combos, odds_json)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE odds_fetched_at = VALUES(odds_fetched_at), saved_at = VALUES(saved_at),
                                n_combos = VALUES(n_combos), odds_json = VALUES(odds_json)');
    $stmt->execute([$race_id, $kind, '3t', $fetched_at, $now ?? odds_snapshot_now(), count($odds),
                    odds_snapshot_encode($odds)]);
}

/**
 * {"1-2-3":12.3,...} を小数1桁で書く。json_encode は本番の serialize_precision 設定で 12.300000000000001 のように
 * 長くなり、1行が約2.6KB になっていた(2026-12-05 実測)ため。読み出しは json_decode でそのまま読める。
 */
function odds_snapshot_encode(array $odds): string {
    $parts = [];
    foreach ($odds as $combo => $v) $parts[] = '"' . $combo . '":' . sprintf('%.1F', $v);   // %F はロケールに左右されない
    return '{' . implode(',', $parts) . '}';
}

/**
 * 買い目を保存した時点のオッズ(kind='pred')。generate_and_save_strategies() が買い目を保存した直後に呼ぶ。
 * 取得時刻は races.odds_updated_at(odds_3t を最後に取り込んだ時刻)。
 */
function odds_snapshot_save_pred(PDO $pdo, int $race_id, array $odds_map, ?string $now = null): void {
    $fetched = null;
    try {
        $st = $pdo->prepare('SELECT odds_updated_at FROM races WHERE id = ?');
        $st->execute([$race_id]);
        $fetched = $st->fetchColumn() ?: null;
    } catch (PDOException $e) { /* 列が無い環境(テスト)では不明のまま */ }
    odds_snapshot_save($pdo, $race_id, 'pred', $odds_map, $fetched, $now);
}

/**
 * 締切前に最後に取れたオッズ(kind='last')。import_odds.php が受け取るたびに呼ぶ。締切後は何もしない(false)。
 */
function odds_snapshot_save_last(PDO $pdo, int $race_id, array $odds, ?string $now = null): bool {
    if (!$odds) return false;
    if (race_deadline_passed($pdo, $race_id, $now)) return false;
    $t = $now ?? odds_snapshot_now();
    odds_snapshot_save($pdo, $race_id, 'last', $odds, $t, $t);
    return true;
}

/** 保存済みスナップショット(なければ null)。odds は 'a-b-c' => float */
function odds_snapshot_get(PDO $pdo, int $race_id, string $kind): ?array {
    try {
        $st = $pdo->prepare("SELECT odds_fetched_at, saved_at, n_combos, odds_json FROM odds_snapshots
                             WHERE race_id = ? AND kind = ? AND bet_type = '3t'");
        $st->execute([$race_id, $kind]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;
    }
    if (!$r) return null;
    $r['odds'] = json_decode($r['odds_json'], true) ?: [];
    unset($r['odds_json']);
    $r['n_combos'] = (int)$r['n_combos'];
    return $r;
}

/**
 * 日別の保存件数: date => ['races'=>出走表のレース数, 'pred'=>, 'pred_with_odds'=>, 'last'=>, 'last_120'=>]。
 */
function odds_snapshot_daily_counts(PDO $pdo, string $from, string $to): array {
    $out = [];
    $st = $pdo->prepare('SELECT date, COUNT(*) AS n FROM races WHERE date BETWEEN ? AND ? GROUP BY date');
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['date']] = ['races' => (int)$r['n'], 'pred' => 0, 'pred_with_odds' => 0, 'last' => 0, 'last_120' => 0];
    }
    try {
        $st = $pdo->prepare("SELECT r.date, s.kind, COUNT(*) AS n,
                                    SUM(CASE WHEN s.n_combos > 0 THEN 1 ELSE 0 END) AS with_odds,
                                    SUM(CASE WHEN s.n_combos >= 120 THEN 1 ELSE 0 END) AS full
                             FROM odds_snapshots s JOIN races r ON r.id = s.race_id
                             WHERE r.date BETWEEN ? AND ? AND s.bet_type = '3t'
                             GROUP BY r.date, s.kind");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = $r['date'];
            $out[$d] = $out[$d] ?? ['races' => 0, 'pred' => 0, 'pred_with_odds' => 0, 'last' => 0, 'last_120' => 0];
            if ($r['kind'] === 'pred') {
                $out[$d]['pred'] = (int)$r['n'];
                $out[$d]['pred_with_odds'] = (int)$r['with_odds'];
            } elseif ($r['kind'] === 'last') {
                $out[$d]['last'] = (int)$r['n'];
                $out[$d]['last_120'] = (int)$r['full'];
            }
        }
    } catch (PDOException $e) { /* テーブル未作成 */ }
    ksort($out);
    return $out;
}

/**
 * DB のテーブル別サイズ(MySQL の information_schema。取れなければ空配列)。
 * @return array table => ['rows'=>概算行数, 'data_mb'=>, 'index_mb'=>, 'total_mb'=>]
 */
function db_table_sizes(PDO $pdo): array {
    try {
        $st = $pdo->query('SELECT TABLE_NAME AS t, TABLE_ROWS AS n, DATA_LENGTH AS d, INDEX_LENGTH AS i
                           FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC');
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['t']] = [
                'rows'     => (int)$r['n'],
                'data_mb'  => round($r['d'] / 1048576, 2),
                'index_mb' => round($r['i'] / 1048576, 2),
                'total_mb' => round(($r['d'] + $r['i']) / 1048576, 2),
            ];
        }
        return $out;
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * 容量の見込み(MB)。$bytes_per_row は1行の実測平均(データ+索引)、$rows_per_day は1日の行数。
 * @return array ['per_day_mb'=>, 'per_month_mb'=>, 'per_year_mb'=>]
 */
function odds_snapshot_projection(float $bytes_per_row, float $rows_per_day): array {
    $day = $bytes_per_row * $rows_per_day / 1048576;
    return ['per_day_mb' => round($day, 2), 'per_month_mb' => round($day * 30, 1), 'per_year_mb' => round($day * 365, 1)];
}
