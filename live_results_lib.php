<?php
/**
 * 日中の結果取り込み(2026-12-06〜)。
 *
 * fetch_results_live.py(live.yml から15分ごとに起動、起動中は約1分ごと)が boatrace.jp の結果ページから読んだ
 * 着順・公式の払戻金・艇の印を live_results.php 経由で受け取り、results / race_payouts / race_lane_status に書き、
 * 夜の一括取り込みと同じ official_settle_race() で清算する。的中一覧(hits.php)とトップの的中の帯に早く出すため。
 *
 * 決まり:
 *   - 対象は「今日のレースで、締切を過ぎていて、結果(着順)がまだ入っていないもの」だけ(live_results_due)。
 *     オッズは取らない。結果がまだ出ていなければ、試した時刻を覚えて間隔を空けて次の回に取りに行く。
 *   - 夜の一括取り込み(公式の成績ファイル)はそのまま。夜の方が正(import_results.php / save_lane_status.php /
 *     save_payouts.php が上書きし、日中の値にしか無い行は消す)。食い違いは live_result_log.diff に残す。
 *   - 公式ページの「返還」の艇と、着の欄の印(欠・F・L)から求めた返還の艇が合わないときは清算しない(夜にまわす)。
 *
 * 表 live_result_log(race_id ごとに1行):
 *   status       not_yet(まだ結果なし)/ cancelled(中止)/ error(取得失敗)/ imported(取り込み済み)/ rejected(内容が不正)
 *   attempts     公式サイトへ取りに行った回数(1日のリクエスト数の集計に使う)
 *   first_try_at / last_try_at / last_not_yet_at(最後に「まだ結果なし」だった時刻)/ found_at(取り込んだ時刻)
 *   settle_status / settled_at  清算の結果(official_settle_race の status)と時刻 = 的中一覧に出る時刻
 *   snapshot     取り込んだ値(着順・払戻・返還・清算)。夜の取り込み後に比べる
 *   checked_at / diff  夜の取り込みと比べた時刻と食い違い(無ければ diff は NULL)
 */
require_once __DIR__ . '/official_settlement_lib.php';
require_once __DIR__ . '/player_master_lib.php';
require_once __DIR__ . '/data_quality.php';   // 締切前の判定(strategy_built_at_sql。2026-12-29〜 最後に作り直した時刻)

const LIVE_FIRST_TRY_MIN = 11;    // 締切からこの分数を過ぎたら取りに行く(2026-12-06: 4→11。公式に結果が出るのは締切の12分後以降だった。
                                  // 4分では1レース平均 8.2回取りに行き、ほとんど「まだ結果なし」だった。docs/live_results_20261206.md)
const LIVE_FIRST_TRY_MIN_LAST = 8; // その場のその日の最終レースだけ早める(2026-12-12〜。12/7〜12/11 は最終レースの大半が
                                  // 締切の11分後の1回目で取れていた=結果はそれより前に出ていた。ほかのレースは11分のまま)
const LIVE_GIVE_UP_MIN   = 240;   // 締切からこの分数を過ぎたら日中は諦める(夜の一括取り込みで入る)
const LIVE_BET_TYPES = ['3連単', '3連複', '2連単', '2連複', '拡連複', '単勝', '複勝'];

function live_results_ensure_table(PDO $pdo): void {
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS live_result_log (
        race_id         INT NOT NULL PRIMARY KEY,
        status          VARCHAR(16) NOT NULL,
        attempts        INT NOT NULL DEFAULT 0,
        first_try_at    DATETIME NULL,
        last_try_at     DATETIME NULL,
        last_not_yet_at DATETIME NULL,
        found_at        DATETIME NULL,
        settle_status   VARCHAR(16) NULL,
        settled_at      DATETIME NULL,
        snapshot        MEDIUMTEXT NULL,
        checked_at      DATETIME NULL,
        diff            TEXT NULL
    )');
    $done[$key] = true;
}

