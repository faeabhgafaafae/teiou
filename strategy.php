<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 戦略別予想</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }

.header-left { display: flex; align-items: center; gap: 12px; flex: 1; margin-bottom: 16px; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; line-height: 1; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; flex-shrink: 0; }
.back-btn:hover { background: var(--navy-weak); }
.header-info h1 { font-size: 18px; font-weight: 700; color: var(--ink); }
.header-meta { display: flex; align-items: center; gap: 8px; margin-top: 2px; }
.header-meta .date { font-size: 12px; color: var(--sub); }
.grade-badge { font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 4px; }
.grade-sg { background: var(--gold-weak); color: var(--gold); }
.grade-g1 { background: var(--navy); color: var(--surface); }
.grade-g2 { background: var(--navy-weak); color: var(--navy); }
.grade-g3 { background: var(--navy-weak); color: var(--navy); }
.grade-ippan { background: var(--bg); color: var(--sub); }

.container { max-width: 800px; margin: 0 auto; padding: 16px 16px 24px; }
footer { text-align: center; padding: 28px 16px; color: var(--sub); font-size: 12px; }
.loading { text-align: center; padding: 60px 20px; color: var(--sub); }
.loading-spinner { width: 32px; height: 32px; border: 3px solid var(--line); border-top-color: var(--navy); border-radius: 50%; animation: spin 0.8s linear infinite; margin: 0 auto 12px; }
@keyframes spin { to { transform: rotate(360deg); } }
.error-msg { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 8px; padding: 16px; color: var(--minus); font-size: 14px; }
.note-box { background: var(--navy-weak); border: 1px solid var(--line); border-radius: 4px; padding: 10px 14px; margin-bottom: 14px; font-size: 12px; color: var(--navy); line-height: 1.5; }

/* ─── 戦略セクション ───────────────────────────────── */
.strat-section { background: var(--surface); border: 1px solid var(--line); border-radius: 8px; margin-bottom: 14px; overflow: hidden; }

.strat-hdr { display: flex; align-items: center; padding: 13px 14px; gap: 10px; cursor: pointer; transition: background 0.1s; }
.strat-hdr:hover { background: var(--bg); }
.strat-bar { width: 4px; min-height: 38px; border-radius: 4px; flex-shrink: 0; align-self: stretch; }
.strat-name-wrap { flex: 1; min-width: 0; }
.strat-name { font-size: 15px; font-weight: 800; }
.strat-desc { font-size: 12px; color: var(--sub); margin-top: 2px; }
.strat-stats-name { flex: 0 0 100%; font-size: 12px; color: var(--sub); text-align: right; white-space: nowrap; }
.strat-stats-wrap { display: flex; flex-wrap: wrap; justify-content: flex-end; width: 126px; row-gap: 2px; column-gap: 14px; flex-shrink: 0; }
.strat-stat { text-align: center; }
.strat-stat-lbl { font-size: 12px; color: var(--sub); font-weight: 700; letter-spacing: 0.04em; display: block; }
.strat-stat-val { font-size: 14px; font-weight: 900; display: block; font-variant-numeric: tabular-nums; line-height: 1.2; }
.strat-stat-val.pos { color: var(--ink); }
.strat-stat-val.neg { color: var(--minus); }
.strat-stat-val.neu { color: var(--navy); }
.strat-stat-val.dim { color: var(--sub); }
.strat-toggle { border: 1px solid var(--line); border-radius: 4px; background: var(--surface); font-size: 12px; color: var(--sub); padding: 5px 8px; cursor: pointer; white-space: nowrap; flex-shrink: 0; line-height: 1; }
.strat-toggle:hover { border-color: var(--line); }

.strat-body { border-top: 1px solid var(--line); }
.strat-empty { padding: 20px 16px; text-align: center; color: var(--sub); font-size: 13px; }

/* ─── 結果バナー ───────────────────────────────────── */
.result-banner { padding: 11px 16px 9px; border-bottom: 1px solid rgba(0,0,0,0.07); }
.banner-hit { background: var(--minus-weak); }
.banner-miss { background: var(--bg); }
.banner-label { font-size: 12px; font-weight: 700; letter-spacing: 0.06em; margin-bottom: 5px; }
.banner-hit .banner-label { color: var(--gold); }
.banner-miss .banner-label { color: var(--sub); }
.banner-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.banner-title { font-size: 18px; font-weight: 900; }
.banner-hit .banner-title { color: var(--gold); }
.banner-miss .banner-title { color: var(--sub); }
.banner-combo-row { display: flex; align-items: center; gap: 3px; }
.banner-odds-txt { font-size: 13px; font-weight: 700; color: var(--gold); }
.banner-payout-txt { font-size: 13px; font-weight: 700; color: var(--gold); }
.banner-win-payout { font-size: 12px; color: var(--sub); margin-left: 2px; }

