<?php
/**
 * schedule_audit.php — 締切時刻のおかしなレースの洗い出し(読み取り専用・DB書き込みなし。2026-12-06〜)
 * 条件は schedule_check_lib.php(8:00 より前 / 21:30 より後 / 同じ場・同じ日で R番号と締切の順が逆)。
 * レースごとに、成績に入っている買い目(締切前に作られ清算済み、pre_deadline_sql)の数と、影運用(2026-12-05〜)の保存の有無も出す。
 *
 * 呼び出し: ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD(既定: 全期間)。管理者ログインでも可。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/schedule_check_lib.php';

header('Content-Type: application/json; charset=utf-8');
require_admin_or_api_key($_GET['api_key'] ?? '');

$from = $_GET['from'] ?? '2000-01-01';
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    http_response_code(400);
    echo json_encode(['error' => 'from/to不正'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = get_db();
$list = schedule_anomalies($pdo, $from, $to);

// 成績に入っている買い目(締切前に作られ清算済み)と、公開の成績の対象(リーク込み期間を除く)か
$ids = array_values(array_unique(array_filter(array_column($list, 'id'))));
$counted = [];
$shadow = [];
if ($ids) {
    foreach (array_chunk($ids, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT sr.race_id, COUNT(*) AS n FROM strategy_results sr WHERE sr.race_id IN ($ph)" . pre_deadline_sql('sr')
                            . ' GROUP BY sr.race_id');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $counted[(int)$r['race_id']] = (int)$r['n'];
        try {
            $st = $pdo->prepare("SELECT race_id, COUNT(*) AS n FROM shadow_predictions WHERE race_id IN ($ph) GROUP BY race_id");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $shadow[(int)$r['race_id']] = (int)$r['n'];
        } catch (PDOException $e) { /* 影運用のテーブルが無い */ }
    }
}
$excluded = function (string $d): bool {
    foreach (public_excluded_periods() as [$f, $t]) if ($d >= $f && $d <= $t) return true;
    return false;
};

$summary = ['early' => 0, 'late' => 0, 'late_midnight_ok' => 0, 'order' => 0, 'warnings' => 0,
            'warning_races_counted' => 0, 'warning_strategies_counted' => 0, 'warning_strategies_counted_public' => 0,
            'warning_races_shadow' => 0];
$warnings = [];
$midnight_days = [];
foreach ($list as $a) {
    $id = (int)$a['id'];
    $a['strategies_counted'] = $counted[$id] ?? 0;
    $a['public'] = !$excluded($a['date']);
    $a['shadow_rows'] = $shadow[$id] ?? 0;
    if ($a['type'] === 'late' && $a['midnight_ok']) {
        $summary['late_midnight_ok']++;
        $midnight_days[$a['date'] . ' ' . $a['venue']] = $a['series_title'];
        continue;
    }
    $summary[$a['type']]++;
    $summary['warnings']++;
    if ($a['strategies_counted'] > 0) {
        $summary['warning_races_counted']++;
        $summary['warning_strategies_counted'] += $a['strategies_counted'];
        if ($a['public']) $summary['warning_strategies_counted_public'] += $a['strategies_counted'];
    }
    if ($a['shadow_rows'] > 0) $summary['warning_races_shadow']++;
    $a['text'] = schedule_warning_text($a);
    $warnings[] = $a;
}

// 2026-07-06 15時まで、出走表の取込み(scrape_racelist.py)は会場コード15以降の場名が1つずれていた(commit 6d98807)。
// その間の出走表・締切時刻は隣の場のもの(成績・払戻は場名で取り込むので正しい)。場ごとのレース数と、成績に入っている買い目を数える
$shift = [];
$st = $pdo->prepare("SELECT r.venue, COUNT(DISTINCT r.id) AS races,
        COUNT(DISTINCT CASE WHEN r.scheduled_time IS NOT NULL THEN r.id END) AS with_time,
        COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM results x WHERE x.race_id = r.id AND x.actual_rank = 1) THEN r.id END) AS with_result,
        MIN(r.date) AS min_d, MAX(r.date) AS max_d
    FROM races r WHERE r.date <= '2026-07-06' AND r.venue IN ('高松','丸亀','児島','宮島','徳山','下関','若松','芦屋','福岡','唐津','大村')
    GROUP BY r.venue");
$st->execute();
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $shift[$r['venue']] = $r + ['strategies_counted' => 0, 'cost' => 0, 'payout' => 0];
$st = $pdo->prepare("SELECT r.venue, COUNT(*) AS n, COALESCE(SUM(sr.cost), 0) AS cost, COALESCE(SUM(sr.payout), 0) AS payout
    FROM strategy_results sr JOIN races r ON r.id = sr.race_id
    WHERE r.date <= '2026-07-06' AND r.venue IN ('高松','丸亀','児島','宮島','徳山','下関','若松','芦屋','福岡','唐津','大村')"
    . pre_deadline_sql('sr') . ' GROUP BY r.venue');
$st->execute();
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $shift[$r['venue']]['strategies_counted'] = (int)$r['n'];
    $shift[$r['venue']]['cost'] = (int)$r['cost'];
    $shift[$r['venue']]['payout'] = (int)$r['payout'];
}
$st = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(sr.cost), 0) AS cost, COALESCE(SUM(sr.payout), 0) AS payout, MIN(r.date) AS min_d
    FROM strategy_results sr JOIN races r ON r.id = sr.race_id WHERE r.date <= '2026-07-06'" . pre_deadline_sql('sr'));
$st->execute();
$shift_all = $st->fetch(PDO::FETCH_ASSOC);

echo json_encode([
    'from' => $from, 'to' => $to,
    'venue_shift_until_20260706' => ['by_venue' => $shift, 'all_venues_counted' => $shift_all],
    'rules' => ['earliest' => SCHEDULE_EARLIEST, 'latest' => SCHEDULE_LATEST, 'latest_midnight' => SCHEDULE_LATEST_MIDNIGHT],
    'summary' => $summary,
    'warnings' => $warnings,
    'midnight_days' => $midnight_days,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