function live_now(?string $now): string {
    return $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}

/** 締切から何分空けて次を試すか(締切からの経過分 $since) */
function live_retry_interval_min(float $since): int {
    if ($since < 30) return 1;
    if ($since < 90) return 5;
    return 15;
}

/**
 * 今取りに行くべきレース(今日・締切を過ぎた・着順がまだ無い・中止でない・間隔を空けた)。締切の古い順。
 * 最初に取りに行くのは締切の LIVE_FIRST_TRY_MIN 分後から。その場のその日の最終レースは LIVE_FIRST_TRY_MIN_LAST 分後から。
 * @return array [['race_id','date','venue','race_no','scheduled_time','minutes_since_deadline','attempts','is_last'], ...]
 */
function live_results_due(PDO $pdo, ?string $now = null): array {
    live_results_ensure_table($pdo);
    $now = live_now($now);
    $today = substr($now, 0, 10);
    $st = $pdo->prepare('SELECT r.id AS race_id, r.date, r.venue, r.race_no, r.scheduled_time,
                                l.status, l.attempts, l.last_try_at,
                                (r.race_no = (SELECT MAX(y.race_no) FROM races y WHERE y.date = r.date AND y.venue = r.venue)) AS is_last
                         FROM races r LEFT JOIN live_result_log l ON l.race_id = r.id
                         WHERE r.date = ? AND r.scheduled_time IS NOT NULL
                           AND NOT EXISTS (SELECT 1 FROM results x WHERE x.race_id = r.id AND x.actual_rank IS NOT NULL)
                         ORDER BY r.scheduled_time, r.id');
    $st->execute([$today]);
    $t_now = strtotime($now);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array($r['status'], ['cancelled', 'imported', 'rejected'], true)) continue;
        $deadline = strtotime(substr((string)$r['date'], 0, 10) . ' ' . $r['scheduled_time']);
        $since = ($t_now - $deadline) / 60;
        $first = (int)$r['is_last'] ? LIVE_FIRST_TRY_MIN_LAST : LIVE_FIRST_TRY_MIN;
        if ($since < $first || $since > LIVE_GIVE_UP_MIN) continue;
        if ($r['last_try_at'] !== null && ($t_now - strtotime($r['last_try_at'])) / 60 < live_retry_interval_min($since) - 0.25) continue;
        $out[] = ['race_id' => (int)$r['race_id'], 'date' => substr((string)$r['date'], 0, 10), 'venue' => $r['venue'],
                  'race_no' => (int)$r['race_no'], 'scheduled_time' => $r['scheduled_time'],
                  'minutes_since_deadline' => round($since, 1), 'attempts' => (int)($r['attempts'] ?? 0),
                  'is_last' => (bool)(int)$r['is_last']];
    }
    return $out;
}