/* ─── フィルターバー ───────────────────────────────── */
.filter-bar { display: flex; gap: 6px; padding: 7px 12px; background: var(--bg); border-bottom: 1px solid var(--line); flex-wrap: wrap; align-items: center; }
.filter-group { display: flex; align-items: center; gap: 3px; }
.filter-pos-lbl { font-size: 12px; font-weight: 700; color: var(--sub); margin-right: 2px; white-space: nowrap; }
.filter-btn { width: 44px; height: 44px; border-radius: 4px; border: 1px solid var(--line); background: var(--bg); color: var(--sub); font-size: 12px; font-weight: 800; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; padding: 0; flex-shrink: 0; }
.filter-btn:hover { border-color: var(--line); }
.filter-divider { width: 1px; height: 18px; background: var(--line); margin: 0 2px; flex-shrink: 0; }

/* ─── 買い目テーブル ───────────────────────────────── */
.ct-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.ct-table { min-width: 360px; width: 100%; }
.ct-hdr { display: flex; padding: 5px 16px; background: var(--bg); gap: 4px; border-bottom: 1px solid var(--line); }
.ct-row { display: flex; padding: 7px 16px; border-bottom: 1px solid var(--line); gap: 4px; align-items: center; }
.ct-row:last-child { border-bottom: none; }
.ct-row.ct-hl { background: var(--gold-weak); }
.ct-row.ct-hit { background: var(--gold-weak); border-left: 3px solid var(--gold); padding-left: 13px; }
.ct-col-combo  { flex: 1; min-width: 108px; display: flex; align-items: center; gap: 3px; }
.ct-col-odds   { width: 78px; text-align: right; flex-shrink: 0; }
.ct-col-cost   { width: 50px; text-align: right; flex-shrink: 0; }
.ct-col-payout { width: 74px; text-align: right; flex-shrink: 0; }
.ct-col-rate   { width: 52px; text-align: right; flex-shrink: 0; }
.ct-th { font-size: 12px; font-weight: 700; color: var(--sub); }
.ct-sep { font-size: 12px; color: var(--sub); }
.ct-waku { width: 22px; height: 22px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; flex-shrink: 0; }
.ct-odds-val { font-size: 13px; font-weight: 700; color: var(--navy); font-variant-numeric: tabular-nums; }
.ct-odds-val.ct-max { color: var(--gold); }
.ct-odds-none { font-size: 13px; color: var(--sub); }
.ct-icon { font-size: 12px; margin-left: 1px; color: var(--gold); }
.ct-cost-val { font-size: 12px; color: var(--sub); }
.ct-payout-val { font-size: 12px; font-weight: 600; color: var(--ink); font-variant-numeric: tabular-nums; }
.ct-rate-val { font-size: 12px; color: var(--sub); font-variant-numeric: tabular-nums; }
.ct-hit-mark { font-size: 13px; margin-right: 2px; color: var(--gold); }
/* 締切後に作られた買い目(成績対象外)。結果と一致しても「的中」の色・印にしない */
.banner-uncounted { background: var(--bg); border: 1px dashed var(--line); }
.banner-uncounted .banner-label { color: var(--sub); font-weight: 700; }
.banner-uncounted .banner-title { color: var(--sub); font-size: 14px; }
.banner-uncounted .banner-note { font-size: 12px; color: var(--sub); margin-top: 4px; }
.ct-row.ct-matched { background: var(--bg); border-left: 3px dashed var(--line); padding-left: 13px; }
.ct-matched-mark { font-size: 12px; color: var(--sub); border: 1px solid var(--line); border-radius: 4px; padding: 0 3px; margin-right: 4px; }

/* ─── 全件表示ボタン ───────────────────────────────── */
.show-all-btn { display: block; width: 100%; padding: 11px 16px; border: none; border-top: 1px solid var(--line); background: var(--bg); font-size: 13px; font-weight: 600; color: var(--navy); cursor: pointer; text-align: center; }
.show-all-btn:hover { background: var(--navy-weak); }

