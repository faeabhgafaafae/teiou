<?php
/**
 * audit_late_strategies.php
 * 締切後に作られた買い目の影響調査(読み取り専用・DB書き込みなし。design_scrape_block_20261130.md 6章)。
 *
 *   daily       : 日別 × 戦略の買い目数・締切後に作られた数・締切時刻不明の数(清算済みの内数も)
 *   races       : 日別の「締切後に作られた買い目があるレース」数
 *   performance : periods の各開始日〜to の4戦略の成績。all = 締切後の買い目も含めた従来の集計、
 *                 pre_deadline = 締切前に作られた買い目だけ(2026-12-01〜の公開・管理画面の集計)
 *   late_races  : list_from〜to の、締切後に作られて清算された買い目があるレース(日付・会場・R・理由)
 *   gap_settled : data_quality.php の欠損期間(type=gap)に清算された買い目の数(0 であること)
 *
 * 判定は strategies.created_at(初回作成時刻。upsert では変わらない)と締切(races.date + scheduled_time、JST)。
 * 呼び出し: ?api_key=xxx&from=2026-09-29&to=2026-11-30&periods=2026-11-05,2026-09-29
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/health_lib.php';   // hc_late_reason(締切後になった理由)

header('Content-Type: application/json; charset=utf-8');

require_admin_or_api_key($_GET['api_key'] ?? '');

$from    = $_GET['from'] ?? '2026-09-29';
$to      = $_GET['to']   ?? date('Y-m-d');
$periods = array_filter(explode(',', $_GET['periods'] ?? '2026-11-05,2026-09-29'));
foreach (array_merge([$from, $to], $periods) as $d) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        http_response_code(400);
        echo json_encode(['error' => '日付が不正です'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

set_time_limit(120);
$pdo = get_db();
$deadline = 'TIMESTAMP(r.date, r.scheduled_time)';

// 日別 × 戦略
$st = $pdo->prepare("
    SELECT r.date, s.strategy_type,
           COUNT(*) AS strategies,
           SUM(CASE WHEN s.created_at > $deadline THEN 1 ELSE 0 END) AS late,
           SUM(CASE WHEN $deadline IS NULL THEN 1 ELSE 0 END) AS unknown_deadline,
           SUM(CASE WHEN sr.id IS NOT NULL THEN 1 ELSE 0 END) AS settled,
           SUM(CASE WHEN sr.id IS NOT NULL AND s.created_at > $deadline THEN 1 ELSE 0 END) AS settled_late,
           SUM(CASE WHEN sr.id IS NOT NULL AND $deadline IS NULL THEN 1 ELSE 0 END) AS settled_unknown
    FROM strategies s
    JOIN races r ON r.id = s.race_id
    LEFT JOIN strategy_results sr ON sr.strategy_id = s.id
    WHERE r.date BETWEEN ? AND ?
    GROUP BY r.date, s.strategy_type
    ORDER BY r.date
");
$st->execute([$from, $to]);
$daily = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $daily[$row['date']][$row['strategy_type']] = array_map('intval', array_diff_key($row, ['date' => 1, 'strategy_type' => 1]));
}

// 日別: 締切後に作られた買い目があるレース数
$st = $pdo->prepare("
    SELECT r.date,
           COUNT(DISTINCT s.race_id) AS races_with_strategies,
           COUNT(DISTINCT CASE WHEN s.created_at > $deadline THEN s.race_id END) AS races_late,
           COUNT(DISTINCT CASE WHEN $deadline IS NULL THEN s.race_id END) AS races_unknown_deadline,
           COUNT(DISTINCT CASE WHEN sr.id IS NOT NULL AND s.created_at > $deadline THEN s.race_id END) AS settled_races_late
    FROM strategies s
    JOIN races r ON r.id = s.race_id
    LEFT JOIN strategy_results sr ON sr.strategy_id = s.id
    WHERE r.date BETWEEN ? AND ?
    GROUP BY r.date
    ORDER BY r.date
");
$st->execute([$from, $to]);
$races = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $races[$row['date']] = array_map('intval', array_diff_key($row, ['date' => 1]));
}

// 期間ごとの4戦略の成績(修正前 = all / 修正後 = pre_deadline)
$perf = function (string $pfrom, string $extra) use ($pdo, $to): array {
    $st = $pdo->prepare('
        SELECT s.strategy_type, COUNT(sr.id) AS races, COALESCE(SUM(sr.is_hit), 0) AS hits,
               COALESCE(SUM(sr.cost), 0) AS cost, COALESCE(SUM(sr.payout), 0) AS payout,
               MIN(r.date) AS min_date, MAX(r.date) AS max_date
        FROM strategy_results sr
        JOIN strategies s ON s.id = sr.strategy_id
        JOIN races r ON r.id = sr.race_id
        WHERE r.date BETWEEN ? AND ?' . public_exclusion_sql('r.date') . $extra . '
        GROUP BY s.strategy_type
    ');
    $st->execute([$pfrom, $to]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $n = (int)$row['races']; $c = (int)$row['cost']; $p = (int)$row['payout'];
        $out[$row['strategy_type']] = [
            'races' => $n, 'hits' => (int)$row['hits'], 'cost' => $c, 'payout' => $p,
            'hit_rate' => $n > 0 ? round((int)$row['hits'] / $n * 100, 1) : null,
            'recovery' => $c > 0 ? round($p / $c * 100, 1) : null,          // 回収率 = 払戻 / 投資
            'min_date' => $row['min_date'], 'max_date' => $row['max_date'],
        ];
    }
    return $out;
};
$performance = [];
foreach ($periods as $p) {
    $performance[$p] = ['all' => $perf($p, ''), 'pre_deadline' => $perf($p, pre_deadline_sql('sr'))];
}

// レース一覧: list_from〜to で、締切後に作られて清算された買い目があるレース(日付・会場・R・理由)。
// 理由はヘルスチェックと同じ判定(health_lib.php の hc_late_reason。出走表の初回取込み時刻と締切の比較)
$list_from = $_GET['list_from'] ?? '2026-11-05';
$late_races = [];
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $list_from)) {
    $st = $pdo->prepare("
        SELECT r.id, r.date, r.venue, r.race_no, r.scheduled_time,
               MIN(s.created_at) AS first_strategy,
               (SELECT COUNT(*) FROM entries e WHERE e.race_id = r.id) AS n_entries,
               (SELECT MIN(e.created_at) FROM entries e WHERE e.race_id = r.id) AS first_entry
        FROM strategies s
        JOIN races r ON r.id = s.race_id
        JOIN strategy_results sr ON sr.strategy_id = s.id
        WHERE r.date BETWEEN ? AND ?
        GROUP BY r.id, r.date, r.venue, r.race_no, r.scheduled_time
        HAVING MIN(s.created_at) > $deadline OR $deadline IS NULL
        ORDER BY r.date, r.venue, r.race_no
    ");
    $st->execute([$list_from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $h = [
            'deadline'       => hc_deadline($row['date'], $row['scheduled_time']),
            'first_strategy' => $row['first_strategy'],
            'n_entries'      => (int)$row['n_entries'],
            'first_entry'    => $row['first_entry'],
        ];
        $reason = hc_late_reason($h);
        $late_races[] = [
            'date' => $row['date'], 'venue' => $row['venue'], 'race_no' => (int)$row['race_no'],
            'deadline' => $h['deadline'], 'first_entry' => $row['first_entry'], 'first_strategy' => $row['first_strategy'],
            'reason' => $reason, 'reason_label' => HC_REASON_LABELS[$reason] ?? $reason,
        ];
    }
}

// 欠損期間(gap)に清算された買い目
$gap = [];
foreach (DATA_QUALITY_ISSUES as $i) {
    if ($i['type'] !== 'gap') continue;
    $st = $pdo->prepare('SELECT COUNT(*) FROM strategy_results sr JOIN races r ON r.id = sr.race_id WHERE r.date BETWEEN ? AND ?');
    $st->execute([$i['from'], $i['to']]);
    $gap[$i['from'] . '〜' . $i['to']] = (int)$st->fetchColumn();
}

echo json_encode([
    'from' => $from, 'to' => $to,
    'daily' => $daily, 'races' => $races,
    'performance' => $performance,
    'late_races' => $late_races,
    'gap_settled' => $gap,
], JSON_UNESCAPED_UNICODE);
