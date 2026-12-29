<?php
/**
 * admin.php  管理画面トップ
 *
 * 1. いまの状態(2026-12-29〜。要対応・今使っている方式・次の判定の予定と終わった判定の結果)
 * 2. 本日のデータ取得(展示・オッズの取得率は締切を過ぎたレースだけ) / ジョブの実行状況(GitHub Actions API・画面側で取得)
 * 3. モデル運用(参照モデル・切り替え履歴・1着的中率) / 影運用(判定前の期間は成績を出さない) / 戦略ロジック
 * 4. 直近7日と全期間の成績(成績・回収率ページと同じ replay_cv_rows)
 * 5. データ品質・毎時ヘルスチェック / 管理ツール
 * データは admin_status_lib.php の admin_page_data。重い集計は置いた結果を使う(毎時 admin_refresh.php が計算し直す)。
 * WAF 制約: CSS はページ内 <style> のみ、JS はテンプレートリテラル(バッククォート)を使わない。
 */
$page_t0 = microtime(true);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/generate_strategies.php';  // 戦略ロジックの定数(TOKKA_POINTS 等)の表示用。関数定義のみ
require_once __DIR__ . '/admin_status_lib.php';     // 管理画面のデータ
require_once __DIR__ . '/admin_views.php';          // 影運用の表(av_shadow_first_tables など)
$user = current_user();
if (!$user || !$user['is_admin']) {
    http_response_code(403);
    echo '<p>管理者権限が必要です</p>';
    exit;
}

session_write_close();   // 集計のあいだ、同じ人の別の画面を待たせない
$now   = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
$today = substr($now, 0, 10);

// ヘルスチェックの項目の名前
$HC_NAMES  = ['racelist' => '出走表', 'odds' => 'オッズ', 'strategies' => '買い目', 'results' => '成績・買い目', 'schedule' => '締切時刻', 'completeness' => 'データのそろい具合', 'blocked' => '公式サイトの403で止まった回'];
$HC_STATUS = ['ok' => '正常', 'retrying' => '自動再実行中', 'alert' => '要対応', 'pending' => '判定前'];

$db_error = null;
$data = null;
try {
    $data = admin_page_data(get_db(), $now);
} catch (Exception $e) {
    $db_error = $e->getMessage();
}
if ($data === null) {   // 集計できないときも画面は出す(要対応に理由を出す)
    $data = ['today' => ['races' => 0, 'venues' => 0, 'closed' => 0, 'cancelled' => 0, 'exhibit_total' => 0, 'exhibit_filled' => 0, 'odds_races' => 0, 'before_last' => null, 'odds_last' => null],
             'health' => [], 'hc_stale' => null, 'strat_points' => [], 'recent' => null, 'top1_daily' => [], 'completeness' => [], 'strat_timing' => [],
             'judges' => [], 'cached_at' => null, 'sec' => []];
}
$alerts = admin_alerts($data, $HC_NAMES);
if ($db_error !== null) array_unshift($alerts, 'DB の集計に失敗しました: ' . $db_error);

// ── 表示用ヘルパ ─────────────────────────────────────────────────────
function rate_pct($num, $den) { return $den > 0 ? round($num / $den * 100, 1) : null; }
function rate_class($pct) {
    if ($pct === null) return 'na';
    return $pct >= 95 ? 'ok' : ($pct >= 80 ? 'warn' : 'danger');
}
// 割合の表示(小数1桁固定。null は '-')
function pct($p) { return $p !== null ? sprintf('%.1f%%', $p) : '-'; }
function hhmm($ts) { return $ts ? date('H:i', strtotime($ts)) : '-'; }
function model_badge(string $model): string {
    $cls = strpos($model, 'v3w') === 0 ? 'v3w' : ($model === 'v2' ? 'v2' : 'other');
    return '<span class="model-badge ' . $cls . '">' . htmlspecialchars(model_label($model)) . '</span>';
}
function signed_class($a, $b) {
    if ($a === null || $b === null) return '';
    return $a > $b ? 'better' : ($a < $b ? 'worse' : '');
}

$td = $data['today'];
// 取得率は締切を過ぎたレース(中止を除く)だけ。色もそれで決める
$exhibit_pct = rate_pct($td['exhibit_filled'], $td['exhibit_total']);
$odds_pct    = rate_pct($td['odds_races'], $td['closed']);

// モデル運用状況(累計)
$top1_sum    = ms_sum_top1($data['top1_daily']);
$v3w_pct     = rate_pct($top1_sum['v3w_hits'],        $top1_sum['races']);
$v2_pct      = rate_pct($top1_sum['v2_hits'],         $top1_sum['races']);
$lane1_pct   = rate_pct($top1_sum['lane1_wins'],      $top1_sum['races']);
$l1rank_pct  = rate_pct($top1_sum['v3w_lane1_rank1'], $top1_sum['races']);

// 日別表(新しい日が上): 結果確定データの無い日は、データ品質の問題(欠損等)に該当するときだけ行を出す
$top1_rows = [];
for ($d = $today; $d >= V3W_PRODUCTION_FROM; $d = date('Y-m-d', strtotime($d . ' -1 day'))) {
    $issue = data_quality_issue_on($d, ['leak', 'gap']);  // 戦略ロジック変更('change')は1着的中の日別表には関係しない
    if (isset($data['top1_daily'][$d])) {
        $top1_rows[] = ['date' => $d, 't' => $data['top1_daily'][$d], 'issue' => $issue];
    } elseif ($issue) {
        $top1_rows[] = ['date' => $d, 't' => null, 'issue' => $issue];
    }
}
// 同じ注意(欠損など)で続く日は1行にまとめる(2026-12-06〜。11/19〜11/29 が1日1行で続いていた)
$top1_rows = admin_merge_issue_rows($top1_rows);

/**
 * 画面に出す文から内部の名前を外す(2026-12-06〜): ファイル名の括弧書き「(design_….md)」「(docs/….md)」と、
 * モデルの内部の名前(「補正版 v3w」にそろえる)。値・判定は変えない。元の文は「詳しく」・各ツールのページにある
 */
function admin_plain(string $s): string {
    $s = preg_replace(['/[((]v3w_cal_a(?:_eq)?[))]/u', '/[((][^()()]*\.md[^()()]*[))]/u'], '', $s);
    return str_replace('較正済み v3w', '補正版 v3w', $s);
}

/** 1着的中率の日別表で、注意(欠損など)だけの日が続く部分を1行にまとめる。行は新しい日付から並ぶ。'date' は「始め〜終わり」 */
function admin_merge_issue_rows(array $rows): array {
    $out = [];
    foreach ($rows as $r) {
        $n = count($out);
        if ($r['t'] === null && $n && $out[$n - 1]['t'] === null && ($out[$n - 1]['issue']['type'] ?? null) === ($r['issue']['type'] ?? null)) {
            $out[$n - 1]['from'] = $r['date'];
            continue;
        }
        if ($r['t'] === null) $r['from'] = $r['date'];
        $out[] = $r;
    }
    foreach ($out as &$r) {
        if ($r['t'] === null && $r['from'] !== $r['date']) $r['date'] = $r['from'] . '〜' . substr($r['date'], 5);
    }
    unset($r);
    return $out;
}

// データ品質の注意(成績データの開始日〜本日に該当するもの)
$dq_issues = data_quality_issues(ADMIN_DATA_FROM, $today);
$dq_open = array_values(array_filter($dq_issues, fn($i) => $i['to'] >= date('Y-m-d', strtotime($today . ' -30 day'))));   // 直近30日にかかるもの(開いておく)
$dq_old  = array_values(array_filter($dq_issues, fn($i) => $i['to'] < date('Y-m-d', strtotime($today . ' -30 day'))));
$DQ_LABELS = ['leak' => 'リーク込み', 'gap' => '欠損', 'change' => 'ロジック変更', 'mislabel' => '場の取り違え', 'rebuilt' => '締切後の作り直し'];