/* ─── ボトムナビ ───────────────────────────────────── */
.bottom-actions { display: flex; gap: 6px; margin-top: 4px; }
.bottom-btn { flex: 1; }

@media (max-width: 600px) {
  .strat-stats-wrap { gap: 10px; }
  .strat-stat-val { font-size: 13px; }
  .header-info h1 { font-size: 16px; }
  .ct-col-cost { display: none; }
  .filter-bar { gap: 5px; padding: 6px 10px; }
}

.premium-lock { background: var(--surface); border: 1px solid var(--line); border-radius: 8px; text-align: center; padding: 40px 20px; }
.premium-lock-icon { font-size: 28px; margin-bottom: 10px; display: block; color: var(--sub); }
.premium-lock p { font-size: 13px; color: var(--sub); margin-bottom: 14px; }
.premium-lock a { display: inline-block; padding: 9px 22px; border-radius: 8px; background: var(--gold); color: var(--surface); font-size: 13px; font-weight: 700; text-decoration: none; }
.premium-lock a:hover { background: var(--gold); }
</style>
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
<script src="strategy-colors.js?v=<?php echo (int)@filemtime(__DIR__ . '/strategy-colors.js'); ?>"></script>
</head>
<body>

  <?php include 'header.php'; ?>

<div class="dashboard-container">

  <script>var ACTIVE_NAV = 'predictions';</script>
  <?php include 'sidebar.php'; ?>

  <main class="main-content">
  <div class="container">

  <div class="header-left">
    <!-- [戻るボタン] パターンB: レース詳細系ページ → JS起動後に races.php?venue=...&date=... へ上書き。新規ページも同パターンで。 -->
    <a class="back-btn" id="backBtn" href="index.php">&larr;</a>
    <div class="header-info">
      <h1 id="pageTitle">戦略別予想</h1>
      <div class="header-meta">
        <span class="date" id="pageDate"></span>
        <span class="grade-badge" id="pageBadge"></span>
      </div>
    </div>
  </div>

  <div class="note-box">
    各戦略の成績(現行モデルの再現成績)と今レースの買い目を表示します。払戻は100円あたりの金額です(実際の買い目の賭け金は予測確率に比例した傾斜配分で、1点平均600円)。
  </div>

  <div id="mainArea">
    <div class="loading"><div class="loading-spinner"></div>データを取得中...</div>
  </div>

  <div class="bottom-actions" id="bottomActions" style="display:none">
    <a class="nav-btn bottom-btn" id="btnRacelist">出走表</a>
    <a class="nav-btn bottom-btn" id="btnPredict">直前情報</a>
    <a class="nav-btn bottom-btn" id="btnAiPredict">予想</a>
  </div>

  </div>
  </main>

</div>

<footer>艇王 &copy; 2026</footer>

<script src="common-header.js?v=<?= filemtime(__DIR__ . '/common-header.js') ?>"></script>
<script>

var params = new URLSearchParams(location.search);
var venue  = params.get('venue')   || '';
var date   = params.get('date')    || todayStr();
var raceNo = params.get('race_no') || '1';

var COMBO_LIMIT = 10;

// 説明はレース日(date)に使われていたロジック(strategy-colors.js の STRATEGY_LOGIC_HISTORY)
var STRAT_DEFS = strategyDefs(date);   // strategy-colors.js(ai-predict.php と strategy.php で共通)

// 開催グレードは races.grade(boatrace.jp から取込み)。未取込みの会場はバッジを出さない(venue_grades_lib.php)
var VENUE_GRADES = <?php require_once __DIR__ . '/venue_grades_lib.php'; echo venue_grades_json(); ?>;
var GRADE_CLASSES = { 'SG':'grade-sg','G1':'grade-g1','G2':'grade-g2','G3':'grade-g3','一般':'grade-ippan' };

var WAKU_STYLES = {
  1: 'background:var(--lane1);color:var(--ink);border:1px solid var(--ink)',
  2: 'background:var(--lane2);color:var(--surface)',
  3: 'background:var(--lane3);color:var(--surface)',
  4: 'background:var(--lane4);color:var(--surface)',
  5: 'background:var(--lane5);color:var(--lane2)',
  6: 'background:var(--lane6);color:var(--surface)'
};

