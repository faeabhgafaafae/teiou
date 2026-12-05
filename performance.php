<?php
require_once __DIR__ . '/auth.php';
$user = current_user();
$plan = $user['plan'] ?? 'free';
// isStandardPlus: Standard以上(セクション1-3対象)。isPremium: Premium専用(セクション4-6対象)
$isStandardPlus = ($plan === 'standard' || $plan === 'premium');
$isPremium = ($plan === 'premium');

// 集計期間の選択肢(value=from日付)。
// 2026-11-05〜: リーク込み期間(data_quality.php の 'leak'、08-19〜09-28)は各APIが集計から除外する
// (PUBLIC_EXCLUDE_LEAK_PERIODS)ため、選択肢はその後の 09-29〜 と全期間の2つにした
// (旧「09-09〜」「08-27〜」はどちらも除外後は 09-29〜 と同じ範囲になるため廃止)。
// 欠損日・ロジック変更の注記は PUBLIC_SHOW_DATA_NOTES=false の間は表示しない(管理画面には常に表示)。
require_once __DIR__ . '/data_quality.php';
$PERIOD_OPTIONS = [
    '2026-09-29' => '現行(2026-09-29〜)',
    '2026-06-29' => '全期間(2026-06-29〜。08-19〜09-28 を除く)',
];
$period_gap_notes = [];
$period_strategy_notes = [];  // from => 戦略名 => [注記](戦略の買い目ロジック変更。data_quality.php の type='change')
foreach (array_keys($PERIOD_OPTIONS) as $from) {
    $period_gap_notes[$from] = array_column(public_data_notes($from, date('Y-m-d'), ['gap', 'change']), 'text');
    $period_strategy_notes[$from] = [];
    foreach (public_data_notes($from, date('Y-m-d'), ['change']) as $i) {
        $period_strategy_notes[$from][$i['strategy']][] = $i['text'];
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 成績・回収率</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; line-height: 1; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; }
.back-btn:hover { background: var(--navy-weak); }
.page-title-row { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
.container { max-width: 1000px; margin: 0 auto; padding: 20px 16px; }

.note { font-size: 12px; color: var(--gold); background: var(--gold-weak); border: 1px solid var(--line); border-radius: 4px; padding: 8px 12px; margin-bottom: 12px; line-height: 1.6; }

/* 期間フィルタ(全体サマリー・日別推移・会場別内訳・戦略比較表に連動) */
.period-filter { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 10px; margin-bottom: 16px; padding: 12px 14px; background: var(--navy-weak); border: 1px solid var(--line); border-radius: 4px; }
.period-filter label { font-size: 12px; font-weight: 700; color: var(--navy); flex-shrink: 0; }
.period-filter select { flex: 1 1 240px; min-width: 0; padding: 9px 12px; border: 1px solid var(--line); border-radius: 4px; font-size: 14px; color: var(--ink); background: var(--surface); }
.period-desc { flex: 1 1 100%; font-size: 12px; color: var(--sub); line-height: 1.6; margin: 0; }
.period-desc.caution { color: var(--gold); font-weight: 600; }
.loading { text-align: center; padding: 30px; color: var(--sub); font-size: 13px; }
.error-msg { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 8px; padding: 14px; color: var(--minus); font-size: 13px; }

/* 戦略カード(サマリー) */
/* 4戦略は外側カードの中なので、内側は枠を付けず 1px の罫線(グリッドの隙間)で区切る */
.strategy-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1px; background: var(--line); }
.strategy-card.card { margin: 0; border: 0; border-radius: 0; background: var(--surface); padding: 12px 16px; }
.strategy-card-name { font-size: 13px; font-weight: 800; color: var(--navy); margin-bottom: 8px; }
.strategy-card-row { display: flex; justify-content: space-between; font-size: 12px; color: var(--sub); padding: 3px 0; }
.strategy-card-row strong { color: var(--ink); font-variant-numeric: tabular-nums; white-space: nowrap; }
.strategy-card-row.profit-plus strong { color: var(--ink); }
.strategy-card-row.profit-minus strong { color: var(--ink); }  /* 回収率は赤を常用しない */

.table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; border: 1px solid var(--line); }
table.data-table { width: 100%; border-collapse: collapse; font-size: 13px; min-width: 480px; }
table.data-table th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 8px 6px; border-bottom: 2px solid var(--line); white-space: nowrap; text-align: center; }
table.data-table td { padding: 8px 6px; border-bottom: 1px solid var(--line); text-align: center; white-space: nowrap; }
table.data-table tr:last-child td { border-bottom: none; }
.roi-plus { color: var(--ink); font-weight: 700; }
.roi-minus { color: var(--ink); font-weight: 700; }  /* 回収率は赤を常用しない */

/* プレミアム限定バナー */
.premium-lock { text-align: center; padding: 30px 16px; }
.premium-lock-icon { font-size: 28px; margin-bottom: 10px; display: block; color: var(--sub); }
.premium-lock p { font-size: 13px; color: var(--sub); margin-bottom: 14px; }
.premium-lock a { display: inline-block; padding: 9px 22px; border-radius: 8px; background: var(--gold); color: var(--surface); font-size: 13px; font-weight: 700; text-decoration: none; }
.premium-lock a:hover { background: var(--gold); }

