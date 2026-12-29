<?php
/**
 * shadow_status.php(読み取り専用・DB書き込みなし。2026-12-05〜)
 * 1. 影運用の判定(admin_status_lib.php の admin_judge_plans)。期間が終わった判定は結果と比べた成績、
 *    判定前の期間は 期間・集まったレース数・判定日 だけ(的中率・回収率・差・途中の判定は、計算も表示もしない。JSON も同じ。2026-12-29〜)
 * 2. 締切前オッズ・影運用の保存件数(日別)
 * 3. DB のテーブル別サイズと、odds_snapshots / shadow_predictions の容量の見込み
 *
 * 呼び出し: ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD(保存件数の期間。既定: 影運用の初日〜本日)。管理者ログインでも可。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/shadow_cal_lib.php';
require_once __DIR__ . '/odds_snapshot_lib.php';
require_once __DIR__ . '/admin_status_lib.php';   // 判定の予定と結果(置いてある結果を読むだけ)
$AV_PAGE = ['title' => '影運用・締切前オッズ', 'purpose' => '新しい買い方を、公開せずに本番と同じレースで試した記録(影運用)。終わった判定の結果と、これからの判定の予定、締切前オッズの保存件数・DB 容量。from/to で保存件数の期間を指定。'];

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
$now = date('Y-m-d H:i:s');
$plans = [];
foreach (admin_judge_plans(substr($now, 0, 10)) as $p) {
    $r = admin_cached($pdo, $p['cache'], $now, false)['data'];
    $plans[] = $p + ($p['done'] ? ['text' => admin_judge_text($p, $r), 'data' => $r] : ['races' => $r['races'], 'days' => $r['days']]);
}
$saved    = shadow_saved_counts($pdo, $from, $to);
$saved_eq = shadow_saved_counts($pdo, $from, $to, SHADOW_CAL_EQ_MODEL);
// 1回目の判定(12-06〜12-19)を、締切ちょうどに作り直されていたレース(REBUILT_RACE_IDS)を除いて計算し直した値(参考。判定は変えない。
// docs/shadow_v3w_cal_20261205.md §7)
$recheck = [];
foreach (av_wants_json() ? [SHADOW_CAL_MODEL, SHADOW_CAL_EQ_MODEL] : [] as $m) {   // JSON だけ(画面には出していない)
    $recheck[$m] = shadow_judge($pdo, date('Y-m-d'), $m, REBUILT_RACE_IDS, [SHADOW_JUDGE_PERIODS[0]])[0];
}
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
        foreach ($saved as $d => $c) { $days++; $rows += $c['saved'] + ($saved_eq[$d]['saved'] ?? 0); }   // 2つの案の合計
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
    'plans' => $plans,
    'recheck_rebuilt' => $recheck,
    'saved' => $saved,
    'odds_snapshots_daily' => $snap,
    'db' => ['total_mb' => round($db_total, 1), 'tables' => $sizes, 'projection' => $proj],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT, 'shadow_status', $AV_PAGE);
