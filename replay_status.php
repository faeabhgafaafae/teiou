<?php
/**
 * replay_status.php — 再現成績(現行の予想方式 v3w の作り方で 6/29 から計算し直した参考値)の管理画面(2026-12-06〜)。
 * 読み取り専用・DB書き込みなし。管理者ログインまたは api_key。公開ページ(performance.php など)には載せない・リンクしない。
 *
 * 画面(2026-12-06 作り直し): 成績・回収率(performance.php)と同じ部品・クラス・グラフの関数を使う
 *   (performance-parts.css / performance-charts.js / strategy-colors.js)。数字・計算は replay_lib.php のまま。
 *   1. 期間のプルダウン(全期間 / 9/29〜 / 11/5〜12/1)と説明文の帯。下の全体サマリー・推移・月別が連動する
 *   2. 全体サマリー: 4戦略の 対象レース数・的中率・投資額・払戻額・回収率(再現の値だけ)
 *   3. 本番の実績との比較(同じレース): 9/29〜の本番の公開の成績に入っている同じレースで比べた表(期間に関係なく固定)
 *   4. 戦略別 成績の推移: 集計単位(月次 / 週次)と戦略のプルダウン、的中率・回収率・累積の回収率のグラフ。
 *      本番の実績の線は、戦略を1つ選んだときだけ破線で重ねる
 *   5. 月別: 学習の日数と各戦略の的中率 / 回収率(7月は学習2日で色つき)
 *   6. 一番下の折りたたみ: 詳しい説明・一撃重視・差の原因・注記
 * ?format=json は従来どおり av_output の JSON。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/replay_lib.php';
require_once __DIR__ . '/data_quality.php';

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
if (($_GET['format'] ?? '') === 'json') {
    av_output([
        'meta' => $rp['meta'],
        'saved_at' => $rp['saved_at'],
        'periods' => $periods,
        'monthly' => ['replay' => $main ? replay_monthly($main) : [], 'actual' => replay_monthly($actual)],
        'cumulative' => ['replay' => replay_cumulative($main), 'actual' => replay_cumulative($actual)],
        'daily' => ['replay' => $main, 'actual' => $actual],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT, 'replay_status', ['title' => '', 'purpose' => '']);
    exit;
}

$meta = $rp['meta'] ?? [];
$chk = $meta['check'] ?? [];
const RS_MIN_ACTUAL = ['month' => 300, 'week' => 100];   // 本番の実績の点を出す最低レース数(1点あたり)

// 画面に渡すデータ(期間ごと)。JS(performance.php と同じ書き方)で描く
$view = [];
foreach (['all' => ['全期間', '全期間(' . $first . '〜' . $last . ')', 'month'],
          'v3w' => ['9/29〜(本番が v3w)', '9/29〜(2026-09-29〜' . $last . '。本番が v3w の期間)', 'week'],
          'nov' => ['11/5〜12/1', '11/5〜12/1(2026-11-05〜12-01)', 'week']] as $id => [$key, $label, $unit]) {
    $p = $periods[$key];
    $in = array_filter($main, fn($k) => $k >= $p['from'] && $k <= $p['to'], ARRAY_FILTER_USE_KEY);
    $months = [];
    foreach (($in ? replay_monthly($in) : []) as $m => $tp) {
        $mm = $meta['models'][$m] ?? [];
        $months[] = ['month' => $m, 'train_days' => $mm['train_days'] ?? null,
                     'types' => array_map(fn($x) => ['hit_rate' => $x['hit_rate'], 'roi' => $x['roi']], $tp)];
    }
    $a_from = $id === 'all' ? '2026-06-29' : $p['from'];
    $series = [];
    foreach (['month', 'week'] as $u) {
        $series[$u] = ['replay' => replay_series($main, $p['from'], $p['to'], $u),
                       'actual' => replay_series($actual, $a_from, $p['to'], $u, RS_MIN_ACTUAL[$u])];
    }
    $view[$id] = ['label' => $label, 'from' => $p['from'], 'to' => $p['to'], 'unit' => $unit,
                  'summary' => array_map(fn($t) => ['strategy_type' => $t] + $p['replay'][$t], REPLAY_TYPES),
                  'series' => $series, 'months' => $months];
}

function rs_e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rs_pct($v): string { return $v === null ? '-' : sprintf('%.1f%%', (float)$v); }
function rs_ci(array $ci): string { return sprintf('%+.1fpt [%+.1f, %+.1f]', $ci[0], $ci[1], $ci[2]); }
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 再現成績</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="performance-parts.css?v=<?= filemtime(__DIR__ . '/performance-parts.css') ?>">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
/* このページだけの部品(折りたたみ・学習が少ない月の行)。ほかは performance-parts.css(performance.php と共通) */
table.data-table tr.few td { background: var(--gold-weak); }
.few-tag { display: inline-block; margin-left: 6px; font-size: 12px; font-weight: 700; color: var(--gold); }
table.data-table td.l, table.data-table th.l { text-align: left; }
details.fold { border: 1px solid var(--line); border-radius: 8px; background: var(--surface); margin-bottom: 10px; }
details.fold summary { cursor: pointer; padding: 12px 16px; font-size: 14px; font-weight: 700; color: var(--ink); }
details.fold .fold-body { padding: 0 16px 16px; }
.fold-body p, .fold-body li { font-size: 12px; color: var(--sub); line-height: 1.7; }
.fold-body ul { padding-left: 18px; margin-bottom: 10px; }
.fold-body h3 { font-size: 13px; color: var(--ink); margin: 14px 0 6px; }
.fold-body .table-wrap { margin-bottom: 8px; }
.sub-note { font-size: 12px; color: var(--sub); line-height: 1.6; margin-top: 8px; }
</style>
<script src="strategy-colors.js?v=<?php echo (int)@filemtime(__DIR__ . '/strategy-colors.js'); ?>"></script>
<script src="performance-charts.js?v=<?php echo (int)@filemtime(__DIR__ . '/performance-charts.js'); ?>"></script>
</head>
<body>
  <?php include __DIR__ . '/header.php'; ?>