/* 会場別内訳・会場横断比較のフィルタ */
.filter-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; }
.filter-row select { padding: 7px 10px; border: 1px solid var(--line); border-radius: 4px; font-size: 13px; color: var(--ink); }
.filter-row label { font-size: 12px; color: var(--sub); font-weight: 600; }
svg.bar-chart { width: 100%; height: auto; }

/* 個別レース詳細(スコア内訳) */
.race-detail-row { border: 1px solid var(--line); border-radius: 8px; margin-bottom: 8px; overflow: hidden; }
.race-detail-hdr { display: flex; align-items: center; gap: 8px; padding: 9px 12px; cursor: pointer; background: var(--surface); flex-wrap: wrap; }
.race-detail-hdr:hover { background: var(--bg); }
.race-detail-venue { font-size: 12px; font-weight: 700; color: var(--ink); }
.race-detail-strat { font-size: 12px; font-weight: 700; padding: 2px 7px; border-radius: 4px; background: var(--line); color: var(--sub); }
.race-detail-hit { font-size: 12px; font-weight: 700; }
.race-detail-hit.hit { color: var(--navy); }
.race-detail-hit.miss { color: var(--sub); }
.race-detail-toggle { margin-left: auto; font-size: 12px; color: var(--sub); border: 1px solid var(--line); border-radius: 4px; padding: 4px 8px; background: var(--surface); cursor: pointer; }
.race-detail-body { display: none; border-top: 1px solid var(--line); padding: 10px 14px; }
.race-detail-body.open { display: block; }

.bk-section { margin-top: 0; }
.bk-lock { background: var(--gold-weak); border: 1px solid var(--line); border-radius: 4px; padding: 8px 12px; text-align: center; font-size: 12px; color: var(--gold); }
.bk-lock a { color: var(--gold); font-weight: 700; text-decoration: none; }
.bk-group-title { font-size: 12px; font-weight: 700; color: var(--sub); letter-spacing: 0.04em; margin: 7px 0 3px; border-left: 2px solid var(--line); padding-left: 5px; }
.bk-row { display: flex; align-items: center; gap: 6px; padding: 2px 0; font-size: 12px; color: var(--ink); }
.bk-label { width: 116px; flex-shrink: 0; color: var(--sub); }
.bk-value { font-weight: 700; color: var(--ink); font-variant-numeric: tabular-nums; }
.bk-sub { color: var(--sub); font-size: 12px; }
.bk-chip { background: var(--navy-weak); color: var(--navy); border-radius: 4px; padding: 1px 7px; font-size: 12px; font-weight: 700; font-variant-numeric: tabular-nums; }

/* 折れ線グラフ */
.chart-legend { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; font-size: 12px; }
.chart-legend-item { display: flex; align-items: center; gap: 4px; }
.chart-legend-dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }
svg.trend-chart { width: 100%; height: auto; }

@media (max-width: 600px) {
  .strategy-grid { grid-template-columns: 1fr; }  /* 12px 以上の文字では2列だと項目名が折り返すので1列 */
}
</style>
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
<script src="strategy-colors.js?v=<?php echo (int)@filemtime(__DIR__ . '/strategy-colors.js'); ?>"></script>
<script src="prediction-factors.js?v=<?php echo (int)@filemtime(__DIR__ . '/prediction-factors.js'); ?>"></script>
</head>
<body>

  <?php include 'header.php'; ?>