/** 取りに行った結果(not_yet / cancelled / error)を記録する。取り込み済みの行は変えない */
function live_results_mark(PDO $pdo, int $race_id, string $status, ?string $now = null): void {
    if (!in_array($status, ['not_yet', 'cancelled', 'error'], true)) throw new InvalidArgumentException('status');
    live_results_ensure_table($pdo);
    $now = live_now($now);
    $cur = $pdo->prepare('SELECT status FROM live_result_log WHERE race_id = ?');
    $cur->execute([$race_id]);
    $prev = $cur->fetchColumn();
    if ($prev === false) {
        $pdo->prepare('INSERT INTO live_result_log (race_id, status, attempts, first_try_at, last_try_at, last_not_yet_at)
                       VALUES (?, ?, 1, ?, ?, ?)')->execute([$race_id, $status, $now, $now, $status === 'not_yet' ? $now : null]);
    } elseif ($prev !== 'imported') {
        $pdo->prepare('UPDATE live_result_log SET status = ?, attempts = attempts + 1, last_try_at = ?,
                       last_not_yet_at = ' . ($status === 'not_yet' ? '?' : 'last_not_yet_at') . ' WHERE race_id = ?')
            ->execute($status === 'not_yet' ? [$status, $now, $now, $race_id] : [$status, $now, $race_id]);
    }
}

/** 受け取った値を確かめて整える。不正なら理由の文字列を返す */
function live_results_validate(array $in): array|string {
    $recs = [];
    foreach ((array)($in['records'] ?? []) as $r) {
        $rank = (int)($r['actual_rank'] ?? 0); $lane = (int)($r['lane'] ?? 0); $pid = (int)($r['player_id'] ?? 0);
        if ($rank < 1 || $rank > 6 || $lane < 1 || $lane > 6 || $pid <= 0) return 'records の値が不正';
        if (isset($recs[$lane])) return '同じ枠が2回ある';
        $recs[$lane] = ['actual_rank' => $rank, 'lane' => $lane, 'player_id' => $pid,
                        'player_name' => isset($r['player_name']) ? (string)$r['player_name'] : null,
                        'race_time' => isset($r['race_time']) && preg_match('/^\d\.\d{2}\.\d$/', (string)$r['race_time']) ? (string)$r['race_time'] : null,
                        'start_timing' => isset($r['start_timing']) && is_numeric($r['start_timing']) ? (float)$r['start_timing'] : null,
                        'course' => isset($r['course']) && (int)$r['course'] >= 1 && (int)$r['course'] <= 6 ? (int)$r['course'] : null];
    }
    $ranks = array_column($recs, 'actual_rank');
    if (!in_array(1, $ranks, true) || !in_array(2, $ranks, true) || !in_array(3, $ranks, true)) return '1〜3着がそろっていない';

    $pays = [];
    foreach ((array)($in['payouts'] ?? []) as $p) {
        $bet = (string)($p['bet_type'] ?? ''); $combo = (string)($p['combo'] ?? ''); $amt = (int)($p['amount'] ?? 0);
        if (!in_array($bet, LIVE_BET_TYPES, true) || !preg_match('/^[1-6](-[1-6]){0,2}$/', $combo) || $amt <= 0) return 'payouts の値が不正';
        $pays[$bet . '|' . $combo] = ['bet_type' => $bet, 'combo' => $combo, 'amount' => $amt,
            'popularity' => isset($p['popularity']) && $p['popularity'] !== null ? (int)$p['popularity'] : null];
    }
    $sts = [];
    foreach ((array)($in['statuses'] ?? []) as $s) {
        $lane = (int)($s['lane'] ?? 0); $code = (string)($s['code'] ?? '');
        if ($lane < 1 || $lane > 6 || !preg_match('/^[A-Z]\d?$/', $code) || isset($recs[$lane])) return 'statuses の値が不正';
        $sts[$lane] = ['lane' => $lane, 'player_id' => isset($s['player_id']) ? (int)$s['player_id'] : null, 'code' => $code];
    }
    $page_refund = array_values(array_unique(array_map('intval', (array)($in['refund_lanes'] ?? []))));
    sort($page_refund);
    return ['records' => array_values($recs), 'payouts' => array_values($pays), 'statuses' => array_values($sts),
            'refund_lanes' => $page_refund];
}

/** 返還になる艇(K・F・L の印)。並べて返す */
function live_refund_lanes(array $statuses): array {
    $out = [];
    foreach ($statuses as $s) if (preg_match(LANE_STATUS_REFUND_RE, (string)$s['code'])) $out[] = (int)$s['lane'];
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
}

/** いま DB に入っている値(着順・払戻・返還・清算)。取り込み時の記録と夜の取り込み後の比較に使う */
function live_results_current(PDO $pdo, int $race_id): array {
    $finish = [];
    $st = $pdo->prepare('SELECT lane, actual_rank FROM results WHERE race_id = ? AND actual_rank IS NOT NULL ORDER BY lane');
    $st->execute([$race_id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $finish[(string)(int)$r['lane']] = (int)$r['actual_rank'];
    $pay = [];
    $st = $pdo->prepare('SELECT bet_type, combo, amount FROM race_payouts WHERE race_id = ?');
    $st->execute([$race_id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $pay[$p['bet_type'] . '|' . $p['combo']] = (int)$p['amount'];
    ksort($pay);
    $refund = [];
    try {
        $st = $pdo->prepare('SELECT lane, code FROM race_lane_status WHERE race_id = ?');
        $st->execute([$race_id]);
        $refund = live_refund_lanes($st->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {}
    $settle = [];
    $st = $pdo->prepare('SELECT s.strategy_type, sr.is_hit, sr.payout, sr.cost FROM strategy_results sr
                         JOIN strategies s ON s.id = sr.strategy_id WHERE sr.race_id = ? ORDER BY s.strategy_type');
    $st->execute([$race_id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $settle[$x['strategy_type']] = [(int)$x['is_hit'], (int)$x['payout'], (int)$x['cost']];
    return ['finish' => $finish, 'payouts' => $pay, 'refund' => $refund, 'settle' => $settle];
}

/**
 * 1レース分を取り込んで清算する。
 * @return array ['status' => 'imported'|'skipped'|'rejected', 'reason'?, 'settle'?]
 */
function live_results_import(PDO $pdo, int $race_id, array $in, ?string $now = null): array {
    live_results_ensure_table($pdo);
    lane_status_ensure_tables($pdo);
    $now = live_now($now);
    $st = $pdo->prepare('SELECT date, scheduled_time FROM races WHERE id = ?');
    $st->execute([$race_id]);
    $race = $st->fetch(PDO::FETCH_ASSOC);
    if (!$race) return ['status' => 'rejected', 'reason' => 'レースが無い'];
    $date = substr((string)$race['date'], 0, 10);
    if ($race['scheduled_time'] === null || strtotime($now) <= strtotime($date . ' ' . $race['scheduled_time'])) {
        return ['status' => 'rejected', 'reason' => '締切前'];
    }
    // 夜の一括取り込み(公式の成績ファイル)が済んだ日・着順が入っているレースは触らない
    $d = $pdo->prepare('SELECT 1 FROM lane_status_days WHERE date = ?');
    $d->execute([$date]);
    if ($d->fetchColumn()) return ['status' => 'skipped', 'reason' => '夜の一括取り込み済みの日'];
    $x = $pdo->prepare('SELECT 1 FROM results WHERE race_id = ? AND actual_rank IS NOT NULL LIMIT 1');
    $x->execute([$race_id]);
    if ($x->fetchColumn()) return ['status' => 'skipped', 'reason' => '着順が入っている'];

    $v = live_results_validate($in);
    $log_attempt = function (string $status) use ($pdo, $race_id, $now) {
        $cur = $pdo->prepare('SELECT 1 FROM live_result_log WHERE race_id = ?');
        $cur->execute([$race_id]);
        if ($cur->fetchColumn()) {
            $pdo->prepare('UPDATE live_result_log SET status = ?, attempts = attempts + 1, last_try_at = ? WHERE race_id = ?')
                ->execute([$status, $now, $race_id]);
        } else {
            $pdo->prepare('INSERT INTO live_result_log (race_id, status, attempts, first_try_at, last_try_at) VALUES (?, ?, 1, ?, ?)')
                ->execute([$race_id, $status, $now, $now]);
        }
    };
    if (is_string($v)) {
        $log_attempt('rejected');
        return ['status' => 'rejected', 'reason' => $v];
    }

    // 選手マスタに無い登録番号(新人)は登録してから(results の外部キー。import_results.php と同じ)
    try {
        ensure_players($pdo, array_map(fn($r) => ['player_id' => $r['player_id'], 'name' => $r['player_name']], $v['records']), 'results_live', $date);
    } catch (PDOException $e) {}

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare('INSERT INTO results (race_id, player_id, lane, actual_rank, time, start_timing, course)
                              VALUES (?, ?, ?, ?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE player_id = VALUES(player_id), actual_rank = VALUES(actual_rank), time = VALUES(time),
                                  start_timing = VALUES(start_timing), course = VALUES(course)');
        foreach ($v['records'] as $r) {
            $ins->execute([$race_id, $r['player_id'], $r['lane'], $r['actual_rank'], $r['race_time'], $r['start_timing'], $r['course']]);
        }
        $pay = $pdo->prepare('INSERT INTO race_payouts (race_id, bet_type, combo, amount, popularity) VALUES (?, ?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE amount = VALUES(amount), popularity = VALUES(popularity)');
        foreach ($v['payouts'] as $p) $pay->execute([$race_id, $p['bet_type'], $p['combo'], $p['amount'], $p['popularity']]);
        $ls = $pdo->prepare('INSERT INTO race_lane_status (race_id, lane, player_id, code) VALUES (?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE player_id = VALUES(player_id), code = VALUES(code)');
        foreach ($v['statuses'] as $s) $ls->execute([$race_id, $s['lane'], $s['player_id'], $s['code']]);

        $refund_ok = live_refund_lanes($v['statuses']) === $v['refund_lanes'];
        $cur = $pdo->prepare('SELECT 1 FROM live_result_log WHERE race_id = ?');
        $cur->execute([$race_id]);
        if (!$cur->fetchColumn()) {
            $pdo->prepare('INSERT INTO live_result_log (race_id, status, attempts, first_try_at, last_try_at) VALUES (?, ?, 0, ?, ?)')
                ->execute([$race_id, 'not_yet', $now, $now]);
        }
        // 返還の艇が合わなければ「取り込み済み」にしない(清算の条件を満たさない → 夜の一括取り込みで清算)
        $pdo->prepare('UPDATE live_result_log SET status = ?, attempts = attempts + 1, last_try_at = ?, found_at = ? WHERE race_id = ?')
            ->execute([$refund_ok ? 'imported' : 'refund_mismatch', $now, $now, $race_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $settle = $refund_ok ? official_settle_race($pdo, $race_id) : 'refund_mismatch';
    $snap = live_results_current($pdo, $race_id);
    $snap['page_refund'] = $v['refund_lanes'];
    $pdo->prepare('UPDATE live_result_log SET settle_status = ?, settled_at = ?, snapshot = ? WHERE race_id = ?')
        ->execute([$settle, $settle === 'ok' ? $now : null, json_encode($snap, JSON_UNESCAPED_UNICODE), $race_id]);
    return ['status' => 'imported', 'settle' => $settle];
}

/** 日中に取り込んだレース(live_result_log に記録があり、取り込み済みのもの)の race_id */
function live_results_imported_ids(PDO $pdo, array $race_ids): array {
    if (!$race_ids) return [];
    try {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $race_ids))), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare("SELECT race_id FROM live_result_log WHERE race_id IN ($ph) AND found_at IS NOT NULL");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $out[] = (int)$id;
        }
        return $out;
    } catch (PDOException $e) {
        return [];   // 表が無い(日中の取り込みをまだ使っていない)
    }
}

/**
 * 夜の一括取り込みが正。日中に取り込んだレースで、夜の値に無い行を消す。
 * $keep: race_id => [残すキー, ...](results は枠番、race_payouts は 'bet_type|combo'、race_lane_status は枠番)
 * @return int 消した行数
 */
function live_results_prune(PDO $pdo, string $table, array $keep): int {
    $ids = live_results_imported_ids($pdo, array_keys($keep));
    if (!$ids) return 0;
    $n = 0;
    foreach ($ids as $rid) {
        $want = array_flip(array_map('strval', $keep[$rid] ?? []));
        if ($table === 'race_payouts') {
            $st = $pdo->prepare('SELECT bet_type, combo FROM race_payouts WHERE race_id = ?');
            $st->execute([$rid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                if (isset($want[$p['bet_type'] . '|' . $p['combo']])) continue;
                $pdo->prepare('DELETE FROM race_payouts WHERE race_id = ? AND bet_type = ? AND combo = ?')->execute([$rid, $p['bet_type'], $p['combo']]);
                $n++;
            }
        } elseif ($table === 'results' || $table === 'race_lane_status') {
            $st = $pdo->prepare("SELECT lane FROM $table WHERE race_id = ?");
            $st->execute([$rid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lane) {
                if (isset($want[(string)(int)$lane])) continue;
                $pdo->prepare("DELETE FROM $table WHERE race_id = ? AND lane = ?")->execute([$rid, (int)$lane]);
                $n++;
            }
        } else {
            throw new InvalidArgumentException('table');
        }
    }
    return $n;
}

/**
 * 夜の一括取り込みの後に、日中に取り込んだ値と比べて食い違いを live_result_log に残す。
 * @return array ['checked' => 件数, 'diff' => [race_id => ['finish','payouts','refund','settle' のうち違ったもの]]]
 */
function live_results_reconcile(PDO $pdo, array $race_ids, ?string $now = null): array {
    $out = ['checked' => 0, 'diff' => []];
    $ids = live_results_imported_ids($pdo, $race_ids);
    if (!$ids) return $out;
    $now = live_now($now);
    $sel = $pdo->prepare('SELECT snapshot FROM live_result_log WHERE race_id = ?');
    $upd = $pdo->prepare('UPDATE live_result_log SET checked_at = ?, diff = ? WHERE race_id = ?');
    foreach ($ids as $rid) {
        $sel->execute([$rid]);
        $snap = json_decode((string)$sel->fetchColumn(), true);
        if (!is_array($snap)) continue;
        $cur = live_results_current($pdo, $rid);
        $diff = [];
        foreach (['finish', 'payouts', 'refund', 'settle'] as $k) {
            $a = $snap[$k] ?? []; $b = $cur[$k];
            if (is_array($a) && !array_is_list($a)) ksort($a);
            if (!array_is_list($b)) ksort($b);
            if ($a != $b) $diff[$k] = ['live' => $snap[$k] ?? null, 'official' => $cur[$k]];
        }
        $upd->execute([$now, $diff ? json_encode($diff, JSON_UNESCAPED_UNICODE) : null, $rid]);
        $out['checked']++;
        if ($diff) $out['diff'][$rid] = array_keys($diff);
    }
    return $out;
}

/**
 * 1日分の取り込みの記録(確かめ用。live_results.php の mode=report)。
 * 時刻はすべて JST。的中一覧に出る時刻 = 清算した時刻(get_hits.php はキャッシュしない)。
 */
function live_results_report(PDO $pdo, string $date): array {
    live_results_ensure_table($pdo);
    $st = $pdo->prepare("SELECT r.id AS race_id, r.venue, r.race_no, r.scheduled_time, l.status, l.attempts, l.first_try_at,
                                l.last_not_yet_at, l.found_at, l.settle_status, l.settled_at, l.checked_at, l.diff,
                                (SELECT x.time FROM results x WHERE x.race_id = r.id AND x.actual_rank = 1 LIMIT 1) AS win_time,
                                (SELECT MAX(sr.is_hit) FROM strategy_results sr JOIN strategies s ON s.id = sr.strategy_id
                                  WHERE sr.race_id = r.id AND " . strategy_built_at_sql('s', 'r') . " < TIMESTAMP(r.date, r.scheduled_time)) AS any_hit
                         FROM races r JOIN live_result_log l ON l.race_id = r.id
                         WHERE r.date = ? ORDER BY r.scheduled_time, r.id");
    $st->execute([$date]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['date' => $date, 'races' => $rows, 'requests' => array_sum(array_map(fn($r) => (int)$r['attempts'], $rows))];
}