<div class="dashboard-container">
  <script>var ACTIVE_NAV = 'admin';</script>
  <?php include __DIR__ . '/sidebar.php'; ?>
  <main class="main-content">
  <div class="container">

  <div class="page-title-row">
    <a class="back-btn" href="admin.php" title="管理画面へ">&larr;</a>
    <h2 class="section-title">再現成績</h2>
  </div>
  <div class="note">参考値です。公開ページには載せていません。オッズの条件は確定オッズで代用しています。</div>

<?php if (!$main): ?>
  <div class="error-msg">再現成績はまだ保存されていません(tools/replay_20261206/ で計算して replay_save.php で保存する)。</div>
<?php else: ?>
  <!-- 期間フィルタ: 全体サマリー/推移/月別に連動 -->
  <div class="period-filter">
    <label for="periodSelect">集計期間</label>
    <select id="periodSelect">
      <?php foreach ($view as $id => $v): ?>
      <option value="<?= rs_e($id) ?>"><?= rs_e($v['label']) ?></option>
      <?php endforeach; ?>
    </select>
    <p class="period-desc" id="periodDesc"></p>
  </div>

  <div class="card">
    <h2>全体サマリー</h2>
    <div id="summaryResult"></div>
  </div>

  <div class="card">
    <h2>本番の実績との比較(同じレース)</h2>
    <?php if (!empty($chk['rows'])): ?>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>戦略</th><th>本番 的中率</th><th>再現 的中率</th><th>差</th><th>本番 回収率</th><th>再現 回収率</th><th>差 [95%]</th></tr></thead>
        <tbody>
        <?php foreach ($chk['rows'] as $r): ?>
          <tr><td><?= rs_e($r['type']) ?></td><td><?= rs_pct($r['actual']['hit_rate']) ?></td><td><?= rs_pct($r['replay']['hit_rate']) ?></td>
            <td><?= rs_e(sprintf('%+.1fpt', $r['replay']['hit_rate'] - $r['actual']['hit_rate'])) ?></td>
            <td><?= rs_pct($r['actual']['roi']) ?></td><td><?= rs_pct($r['replay']['roi']) ?></td><td><?= rs_e(rs_ci($r['roi_diff_ci'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="sub-note"><?= rs_e(($chk['from'] ?? '') . '〜' . ($chk['to'] ?? '')) ?> の本番の公開の成績に入っている同じ <?= number_format((int)$chk['races']) ?>R で比べた値(上の期間の切り替えとは連動しない)。差 = 再現 − 本番。[95%] は日単位のブートストラップの区間。一撃重視は本番が 10/8 から v2(下の「一撃重視」)。</p>
    <?php else: ?>
    <div class="error-msg">比較の表はまだ保存されていません</div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>戦略別 成績の推移(的中率・回収率)</h2>
    <div class="filter-row">
      <label for="bucketSelect">集計単位:</label>
      <select id="bucketSelect">
        <option value="month">月次</option>
        <option value="week">週次(月曜起点)</option>
      </select>
      <label for="strategySelect">戦略:</label>
      <select id="strategySelect">
        <option value="">全戦略</option>
        <?php foreach (REPLAY_TYPES as $t): ?><option value="<?= rs_e($t) ?>"><?= rs_e($t) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div id="trendResult"></div>
  </div>

  <div class="card">
    <h2>月別</h2>
    <div id="monthResult"></div>
  </div>

  <details class="fold">
    <summary>詳しい説明・注記</summary>
    <div class="fold-body">
      <ul>
        <li>現行の予想方式(v3w の作り方)で、運用開始の 6/29 から計算し直した参考値。本番の予想・買い目・公開の成績(実績)は変えていない。成績・回収率のページなど公開ページには載せていない。</li>
        <li>計算: <?= rs_e($meta['computed_at'] ?? '-') ?>(保存 <?= rs_e($rp['saved_at'] ?? '-') ?>)。対象: <?= rs_e(implode('〜', $meta['range'] ?? [])) ?>。欠損期間 11/19〜11/29・場の取り違え・中止・不成立は除外(本番の成績と同じ扱い)。</li>
        <li>モデル: 各月、その月より前のデータだけで v3w と同じ作り方(22項目・重み付き学習・同じ設定)で学習し直した(ウォークフォワード)。学習の手順は、本番 v3w の学習データで学習すると本番の定数と一致することを確認済み。7月は学習に使える期間が 6/29〜6/30 の2日しかない。6/29・6/30 は学習データが無いので予測していない。</li>
        <li>買い目: 本番と同じ関数・同じ賭け金配分で4戦略。的中特化はすべての日で現行のロジック(上位5艇から15点)。一撃重視も v3w で作った。</li>
        <li>オッズの条件(バランスの100倍超え除外・一撃重視の15倍未満除外): 締切前のオッズが残っていないので、保存されている最後のオッズ(ほとんどがレース後の確定オッズ)で代用した。</li>
        <li>払戻: 本番の清算と同じ計算(公式の払戻金 × 賭け金 ÷ 100、同着は両方、欠場・フライング・出遅れの艇を含む組は返還)。</li>
        <li>入力: レース日より前の成績と締切前の直前情報(展示タイム・展示ST)だけ。風速・波高は締切前の値が残っていないので学習データの中央値で埋めた。再現成績は「締切前の情報がそろっていた場合の v3w」の値(本番は、締切前の最後の予測の時点で展示がまだ取り込まれていないレースがあった)。</li>
        <li>推移のグラフ: 回収率は performance.php と同じく「回収率 − 100%」で描く(0 の線 = 回収率 100%)。本番の実績は、戦略を1つ選んだときだけ破線で重ね、1点の本番のレースが <?= RS_MIN_ACTUAL['month'] ?>R(月次)・<?= RS_MIN_ACTUAL['week'] ?>R(週次)未満の点は出さない。本番の実績は公開の成績と同じ範囲(リーク込み期間 8/19〜9/28・場の取り違えを除く、締切前に作られた買い目)で、9/29 より前の本番は v2。</li>
        <li>手順とコード: docs/replay_v3w_20261206.md、tools/replay_20261206/。</li>
      </ul>
      <h3>期間の集計(再現と本番の実績。レースの集合は違う)</h3>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th class="l">期間</th><th>戦略</th><th>再現 R</th><th>再現 的中率</th><th>再現 回収率</th><th>本番 R</th><th>本番 的中率</th><th>本番 回収率</th><th>参考 展示なし 回収率</th></tr></thead>
          <tbody>
          <?php foreach ($periods as $name => $p): foreach (array_merge(REPLAY_TYPES, ['合計']) as $t): $r = $p['replay'][$t]; $a = $p['actual'][$t]; ?>
            <tr><td class="l"><?= rs_e($name) ?></td><td><?= rs_e($t) ?></td><td><?= number_format($r['n']) ?></td><td><?= rs_pct($r['hit_rate']) ?></td><td><?= rs_pct($r['roi']) ?></td>
              <td><?= number_format($a['n']) ?></td><td><?= rs_pct($a['hit_rate']) ?></td><td><?= rs_pct($a['roi']) ?></td><td><?= rs_pct($p['noex'][$t]['roi'] ?? null) ?></td></tr>
          <?php endforeach; endforeach; ?>
          </tbody>
        </table>
      </div>
      <p>「参考 展示なし」= 同じモデルで展示タイム・展示ST を使わずに予測した回収率。</p>
    </div>
  </details>

  <?php if (!empty($chk['ichigeki'])): ?>
  <details class="fold">
    <summary>一撃重視</summary>
    <div class="fold-body">
      <p>9/29〜10/7 は本番も v3w。10/8〜は本番が v2 なので参考。</p>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th class="l">期間</th><th>R</th><th>本番 的中率</th><th>本番 回収率</th><th>再現 的中率</th><th>再現 回収率</th></tr></thead>
          <tbody>
          <?php foreach ($chk['ichigeki'] as $r): ?>
            <tr><td class="l"><?= rs_e($r['period']) ?></td><td><?= number_format((int)$r['actual']['n']) ?></td><td><?= rs_pct($r['actual']['hit_rate']) ?></td><td><?= rs_pct($r['actual']['roi']) ?></td>
              <td><?= rs_pct($r['replay']['hit_rate']) ?></td><td><?= rs_pct($r['replay']['roi']) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </details>
  <?php endif; ?>

  <?php if (!empty($chk['cause'])): ?>
  <details class="fold">
    <summary>差の原因</summary>
    <div class="fold-body">
      <p>本番の v3w の予測が締切前に保存されているレースで、本番の確率に一番近い再現の条件で分けた。「同じ」= 入力が同じ、「展示なし」= 本番が最後に予測した時点で展示タイム・展示ST がまだ取り込まれていなかった、「その他」= 当地成績・モーターなどの入力が違った。入力が同じレースでは再現と本番はほぼ同じ。再現は本番の v3w の定数・当時の買い目ロジックで計算した値。</p>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th class="l">本番の予測</th><th>R</th><th>戦略</th><th>本番 的中率 / 回収率</th><th>再現 的中率 / 回収率</th><th>回収率の差 [95%]</th></tr></thead>
          <tbody>
          <?php foreach ($chk['cause'] as $r): ?>
            <tr><td class="l"><?= rs_e($r['group']) ?></td><td><?= number_format((int)$r['races']) ?></td><td><?= rs_e($r['type']) ?></td>
              <td><?= rs_pct($r['actual']['hit_rate']) ?> / <?= rs_pct($r['actual']['roi']) ?></td>
              <td><?= rs_pct($r['v3w_asof']['hit_rate']) ?> / <?= rs_pct($r['v3w_asof']['roi']) ?></td><td><?= rs_e(rs_ci($r['roi_diff_ci'])) ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </details>
  <?php endif; ?>
<?php endif; ?>

  </div>
  </main>
</div>

<?php if ($main): ?>
<script>
// app.js を読み込まないページなので #headerDate・#headerLogo をここで設定する(admin.php と同じ)
window.addEventListener('DOMContentLoaded', function() {
  var d = new Date();
  var days = ['日','月','火','水','木','金','土'];
  var el = document.getElementById('headerDate');
  if (el) el.textContent = d.getFullYear() + '年' + (d.getMonth() + 1) + '月' + d.getDate() + '日 (' + days[d.getDay()] + ')';
  var logo = document.getElementById('headerLogo');
  if (logo) logo.addEventListener('click', function() { location.href = 'index.php'; });
});

// 再現成績のデータ(replay_lib.php。期間ごと)。描き方は performance.php と同じ(performance-charts.js)
var REPLAY = <?= json_encode($view, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
var TYPES = <?= json_encode(REPLAY_TYPES, JSON_UNESCAPED_UNICODE) ?>;
var MIN_ACTUAL = <?= json_encode(RS_MIN_ACTUAL) ?>;

function periodData() { return REPLAY[document.getElementById('periodSelect').value] || REPLAY.all; }
function pct1(v) { return (v === null || v === undefined) ? '-' : Number(v).toFixed(1) + '%'; }
function makeError(text) { var d = document.createElement('div'); d.className = 'error-msg'; d.textContent = text; return d; }

function updatePeriodDesc() {
  var p = periodData();
  document.getElementById('periodDesc').textContent = p.from + '〜' + p.to + ' の再現成績です(各月の予想は、その月より前のデータだけで学習し直したモデルで作った値)。'
    + '買い目は本番と同じ関数、払戻は公式の払戻金。11/19〜11/29 は欠損期間で集計から除いています。';
}

// 全体サマリー(performance.php の loadSummary と同じカード。再現の値だけ)
function renderSummary() {
  var el = document.getElementById('summaryResult');
  el.textContent = '';
  var grid = document.createElement('div');
  grid.className = 'strategy-grid';
  periodData().summary.forEach(function(s) {
    var card = document.createElement('div');
    card.className = 'card strategy-card';
    var name = document.createElement('div');
    name.className = 'strategy-card-name';
    name.textContent = s.strategy_type;
    card.appendChild(name);
    var rows = [
      ['対象レース数', s.n.toLocaleString() + '件'],
      ['的中率', pct1(s.hit_rate)],
      ['投資額', s.cost.toLocaleString() + '円'],
      ['払戻額', s.payout.toLocaleString() + '円'],
      ['回収率', pct1(s.roi)]
    ];
    rows.forEach(function(r) {
      var rowEl = document.createElement('div');
      rowEl.className = 'strategy-card-row';
      var lbl = document.createElement('span');
      lbl.textContent = r[0];
      var val = document.createElement('strong');
      val.textContent = r[1];
      rowEl.appendChild(lbl); rowEl.appendChild(val);
      card.appendChild(rowEl);
    });
    grid.appendChild(card);
  });
  el.appendChild(grid);
}

// 推移(performance.php の loadDaily と同じ並び: 的中率 → 回収率。その下に累積の回収率)
function chartTitle(text, first) {
  var t = document.createElement('div');
  t.style.fontSize = '12px'; t.style.fontWeight = '700'; t.style.color = 'var(--sub)'; t.style.margin = first ? '8px 0 4px' : '18px 0 4px';
  t.textContent = text;
  return t;
}
function renderTrend() {
  var el = document.getElementById('trendResult');
  el.textContent = '';
  var p = periodData();
  var unit = document.getElementById('bucketSelect').value;
  var only = document.getElementById('strategySelect').value;
  var ser = p.series[unit];
  var rows = [];
  var names = [];
  var opts;
  if (!only) {
    rows = ser.replay;
    names = TYPES.slice();
    opts = { dots: true };
  } else {
    ser.replay.forEach(function(r) { if (r.strategy_type === only) rows.push(Object.assign({}, r, { series: '再現' })); });
    ser.actual.forEach(function(r) { if (r.strategy_type === only) rows.push(Object.assign({}, r, { series: '本番の実績' })); });
    names = ['再現', '本番の実績'];
    opts = { seriesKey: 'series', dots: true, colorOf: function() { return strategyChartColor(only); },
             dashed: function(n) { return n === '本番の実績'; },
             labelOf: function(n) { return n === '本番の実績' ? '本番の実績(破線)' : '再現(' + only + ')'; } };
  }
  var order = [];
  ser.replay.forEach(function(r) { if (order.indexOf(r.date) === -1) order.push(r.date); });
  ser.actual.forEach(function(r) { if (order.indexOf(r.date) === -1) order.push(r.date); });
  order.sort();
  opts.dateOrder = order;
  if (!rows.length) { el.appendChild(makeError('データがありません')); return; }

  var note = document.createElement('div');
  note.className = 'note';
  note.textContent = (unit === 'week' ? '各週(月曜起点)の合算値です。x軸のラベルはその週の月曜日の日付(期間の最初の週は期間の初日)です。' : '各月の合算値です。')
    + (only ? '本番の実績は破線で、1点の本番のレースが ' + MIN_ACTUAL[unit] + 'R 未満の点は出していません。' : '戦略を1つ選ぶと、本番の実績を破線で重ねて表示します。')
    + '点にカーソルを合わせると値が出ます。';
  el.appendChild(note);

  var metric = function(k) { return rows.filter(function(r) { return r[k] !== undefined && r[k] !== null; }); };
  var legendOpts = only ? opts : {};
  el.appendChild(chartTitle('的中率(%)の推移', true));
  el.appendChild(buildLegend(names, legendOpts));
  el.appendChild(buildTrendChart(metric('hit_rate'), 'hit_rate', '%', opts));
  el.appendChild(chartTitle('回収率の推移(回収率−100%。0% で回収率100%)', false));
  el.appendChild(buildLegend(names, legendOpts));
  el.appendChild(buildTrendChart(metric('roi'), 'roi', '%', opts));
  el.appendChild(chartTitle('累積の回収率の推移(期間の初めからの累積。回収率−100%)', false));
  el.appendChild(buildLegend(names, legendOpts));
  el.appendChild(buildTrendChart(metric('cum_roi'), 'cum_roi', '%', opts));
}

// 月別(performance.php の表と同じ書式)。学習が7日未満の月(7月 = 2日)は色つき
function renderMonths() {
  var el = document.getElementById('monthResult');
  el.textContent = '';
  var p = periodData();
  var wrap = document.createElement('div');
  wrap.className = 'table-wrap';
  var table = document.createElement('table');
  table.className = 'data-table';
  var thead = document.createElement('thead');
  var hrow = document.createElement('tr');
  ['月', '学習の日数'].concat(TYPES.map(function(t) { return t + ' 的中率 / 回収率'; })).forEach(function(h) {
    var th = document.createElement('th'); th.textContent = h; hrow.appendChild(th);
  });
  thead.appendChild(hrow); table.appendChild(thead);
  var tbody = document.createElement('tbody');
  var few = false;
  p.months.forEach(function(m) {
    var tr = document.createElement('tr');
    var short = m.train_days !== null && m.train_days < 7;
    if (short) { tr.className = 'few'; few = true; }
    var td = document.createElement('td'); td.textContent = Number(m.month.slice(5)) + '月'; tr.appendChild(td);
    td = document.createElement('td'); td.textContent = m.train_days === null ? '-' : m.train_days + '日';
    if (short) { var tag = document.createElement('span'); tag.className = 'few-tag'; tag.textContent = '参考にならない'; td.appendChild(tag); }
    tr.appendChild(td);
    TYPES.forEach(function(t) {
      var c = document.createElement('td'); c.textContent = pct1(m.types[t].hit_rate) + ' / ' + pct1(m.types[t].roi); tr.appendChild(c);
    });
    tbody.appendChild(tr);
  });
  table.appendChild(tbody); wrap.appendChild(table); el.appendChild(wrap);
  var note = document.createElement('p');
  note.className = 'sub-note';
  note.textContent = '学習の日数 = その月の予想に使ったモデルを学習したデータの日数(その月より前の全期間)。'
    + (few ? '7月は学習が 6/29〜6/30 の2日分しかなく、参考になりません(色つきの行)。' : '')
    + (periodData() !== REPLAY.all ? '期間の途中から・途中までの月は、期間に入る日だけの値です。' : '');
  el.appendChild(note);
}

function renderAll() { updatePeriodDesc(); renderSummary(); renderTrend(); renderMonths(); }
document.getElementById('periodSelect').addEventListener('change', function() {
  document.getElementById('bucketSelect').value = periodData().unit;   // 期間を変えたら、その期間の既定の集計単位に戻す
  renderAll();
});
document.getElementById('bucketSelect').addEventListener('change', renderTrend);
document.getElementById('strategySelect').addEventListener('change', renderTrend);
renderAll();
</script>
<?php endif; ?>
</body>
</html>