<div class="dashboard-container">

  <script>var ACTIVE_NAV = 'performance';</script>
  <?php include 'sidebar.php'; ?>

  <main class="main-content">
  <div class="container">

  <div class="page-title-row">
    <a class="back-btn" href="index.php">&larr;</a>
    <h2 class="section-title">成績・回収率</h2>
  </div>

  <!-- 期間フィルタ: 全体サマリー/日別推移/会場別内訳/戦略比較表に連動 -->
  <div class="period-filter">
    <label for="periodSelect">集計期間</label>
    <select id="periodSelect">
      <?php foreach ($PERIOD_OPTIONS as $value => $label): ?>
      <option value="<?= htmlspecialchars($value) ?>"><?= htmlspecialchars($label) ?></option>
      <?php endforeach; ?>
    </select>
    <p class="period-desc" id="periodDesc"></p>
    <p class="period-desc caution" id="periodGapNote" hidden></p>
  </div>

  <!-- 1. 全体サマリー(無料) -->
  <div class="card">
    <h2>全体サマリー</h2>
    <div id="summaryResult"><div class="loading">読み込み中...</div></div>
  </div>

  <!-- 2. 日別推移グラフ(premium) -->
  <div class="card">
    <h2>戦略別 成績の推移(的中率・回収率)</h2>
    <?php if ($isStandardPlus): ?>
      <div class="filter-row">
        <label for="dailyBucketSelect">集計単位:</label>
        <select id="dailyBucketSelect">
          <option value="daily">日次</option>
          <option value="weekly">週次(月曜起点)</option>
        </select>
      </div>
      <div id="dailyResult"><div class="loading">読み込み中...</div></div>
    <?php else: ?>
      <div class="premium-lock">
        <span class="premium-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
        <p>日別推移グラフは Standard / Premium プラン限定機能です。</p>
        <a href="mypage.php#planCardStandard">プランをアップグレード</a>
      </div>
    <?php endif; ?>
  </div>

  <!-- 3. 会場別内訳(premium) -->
  <div class="card">
    <h2>会場別 内訳</h2>
    <?php if ($isStandardPlus): ?>
      <div class="filter-row" id="venueBreakdownFilterRow" style="display:none;">
        <label>会場:</label>
        <select id="venueBreakdownFilterVenue">
          <option value="">全会場</option>
        </select>
        <label>戦略:</label>
        <select id="venueBreakdownFilterStrategy">
          <option value="">すべて</option>
          <option value="的中特化">的中特化</option>
          <option value="バランス">バランス</option>
          <option value="一撃重視">一撃重視</option>
          <option value="絞り込み">絞り込み</option>
        </select>
      </div>
      <div id="venueResult"><div class="loading">読み込み中...</div></div>
    <?php else: ?>
      <div class="premium-lock">
        <span class="premium-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
        <p>会場別の内訳は Standard / Premium プラン限定機能です。</p>
        <a href="mypage.php#planCardStandard">プランをアップグレード</a>
      </div>
    <?php endif; ?>
  </div>

  <!-- 4. 戦略比較表(premium) -->
  <div class="card">
    <h2>戦略比較表</h2>
    <?php if ($isStandardPlus): ?>
      <div id="compareResult"><div class="loading">読み込み中...</div></div>
    <?php else: ?>
      <div class="premium-lock">
        <span class="premium-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
        <p>戦略比較表は Standard / Premium プラン限定機能です。</p>
        <a href="mypage.php#planCardStandard">プランをアップグレード</a>
      </div>
    <?php endif; ?>
  </div>

  <!-- 5. 会場横断比較(premium限定) -->
  <div class="card" id="venueCmpCard">
    <h2>会場横断比較</h2>
    <?php if ($isPremium): ?>
      <div class="note">全会場・全期間の的中率をランキング形式で比較できます。会場ごとの詳しい数値(投資額・払戻額・回収率)は上の「会場別 内訳」で確認できます。</div>
      <div class="filter-row">
        <label>戦略:</label>
        <select id="venueCmpFilterStrategy">
          <option value="">すべて(合算)</option>
          <option value="的中特化">的中特化</option>
          <option value="バランス">バランス</option>
          <option value="一撃重視">一撃重視</option>
          <option value="絞り込み">絞り込み</option>
        </select>
      </div>
      <div id="venueCmpChartResult"><div class="loading">読み込み中...</div></div>
    <?php else: ?>
      <div class="premium-lock">
        <span class="premium-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
        <p>会場横断の的中率比較は Premium プラン限定機能です。</p>
        <a href="mypage.php#planCardPremium">プランをアップグレード</a>
      </div>
    <?php endif; ?>
  </div>

  <!-- 6. 個別レース詳細(予想の根拠、Standard 以上。plan_access.php) -->
  <div class="card">
    <h2>個別レース詳細(予想の根拠)</h2>
    <?php if ($isStandardPlus): ?>
      <div id="raceDetailResult"><div class="loading">読み込み中...</div></div>
    <?php else: ?>
      <div class="premium-lock">
        <span class="premium-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
        <p>個別レースの予想の根拠は Standard / Premium プラン限定機能です。</p>
        <a href="mypage.php#planCardStandard">プランをアップグレード</a>
      </div>
    <?php endif; ?>
  </div>

  </div>
  </main>

</div>

<script src="common-header.js?v=<?= filemtime(__DIR__ . '/common-header.js') ?>"></script>
<script>

var IS_STANDARD_PLUS = <?php echo $isStandardPlus ? 'true' : 'false'; ?>;
var IS_PREMIUM       = <?php echo $isPremium      ? 'true' : 'false'; ?>;
// 戦略の色は strategy-colors.js(サイト共通の定義)。グラフ・凡例は strategyChartColor()
var ALL_VENUES = [
  '桐生','戸田','江戸川','平和島','多摩川','浜名湖',
  '蒲郡','常滑','津','三国','琵琶湖','住之江',
  '尼崎','鳴門','高松','丸亀','児島','宮島','徳山',
  '下関','若松','芦屋','福岡','唐津','大村'
];

function formatDateJP(iso) {
  if (!iso) return '';
  var parts = iso.split('-');
  if (parts.length !== 3) return iso;
  return parts[0] + '年' + Number(parts[1]) + '月' + Number(parts[2]) + '日';
}