function todayStr() {
  var d = new Date();
  return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
}
function pad2(n) { return n < 10 ? '0' + n : '' + n; }
function fmtDate(ds) {
  var d = new Date(ds + 'T00:00:00');
  var w = ['日','月','火','水','木','金','土'];
  return (d.getMonth() + 1) + '/' + d.getDate() + ' (' + w[d.getDay()] + ')';
}

// ─── ヘッダー初期化 ────────────────────────────────────
var vg = VENUE_GRADES[venue] || '';
document.getElementById('pageTitle').textContent = (venue ? venueDisplayName(venue) + ' ' + raceNo + 'R ' : '') + '戦略別予想';
document.title = '艇王 - ' + (venue ? venueDisplayName(venue) + ' ' : '') + '戦略別予想';
var badge = document.getElementById('pageBadge');
badge.textContent = vg;
badge.className = 'grade-badge ' + (GRADE_CLASSES[vg] || 'grade-ippan');
if (!vg) badge.style.display = 'none';  // グレード未取込み
document.getElementById('pageDate').textContent = fmtDate(date);

var baseQ = 'venue=' + encodeURIComponent(venue) + '&date=' + date + '&race_no=' + raceNo;
// [戻るボタン] パターンB: venue+date を付けてレース一覧へ戻す
document.getElementById('backBtn').href = 'races.php?venue=' + encodeURIComponent(venue) + '&date=' + date;
document.getElementById('btnRacelist').href  = 'racelist.php?'  + baseQ;
document.getElementById('btnPredict').href   = 'predict.php?'   + baseQ;
document.getElementById('btnAiPredict').href = 'ai-predict.php?' + baseQ;
document.getElementById('bottomActions').style.display = 'flex';

// ─── ユーティリティ ────────────────────────────────────
function makeWakuBadge(lane) {
  var el = document.createElement('span');
  el.className = 'ct-waku';
  el.style.cssText = WAKU_STYLES[lane] || 'background:var(--line);color:var(--ink)';
  el.textContent = lane;
  return el;
}

function makeTh(cls, text) {
  var el = document.createElement('div');
  el.className = cls + ' ct-th';
  el.textContent = text;
  return el;
}

// ─── 結果バナー ────────────────────────────────────────
function makeBanner(stratIsHit, hitCombo, hitOdds, hitPayout) {
  var banner = document.createElement('div');
  banner.className = 'result-banner ' + (stratIsHit ? 'banner-hit' : 'banner-miss');

  // 的中の時は下の大きな「的中」だけにする(小ラベル「的中！」と二重にしない)
  if (!stratIsHit) {
    var lbl = document.createElement('div'); lbl.className = 'banner-label';
    lbl.textContent = '今回の結果';
    banner.appendChild(lbl);
  }

  var row = document.createElement('div'); row.className = 'banner-row';

  var title = document.createElement('div'); title.className = 'banner-title';
  title.textContent = stratIsHit ? '的中' : '不的中';
  row.appendChild(title);

  if (hitCombo) {
    var comboRow = document.createElement('div'); comboRow.className = 'banner-combo-row';
    var parts = hitCombo.split('-');
    for (var j = 0; j < parts.length; j++) {
      comboRow.appendChild(makeWakuBadge(Number(parts[j])));
      if (j < parts.length - 1) {
        var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
        comboRow.appendChild(sep);
      }
    }
    row.appendChild(comboRow);
  }

  if (stratIsHit) {
    if (hitOdds !== null && hitOdds !== undefined) {
      var oddsEl = document.createElement('div'); oddsEl.className = 'banner-odds-txt';
      oddsEl.textContent = Number(hitOdds).toFixed(1) + '倍';
      row.appendChild(oddsEl);
    }
    if (hitPayout !== null && hitPayout !== undefined) {
      var payEl = document.createElement('div'); payEl.className = 'banner-payout-txt';
      payEl.textContent = Number(hitPayout).toLocaleString() + '円';
      row.appendChild(payEl);
    }
  } else {
    if (hitPayout !== null && hitPayout !== undefined) {
      var missPayEl = document.createElement('div'); missPayEl.className = 'banner-win-payout';
      missPayEl.textContent = Number(hitPayout).toLocaleString() + '円';
      row.appendChild(missPayEl);
    }
  }

  banner.appendChild(row);
  return banner;
}