// 買い目の初回生成時刻と締切: 期間別の集計と直近14日の日別(締切前に生成された割合)
function timing_sum(array $days, string $from, string $to): array {
    $s = ['races' => 0, 'before_deadline' => 0, 'after_deadline' => 0, 'unknown' => 0];
    foreach ($days as $d => $t) {
        if ($d < $from || $d > $to) continue;
        foreach ($s as $k => $_) $s[$k] += $t[$k];
    }
    return $s;
}
$timing_open = [
    '締切前に作る仕組みの導入後(2026-11-05〜)' => timing_sum($data['strat_timing'], '2026-11-05', $today),
    'うち、保存した買い目を成績に使う期間(' . REPLAY_CV_SAVED_FROM . '〜)' => timing_sum($data['strat_timing'], REPLAY_CV_SAVED_FROM, $today),
];
$timing_old = [
    '導入前(' . ADMIN_DATA_FROM . '〜2026-11-04)' => timing_sum($data['strat_timing'], ADMIN_DATA_FROM, '2026-11-04'),
    '全期間(' . ADMIN_DATA_FROM . '〜)'           => timing_sum($data['strat_timing'], ADMIN_DATA_FROM, $today),
];
$timing_recent = array_slice($data['strat_timing'], -14, null, true);
krsort($timing_recent);

// 戦略ロジックの表示(generate_strategies.php の定数から組み立てる。exact=全レースこの点数になるはずの戦略)
$STRATEGY_LOGIC = [
    '的中特化' => [
        'text'   => '予想上位' . TOKKA_POOL_SIZE . '艇の3連単から Harville 確率の高い順に' . TOKKA_POINTS . '点('
                    . date('n/j', strtotime(TOKKA_FROM_DATE)) . '〜。それ以前は上位' . TOKKA_LEGACY_POOL . '艇から' . TOKKA_LEGACY_POINTS . '点)',
        'points' => TOKKA_POINTS . '点',
        'exact'  => TOKKA_POINTS,
    ],
    'バランス' => [
        'text'   => '予想1・2位を1着に固定 × 上位4艇から2・3着(オッズ' . (int)BALANCE_MAX_ODDS . '倍超は除外)',
        'points' => '最大12点',
        'exact'  => null,
    ],
    '一撃重視' => [
        'text'   => '予想1位を1着に固定 × 2〜4位から2・3着(オッズ' . (int)ICHIGEKI_MIN_ODDS . '倍未満は除外)',
        'points' => '最大6点',
        'exact'  => null,
    ],
    '絞り込み' => [
        'text'   => '予想上位3艇の3連単6通りから Harville 確率の高い順に3点',
        'points' => '3点',
        'exact'  => 3,
    ],
];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 管理画面</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; line-height: 1; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; }
.back-btn:hover { background: var(--navy-weak); }
.page-title-row { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
.container { max-width: 900px; margin: 0 auto; padding: 20px 16px; }

h2.sub { font-size: 14px; font-weight: 700; margin: 22px 0 10px; color: var(--ink); }
h2.sub:first-of-type { margin-top: 4px; }
.dash-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; }
.dcard { background: var(--bg); border: 1px solid var(--line); border-radius: 8px; padding: 12px 14px; }
.dcard-label { font-size: 12px; color: var(--sub); margin-bottom: 4px; }
.dcard-val { font-size: 22px; font-weight: 700; color: var(--navy); line-height: 1.2; }
.dcard-sub { font-size: 12px; color: var(--sub); margin-top: 3px; }
.dcard.ok     .dcard-val { color: var(--navy); }
.dcard.warn   { border-color: var(--gold); background: var(--gold-weak); }
.dcard.warn   .dcard-val { color: var(--gold); }
.dcard.danger { border-color: var(--line); background: var(--minus-weak); }
.dcard.danger .dcard-val { color: var(--minus); }
.dcard.v3     { border-color: var(--navy); background: var(--navy-weak); }
.better { color: var(--navy); font-weight: 700; }
.worse  { color: var(--minus); }
.no-data { color: var(--sub); }
.note { font-size: 12px; color: var(--sub); margin-top: 8px; line-height: 1.6; }
.error-box { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 4px; padding: 12px 16px; color: var(--minus); margin-bottom: 16px; font-size: 12px; }

.table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; border: 1px solid var(--line); }
.table-wrap.scroll-y { max-height: 360px; overflow-y: auto; }
table.dash { width: 100%; min-width: 480px; border-collapse: collapse; background: var(--surface); }
table.dash th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 7px 10px; text-align: center; border-bottom: 2px solid var(--line); white-space: nowrap; }
table.dash td { padding: 7px 10px; text-align: center; font-size: 13px; border-bottom: 1px solid var(--line); }
table.dash tr:last-child td { border-bottom: none; }
table.dash tr.total-row td { font-weight: 700; background: var(--bg); }
table.dash tr.issue-row td { color: var(--sub); background: var(--bg); font-size: 12px; }

.job-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 12px; font-weight: 700; }
.job-badge.success { background: var(--navy-weak); color: var(--navy); }
.job-badge.failure { background: var(--minus-weak); color: var(--minus); }
.job-badge.cancelled { background: var(--bg); color: var(--sub); }
.job-badge.running { background: var(--navy-weak); color: var(--navy); }
.job-badge.waiting { background: var(--bg); color: var(--sub); }
.job-badge.unknown { background: var(--bg); color: var(--sub); }

.model-badge { white-space: nowrap; display: inline-block; padding: 1px 8px; border-radius: 4px; font-size: 12px; font-weight: 700; }
.model-badge.v3w { background: var(--navy-weak); color: var(--navy); }
.model-badge.v2  { background: var(--gold-weak); color: var(--gold); }
.model-badge.other { background: var(--bg); color: var(--sub); }
.ref-list { font-size: 12px; line-height: 1.8; }
.history { font-size: 12px; color: var(--ink); line-height: 1.8; margin: 8px 0 12px; }
.history b { color: var(--navy); margin-right: 6px; }
.history a { color: var(--navy); }
h3.dq-sub { font-size: 13px; margin: 14px 0 6px; color: var(--ink); }
td.logic-cell { text-align: left; white-space: normal; min-width: 220px; font-size: 12px; }

.dq-list { list-style: none; }
.dq-item { border: 1px solid var(--gold); background: var(--gold-weak); border-radius: 4px; padding: 10px 14px; margin-bottom: 8px; font-size: 12px; line-height: 1.6; color: var(--ink); }
.dq-item.gap { border-color: var(--line); background: var(--bg); }
.dq-tag { display: inline-block; font-size: 12px; font-weight: 700; padding: 1px 8px; border-radius: 4px; margin-right: 6px; background: var(--gold-weak); color: var(--gold); }
.dq-item.gap .dq-tag { background: var(--line); color: var(--sub); }
.dq-period { font-weight: 700; margin-right: 6px; }

