<?php
/**
 * admin_timing.php — 管理画面の集計ごとの秒数(読み取り専用。2026-12-29〜)。?api_key=xxx または管理者ログイン。
 * 秒数だけを返す(集計の中身は返さない)。set=old は 2026-12-29 に直す前の管理画面が開くたびに行っていた集計。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/health_lib.php';
require_once __DIR__ . '/day_completeness_lib.php';
require_once __DIR__ . '/shadow_cal_lib.php';
require_admin_or_api_key($_GET['api_key'] ?? '');
set_time_limit(120);
$pdo = get_db();
$t = date('Y-m-d'); $f = '2026-06-29';
$jobs = [
    'races_today'    => fn() => $pdo->query("SELECT COUNT(*) FROM entries e JOIN races r ON r.id = e.race_id WHERE r.date = '$t' AND e.exhibit_time IS NOT NULL")->fetchColumn(),
    'top1_daily'     => fn() => ms_top1_daily($pdo, V3W_PRODUCTION_FROM, $t),
    'health'         => fn() => hc_list($pdo, date('Y-m-d', strtotime('-3 days'))),
    'completeness'   => fn() => dc_days($pdo, $f, $t, $t),
    'strat_timing'   => fn() => ms_strategy_timing($pdo, $f, $t),
    'strat_points'   => fn() => ms_strategy_points($pdo, $t, $t),
    'shadow_report'  => fn() => shadow_report($pdo, SHADOW_CAL_FROM, $t),
    'shadow_judge'   => fn() => shadow_judge($pdo, $t),
    'shadow_report_eq' => fn() => shadow_report($pdo, SHADOW_CAL_FROM, $t, SHADOW_CAL_EQ_MODEL),
    'shadow_judge_eq'  => fn() => shadow_judge($pdo, $t, SHADOW_CAL_EQ_MODEL),
    'strat_7d'       => fn() => ms_strategy_results($pdo, date('Y-m-d', strtotime('-6 days')), $t),
    'strat_all'      => fn() => $pdo->query("SELECT s.strategy_type, COUNT(sr.id), SUM(sr.is_hit), SUM(sr.cost), SUM(sr.payout) FROM strategy_results sr
                                  JOIN strategies s ON s.id = sr.strategy_id WHERE 1=1" . pre_deadline_sql('sr') . ' GROUP BY s.strategy_type')->fetchAll(),
];
$out = []; $all = microtime(true);
foreach ($jobs as $k => $fn) {
    $s = microtime(true);
    try { $fn(); $out[$k] = round(microtime(true) - $s, 2); } catch (Throwable $e) { $out[$k] = 'error'; }
}
json_response(['at' => date('Y-m-d H:i:s'), 'sec' => $out, 'total' => round(microtime(true) - $all, 2), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576)]);