// ============================================================
// 期間フィルタ: セレクタの値(from日付)を各APIに渡し、4セクションを連動させる
// ============================================================
var PERIOD_DESC = {
  '2026-09-29': { text: '現在の予測モデルと買い方の成績です(確率傾斜配分、1点平均600円)。予測モデルは 2026-09-29 のレースまでv2ロジスティック回帰、2026-09-30 のレースから重み付き学習モデル v3w です。成績は締切前に作られた買い目だけを集計しています。払戻は公式の払戻金(3連単、同着・返還も公式どおり)で計算しています。', caution: false },
  '2026-06-29': { text: '全期間の成績です。v1(手動スコア、〜8/18)と 2026-09-29 以降の成績の合算で、2026-08-19〜09-28 は集計対象外です。06-29〜07-06 の下関・児島・唐津・福岡・芦屋・若松のレースも、出走表の取込みで場を取り違えていたため集計から除いています。買い方(1点100円均等・傾斜配分)が期間内で異なるため、投資額・払戻額の絶対値より的中率・回収率(比率)を参考にしてください。成績は締切前に作られた買い目だけを集計しています。払戻は公式の払戻金(3連単、同着・返還も公式どおり)で計算しています。', caution: false }
};
// 期間ごとの欠損日の注記(data_quality.php の DATA_QUALITY_ISSUES から期間該当分をサーバー側で判定)
var PERIOD_GAP_NOTES = <?= json_encode($period_gap_notes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
// 期間ごと・戦略ごとの買い目ロジック変更の注記(戦略カード・戦略比較表に表示)
var PERIOD_STRATEGY_NOTES = <?= json_encode((object)array_map(fn($m) => (object)$m, $period_strategy_notes), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
function strategyNotes(type) {
  var m = PERIOD_STRATEGY_NOTES[getPeriodFrom()] || {};
  return m[type] || [];
}
function getPeriodFrom() {
  var sel = document.getElementById('periodSelect');
  return sel ? sel.value : '2026-09-29';
}
function withPeriod(url) {
  var from = getPeriodFrom();
  return url + (url.indexOf('?') === -1 ? '?' : '&') + 'from=' + encodeURIComponent(from);
}
function updatePeriodDesc() {
  var el = document.getElementById('periodDesc');
  if (!el) return;
  var d = PERIOD_DESC[getPeriodFrom()] || { text: '', caution: false };
  el.textContent = d.text;
  el.className = 'period-desc' + (d.caution ? ' caution' : '');

  var gapEl = document.getElementById('periodGapNote');
  if (!gapEl) return;
  var notes = (PERIOD_GAP_NOTES[getPeriodFrom()] || []).map(function(t) { return '※ ' + t; });
  gapEl.textContent = notes.join(' ');
  gapEl.hidden = notes.length === 0;
}

function makeLoading(text) {
  var d = document.createElement('div');
  d.className = 'loading';
  d.textContent = text;
  return d;
}
function makeError(text) {
  var d = document.createElement('div');
  d.className = 'error-msg';
  d.textContent = text;
  return d;
}
// 回収率(払戻÷投資)。API の roi は損益率(回収率−100)なので +100 して表示する(サイト全体で「回収率」はこの意味)
function roiSpan(roi) {
  var span = document.createElement('span');
  span.className = roi >= 0 ? 'roi-plus' : 'roi-minus';
  span.textContent = (roi + 100).toFixed(1) + '%';
  return span;
}

// ============================================================
// 1. 全体サマリー
// ============================================================
async function loadSummary() {
  var el = document.getElementById('summaryResult');
  el.textContent = '';
  el.appendChild(makeLoading('読み込み中...'));

  try {
    var res = await fetch(withPeriod('get_performance_summary.php'));
    var data = await res.json();
    if (data.error) throw new Error(data.error);

    el.textContent = '';

    var note = document.createElement('div');
    note.className = 'note';
    var rc = (data.date_range && data.date_range.race_count) ? Number(data.date_range.race_count) : 0;
    var rangeText = rc > 0
      ? ('集計期間: ' + formatDateJP(data.date_range.min_date) + ' 〜 ' + formatDateJP(data.date_range.max_date) + '(対象 ' + rc.toLocaleString() + 'レース)。')
      : 'この期間の対象レースはまだありません。';
    note.textContent = rangeText + (rc > 0 && rc < 300 ? ' サンプル数が少ないため、数値は今後変動しやすい点にご留意ください。' : '');
    el.appendChild(note);

    if (!data.stats || data.stats.length === 0) {
      el.appendChild(makeError('集計対象データがありません'));
      return;
    }

    var grid = document.createElement('div');
    grid.className = 'strategy-grid';
    data.stats.forEach(function(s) {
      var card = document.createElement('div');
      card.className = 'card strategy-card';

      var name = document.createElement('div');
      name.className = 'strategy-card-name';
      name.textContent = s.strategy_type;
      card.appendChild(name);
      strategyNotes(s.strategy_type).forEach(function(t) {
        var sn = document.createElement('div');
        sn.className = 'note';
        sn.textContent = '※ ' + t;
        card.appendChild(sn);
      });

      var rows = [
        ['対象レース数', s.total_races + '件'],
        ['的中率', s.hit_rate.toFixed(1) + '%'],
        ['投資額', s.total_cost.toLocaleString() + '円'],
        ['払戻額', s.total_payout.toLocaleString() + '円'],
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

      var roiRow = document.createElement('div');
      roiRow.className = 'strategy-card-row ' + (s.profit >= 0 ? 'profit-plus' : 'profit-minus');
      var roiLbl = document.createElement('span');
      roiLbl.textContent = '回収率';
      var roiVal = document.createElement('strong');
      roiVal.textContent = (s.roi + 100).toFixed(1) + '%';
      roiRow.appendChild(roiLbl); roiRow.appendChild(roiVal);
      card.appendChild(roiRow);

      grid.appendChild(card);
    });
    el.appendChild(grid);
  } catch (e) {
    el.textContent = '';
    el.appendChild(makeError('データの取得に失敗しました'));
  }
}

// ============================================================
// 2. 日別推移グラフ(SVG、premiumのみ)
// ============================================================
function buildTrendChart(daily, metricKey, metricSuffix) {
  var strategies = {};
  daily.forEach(function(d) {
    if (!strategies[d.strategy_type]) strategies[d.strategy_type] = [];
    strategies[d.strategy_type].push(d);
  });

  var dates = [];
  daily.forEach(function(d) { if (dates.indexOf(d.date) === -1) dates.push(d.date); });
  dates.sort();

  var W = 640, H = 220, padL = 40, padR = 10, padT = 10, padB = 24;
  var plotW = W - padL - padR, plotH = H - padT - padB;

  var values = daily.map(function(d) { return d[metricKey]; });
  var minV = Math.min(0, Math.min.apply(null, values));
  var maxV = Math.max(10, Math.max.apply(null, values));
  var range = maxV - minV || 1;

  function xPos(i) { return padL + (dates.length <= 1 ? 0 : (i / (dates.length - 1)) * plotW); }
  function yPos(v) { return padT + plotH - ((v - minV) / range) * plotH; }

  var svgParts = [];
  svgParts.push('<svg class="trend-chart" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg">');
  // 0ライン
  var zeroY = yPos(0);
  svgParts.push('<line x1="' + padL + '" y1="' + zeroY + '" x2="' + (W - padR) + '" y2="' + zeroY + '" stroke="var(--line)" stroke-width="1" />');

  Object.keys(strategies).forEach(function(type) {
    var color = strategyChartColor(type);   // グラフは落ち着いた4色(枠番色とは別)
    var points = [];
    dates.forEach(function(date, i) {
      var row = strategies[type].filter(function(d) { return d.date === date; })[0];
      if (row) points.push(xPos(i) + ',' + yPos(row[metricKey]));
    });
    if (points.length > 0) {
      svgParts.push('<polyline points="' + points.join(' ') + '" fill="none" stroke="' + color + '" stroke-width="2" />');
    }
  });

  // x軸ラベル(先頭・末尾のみ)
  if (dates.length > 0) {
    svgParts.push('<text x="' + padL + '" y="' + (H - 6) + '" font-size="12" fill="var(--line)">' + dates[0] + '</text>');
    svgParts.push('<text x="' + (W - padR) + '" y="' + (H - 6) + '" font-size="12" fill="var(--line)" text-anchor="end">' + dates[dates.length - 1] + '</text>');
  }

  svgParts.push('</svg>');

  var wrap = document.createElement('div');
  wrap.innerHTML = svgParts.join('');
  return wrap.firstChild;
}

function buildLegend(types) {
  var legend = document.createElement('div');
  legend.className = 'chart-legend';
  types.forEach(function(t) {
    var item = document.createElement('div');
    item.className = 'chart-legend-item';
    var dot = document.createElement('span');
    dot.className = 'chart-legend-dot';
    dot.style.background = strategyChartColor(t);
    var label = document.createElement('span');
    label.textContent = t;
    item.appendChild(dot); item.appendChild(label);
    legend.appendChild(item);
  });
  return legend;
}

function getDailyBucket() {
  var s = document.getElementById('dailyBucketSelect');
  return (s && s.value === 'weekly') ? 'weekly' : 'daily';
}

async function loadDaily() {
  if (!IS_STANDARD_PLUS) return;
  var el = document.getElementById('dailyResult');
  el.textContent = '';
  el.appendChild(makeLoading('読み込み中...'));

  var bucket = getDailyBucket();
  try {
    var res = await fetch(withPeriod('get_performance_daily.php') + '&bucket=' + bucket);
    var data = await res.json();
    if (data.error) throw new Error(data.message || data.error);

    el.textContent = '';
    if (!data.daily || data.daily.length === 0) {
      el.appendChild(makeError('データがありません'));
      return;
    }

    var types = [];
    data.daily.forEach(function(d) { if (types.indexOf(d.strategy_type) === -1) types.push(d.strategy_type); });

    var note = document.createElement('div');
    note.className = 'note';
    note.textContent = bucket === 'weekly'
      ? '各週(月曜起点)の合算値で集計しています。x軸のラベルはその週の月曜日の日付です。'
      : '運用開始から日が浅いため、日別の変動が大きく出る場合があります。長期の傾向は「週次」表示が見やすくなります。';
    el.appendChild(note);

    var titleR1 = document.createElement('div');
    titleR1.style.fontSize = '12px'; titleR1.style.fontWeight = '700'; titleR1.style.color = 'var(--sub)'; titleR1.style.margin = '8px 0 4px';
    titleR1.textContent = '的中率(%)の推移';
    el.appendChild(titleR1);
    el.appendChild(buildLegend(types));
    el.appendChild(buildTrendChart(data.daily, 'hit_rate'));

    var titleR2 = document.createElement('div');
    titleR2.style.fontSize = '12px'; titleR2.style.fontWeight = '700'; titleR2.style.color = 'var(--sub)'; titleR2.style.margin = '18px 0 4px';
    // グラフは収支トントン(0%)の線を基準に上下で見せるため、回収率ではなく損益率(回収率−100%)で描く
    titleR2.textContent = '損益率(%)の推移(回収率−100%。0% で収支トントン)';
    el.appendChild(titleR2);
    el.appendChild(buildLegend(types));
    el.appendChild(buildTrendChart(data.daily, 'roi'));
  } catch (e) {
    el.textContent = '';
    el.appendChild(makeError('データの取得に失敗しました'));
  }
}

// ============================================================
// 3. 会場別内訳(premium)
// 会場・戦略のプルダウンフィルタは旧premium_dashboard.phpの
// フィルタロジックを移植したもの。
// ============================================================
var venueBreakdownAllRows = [];
var venueFiltersInitialized = false;

function renderVenueBreakdownTable() {
  var el = document.getElementById('venueResult');
  el.textContent = '';

  var venueFilter    = document.getElementById('venueBreakdownFilterVenue').value;
  var strategyFilter = document.getElementById('venueBreakdownFilterStrategy').value;

  var filtered = venueBreakdownAllRows.filter(function(r) {
    if (venueFilter    && r.venue         !== venueFilter)    return false;
    if (strategyFilter && r.strategy_type !== strategyFilter) return false;
    return true;
  });

  var note = document.createElement('div');
  note.className = 'note';
  note.textContent = '賭式別(3連単/2連単等)の内訳は、現在すべての戦略が3連単のみを対象としているため区別できるデータがなく、非表示にしています。';
  el.appendChild(note);

  if (filtered.length === 0) {
    el.appendChild(makeError('該当するデータがありません'));
    return;
  }

  var wrap = document.createElement('div');
  wrap.className = 'table-wrap';
  var table = document.createElement('table');
  table.className = 'data-table';
  var thead = document.createElement('thead');
  var hrow = document.createElement('tr');
  ['会場', '戦略', '対象数', '的中率', '投資額', '払戻額', '回収率'].forEach(function(h) {
    var th = document.createElement('th');
    th.textContent = h;
    hrow.appendChild(th);
  });
  thead.appendChild(hrow);
  table.appendChild(thead);
  var tbody = document.createElement('tbody');
  filtered.forEach(function(r) {
    var tr = document.createElement('tr');
    var tdVenue = document.createElement('td'); tdVenue.textContent = venueDisplayName(r.venue); tr.appendChild(tdVenue);
    var tdType = document.createElement('td'); tdType.textContent = r.strategy_type; tr.appendChild(tdType);
    var tdCount = document.createElement('td'); tdCount.textContent = r.total_races; tr.appendChild(tdCount);
    var tdHit = document.createElement('td'); tdHit.textContent = r.hit_rate.toFixed(1) + '%'; tr.appendChild(tdHit);
    var tdCost = document.createElement('td'); tdCost.textContent = r.total_cost.toLocaleString() + '円'; tr.appendChild(tdCost);
    var tdPayout = document.createElement('td'); tdPayout.textContent = r.total_payout.toLocaleString() + '円'; tr.appendChild(tdPayout);
    var tdRoi = document.createElement('td'); tdRoi.appendChild(roiSpan(r.roi)); tr.appendChild(tdRoi);
    tbody.appendChild(tr);
  });
  table.appendChild(tbody);
  wrap.appendChild(table);
  el.appendChild(wrap);
}

async function loadVenue() {
  if (!IS_STANDARD_PLUS) return;
  var el = document.getElementById('venueResult');
  el.textContent = '';
  el.appendChild(makeLoading('読み込み中...'));

  try {
    var res = await fetch(withPeriod('get_performance_venue.php'));
    var data = await res.json();
    if (data.error) throw new Error(data.message || data.error);

    if (!data.by_venue || data.by_venue.length === 0) {
      venueBreakdownAllRows = [];
      el.textContent = '';
      el.appendChild(makeError('この期間の対象データがありません'));
      return;
    }
    venueBreakdownAllRows = data.by_venue;

    // 会場プルダウンの生成とイベント登録は初回のみ(期間変更での再描画時は重複させない)
    if (!venueFiltersInitialized) {
      var venueSelEl = document.getElementById('venueBreakdownFilterVenue');
      ALL_VENUES.forEach(function(v) {
        var opt = document.createElement('option');
        opt.value = v;
        opt.textContent = venueDisplayName(v);
        venueSelEl.appendChild(opt);
      });
      venueSelEl.addEventListener('change', renderVenueBreakdownTable);
      document.getElementById('venueBreakdownFilterStrategy').addEventListener('change', renderVenueBreakdownTable);
      document.getElementById('venueBreakdownFilterRow').style.display = 'flex';
      venueFiltersInitialized = true;
    }

    renderVenueBreakdownTable();
  } catch (e) {
    el.textContent = '';
    el.appendChild(makeError('データの取得に失敗しました'));
  }
}

// ============================================================
// 4. 戦略比較表。セクション1と同じ get_performance_summary.php を流用し、追加APIコールを避ける
// ============================================================
async function loadCompare() {
  if (!IS_STANDARD_PLUS) return;
  var el = document.getElementById('compareResult');
  el.textContent = '';
  el.appendChild(makeLoading('読み込み中...'));

  try {
    var res = await fetch(withPeriod('get_performance_summary.php'));
    var data = await res.json();
    if (data.error) throw new Error(data.error);

    el.textContent = '';
    if (!data.stats || data.stats.length === 0) {
      el.appendChild(makeError('この期間の対象データがありません'));
      return;
    }

    var wrap = document.createElement('div');
    wrap.className = 'table-wrap';
    var table = document.createElement('table');
    table.className = 'data-table';
    var thead = document.createElement('thead');
    var hrow = document.createElement('tr');
    var headers = ['指標'].concat(data.stats.map(function(s) { return s.strategy_type; }));
    headers.forEach(function(h) {
      var th = document.createElement('th');
      th.textContent = h;
      hrow.appendChild(th);
    });
    thead.appendChild(hrow);
    table.appendChild(thead);

    var tbody = document.createElement('tbody');
    var metricRows = [
      ['対象レース数', function(s) { return s.total_races + '件'; }],
      ['的中率', function(s) { return s.hit_rate.toFixed(1) + '%'; }],
      ['投資額', function(s) { return s.total_cost.toLocaleString() + '円'; }],
      ['払戻額', function(s) { return s.total_payout.toLocaleString() + '円'; }],
      ['回収率', function(s) { return roiSpan(s.roi); }],
    ];
    metricRows.forEach(function(mr) {
      var tr = document.createElement('tr');
      var tdLabel = document.createElement('td');
      tdLabel.style.fontWeight = '700';
      tdLabel.style.textAlign = 'left';
      tdLabel.style.paddingLeft = '10px';
      tdLabel.textContent = mr[0];
      tr.appendChild(tdLabel);
      data.stats.forEach(function(s) {
        var td = document.createElement('td');
        var v = mr[1](s);
        if (typeof v === 'string') td.textContent = v; else td.appendChild(v);
        tr.appendChild(td);
      });
      tbody.appendChild(tr);
    });
    table.appendChild(tbody);
    wrap.appendChild(table);
    el.appendChild(wrap);
    data.stats.forEach(function(s) {
      strategyNotes(s.strategy_type).forEach(function(t) {
        var sn = document.createElement('div');
        sn.className = 'note';
        sn.textContent = '※ ' + t;
        el.appendChild(sn);
      });
    });
  } catch (e) {
    el.textContent = '';
    el.appendChild(makeError('データの取得に失敗しました'));
  }
}

// ============================================================
// 期間フィルタ連動: 初回ロード + セレクタ変更で4セクションを再取得
// ============================================================
function reloadPeriodSections() {
  updatePeriodDesc();
  loadSummary();
  loadDaily();
  loadVenue();
  loadCompare();
}
document.getElementById('periodSelect').addEventListener('change', reloadPeriodSections);
var dailyBucketSel = document.getElementById('dailyBucketSelect');
if (dailyBucketSel) dailyBucketSel.addEventListener('change', loadDaily);
reloadPeriodSections();

// ============================================================
// 5. 会場横断比較(premium限定、旧premium_dashboard.phpから統合)
// get_dashboard_comparison.php のデータ取得ロジックはそのまま流用。
// ============================================================
var venueCmpAllRows = [];

function buildVenueCmpBarChart(rows) {
  var sorted = rows.slice().sort(function(a, b) { return b.hit_rate - a.hit_rate; });
  var BAR_H = 18, GAP = 6, padL = 60, padR = 100, W = 640;
  var H = GAP + sorted.length * (BAR_H + GAP);
  var plotW = W - padL - padR;

  var svgParts = [];
  svgParts.push('<svg class="bar-chart" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg">');
  sorted.forEach(function(row, i) {
    var y = GAP + i * (BAR_H + GAP);
    var rate = Math.max(0, Math.min(100, row.hit_rate)) / 100;
    var barW = Math.max(2, rate * plotW);
    var color = 'var(--navy)';
    svgParts.push('<rect x="' + padL + '" y="' + y + '" width="' + plotW + '" height="' + BAR_H + '" rx="4" fill="var(--bg)" />');
    svgParts.push('<rect x="' + padL + '" y="' + y + '" width="' + barW + '" height="' + BAR_H + '" rx="4" fill="' + color + '" />');
    svgParts.push('<text x="' + (padL - 6) + '" y="' + (y + BAR_H / 2 + 4) + '" font-size="12" fill="var(--line)" text-anchor="end">' + venueDisplayName(row.venue) + '</text>');
    svgParts.push('<text x="' + (padL + barW + 6) + '" y="' + (y + BAR_H / 2 + 4) + '" font-size="12" fill="var(--line)">' + row.hit_rate.toFixed(1) + '% (' + row.total_races + '件)</text>');
  });
  svgParts.push('</svg>');
  var wrap = document.createElement('div');
  wrap.innerHTML = svgParts.join('');
  return wrap.firstChild;
}

function renderVenueCmpChart() {
  var el = document.getElementById('venueCmpChartResult');
  el.textContent = '';

  var strategyFilter = document.getElementById('venueCmpFilterStrategy').value;
  var byVenue = {};
  venueCmpAllRows.forEach(function(r) {
    if (strategyFilter && r.strategy_type !== strategyFilter) return;
    if (!byVenue[r.venue]) byVenue[r.venue] = { venue: r.venue, total_races: 0, hits: 0 };
    byVenue[r.venue].total_races += r.total_races;
    byVenue[r.venue].hits += r.hits;
  });
  var venueRows = Object.keys(byVenue).map(function(v) {
    var b = byVenue[v];
    b.hit_rate = b.total_races > 0 ? (b.hits / b.total_races * 100) : 0;
    return b;
  }).filter(function(b) { return b.total_races > 0; });

  if (venueRows.length === 0) {
    el.appendChild(makeError('データがありません'));
    return;
  }

  var note = document.createElement('div');
  note.className = 'note';
  note.textContent = strategyFilter
    ? ('戦略「' + strategyFilter + '」の会場別的中率ランキングです。')
    : '全戦略を合算した会場別的中率ランキングです。';
  el.appendChild(note);
  el.appendChild(buildVenueCmpBarChart(venueRows));
}

async function loadVenueComparison() {
  if (!IS_PREMIUM) return;

  document.getElementById('venueCmpFilterStrategy').addEventListener('change', renderVenueCmpChart);

  try {
    var res = await fetch('get_dashboard_comparison.php');
    var data = await res.json();
    if (data.error) throw new Error(data.message || data.error);
    venueCmpAllRows = data.by_venue || [];
    if (venueCmpAllRows.length === 0) {
      document.getElementById('venueCmpChartResult').appendChild(makeError('データがありません'));
      return;
    }
    renderVenueCmpChart();
  } catch (e) {
    document.getElementById('venueCmpChartResult').textContent = '';
    document.getElementById('venueCmpChartResult').appendChild(makeError('データの取得に失敗しました'));
  }
}
loadVenueComparison();

// ============================================================
// 6. 個別レース詳細(スコア内訳、premium限定)
// 予想の根拠(get_prediction.php の factors)を prediction-factors.js で表示する(ai-predict.php と共通。
// 2026-11-07 に旧 v1 のスコア内訳から置き換え)。
// ============================================================
// 1艇分の予想の根拠(prediction-factors.js。get_prediction.php の factors)
function renderRaceBreakdown(container, pred) {
  container.textContent = '';
  var head = document.createElement('div');
  head.style.cssText = 'font-size:12px;font-weight:700;color:var(--ink);margin-bottom:4px;';
  head.textContent = pred.name + '(' + pred.lane + '号艇・予測' + pred.predicted_rank + '位' +
    (pred.score_total != null ? '・1着確率 ' + Number(pred.score_total).toFixed(1) + '%' : '') + ')';
  container.appendChild(head);
  container.appendChild(renderPredictionFactors(pred.factors));
}

async function toggleRaceDetail(row, body, race) {
  var isOpen = body.classList.contains('open');
  if (isOpen) {
    body.classList.remove('open');
    return;
  }
  body.classList.add('open');
  // クリックのたびに再フェッチしないようにフラグで制御
  if (body.dataset.loaded === '1') return;
  body.textContent = '';
  body.appendChild(makeLoading('読み込み中...'));

  try {
    var qs = 'date=' + encodeURIComponent(race.date) + '&venue=' + encodeURIComponent(race.venue) + '&race_no=' + race.race_no;
    var res = await fetch('get_prediction.php?' + qs);
    var data = await res.json();
    if (data.error) throw new Error(data.error);

    body.textContent = '';
    if (!data.predictions || data.predictions.length === 0) {
      body.appendChild(makeError('予測データがありません'));
      return;
    }
    data.predictions.forEach(function(p, idx) {
      var box = document.createElement('div');
      box.className = 'bk-section';
      if (idx > 0) {
        box.style.borderTop = '1px dashed var(--line)';
        box.style.paddingTop = '8px';
        box.style.marginTop = '8px';
      }
      renderRaceBreakdown(box, p);
      body.appendChild(box);
    });
    body.dataset.loaded = '1';
  } catch (e) {
    body.textContent = '';
    body.appendChild(makeError('予想の根拠の取得に失敗しました'));
  }
}

function renderRaceDetailRow(race) {
  var wrap = document.createElement('div');
  wrap.className = 'race-detail-row';

  var hdr = document.createElement('div');
  hdr.className = 'race-detail-hdr';

  var venueEl = document.createElement('span');
  venueEl.className = 'race-detail-venue';
  venueEl.textContent = venueDisplayName(race.venue) + ' ' + formatDateJP(race.date) + ' ' + race.race_no + 'R';
  hdr.appendChild(venueEl);

  var stratEl = document.createElement('span');
  stratEl.className = 'race-detail-strat';
  stratEl.textContent = race.strategy_type;
  hdr.appendChild(stratEl);

  var hitEl = document.createElement('span');
  hitEl.className = 'race-detail-hit ' + (race.is_hit ? 'hit' : 'miss');
  hitEl.textContent = race.is_hit ? ('的中 +' + race.payout.toLocaleString() + '円') : '不的中';
  hdr.appendChild(hitEl);

  if (race.combination) {
    var comboEl = document.createElement('span');
    comboEl.style.cssText = 'font-size:12px;color:var(--sub);';
    comboEl.textContent = '結果 ' + race.combination;
    hdr.appendChild(comboEl);
  }

  var toggleBtn = document.createElement('button');
  toggleBtn.className = 'race-detail-toggle';
  toggleBtn.type = 'button';
  toggleBtn.textContent = '予想の根拠を見る';
  hdr.appendChild(toggleBtn);

  var body = document.createElement('div');
  body.className = 'race-detail-body';

  hdr.addEventListener('click', function() {
    toggleRaceDetail(hdr, body, race);
  });

  wrap.appendChild(hdr);
  wrap.appendChild(body);
  return wrap;
}

async function loadRaceDetails() {
  if (!IS_STANDARD_PLUS) return;
  var el = document.getElementById('raceDetailResult');
  el.textContent = '';
  el.appendChild(makeLoading('読み込み中...'));

  try {
    var res = await fetch('get_performance_races.php');
    var data = await res.json();
    if (data.error) throw new Error(data.message || data.error);

    el.textContent = '';
    if (!data.races || data.races.length === 0) {
      el.appendChild(makeError('データがありません'));
      return;
    }
    var note = document.createElement('div');
    note.className = 'note';
    note.textContent = '直近30件の戦略買い目を表示しています。「予想の根拠を見る」で、統計モデルの計算で各艇の評価を上げた・下げた主な要因を確認できます。';
    el.appendChild(note);

    data.races.forEach(function(race) {
      el.appendChild(renderRaceDetailRow(race));
    });
  } catch (e) {
    el.textContent = '';
    el.appendChild(makeError('データの取得に失敗しました'));
  }
}
loadRaceDetails();
</script>
</body>
</html>