// ─── 締切後に作られた買い目(成績対象外)のバナー ───────────────
// 結果と一致しても通常の「的中」表示にしない(strategy_detail.php が is_hit を立てず matched_result で返す)
function makeUncountedBanner(strat, isFinished, hitCombo) {
  var banner = document.createElement('div');
  banner.className = 'result-banner banner-uncounted';
  var lbl = document.createElement('div'); lbl.className = 'banner-label';
  lbl.textContent = strat.uncounted_label || '締切後に作成（成績対象外）';
  banner.appendChild(lbl);
  if (isFinished) {
    var row = document.createElement('div'); row.className = 'banner-row';
    var title = document.createElement('div'); title.className = 'banner-title';
    title.textContent = strat.matched_result ? '結果と一致（成績対象外）' : '結果と不一致（成績対象外）';
    row.appendChild(title);
    if (hitCombo) {
      var comboRow = document.createElement('div'); comboRow.className = 'banner-combo-row';
      var parts = hitCombo.split('-');
      for (var j = 0; j < parts.length; j++) {
        comboRow.appendChild(makeWakuBadge(Number(parts[j])));
        if (j < parts.length - 1) {
          var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
          comboRow.appendChild(sep);
        }
      }
      row.appendChild(comboRow);
    }
    banner.appendChild(row);
  }
  var note = document.createElement('div'); note.className = 'banner-note';
  note.textContent = '締切前に買い目がなく、締切後に作成したため、的中率・回収率などの成績には含めていません。';
  banner.appendChild(note);
  return banner;
}

// ─── 買い目行 ──────────────────────────────────────────
function makeComboRow(item, maxOdds, isFinished) {
  var isMax = maxOdds !== null && item.odds !== null && item.odds === maxOdds;
  var isHit = isFinished && item.is_hit;
  var isMatched = isFinished && item.matched;   // 成績対象外の買い目で結果と一致(的中扱いにしない)

  var rowClass = 'ct-row';
  if (isHit)          { rowClass += ' ct-hit'; }
  else if (isMatched) { rowClass += ' ct-matched'; }
  else if (isMax)     { rowClass += ' ct-hl'; }

  var row = document.createElement('div'); row.className = rowClass;

  var comboCell = document.createElement('div'); comboCell.className = 'ct-col-combo';
  if (isHit) {
    var mark = document.createElement('span'); mark.className = 'ct-hit-mark'; mark.innerHTML = '<i class="fa-solid fa-star" aria-hidden="true"></i>';
    comboCell.appendChild(mark);
  }
  if (isMatched) {
    var mmark = document.createElement('span'); mmark.className = 'ct-matched-mark'; mmark.textContent = '結果と一致';
    comboCell.appendChild(mmark);
  }
  var parts = item.combo.split('-');
  for (var j = 0; j < parts.length; j++) {
    comboCell.appendChild(makeWakuBadge(Number(parts[j])));
    if (j < parts.length - 1) {
      var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
      comboCell.appendChild(sep);
    }
  }

  var oddsCell = document.createElement('div'); oddsCell.className = 'ct-col-odds';
  if (item.odds !== null) {
    var oddsVal = document.createElement('span');
    oddsVal.className = 'ct-odds-val' + (isMax && !isHit ? ' ct-max' : '');
    oddsVal.textContent = Number(item.odds).toFixed(1) + '倍';
    oddsCell.appendChild(oddsVal);
    if (isMax && !isHit) {
      var icon = document.createElement('span'); icon.className = 'ct-icon'; icon.innerHTML = '<i class="fa-solid fa-star" aria-hidden="true"></i>';
      oddsCell.appendChild(icon);
    }
  } else {
    var oddsNone = document.createElement('span'); oddsNone.className = 'ct-odds-none'; oddsNone.textContent = '-';
    oddsCell.appendChild(oddsNone);
  }

  var costCell = document.createElement('div'); costCell.className = 'ct-col-cost';
  var costVal = document.createElement('span'); costVal.className = 'ct-cost-val'; costVal.textContent = '100円';
  costCell.appendChild(costVal);

  var payoutCell = document.createElement('div'); payoutCell.className = 'ct-col-payout';
  if (item.odds !== null) {
    var payoutVal = document.createElement('span'); payoutVal.className = 'ct-payout-val';
    payoutVal.textContent = Math.floor(item.odds * 100).toLocaleString() + '円';
    payoutCell.appendChild(payoutVal);
  } else {
    var payoutNone = document.createElement('span'); payoutNone.className = 'ct-odds-none'; payoutNone.textContent = '-';
    payoutCell.appendChild(payoutNone);
  }

  var rateCell = document.createElement('div'); rateCell.className = 'ct-col-rate';
  if (item.odds !== null && item.odds > 0) {
    var rateVal = document.createElement('span'); rateVal.className = 'ct-rate-val';
    var pct = 100 / item.odds;
    rateVal.textContent = pct < 1 ? pct.toFixed(2) + '%' : pct.toFixed(1) + '%';
    rateCell.appendChild(rateVal);
  } else {
    var rateNone = document.createElement('span'); rateNone.className = 'ct-odds-none'; rateNone.textContent = '-';
    rateCell.appendChild(rateNone);
  }

  row.appendChild(comboCell); row.appendChild(oddsCell); row.appendChild(costCell);
  row.appendChild(payoutCell); row.appendChild(rateCell);
  return row;
}