.tool-group { margin-bottom: 22px; }
.tool-group h3 { font-size: 12px; font-weight: 700; color: var(--sub); letter-spacing: 0.04em; margin-bottom: 8px; border-left: 2px solid var(--line); padding-left: 6px; }
.tool-link { display: block; padding: 12px 14px; border: 1px solid var(--line); border-radius: 4px; margin-bottom: 8px; text-decoration: none; color: var(--ink); background: var(--surface); transition: background 0.15s; }
.tool-link:hover { background: var(--bg); }
.tool-link strong { display: block; font-size: 14px; margin-bottom: 2px; color: var(--navy); }
.tool-link span { font-size: 12px; color: var(--sub); }
.tool-group.legacy .tool-link { background: var(--bg); }
.tool-group.legacy .tool-link strong { color: var(--sub); }
.tool-note { padding: 12px 14px; border: 1px dashed var(--line); border-radius: 8px; margin-bottom: 8px; background: var(--bg); }
.tool-note strong { display: block; font-size: 14px; margin-bottom: 2px; color: var(--sub); }
.tool-note span { font-size: 12px; color: var(--sub); }
/* 2026-12-06〜 目次・「詳しく」の折りたたみ・折り返さない列 */
.toc { display: flex; flex-wrap: wrap; gap: 6px 8px; margin: 0 0 18px; padding: 12px 14px; background: var(--navy-weak); border: 1px solid var(--line); border-radius: 4px; }
.toc a { font-size: 12px; color: var(--navy); text-decoration: none; padding: 4px 8px; border: 1px solid var(--line); border-radius: 4px; background: var(--surface); white-space: nowrap; }
.toc a.ext { font-weight: 700; }
details.more { margin-top: 6px; }
details.more summary { font-size: 12px; color: var(--navy); cursor: pointer; }
details.more .note { margin-top: 4px; }
td.name, th.name { white-space: nowrap; text-align: left; }
table.dash.fit { min-width: 0; }
table.dash th.grp { border-bottom: 1px solid var(--line); }
h2.sub { scroll-margin-top: 12px; }
table.dash td:first-child, td.nw { white-space: nowrap; }
.note a, .cache-line a { color: var(--navy); }
details.more + .dash-grid { margin-top: 10px; }
/* 2026-12-29〜 いまの状態 */
.now-box { border: 1px solid var(--line); border-radius: 8px; background: var(--surface); padding: 14px 16px; margin-bottom: 16px; }
.now-box h2.sub { margin: 0 0 8px; }
.now-box h3 { font-size: 12px; font-weight: 700; color: var(--sub); margin: 14px 0 6px; }
.now-ok { font-size: 14px; font-weight: 700; color: var(--navy); background: var(--navy-weak); border-radius: 4px; padding: 8px 12px; }
.now-box .error-box { margin-bottom: 8px; line-height: 1.7; overflow-wrap: anywhere; }
.now-box .error-box ul { margin: 4px 0 0 18px; }
.now-models { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 6px; font-size: 13px; }
.now-models div { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; border: 1px solid var(--line); border-radius: 4px; padding: 6px 10px; }
.now-list { list-style: none; font-size: 13px; line-height: 1.7; }
.now-list li { padding: 6px 0; border-top: 1px solid var(--line); }
.now-list li:first-child { border-top: none; }
.now-list .when { color: var(--sub); font-size: 12px; display: block; }
.cache-line { font-size: 12px; color: var(--sub); margin: 0 0 12px; }
.cache-line button { font-size: 12px; color: var(--navy); background: var(--surface); border: 1px solid var(--line); border-radius: 4px; padding: 3px 10px; margin-left: 6px; cursor: pointer; }
/* 影運用の表(admin_views.php の av_table)をこの画面でも使う */
h2.av-h { font-size: 13px; font-weight: 700; margin: 14px 0 4px; color: var(--ink); }
.av-desc { font-size: 12px; color: var(--sub); line-height: 1.6; margin-bottom: 6px; }
.av-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border: 1px solid var(--line); border-radius: 8px; }
table.av { width: 100%; border-collapse: collapse; background: var(--surface); }
table.av th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 7px 10px; border-bottom: 2px solid var(--line); white-space: nowrap; text-align: center; }
table.av td { padding: 6px 10px; font-size: 13px; border-bottom: 1px solid var(--line); text-align: right; white-space: nowrap; }
table.av td.l { text-align: left; white-space: normal; min-width: 11em; }
table.av td.c { text-align: center; }
table.av tr.total td { font-weight: 700; background: var(--bg); }
</style>
</head>
<body>

  <?php include 'header.php'; ?>

