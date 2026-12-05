<?php
/**
 * replay_status.php — 再現成績(現行の予想方式 v3w の作り方で 6/29 から計算し直した参考値)の管理画面(2026-12-06〜)。
 * 読み取り専用・DB書き込みなし。管理者ログインまたは api_key。公開ページ(performance.php など)には載せない・リンクしない。
 *
 * 1. 期間の集計(全期間・9/29〜・11/5〜12/1): 再現と本番の実績(公開の成績と同じ範囲)
 * 2. 月別の回収率・的中率の折れ線(4戦略。本番の実績がある月は破線で重ねる)
 * 3. 累積の回収率の推移
 * 4. 月別の表(各月の予想に使ったモデルの学習期間・日数)
 * 5. 9/29〜の本番の実績との比べ合わせ(同じレース)と差の原因(replay_report.py が計算して保存した表)
 * 再現の値は replay_save.php で保存したもの(replay_lib.php)。本番の実績はここで DB から集計する。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/replay_lib.php';
require_once __DIR__ . '/data_quality.php';
$AV_PAGE = ['title' => '再現成績(現行方式で6/29から計算し直した参考値)', 'purpose' => '現行の予想方式(v3w の作り方)で、運用開始の 6/29 から今までを計算し直した成績。各月の予想は、その月より前のデータだけで学習し直したモデルで作った(ウォークフォワード)。買い目は本番と同じ関数、払戻は公式の払戻金。本番の予想・買い目・公開の成績は変えておらず、公開ページには載せていない。'];

require_admin_or_api_key($_GET['api_key'] ?? '');

$pdo = get_db();
$rp = replay_load($pdo);
$main = $rp['daily']['wf'] ?? [];
$noex = $rp['daily']['wf_noex'] ?? [];
$dates = array_keys($main);
$first = $dates ? min($dates) : '2026-07-01';
$last  = $dates ? max($dates) : date('Y-m-d');
$actual = replay_actual_daily($pdo, '2026-06-29', $last);

$periods = [];
foreach (['全期間' => [$first, $last], '9/29〜(本番が v3w)' => ['2026-09-29', $last], '11/5〜12/1' => ['2026-11-05', '2026-12-01']] as $name => [$f, $t]) {
    $periods[$name] = ['from' => $f, 'to' => $t, 'replay' => replay_sum($main, $f, $t), 'noex' => replay_sum($noex, $f, $t),
                       'actual' => replay_sum($actual, $name === '全期間' ? '2026-06-29' : $f, $t)];
}
av_output([
    'meta' => $rp['meta'],
    'saved_at' => $rp['saved_at'],
    'periods' => $periods,
    'monthly' => ['replay' => $main ? replay_monthly($main) : [], 'actual' => replay_monthly($actual)],
    'cumulative' => ['replay' => replay_cumulative($main), 'actual' => replay_cumulative($actual)],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT, 'replay_status', $AV_PAGE);