// ─── 戦略セクション ────────────────────────────────────
function renderStrategySection(strat, def, statRow, ctx) {
  var isFinished     = ctx ? ctx.isFinished     : false;
  var hitCombination = ctx ? ctx.hitCombination : null;
  var hitOdds        = ctx ? ctx.hitOdds        : null;
  var hitPayout      = ctx ? ctx.hitPayout      : null;
  var color          = def ? def.color : 'var(--sub)';

  var section = document.createElement('div'); section.className = 'strat-section';

  // ── ヘッダー
  var hdr = document.createElement('div'); hdr.className = 'strat-hdr';

  var bar = document.createElement('div'); bar.className = 'strat-bar';
  bar.style.background = color;
  hdr.appendChild(bar);

  var nameWrap = document.createElement('div'); nameWrap.className = 'strat-name-wrap';
  var nameEl = document.createElement('div'); nameEl.className = 'strat-name'; nameEl.style.color = color;
  nameEl.textContent = strat.strategy_type;
  var descEl = document.createElement('div'); descEl.className = 'strat-desc';
  descEl.textContent = def ? def.desc : '';
  nameWrap.appendChild(nameEl); nameWrap.appendChild(descEl);
  hdr.appendChild(nameWrap);

  var statsWrap = document.createElement('div'); statsWrap.className = 'strat-stats-wrap';
  var statsName = document.createElement('span'); statsName.className = 'strat-stats-name'; statsName.textContent = '現行モデルの再現成績';  // 成績ページと同じ数字・名前
  statsWrap.appendChild(statsName);

  var hitRate = statRow && statRow.total_races > 0 ? Number(statRow.hit_rate) : null;
  var roi     = statRow && statRow.total_races > 0 ? Number(statRow.roi)      : null;

  var hrStat = document.createElement('div'); hrStat.className = 'strat-stat';
  var hrLbl  = document.createElement('span'); hrLbl.className = 'strat-stat-lbl'; hrLbl.textContent = '的中率';
  var hrVal  = document.createElement('span');
  hrVal.className = 'strat-stat-val ' + (hitRate === null ? 'dim' : hitRate >= 20 ? 'pos' : 'neu');
  hrVal.textContent = hitRate !== null ? hitRate.toFixed(1) + '%' : '---';
  hrStat.appendChild(hrLbl); hrStat.appendChild(hrVal);
  statsWrap.appendChild(hrStat);

  var roiStat = document.createElement('div'); roiStat.className = 'strat-stat';
  var roiLbl  = document.createElement('span'); roiLbl.className = 'strat-stat-lbl'; roiLbl.textContent = '回収率';
  var roiVal  = document.createElement('span');
  roiVal.className = 'strat-stat-val ' + (roi === null ? 'dim' : 'pos');  // 回収率は赤を常用しない
  // 回収率(払戻÷投資)。roi は損益率なので +100(ai-predict.php の戦略カードと同じ表示)
  roiVal.textContent = roi !== null ? (roi + 100).toFixed(1) + '%' : '---';
  roiStat.appendChild(roiLbl); roiStat.appendChild(roiVal);
  statsWrap.appendChild(roiStat);

  hdr.appendChild(statsWrap);

  var toggleBtn = document.createElement('button'); toggleBtn.className = 'strat-toggle';
  toggleBtn.innerHTML = '閉じる <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>';
  hdr.appendChild(toggleBtn);

  section.appendChild(hdr);

  // ── ボディ
  var body = document.createElement('div'); body.className = 'strat-body';
  var expanded = true;

  hdr.onclick = function() {
    if (expanded) {
      body.style.display = 'none'; toggleBtn.innerHTML = '開く <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>'; expanded = false;
    } else {
      body.style.display = ''; toggleBtn.innerHTML = '閉じる <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>'; expanded = true;
    }
  };

  var combos = strat.combinations || [];
  if (!combos.length) {
    var empty = document.createElement('div'); empty.className = 'strat-empty';
    empty.textContent = '買い目が生成されていません（予想画面を開くと生成されます）';
    body.appendChild(empty);
    section.appendChild(body);
    return section;
  }

  // 的中バナー
  if (strat.uncounted) {
    // 締切後に作られた買い目: 結果の前後にかかわらず「成績対象外」と表示し、的中バナーは出さない
    body.appendChild(makeUncountedBanner(strat, isFinished, hitCombination));
  } else if (isFinished) {
    body.appendChild(makeBanner(strat.is_hit, hitCombination, hitOdds, hitPayout));
  }

  // 最大オッズ
  var maxOdds = null;
  for (var i = 0; i < combos.length; i++) {
    var o = combos[i].odds;
    if (o !== null && (maxOdds === null || o > maxOdds)) { maxOdds = o; }
  }

  // 行生成
  var rowEls    = [];
  var combosArr = [];
  for (var i = 0; i < combos.length; i++) {
    rowEls.push(makeComboRow(combos[i], maxOdds, isFinished));
    combosArr.push(combos[i].combo);
  }

  // 共有状態
  var filterSel     = [[], [], []];
  var showAllExpanded = false;

  function applyVisibility() {
    for (var ri = 0; ri < rowEls.length; ri++) {
      var passFilter = true;
      var passLimit  = showAllExpanded || ri < COMBO_LIMIT;
      var pts = combosArr[ri].split('-');
      for (var pi = 0; pi < 3; pi++) {
        if (filterSel[pi].length > 0) {
          var ln = parseInt(pts[pi], 10);
          var found = false;
          for (var si = 0; si < filterSel[pi].length; si++) {
            if (filterSel[pi][si] === ln) { found = true; break; }
          }
          if (!found) { passFilter = false; break; }
        }
      }
      rowEls[ri].style.display = (passFilter && passLimit) ? '' : 'none';
    }
  }

  // フィルターバー
  var filterBar = document.createElement('div'); filterBar.className = 'filter-bar';
  var POS_LABELS = ['1着', '2着', '3着'];

  for (var pi = 0; pi < 3; pi++) {
    (function(posIdx) {
      if (posIdx > 0) {
        var dvd = document.createElement('div'); dvd.className = 'filter-divider';
        filterBar.appendChild(dvd);
      }
      var grp = document.createElement('div'); grp.className = 'filter-group';
      var plbl = document.createElement('span'); plbl.className = 'filter-pos-lbl';
      plbl.textContent = POS_LABELS[posIdx];
      grp.appendChild(plbl);
      for (var lane = 1; lane <= 6; lane++) {
        (function(laneNum) {
          var fbtn = document.createElement('button'); fbtn.className = 'filter-btn';
          fbtn.textContent = laneNum;
          fbtn.onclick = function() {
            var idx = -1;
            for (var si = 0; si < filterSel[posIdx].length; si++) {
              if (filterSel[posIdx][si] === laneNum) { idx = si; break; }
            }
            if (idx >= 0) {
              filterSel[posIdx].splice(idx, 1);
              fbtn.style.cssText = ''; fbtn.className = 'filter-btn';
            } else {
              filterSel[posIdx].push(laneNum);
              fbtn.style.cssText = WAKU_STYLES[laneNum] || ''; fbtn.className = 'filter-btn active';
            }
            applyVisibility();
          };
          grp.appendChild(fbtn);
        })(lane);
      }
      filterBar.appendChild(grp);
    })(pi);
  }
  body.appendChild(filterBar);

  // テーブル
  var wrap = document.createElement('div'); wrap.className = 'ct-wrap';
  var table = document.createElement('div'); table.className = 'ct-table';
  var thdr = document.createElement('div'); thdr.className = 'ct-hdr';
  thdr.appendChild(makeTh('ct-col-combo', '3連単'));
  thdr.appendChild(makeTh('ct-col-odds',  'オッズ'));
  thdr.appendChild(makeTh('ct-col-cost',  '購入'));
  thdr.appendChild(makeTh('ct-col-payout','払戻'));
  thdr.appendChild(makeTh('ct-col-rate',  '的中率'));
  table.appendChild(thdr);
  for (var i = 0; i < rowEls.length; i++) { table.appendChild(rowEls[i]); }
  wrap.appendChild(table);
  body.appendChild(wrap);

  // 全件表示ボタン
  if (combos.length > COMBO_LIMIT) {
    var showBtn = document.createElement('button'); showBtn.className = 'show-all-btn';
    showBtn.textContent = 'すべての買い目を表示する（全 ' + combos.length + ' 件）';
    (function(btn) {
      btn.onclick = function() {
        if (!showAllExpanded) {
          showAllExpanded = true;
          applyVisibility();
          btn.textContent = '折りたたむ';
        } else {
          showAllExpanded = false;
          applyVisibility();
          btn.textContent = 'すべての買い目を表示する（全 ' + combos.length + ' 件）';
        }
      };
    })(showBtn);
    body.appendChild(showBtn);
  }

  // 初期表示（上位 COMBO_LIMIT 件）
  applyVisibility();

  section.appendChild(body);
  return section;
}