<div class="dashboard-container">

  <script>var ACTIVE_NAV = 'admin';</script>
  <?php include 'sidebar.php'; ?>

  <main class="main-content">
  <div class="container">

  <div class="page-title-row">
    <a class="back-btn" href="index.php">&larr;</a>
    <h2 class="section-title">管理画面</h2>
  </div>

  <section class="now-box" id="sec-now">
    <h2 class="sub">いまの状態(<?= htmlspecialchars(date('n/j H:i', strtotime($now))) ?>)</h2>
    <?php if (!empty($data['hc_stale'])): $hs = $data['hc_stale']; ?>
    <div class="error-box" id="hc-stale">
      <b>毎時のヘルスチェックが止まっている可能性があります</b>:
      <?php if ($hs['last'] === null): ?>記録がありません。
      <?php else: ?>最後の記録は <?= htmlspecialchars(substr($hs['last'], 5, 11)) ?>(<?= floor($hs['minutes'] / 60) ?>時間<?= $hs['minutes'] % 60 ?>分前)。<?php endif; ?>
      いつもは毎時 :20 ごろに記録されます。cron-job.org の起動と、Actions の「ヘルスチェック(毎時)」の実行・ログの [RECORD ERROR] を確かめてください(<?= HC_STALE_MIN / 60 ?>時間以上空いたら表示。夜間 <?= HC_STALE_DAY_FROM ?> までは判定しない)。
    </div>
    <?php endif; ?>
    <?php if ($alerts): ?>
    <div class="error-box"><b>要対応 <?= count($alerts) ?>件</b>
      <ul><?php foreach ($alerts as $a): ?><li><?= htmlspecialchars($a) ?></li><?php endforeach; ?></ul>
    </div>
    <?php elseif (empty($data['hc_stale'])): ?>
    <p class="now-ok">問題なし</p>
    <?php endif; ?>

    <h3>今使っている方式</h3>
    <div class="now-models">
      <?php foreach (STRATEGY_MODEL_MAP as $type => $m): ?><div><?= htmlspecialchars($type) ?> <?= model_badge($m) ?></div><?php endforeach; ?>
      <div>予測の表示 <?= model_badge(PREDICTION_DISPLAY_MODEL) ?></div>
    </div>

    <?php $j_next = array_filter($data['judges'], fn($j) => !$j['done']); $j_done = array_reverse(array_filter($data['judges'], fn($j) => $j['done'])); ?>
    <?php if ($j_next): ?>
    <h3>次の判定の予定</h3>
    <ul class="now-list">
      <?php foreach ($j_next as $j): ?>
      <li><b><?= av_md($j['judge_on']) ?> 以降</b>: <?= htmlspecialchars($j['title']) ?><span class="when">対象 <?= av_md($j['from']) ?>〜<?= av_md($j['to']) ?>・いま <?= number_format($j['races']) ?>レース</span></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($j_done): ?>
    <h3>終わった判定</h3>
    <ul class="now-list">
      <?php foreach ($j_done as $j): ?>
      <li><?= htmlspecialchars($j['title']) ?>: <?= htmlspecialchars($j['text']) ?><span class="when">対象 <?= av_md($j['from']) ?>〜<?= av_md($j['to']) ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>

  <nav class="toc" aria-label="目次">
    <a href="#sec-now">いまの状態</a><a href="#sec-today">本日のデータ取得</a><a href="#sec-jobs">ジョブ実行状況</a><a href="#sec-model">モデル運用</a>
    <a href="#sec-shadow">影運用</a><a href="#sec-logic">戦略ロジック</a><a href="#sec-recent">直近7日の成績</a>
    <a href="#sec-dq">データ品質</a><a href="#sec-tools">管理ツール</a>
    <a class="ext" href="shadow_status.php">影運用の詳細 &rarr;</a><a class="ext" href="performance_admin.php">成績の内訳 &rarr;</a>
  </nav>

  <p class="cache-line" id="cacheLine"<?= $data['cached_at'] ? ' data-at="' . htmlspecialchars($data['cached_at']) . '"' : '' ?>>
    1着的中率・影運用のレース数・データのそろい具合・生成時刻は <?= $data['cached_at'] ? htmlspecialchars(date('n/j H:i', strtotime($data['cached_at']))) : '-' ?> の集計(毎時、自動で集計し直します)
    <button type="button" id="refreshBtn">集計し直す</button> <span id="refreshMsg"></span>
  </p>

  <!-- ── 1. 本日のデータ取得状況 ─────────────────────────────── -->
  <h2 class="sub" id="sec-today">本日のデータ取得状況(<?= htmlspecialchars($today) ?>)</h2>
  <div class="dash-grid">
    <div class="dcard">
      <div class="dcard-label">開催</div>
      <div class="dcard-val"><?= $td['venues'] ?>会場</div>
      <div class="dcard-sub"><?= $td['races'] ?>レース(締切済み <?= $td['closed'] ?><?= $td['cancelled'] ? '・中止 ' . $td['cancelled'] : '' ?>)</div>
    </div>
    <div class="dcard <?= rate_class($exhibit_pct) ?>">
      <div class="dcard-label">直前情報(展示タイム)取得率</div>
      <div class="dcard-val"><?= pct($exhibit_pct) ?></div>
      <div class="dcard-sub">締切済み <?= number_format($td['exhibit_filled']) ?>/<?= number_format($td['exhibit_total']) ?>艇 ・ 最終 <?= hhmm($td['before_last']) ?></div>
    </div>
    <div class="dcard <?= rate_class($odds_pct) ?>">
      <div class="dcard-label">オッズ取得率</div>
      <div class="dcard-val"><?= pct($odds_pct) ?></div>
      <div class="dcard-sub">締切済み <?= $td['odds_races'] ?>/<?= $td['closed'] ?>レース ・ 最終 <?= hhmm($td['odds_last']) ?></div>
    </div>
  </div>
  <p class="note">※ 締切を過ぎたレース(中止を除く)だけで計算しています。欠場の艇は展示タイムが無いので、100%にならない日があります。80%を切ったら取得ジョブの失敗を疑ってください。</p>

  <!-- ── 2. ジョブ実行状況(GitHub Actions・クライアント側で遅延取得) ── -->
  <h2 class="sub" id="sec-jobs">直近のジョブ実行状況</h2>
  <div class="table-wrap">
    <table class="dash" id="jobTable">
      <thead>
        <tr><th>ワークフロー</th><th>最新の結果</th><th>最終成功</th><th>直近10回</th></tr>
      </thead>
      <tbody>
        <tr data-wf="boatrace.yml"><td>日次データ取得</td><td colspan="3" class="no-data">読み込み中…</td></tr>
        <tr data-wf="live.yml"><td>直前情報・オッズ・日中の結果</td><td colspan="3" class="no-data">読み込み中…</td></tr>
      </tbody>
    </table>
  </div>
  <p class="note">※ 取得に失敗したときは、上の「最終」時刻からジョブが動いているかを判断してください。</p>
  <details class="more"><summary>詳しく</summary><p class="note">GitHub Actions API から取得(公開リポジトリ・未認証、60回/時の制限あり)。日次データ取得 = boatrace.yml、直前情報・オッズ・日中の結果 = live.yml。</p></details>

  <!-- ── 3. モデル運用状況 ──────────────────────────────────── -->
  <h2 class="sub" id="sec-model">モデル運用状況</h2>
  <div class="table-wrap">
    <table class="dash">
      <thead>
        <tr>
          <th>参照モデル</th>
          <?php foreach (STRATEGY_MODEL_MAP as $type => $m): ?><th><?= htmlspecialchars($type) ?></th><?php endforeach; ?>
          <th>予測表示</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>現在</td>
          <?php foreach (STRATEGY_MODEL_MAP as $type => $m): ?><td><?= model_badge($m) ?></td><?php endforeach; ?>
          <td><?= model_badge(PREDICTION_DISPLAY_MODEL) ?></td>
        </tr>
      </tbody>
    </table>
  </div>
  <div class="history">
    <?php foreach (MODEL_SWITCH_HISTORY as $h): ?>
      <div><b><?= htmlspecialchars($h['date']) ?></b><?= htmlspecialchars(admin_plain($h['text'])) ?></div>
    <?php endforeach; ?>
    <div>v3w の予測が無いレースは <?= model_badge(STRATEGY_MODEL_FALLBACK) ?> で買い目を作ります。v2 の予測は常に並行保存しています。</div>
  </div>
  <details class="more"><summary>詳しく</summary><div class="note">
    設定は model_switch.php。買い目ごとの実際の参照先は strategies.model_ref に残ります。切り替えの記録:
    <?php foreach (MODEL_SWITCH_HISTORY as $h): if (empty($h['doc'])) continue; ?>
      <a href="<?= htmlspecialchars(REPO_DOC_BASE_URL . $h['doc']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($h['doc']) ?></a>
    <?php endforeach; ?>
  </div></details>

  <div class="dash-grid">
    <div class="dcard v3">
      <div class="dcard-label">v3w 1着的中率(<?= htmlspecialchars(V3W_PRODUCTION_FROM) ?>〜累計)</div>
      <div class="dcard-val"><?= pct($v3w_pct) ?></div>
      <div class="dcard-sub"><?= $top1_sum['v3w_hits'] ?>/<?= $top1_sum['races'] ?>レース(結果確定分)</div>
    </div>
    <div class="dcard">
      <div class="dcard-label">1号艇決め打ち(同レース)</div>
      <div class="dcard-val"><?= pct($lane1_pct) ?></div>
      <div class="dcard-sub">
        <?php if ($v3w_pct !== null && $lane1_pct !== null): ?>
          v3w との差 <span class="<?= signed_class($v3w_pct, $lane1_pct) ?>"><?= sprintf('%+.1f', $v3w_pct - $lane1_pct) ?>pt</span>
        <?php else: ?>結果確定待ち<?php endif; ?>
      </div>
    </div>
    <div class="dcard">
      <div class="dcard-label">v2(並行保存・同レース)</div>
      <div class="dcard-val"><?= pct($v2_pct) ?></div>
      <div class="dcard-sub">
        <?php if ($v3w_pct !== null && $v2_pct !== null): ?>
          v3w との差 <span class="<?= signed_class($v3w_pct, $v2_pct) ?>"><?= sprintf('%+.1f', $v3w_pct - $v2_pct) ?>pt</span>
        <?php else: ?>結果確定待ち<?php endif; ?>
      </div>
    </div>
  </div>

  <div class="table-wrap scroll-y" style="margin-top: 12px;">
    <table class="dash">
      <thead>
        <tr><th>日付</th><th>レース</th><th>v3w</th><th>v2(並行保存)</th><th>1号艇決め打ち</th><th>v3w − 1号艇</th><th>v3w 1号艇1位率</th></tr>
      </thead>
      <tbody>
      <?php if ($top1_sum['races'] > 0): ?>
        <tr class="total-row">
          <td>累計</td>
          <td><?= $top1_sum['races'] ?></td>
          <td><?= pct($v3w_pct) ?></td>
          <td><?= pct($v2_pct) ?></td>
          <td><?= pct($lane1_pct) ?></td>
          <td class="<?= signed_class($v3w_pct, $lane1_pct) ?>"><?= sprintf('%+.1f', $v3w_pct - $lane1_pct) ?></td>
          <td><?= pct($l1rank_pct) ?></td>
        </tr>
      <?php endif; ?>
      <?php foreach ($top1_rows as $row): ?>
        <?php if ($row['t'] === null): ?>
        <tr class="issue-row">
          <td><?= htmlspecialchars($row['date']) ?></td>
          <td colspan="6"><?= htmlspecialchars($DQ_LABELS[$row['issue']['type']] ?? '注意') ?>(「データ品質の注意」参照)</td>
        </tr>
        <?php else:
            $t  = $row['t'];
            $v3 = rate_pct($t['v3w_hits'], $t['races']);
            $l1 = rate_pct($t['lane1_wins'], $t['races']);
        ?>
        <tr>
          <td><?= htmlspecialchars($row['date']) ?></td>
          <td><?= $t['races'] ?></td>
          <td><?= pct($v3) ?></td>
          <td><?= pct(rate_pct($t['v2_hits'], $t['races'])) ?></td>
          <td><?= pct($l1) ?></td>
          <td class="<?= signed_class($v3, $l1) ?>"><?= sprintf('%+.1f', $v3 - $l1) ?></td>
          <td><?= pct(rate_pct($t['v3w_lane1_rank1'], $t['races'])) ?></td>
        </tr>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php if (!$top1_rows): ?>
        <tr><td colspan="7" class="no-data">結果確定済みのレースがありません</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="note">※ 結果の取り込み前に保存された予測と着順の突き合わせ(v2・v3w とも予測があり、結果が確定したレース)。数日〜数週間の差は誤差の範囲です。</p>
  <details class="more"><summary>詳しく</summary><p class="note">v3w = predictions_v2、v2 = predictions。11/04 の再集計(09-30〜11-03、本番 5,043R)では v3w − 1号艇決め打ち = +0.7pt で、有意差はありませんでした(<a href="<?= htmlspecialchars(REPO_DOC_BASE_URL . 'design_v3w_postswitch_20261104.md') ?>" target="_blank" rel="noopener">design_v3w_postswitch_20261104.md</a>)。</p></details>

  <!-- ── 3c. 影運用(admin_status_lib.php の admin_judge_plans。判定前の期間は成績を出さない) ────────────── -->
  <h2 class="sub" id="sec-shadow">影運用(公開せずに試している買い方)</h2>
  <?php if ($j_next): ?>
  <?= av_shadow_pending_table(array_values($j_next)) ?>
  <p class="note">※ 判定日までは、的中率・回収率・差・判定の途中経過を計算も表示もしません。条件は始める前に決めたもので、変えません。</p>
  <?php endif; ?>
  <?php foreach ($j_done as $j): ?>
  <h3 class="dq-sub">終わった判定: <?= htmlspecialchars($j['title']) ?>(<?= av_md($j['from']) ?>〜<?= av_md($j['to']) ?>)</h3>
  <p class="note" style="margin-top: 0;"><b><?= htmlspecialchars($j['text']) ?></b></p>
  <details class="more"><summary>詳しく</summary>
    <?= $j['key'] === 'first' ? av_shadow_first_tables($j['data']) : ($j['key'] === 'ichigeki' ? av_shadow_judge_tables($j['data'], true) : av_view_shadow_blend($j['data'])) ?>
  </details>
  <?php endforeach; ?>
  <p class="note">※ 補正版 v3w は、v3w の1着確率を実際の着順の傾向に合わせて補正したもの。<?= av_md(STRATEGY_CAL_A_FROM) ?> から的中特化・バランス・絞り込みの本番の買い目に使っているので、この3戦略の本番と影の比較はやめました。一撃重視の2回目と混ぜた確率の買い目は、本番には使っていません。</p>
  <details class="more"><summary>詳しく(記録)</summary><p class="note">条件と判定の記録: <a href="<?= htmlspecialchars(REPO_DOC_BASE_URL . 'docs/shadow_v3w_cal_20261205.md') ?>" target="_blank" rel="noopener">補正版 v3w</a> / <a href="<?= htmlspecialchars(REPO_DOC_BASE_URL . 'docs/blend_odds_20261217.md') ?>" target="_blank" rel="noopener">混ぜた確率</a>。日別の表・保存件数・DB の容量は <a href="shadow_status.php">影運用の詳細</a>。</p></details>

  <!-- ── 3b. 戦略ロジック(generate_strategies.php の定数)と本日分の買い目点数 ────────────── -->
  <h2 class="sub" id="sec-logic">戦略ロジック</h2>
  <div class="table-wrap">
    <table class="dash">
      <thead>
        <tr><th class="name">戦略</th><th>参照</th><th>現在のロジック</th><th>想定点数</th><th>本日の点数 平均(最小〜最大)</th><th>本日のレース</th></tr>
      </thead>
      <tbody>
      <?php foreach ($STRATEGY_LOGIC as $type => $lg):
          $pt = $data['strat_points'][$type] ?? null;
          $pt_cls = '';
          if ($pt !== null && $lg['exact'] !== null) {
              $pt_cls = ($pt['min'] === $lg['exact'] && $pt['max'] === $lg['exact']) ? 'better' : 'worse';
          }
      ?>
        <tr>
          <td class="name"><?= htmlspecialchars($type) ?></td>
          <td><?= model_badge(STRATEGY_MODEL_MAP[$type] ?? '-') ?></td>
          <td class="logic-cell"><?= htmlspecialchars($lg['text']) ?></td>
          <td><?= htmlspecialchars($lg['points']) ?></td>
          <td class="<?= $pt_cls ?>">
            <?php if ($pt === null): ?><span class="no-data">未生成</span>
            <?php else: ?><?= sprintf('%.1f', $pt['avg']) ?>点(<?= $pt['min'] ?>〜<?= $pt['max'] ?>)<?php endif; ?>
          </td>
          <td><?= $pt !== null ? $pt['races'] : '<span class="no-data">-</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="note">※ 賭け金はすべて確率比例の傾斜配分(1点平均<?= number_format(STAKE_UNIT) ?>円・最低<?= STAKE_MIN ?>円)。的中特化は全レース <?= TOKKA_POINTS ?>点なら青、外れるレースがあれば赤。</p>
  <details class="more"><summary>詳しく</summary><p class="note">※ ロジックの文言は generate_strategies.php の定数から組み立てています。賭け金はすべて確率比例の傾斜配分(1点平均<?= number_format(STAKE_UNIT) ?>円・最低<?= STAKE_MIN ?>円)。
    本日の点数は strategies に保存済みの買い目(<?= htmlspecialchars($today) ?>、出走表取込み後に生成)で、
    <a href="model_switch_status.php?from=<?= htmlspecialchars($today) ?>&to=<?= htmlspecialchars($today) ?>">model_switch_status.php</a> の strategy_points と同じ集計です。
    的中特化は全レース <?= TOKKA_POINTS ?>点なら青、外れるレースがあれば赤で表示します。</p></details>

  <!-- ── 4. 4戦略の直近成績(成績・回収率ページと同じ replay_cv_rows) ──────────────────── -->
  <h2 class="sub" id="sec-recent">直近7日の成績と全期間</h2>
  <?php $rc = $data['recent']; ?>
  <?php if ($rc === null): ?>
  <p class="note">集計できませんでした</p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="dash fit">
      <thead>
        <tr><th class="name" rowspan="2">戦略</th><th class="grp" colspan="3">直近7日</th><th class="grp" colspan="3">全期間</th><th rowspan="2">回収率の差</th></tr>
        <tr><th>レース</th><th>的中率</th><th>回収率</th><th>レース</th><th>的中率</th><th>回収率</th></tr>
      </thead>
      <tbody>
      <?php foreach (REPLAY_CV_TYPES as $type):
          $k7 = $rc['d7'][$type] ?? null; $ka = $rc['all'][$type] ?? null;
          $diff = $k7 && $ka ? $k7['roi'] - $ka['roi'] : null;
      ?>
        <tr>
          <td class="name"><?= htmlspecialchars($type) ?></td>
          <?php foreach ([$k7, $ka] as $k): ?>
          <td><?= $k ? number_format($k['total_races']) : '-' ?></td><td><?= $k ? pct($k['hit_rate']) : '-' ?></td><td><?= $k ? pct($k['roi'] + 100) : '-' ?></td>
          <?php endforeach; ?>
          <td class="<?= $diff !== null ? ($diff > 0 ? 'better' : ($diff < 0 ? 'worse' : '')) : '' ?>"><?= $diff !== null ? sprintf('%+.1fpt', $diff) : '-' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="note">※ 直近7日 = <?= av_md($rc['from7']) ?>〜今日の清算済み分、全期間 = <?= htmlspecialchars((string)$rc['range']['min_date']) ?>〜(<?= number_format($rc['range']['race_count']) ?>レース)。どちらも<a href="performance.php">成績・回収率ページ</a>と同じ元データで、全期間はそのページの数字と同じです。7日分の回収率はブレが大きく、±10pt 程度の差は誤差の範囲です。</p>
  <details class="more"><summary>詳しく</summary><p class="note">6/29〜12/5 は今の方式で計算し直した成績、12/6〜12/27 の的中特化・バランス・絞り込みは影運用で締切前に保存した補正版 v3w の買い目、一撃重視は 12/6 から、4戦略とも 12/28 からは公開した買い目です。リークのあった期間(8/19〜9/28)は、保存した予想ではなく計算し直した成績なので、リークは含みません。月別の数字と作り方は <a href="performance_admin.php">成績の内訳</a>。</p></details>
  <?php endif; ?>

  <!-- ── 5. データ品質の注意(data_quality.php。performance.php の注記と同じ定数・判定) ── -->
  <h2 class="sub" id="sec-dq">データ品質の注意</h2>
  <?php if (!$dq_issues): ?>
  <p class="note">該当なし</p>
  <?php else: ?>
  <?php $dq_li = function (array $list) use ($DQ_LABELS) { foreach ($list as $iss): ?>
    <li class="dq-item <?= htmlspecialchars($iss['type']) ?>">
      <span class="dq-tag"><?= htmlspecialchars($DQ_LABELS[$iss['type']] ?? $iss['type']) ?></span>
      <span class="dq-period"><?= htmlspecialchars($iss['from'] === $iss['to'] ? $iss['from'] : $iss['from'] . '〜' . $iss['to']) ?></span>
      <?= htmlspecialchars(admin_plain($iss['text'])) ?>
    </li>
  <?php endforeach; }; ?>
  <?php if ($dq_open): ?><ul class="dq-list"><?php $dq_li($dq_open); ?></ul>
  <?php else: ?><p class="note">直近30日に該当する注意はありません</p><?php endif; ?>
  <?php if ($dq_old): ?>
  <details class="more"><summary>30日より前の注意(<?= count($dq_old) ?>件)</summary><ul class="dq-list" style="margin-top: 8px;"><?php $dq_li($dq_old); ?></ul></details>
  <?php endif; ?>
  <?php endif; ?>
  <?php
    $hc_from = date('Y-m-d', strtotime($today . ' -3 days'));
    $hc_bad  = array_values(array_filter($data['health'], fn($h) => $h['status'] !== 'ok'));   // 直近30日の、正常でない行
    $hc_ok   = array_values(array_filter($data['health'], fn($h) => $h['status'] === 'ok' && $h['check_date'] >= $hc_from));
    $hc_table = function (array $list) use ($HC_NAMES, $HC_STATUS) { ?>
  <div class="table-wrap">
    <table class="dash">
      <thead><tr><th>日付</th><th>項目</th><th>状態</th><th>自動再実行</th><th>内容</th><th>最終確認</th></tr></thead>
      <tbody>
      <?php foreach ($list as $h): ?>
        <tr>
          <td><?= htmlspecialchars($h['check_date']) ?></td>
          <td class="nw"><?= htmlspecialchars($HC_NAMES[$h['check_name']] ?? $h['check_name']) ?></td>
          <td class="nw <?= $h['status'] === 'ok' ? 'better' : ($h['status'] === 'alert' ? 'worse' : '') ?>"><?= htmlspecialchars($HC_STATUS[$h['status']] ?? $h['status']) ?></td>
          <td><?= (int)$h['attempts'] ?>回</td>
          <td class="logic-cell"><?= htmlspecialchars((string)$h['detail']) ?></td>
          <td><?= htmlspecialchars(substr((string)$h['updated_at'], 5, 11)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php }; ?>
  <h3 class="dq-sub">毎時ヘルスチェック</h3>
  <?php if ($hc_bad): $hc_table($hc_bad); else: ?>
  <p class="note" style="margin-top: 0;"><?= $data['health'] ? '問題のある行はありません(直近30日)' : '記録なし(毎時のヘルスチェックの実行待ち)' ?></p>
  <?php endif; ?>
  <?php if ($hc_ok): ?>
  <details class="more"><summary>正常な行(直近3日・<?= count($hc_ok) ?>件)</summary><?php $hc_table($hc_ok); ?></details>
  <?php endif; ?>
  <p class="note">※ 毎時、出走表・オッズ・成績・買い目の欠けを確認し、欠けていれば取得をやり直します(同じ日・項目で最大2回)。それでも直らないと「要対応」になります。前日より前の警告も毎時確認し直し、解消したら消えます(中止のレースは未清算に数えません)。</p>
  <details class="more"><summary>詳しく</summary><p class="note">healthcheck.yml(cron-job.org から毎時)が health_check.php で確認し、欠けていれば boatrace.yml を対象日指定で再実行します。前日より前の警告の確認し直しと重い集計は、その最後に admin_refresh.php で行います。</p></details>

  <?php
    $dc_gaps = array_values(array_filter($data['completeness'], fn($d) => $d['status'] === 'gap'));
    $dc_ok = count(array_filter($data['completeness'], fn($d) => $d['status'] === 'ok'));
  ?>
  <h3 class="dq-sub">日ごとのデータのそろい具合</h3>
  <?php if ($dc_gaps): ?>
  <div class="error-box"><b>欠けのある日が <?= count($dc_gaps) ?>日あります</b>(成績ファイルの公式のレース一覧と比べた結果)</div>
  <?php endif; ?>
  <div class="table-wrap">
    <table class="dash">
      <thead><tr><th>日付</th><th>レース</th><th>成績あり</th><th>3連単の払戻あり</th><th>中止・不成立</th><th>欠け</th></tr></thead>
      <tbody>
      <?php foreach ($dc_gaps as $d): ?>
        <tr>
          <td><?= htmlspecialchars($d['date']) ?></td>
          <td><?= (int)$d['races'] ?><?= $d['official'] ? '(公式 ' . (int)$d['official']['races'] . ')' : '' ?></td>
          <td><?= (int)$d['with_results'] ?></td>
          <td><?= (int)$d['with_payouts'] ?></td>
          <td><?= $d['cancelled_or_void'] === null ? '—' : (int)$d['cancelled_or_void'] ?></td>
          <td class="logic-cell worse"><?= htmlspecialchars(implode(' / ', $d['gaps'])) ?>
            <?php foreach ($d['missing'] as $list): ?><br><span class="note"><?= htmlspecialchars(implode('・', $list)) ?></span><?php endforeach; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$dc_gaps): ?><tr><td colspan="6" class="no-data">欠けのある日はありません</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="note">※ <?= ADMIN_DATA_FROM ?>〜前日の <?= $dc_ok + count($dc_gaps) ?>日を確認(欠けなし <?= $dc_ok ?>日)。成績ファイル(払戻表)に並ぶレースと状態(結果あり・中止・3連単不成立)を正として、DB のレース・成績・3連単の払戻と比べます。</p>
  <details class="more"><summary>詳しく</summary><p class="note">公式のレース一覧は夜の成績取込み(download_results.py)が保存します。ファイルの中身(日付・行・払戻)がおかしい日は取込みを止め、Actions の失敗として通知します。前日分は毎時のヘルスチェックでも確認し、欠けていれば成績を取り直します。</p></details>

  <h3 class="dq-sub">締切後に初めて生成された買い目</h3>
  <?php $timing_table = function (array $periods) { ?>
  <div class="table-wrap">
    <table class="dash">
      <thead><tr><th>期間</th><th>レース</th><th>締切前に生成</th><th>締切後に生成</th><th>締切時刻不明</th></tr></thead>
      <tbody>
      <?php foreach ($periods as $label => $t): ?>
        <tr>
          <td class="logic-cell" style="min-width: 13em; white-space: normal;"><?= htmlspecialchars($label) ?></td>
          <td><?= number_format($t['races']) ?></td>
          <td><?= number_format($t['before_deadline']) ?>(<?= pct(rate_pct($t['before_deadline'], $t['races'])) ?>)</td>
          <td class="<?= $t['after_deadline'] > 0 ? 'worse' : '' ?>"><?= number_format($t['after_deadline']) ?>(<?= pct(rate_pct($t['after_deadline'], $t['races'])) ?>)</td>
          <td><?= number_format($t['unknown']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php }; $timing_table($timing_open); ?>
  <details class="more"><summary>11/5 より前と全期間</summary><?php $timing_table($timing_old); ?></details>
  <div class="table-wrap scroll-y" style="margin-top: 8px;">
    <table class="dash">
      <thead><tr><th>日付</th><th>レース</th><th>締切前に生成された割合</th><th>締切後に生成</th></tr></thead>
      <tbody>
      <?php foreach ($timing_recent as $d => $t):
          $n_cancel = $t['after_cancelled'] ?? 0;   // 中止のレースは割合に入れない(中止のあと公式の締切が早い時刻に変わり、締切後に作ったように見える)
          $bp = rate_pct($t['before_deadline'], $t['races'] - $n_cancel); ?>
        <tr>
          <td><?= htmlspecialchars($d) ?></td>
          <td><?= $t['races'] ?></td>
          <td class="<?= $bp !== null ? ($bp >= 95 ? 'better' : 'worse') : '' ?>"><?= pct($bp) ?></td>
          <td><?= $t['after_deadline'] ?><?= $n_cancel ? '(うち中止 ' . $n_cancel . ')' : '' ?><?= !empty($t['after_races']) ? '<br><span class="note">' . htmlspecialchars(implode('・', array_slice($t['after_races'], 0, 10))) . '</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$timing_recent): ?><tr><td colspan="4" class="no-data">データなし</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <p class="note">※ 買い目の初回生成時刻と締切時刻の比較(レース単位)。成績・回収率ページと管理画面の成績のうち、保存した買い目を使う期間(12/6〜)は、締切前に作られた買い目だけを集計しています。日別の割合は中止のレースを除いた値です。</p>
  <details class="more"><summary>詳しく</summary><p class="note">※ 買い目(strategies)の初回生成時刻と締切時刻(races.scheduled_time)の比較。レース単位(4戦略のうち最も早い生成時刻)。
    2026-11-04 までは、閲覧されたレース以外は結果取込み前の夜バッチ(締切後)で初めて買い目が作られていました。
    2026-11-05 から live.yml の各実行(約15分ごと)で締切35分前以内のレースを締切前に生成し、締切後は保存済みの予想・買い目を上書きしません(夜バッチは補完のみ)。
    的中一覧と、成績のうち保存した買い目を使う期間は、<b>締切前に作られた買い目だけ</b>を集計しています
    (締切後に作られた買い目・締切時刻が不明なレースは成績に含めません。データは残しています。data_quality.php の pre_deadline_sql)。<br>
    ※ <b>締切後に生成された買い目のバランス・一撃重視は、オッズ条件(バランス <?= (int)BALANCE_MAX_ODDS ?>倍超を除外・一撃重視 <?= (int)ICHIGEKI_MIN_ODDS ?>倍未満を除外)の判定に確定オッズを使っています</b>
    (締切前に生成された分は生成時点のオッズ)。的中特化・絞り込みはオッズを使わないため影響しません。</p></details>

  <details class="more"><summary>詳しく(公開ページでの扱い)</summary><p class="note">※ 定義は data_quality.php。管理画面ではすべて表示しています。公開ページ(performance.php)では
    注記を<?= PUBLIC_SHOW_DATA_NOTES ? '表示しています' : '表示していません' ?>(PUBLIC_SHOW_DATA_NOTES)。6/29〜12/5 の成績は計算し直したもので、リーク込みの予想は使っていません。保存した買い目を集計する場所では、リーク込み期間・場の取り違え・締切後の作り直しのレースを除いています。</p></details>

  <!-- ── ツールリンク一覧 ────────────────────────────────────── -->
  <h2 class="sub" id="sec-tools" style="margin-top: 28px;">管理ツール</h2>

  <div class="tool-group">
    <h3>モデル運用・監視(読み取り専用)</h3>
    <a class="tool-link" href="model_switch_status.php?from=<?= htmlspecialchars(V3W_PRODUCTION_FROM) ?>&to=<?= htmlspecialchars($today) ?>">
      <strong>モデル切り替え監視(model_switch_status.php)</strong>
      <span>日別の予測の保存状況、買い目・清算のモデル別の件数と成績、保存済み予測の1着的中(from/to で期間指定)</span>
    </a>
    <a class="tool-link" href="shadow_status.php">
      <strong>影運用・締切前オッズ(shadow_status.php)</strong>
      <span>終わった判定の結果とこれからの判定の予定(判定前の成績は出さない)、締切前オッズの保存件数、DB のテーブル別容量</span>
    </a>
    <a class="tool-link" href="performance_admin.php">
      <strong>成績の内訳(performance_admin.php)</strong>
      <span>成績・回収率ページの数字(6/29〜)の月別と計算の方法、公開した買い目だけの成績(12/28〜・v3w 以降・全期間)</span>
    </a>
    <a class="tool-link" href="race_payout_check.php">
      <strong>レース画面の払戻の照合(race_payout_check.php)</strong>
      <span>会員のレース画面に出す的中・払戻が、保存済みの清算と同じかを日ごとに確かめる(差が0件なら正常。from/to で31日まで。JSON)</span>
    </a>
    <a class="tool-link" href="audit_leak_rewrites.php?from=<?= htmlspecialchars(ADMIN_DATA_FROM) ?>&to=<?= htmlspecialchars($today) ?>">
      <strong>リーク書き換え監査(audit_leak_rewrites.php)</strong>
      <span>結果取込み後に予測が書き換えられたレースの日別件数(2026-09-29 以降は0件のはず。from/toで期間指定)</span>
    </a>
  </div>

  <div class="tool-group">
    <h3>戦略シミュレーション(読み取り専用)</h3>
    <a class="tool-link" href="simulate_balance.php?days=30">
      <strong>バランス戦略シミュレーター</strong>
      <span>オッズ上限/バンド/EVフィルタの比較</span>
    </a>
    <a class="tool-link" href="simulate_ichigeki.php?days=14">
      <strong>一撃重視戦略シミュレーター</strong>
      <span>オッズ閾値・選定プールの比較(days=30 以上はデータ量で HTTP 500 になるため既定14日。21日までは動作確認済み)</span>
    </a>
  </div>

  <div class="tool-group">
    <h3>データエクスポート(読み取り専用)</h3>
    <a class="tool-link" href="export_lr_data_v3.php?from=<?php echo $today; ?>&to=<?php echo $today; ?>&stats=1">
      <strong>v3学習用データエクスポート</strong>
      <span>月次再学習用CSV出力(from/toで期間指定)</span>
    </a>
    <a class="tool-link" href="export_odds_payouts_v3.php?from=<?php echo $today; ?>&to=<?php echo $today; ?>&mode=payouts">
      <strong>オッズ・払戻エクスポート</strong>
      <span>オフライン戦略KPI検証用(from/to/modeで指定。mode=odds|payouts|finish)</span>
    </a>
  </div>

  <div class="tool-group">
    <h3>メンテナンス</h3>
    <a class="tool-link" href="backfill_list_run.php">
      <strong>直前情報バックフィル対象一覧</strong>
      <span>exhibit_time/start_timing欠損レースの一覧</span>
    </a>
    <div class="tool-note">
      <strong>払戻バックフィル(backfill_payout.php)</strong>
      <span>POSTリクエスト専用のため直リンクなし。curl等で叩いてください(管理者セッションがあればapi_key不要)</span>
    </div>
  </div>

  <div class="tool-group legacy">
    <h3>旧(役目を終えたツール・参照用)</h3>
    <a class="tool-link" href="replay_status.php">
      <strong>前の再現成績(replay_status.php)</strong>
      <span>12/6 に、補正前の v3w の作り方で計算した参考値。公開ページの成績(12/29〜)は別の計算なので、数字は合わない。今の数字は上の「成績の内訳」</span>
    </a>
    <a class="tool-link" href="shadow_eval_v3.php?from=2026-09-13&to=2026-09-29">
      <strong>v3wシャドウ評価(shadow_eval_v3.php)</strong>
      <span>v3w を本番にする前(9月)の1着的中率・旧ロジックの戦略シミュレーション。今の監視は上の「モデル切り替え監視」を使用</span>
    </a>
    <a class="tool-link" href="analyze_ichigeki.php">
      <strong>一撃重視 詳細分析(一時分析)</strong>
      <span>2026-08〜09 の一撃重視調査用(既定期間 08-28〜09-07)</span>
    </a>
  </div>

  <p class="note" id="page-sec">この画面の表示にかかった時間(サーバー側): <?= sprintf('%.2f', microtime(true) - $page_t0) ?>秒</p>

  </div>
  </main>

</div>

<script>
// app.js を読み込まないページなので #headerDate・#headerLogo をここで設定する
window.addEventListener('DOMContentLoaded', function() {
  var _d = new Date();
  var _days = ['日','月','火','水','木','金','土'];
  var _dateStr = _d.getFullYear() + '年' + (_d.getMonth()+1) + '月' + _d.getDate() + '日 (' + _days[_d.getDay()] + ')';
  var _headerDateEl = document.getElementById('headerDate');
  if (_headerDateEl) _headerDateEl.textContent = _dateStr;
  var _headerLogoEl = document.getElementById('headerLogo');
  if (_headerLogoEl) _headerLogoEl.addEventListener('click', function() { location.href = 'index.php'; });
});

// ── 重い集計を計算し直す(admin_refresh.php)。90分より古ければ、開いたあとに裏で計算し直す ──────
(function() {
  var line = document.getElementById('cacheLine'), btn = document.getElementById('refreshBtn'), msg = document.getElementById('refreshMsg');
  if (!line || !btn) return;
  function run(auto) {
    btn.disabled = true;
    msg.textContent = '集計しています…(10秒ほど)';
    fetch('admin_refresh.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Teiou-Request': '1' }, body: '{}' })
      .then(function(res) { if (!res.ok) throw new Error('HTTP ' + res.status); return res.json(); })
      .then(function() {
        if (auto) { msg.textContent = '新しい集計ができました。'; btn.textContent = '画面に反映する'; btn.disabled = false; btn.onclick = function() { location.reload(); }; }
        else location.reload();
      })
      .catch(function(e) { msg.textContent = '集計に失敗しました(' + e.message + ')'; btn.disabled = false; });
  }
  btn.onclick = function() { run(false); };
  var at = line.getAttribute('data-at');
  if (at && Date.now() - new Date(at.replace(' ', 'T') + '+09:00').getTime() > 90 * 60 * 1000) run(true);
})();

