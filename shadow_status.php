<?php
/**
 * shadow_status.php(読み取り専用・DB書き込みなし。2026-12-05〜)
 * 1. 較正済み v3w(案A)の影運用と本番を、同じレースで比べた成績(shadow_cal_lib.php の shadow_report)
 * 2. 締切前オッズの保存件数(odds_snapshot_lib.php。日別)
 * 3. DB のテーブル別サイズと、odds_snapshots / shadow_predictions の容量の見込み
 * 4. 本番への切り替えの判定(docs/shadow_v3w_cal_20261205.md §5。shadow_judge)
 *
 * 呼び出し: ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD(既定: 影運用の初日〜本日)。管理者ログインでも可。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/shadow_cal_lib.php';
require_once __DIR__ . '/odds_snapshot_lib.php';
require_once __DIR__ . '/shadow_blend_lib.php';   // 混ぜた確率の影運用(docs/blend_odds_20261217.md)
$AV_PAGE = ['title' => '影運用・締切前オッズ', 'purpose' => '較正済み v3w(実験の案A)の影運用を本番と同じレースで比べた成績と、締切前オッズの保存件数・DB 容量を確認する画面。影運用の予想・買い目は公開ページ・成績・会員の表示には出していない。from/to で期間を指定。'];

header('Content-Type: application/json; charset=utf-8');
require_admin_or_api_key($_GET['api_key'] ?? '');

$from = $_GET['from'] ?? SHADOW_CAL_FROM;
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    http_response_code(400);
    echo json_encode(['error' => 'from/to不正'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = get_db();
$report = shadow_report($pdo, $from, $to);
$judge  = shadow_judge($pdo, date('Y-m-d'));   // 切り替えの判定(期間は固定。from/to に関係なく §5 の期間で計算)
// 均等配分案(v3w_cal_a_eq。§5 追記2)と、2つの案の選択
$report_eq = shadow_report($pdo, $from, $to, SHADOW_CAL_EQ_MODEL);
$judge_eq  = shadow_judge($pdo, date('Y-m-d'), SHADOW_CAL_EQ_MODEL);
$choice = [];
foreach ($judge as $i => $j) {
    if (!empty($j['started']) && !empty($judge_eq[$i]['started'])) $choice[] = ['from' => $j['from'], 'to' => $j['to'], 'final' => $j['final']] + shadow_judge_choose($j, $judge_eq[$i]);
}
// 1回目の判定(12-06〜12-19)を、締切ちょうどに作り直されていたレース(REBUILT_RACE_IDS)を除いて計算し直した値(参考。判定は変えない。
// docs/shadow_v3w_cal_20261205.md §7)
$recheck = [];
foreach ([SHADOW_CAL_MODEL, SHADOW_CAL_EQ_MODEL] as $m) {
    $recheck[$m] = shadow_judge($pdo, date('Y-m-d'), $m, REBUILT_RACE_IDS, [SHADOW_JUDGE_PERIODS[0]])[0];
}
// 混ぜた確率で選んだ版(v3w_blend / v3w_blend_eq)。§5 の判定とは別の条件(docs/blend_odds_20261217.md §6)
$blend = ['report' => [], 'judge' => []];
foreach ([SHADOW_BLEND_MODEL, SHADOW_BLEND_EQ_MODEL] as $m) {
    $blend['report'][$m] = shadow_report($pdo, $from, $to, $m);
    $blend['judge'][$m]  = shadow_blend_judge($pdo, date('Y-m-d'), $m);
}
$jb = $blend['judge'][SHADOW_BLEND_MODEL];
$blend['final'] = !empty($jb['final']);
$blend['choice'] = !empty($jb['started']) ? shadow_blend_choose($jb, $blend['judge'][SHADOW_BLEND_EQ_MODEL]) : [];
$snap   = odds_snapshot_daily_counts($pdo, $from, $to);
$sizes  = db_table_sizes($pdo);

// 容量の見込み: 実測の1行あたりサイズ × 1日の行数(保存件数が揃った日の平均)
$proj = [];
foreach (['odds_snapshots' => ['pred', 'last'], 'shadow_predictions' => null] as $t => $kinds) {
    if (!isset($sizes[$t]) || $sizes[$t]['rows'] <= 0) continue;
    $bytes = $sizes[$t]['total_mb'] * 1048576 / $sizes[$t]['rows'];
    $days = 0; $rows = 0;
    if ($kinds) {
        foreach ($snap as $d => $c) if ($c['pred'] + $c['last'] > 0) { $days++; $rows += $c['pred'] + $c['last']; }
    } else {
        foreach ($report['saved'] as $d => $c) { $days++; $rows += $c['saved'] + ($report_eq['saved'][$d]['saved'] ?? 0); }   // 2つの案の合計
    }
    if ($days > 0) {
        $proj[$t] = ['bytes_per_row' => (int)round($bytes), 'rows_per_day' => round($rows / $days, 1)]
                  + odds_snapshot_projection($bytes, $rows / $days);
    }
}
// InnoDB の行数・サイズは概算で、行が少ないうちはページ単位の確保で1行あたりが大きく出るため、中身の長さも出す
try {
    $proj['odds_snapshots_json_avg_bytes'] = (int)round((float)$pdo->query('SELECT AVG(LENGTH(odds_json)) FROM odds_snapshots')->fetchColumn());
} catch (PDOException $e) {}
$db_total = 0.0;
foreach ($sizes as $s) $db_total += $s['total_mb'];

av_output([
    'from' => $from, 'to' => $to,
    'shadow' => $report,
    'judge' => $judge,
    'shadow_eq' => $report_eq,
    'judge_eq' => $judge_eq,
    'choice' => $choice,
    'recheck_rebuilt' => $recheck,
    'blend' => $blend,
    'odds_snapshots_daily' => $snap,
    'db' => ['total_mb' => round($db_total, 1), 'tables' => $sizes, 'projection' => $proj],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT, 'shadow_status', $AV_PAGE);
