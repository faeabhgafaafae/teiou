<?php
/**
 * replay_status.php — 再現成績(現行の予想方式 v3w の作り方で 6/29 から計算し直した参考値)の管理画面(2026-12-06〜)。
 * 読み取り専用・DB書き込みなし。管理者ログインまたは api_key。公開ページ(performance.php など)には載せない・リンクしない。
 *
 * 画面(2026-12-06 作り直し。performance.php と同じ部品・見た目。表示は admin_views.php の av_view_replay_status):
 * 1. 期間の切り替え(全期間 / 9/29〜 / 11/5〜12/1。下のカード・グラフ・表が連動)
 * 2. 戦略カード(4戦略+合計。再現の的中率・回収率・レース数と、本番の実績・差)
 * 3. 推移のグラフ(回収率 / 的中率 / 累積の回収率。全戦略 = 再現4本、戦略1つ = 再現(実線)と本番(破線))
 * 4. 月別の表(学習の日数。7月は学習2日で色つき)
 * 5. 折りたたみ: 本番の実績との比べ合わせ・一撃重視・差の原因・注記
 * 再現の値は replay_save.php で保存したもの(replay_lib.php)。本番の実績はここで DB から集計する。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/replay_lib.php';
require_once __DIR__ . '/data_quality.php';
// 一番上の注意書きは2行以内(スマホ幅でも)。詳しい説明は画面の「注記」(折りたたみ)へ
$AV_PAGE = ['title' => '再現成績(現行方式で6/29から計算し直した参考値)', 'purpose' => '参考値です。公開ページには載せていません。オッズの条件は確定オッズで代用しています。'];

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
    // 2026-12-06〜 画面の期間の切り替え(週ごとの点)に使う日別の値と、表示の選択(?period=&metric=&strategy=)
    'daily' => ['replay' => $main, 'actual' => $actual],
    'view' => av_rp_view(['period' => $_GET['period'] ?? '', 'metric' => $_GET['metric'] ?? '', 'strategy' => $_GET['strategy'] ?? '']),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT, 'replay_status', $AV_PAGE);