// ─── 全体レンダリング ──────────────────────────────────
function renderSections(comboData, statsMap) {
  var area = document.getElementById('mainArea');
  area.textContent = '';

  var ctx = null;
  var comboMap = {};
  if (comboData) {
    ctx = {
      isFinished:     comboData.is_finished     || false,
      hitCombination: comboData.hit_combination || null,
      hitOdds:        comboData.hit_odds        || null,
      hitPayout:      comboData.hit_payout      || null,
    };
    var strats = comboData.strategies || [];
    for (var i = 0; i < strats.length; i++) { comboMap[strats[i].strategy_type] = strats[i]; }
  }

  for (var i = 0; i < STRAT_DEFS.length; i++) {
    var def      = STRAT_DEFS[i];
    var statRow  = statsMap[def.type] || null;
    var strat    = comboMap[def.type] || { strategy_type: def.type, combinations: [], combo_count: 0, total_cost: 0, is_hit: false };
    area.appendChild(renderStrategySection(strat, def, statRow, ctx));
  }
}

// ─── API取得 ───────────────────────────────────────────
// 取得失敗(通信エラー・HTTPエラー)は例外を投げ、init()側でエラー表示する。
// 「まだ買い目が生成されていない」等の正常な空データとは区別する。
async function fetchStats() {
  var res = await fetch('strategy_stats.php');
  if (!res.ok) throw new Error('strategy_stats.php HTTP ' + res.status);
  var data = await res.json();
  var map = {};
  var rows = data.stats || [];
  for (var i = 0; i < rows.length; i++) { map[rows[i].strategy_type] = rows[i]; }
  return map;
}