// ── ジョブ実行状況(GitHub Actions API、未認証・公開リポジトリ) ──────
(function() {
  var REPO = 'faeabhgafaafae/teiou';

  // まだ動き出していない状態(GitHub の status)
  function isWaiting(status) {
    return status === 'pending' || status === 'waiting' || status === 'requested';
  }

  function badge(conclusion, status) {
    if (isWaiting(status)) return '<span class="job-badge waiting">待機中</span>';
    if (status === 'in_progress' || status === 'queued') return '<span class="job-badge running">実行中</span>';
    switch (conclusion) {
      case 'success':   return '<span class="job-badge success">成功</span>';
      case 'failure':   return '<span class="job-badge failure">失敗</span>';
      case 'cancelled': return '<span class="job-badge cancelled">キャンセル</span>';
      default:          return '<span class="job-badge unknown">' + (conclusion || '不明') + '</span>';
    }
  }

  function jstTime(iso) {
    if (!iso) return '-';
    return new Date(iso).toLocaleString('ja-JP', { timeZone: 'Asia/Tokyo', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  }

  function render(wf, runs) {
    var tr = document.querySelector('#jobTable tr[data-wf="' + wf + '"]');
    if (!tr) return;
    var name = tr.cells[0].outerHTML;
    if (!runs || !runs.length) {
      tr.innerHTML = name + '<td colspan="3" class="no-data">実行履歴なし</td>';
      return;
    }
    var latest = runs[0];
    var lastSuccess = null;
    var failStreak = 0;
    for (var i = 0; i < runs.length; i++) {
      if (runs[i].conclusion === 'success') { if (!lastSuccess) lastSuccess = runs[i]; }
    }
    for (var j = 0; j < runs.length; j++) {
      if (runs[j].status !== 'completed') continue;         // 実行中はスキップ
      if (runs[j].conclusion === 'failure') { failStreak++; continue; }
      if (runs[j].conclusion === 'cancelled') continue;      // live.ymlのconcurrencyキャンセルは失敗扱いしない
      break;
    }
    var history = runs.slice(0, 10).map(function(r) {
      // 実行中=砂時計 / 成功=紺 / 失敗=赤 / その他=灰 の丸
      // 管理画面は WAF の制約で外部CSS(Font Awesome)を読まないので、CSS の丸で表す
      var c = r.status !== 'completed' ? 'transparent' : (r.conclusion === 'success' ? 'var(--navy)' : (r.conclusion === 'failure' ? 'var(--minus)' : 'var(--sub)'));
      var t = isWaiting(r.status) ? '待機中' : (r.status !== 'completed' ? '実行中' : r.conclusion);
      return '<span title="' + t + '" style="display:inline-block; width:10px; height:10px; border-radius:50%; border:1px solid var(--sub); background:' + c + '; margin-right:2px;"></span>';
    }).join('');
    var latestHtml = badge(latest.conclusion, latest.status);
    if (failStreak >= 2) {
      latestHtml += ' <span class="worse" style="font-size:12px;">連続失敗' + failStreak + '回</span>';
    }
    tr.innerHTML = name +
      '<td>' + latestHtml + '</td>' +
      '<td style="font-size:12px;">' + (lastSuccess ? jstTime(lastSuccess.run_started_at || lastSuccess.created_at) : '<span class="no-data">なし</span>') + '</td>' +
      '<td style="font-size:12px; letter-spacing:2px;" title="左が最新">' + history + '</td>';
  }

  ['boatrace.yml', 'live.yml'].forEach(function(wf) {
    fetch('https://api.github.com/repos/' + REPO + '/actions/workflows/' + wf + '/runs?per_page=10')
      .then(function(res) { if (!res.ok) throw new Error('HTTP ' + res.status); return res.json(); })
      .then(function(json) { render(wf, json.workflow_runs || []); })
      .catch(function(e) {
        var tr = document.querySelector('#jobTable tr[data-wf="' + wf + '"]');
        if (tr) tr.innerHTML = tr.cells[0].outerHTML + '<td colspan="3" class="no-data">取得失敗(' + e.message + ')</td>';
      });
  });
})();
</script>
</body>
</html>