async function fetchCombos() {
  if (!venue || !raceNo) return null;
  var url = 'strategy_detail.php?venue=' + encodeURIComponent(venue) + '&date=' + date + '&race_no=' + raceNo;
  var res = await fetch(url);
  if (!res.ok) throw new Error('strategy_detail.php HTTP ' + res.status);
  return await res.json();
}

function renderPremiumLock() {
  var area = document.getElementById('mainArea');
  area.textContent = '';
  var lock = document.createElement('div');
  lock.className = 'premium-lock';
  var icon = document.createElement('span');
  icon.className = 'premium-lock-icon';
  icon.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i>';
  var p = document.createElement('p');
  p.textContent = '戦略別の買い目候補はStandard/Premium会員限定です。';
  var a = document.createElement('a');
  a.href = 'mypage.php#planCardStandard';
  a.textContent = 'プランをアップグレード';
  lock.appendChild(icon);
  lock.appendChild(p);
  lock.appendChild(a);
  area.appendChild(lock);
}

// ─── 起動 ──────────────────────────────────────────────
async function init() {
  var userPlan = 'free';
  try {
    var meData = await window.getMe();  // sidebar.php(ページ内で1回だけ取得)
    if (meData && meData.user && meData.user.plan) { userPlan = meData.user.plan; }
  } catch (e) {}

  if (userPlan === 'free') {
    renderPremiumLock();
    return;
  }

  try {
    var results = await Promise.all([fetchStats(), fetchCombos()]);
    renderSections(results[1], results[0]);
  } catch (e) {
    var area = document.getElementById('mainArea');
    area.textContent = '';
    var err = document.createElement('div');
    err.className = 'error-msg';
    err.textContent = 'データの取得に失敗しました';
    area.appendChild(err);
  }
}

init();
</script>
</body>
</html>
