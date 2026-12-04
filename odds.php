<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - オッズ</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
.header-left { display: flex; align-items: center; gap: 12px; margin-bottom: 16px; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; line-height: 1; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; }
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
.container { max-width: 860px; margin: 0 auto; padding: 20px 16px; }
.loading { text-align: center; padding: 60px 20px; color: var(--sub); }
.loading-spinner { width: 32px; height: 32px; border: 3px solid var(--line); border-top-color: var(--navy); border-radius: 50%; animation: spin 0.8s linear infinite; margin: 0 auto 12px; }
@keyframes spin { to { transform: rotate(360deg); } }
.error-msg { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 8px; padding: 16px; color: var(--minus); font-size: 14px; }
footer { text-align: center; padding: 28px 16px; color: var(--sub); font-size: 12px; }

.race-bar { background: var(--surface); border: 1px solid var(--line); border-radius: 4px; padding: 14px 20px; margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
.race-bar-left { display: flex; align-items: center; gap: 14px; }
.race-no-lg { font-size: 26px; font-weight: 800; color: var(--navy); }
.race-bar-detail { font-size: 13px; color: var(--sub); }
.race-bar-detail strong { color: var(--ink); }
.race-bar-right { display: flex; gap: 6px; }

.mode-switch { display: flex; gap: 4px; margin-bottom: 12px; padding: 4px; background: var(--line); border-radius: 4px; }
.mode-btn { flex: 1; padding: 8px; border: none; border-radius: 4px; background: transparent; font-size: 13px; font-weight: 600; color: var(--sub); cursor: pointer; transition: all 0.15s; }
.mode-btn:hover { color: var(--sub); background: var(--line); }
.mode-btn.active { background: var(--navy); color: var(--surface); }

.bettype-tabs { display: flex; gap: 6px; margin-bottom: 12px; overflow-x: auto; -webkit-overflow-scrolling: touch; padding-bottom: 2px; }
.bettype-btn { flex: 0 0 auto; padding: 8px 14px; border: 1px solid var(--line); border-radius: 4px; background: var(--surface); font-size: 13px; font-weight: 600; color: var(--sub); cursor: pointer; white-space: nowrap; transition: all 0.15s; }
.bettype-btn:hover { border-color: var(--navy); color: var(--navy); }
.bettype-btn.active { background: var(--navy); border-color: var(--navy); color: var(--surface); }

.matrix-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; border: 1px solid var(--line); background: var(--surface); }
.odds-matrix { width: 100%; border-collapse: collapse; min-width: 520px; }
.odds-matrix th, .odds-matrix td { border: 1px solid var(--line); text-align: center; vertical-align: middle; }
.corner { background: var(--bg); font-size: 12px; color: var(--sub); padding: 8px 4px; width: 56px; white-space: nowrap; }
.wh { padding: 8px 4px; font-weight: 800; font-size: 15px; min-width: 40px; }
.matrix-cell { padding: 5px 6px; vertical-align: top; }
.matrix-cell.diagonal { background: var(--bg); color: var(--sub); font-size: 16px; padding: 20px 0; }
.cell-odds { display: flex; align-items: center; gap: 3px; padding: 1px 0; }
.wm { display: inline-flex; align-items: center; justify-content: center; width: 15px; height: 15px; border-radius: 4px; font-weight: 800; font-size: 12px; flex-shrink: 0; }
.cell-odds-val { flex: 1; text-align: right; font-size: 12px; font-variant-numeric: tabular-nums; color: var(--ink); }
.cell-odds-val.dim { color: var(--sub); }

.popular-list { background: var(--surface); border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
.popular-header { display: flex; align-items: center; padding: 8px 16px; background: var(--bg); border-bottom: 1px solid var(--line); font-size: 12px; font-weight: 700; color: var(--sub); gap: 10px; }
.popular-header-rank { width: 32px; text-align: center; }
.popular-header-combo { flex: 1; }
.popular-header-odds { width: 70px; text-align: right; }
.popular-row { display: flex; align-items: center; padding: 7px 16px; border-bottom: 1px solid var(--line); gap: 10px; }
.popular-row:last-child { border-bottom: none; }
.popular-rank { width: 32px; text-align: center; font-size: 12px; font-weight: 700; color: var(--sub); }
.popular-rank.dim { color: var(--sub); }
.popular-combo { flex: 1; display: flex; align-items: center; gap: 2px; }
.popular-sep { color: var(--sub); font-size: 12px; margin: 0 1px; }
.pw { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 4px; font-weight: 800; font-size: 12px; }
.popular-odds { width: 70px; text-align: right; font-size: 14px; font-weight: 700; color: var(--navy); font-variant-numeric: tabular-nums; }
.popular-odds.dim { color: var(--sub); font-weight: 400; }

@media (max-width: 600px) {
  .race-bar { flex-direction: column; align-items: flex-start; }
  .race-bar-right { width: 100%; }
  .nav-btn { flex: 1; text-align: center; }
  .header-info h1 { font-size: 16px; }
  .mode-btn { font-size: 12px; padding: 7px 4px; }
  .cell-odds-val { font-size: 12px; }
  .wm { width: 13px; height: 13px; font-size: 12px; }
  .matrix-cell { padding: 3px 4px; }
  .popular-row { padding: 6px 12px; }
  .pw { width: 20px; height: 20px; font-size: 12px; }
}
</style>
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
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
      <h1 id="pageTitle">オッズ</h1>
      <div class="header-meta">
        <span class="date" id="pageDate"></span>
        <span class="grade-badge" id="pageBadge"></span>
      </div>
    </div>
  </div>

  <div class="race-bar" id="raceBar" style="display:none">
    <div class="race-bar-left">
      <div class="race-no-lg" id="raceNoLg"></div>
      <div class="race-bar-detail" id="raceBarDetail"></div>
    </div>
    <div class="race-bar-right">
      <a class="nav-btn" id="btnPrev"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> 前R</a>
      <a class="nav-btn" id="btnNext">次R <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
    </div>
  </div>

  <div class="bettype-tabs" id="bettypeTabs" style="display:none"></div>

  <div class="mode-switch" id="modeSwitch" style="display:none">
    <button class="mode-btn active" id="btnMatrix">通常</button>
    <button class="mode-btn" id="btnPopular">人気順</button>
  </div>

  <div id="oddsContent">
    <div class="loading"><div class="loading-spinner"></div>オッズデータを取得中...</div>
  </div>

  <div id="matrixView" style="display:none"></div>
  <div id="popularView" style="display:none"></div>

  </div>
  </main>

</div>

<footer>艇王 &copy; 2026</footer>

<script src="common-header.js?v=<?= filemtime(__DIR__ . '/common-header.js') ?>"></script>
<script>

var params = new URLSearchParams(location.search);
var venue = params.get('venue') || '';
var date = params.get('date') || todayStr();
var raceNo = parseInt(params.get('race_no') || '1', 10);

function todayStr() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0'); }

// 開催グレードは races.grade(boatrace.jp から取込み)。未取込みの会場はバッジを出さない(venue_grades_lib.php)
var VENUE_GRADES = <?php require_once __DIR__ . '/venue_grades_lib.php'; echo venue_grades_json(); ?>;
var GRADE_CLASSES = { 'SG':'grade-sg','G1':'grade-g1','G2':'grade-g2','G3':'grade-g3','一般':'grade-ippan' };
var WAKU_BG = { 1:'var(--lane1)', 2:'var(--lane2)', 3:'var(--lane3)', 4:'var(--lane4)', 5:'var(--lane5)', 6:'var(--lane6)' };
var WAKU_FG = { 1:'var(--ink)', 2:'var(--surface)', 3:'var(--surface)', 4:'var(--surface)', 5:'var(--lane2)', 6:'var(--surface)' };
var WAKU_BORDER = { 1:'1px solid var(--ink)', 2:'none', 3:'none', 4:'none', 5:'none', 6:'none' };
var vg = VENUE_GRADES[venue] || '';

function fmtDate(ds) { var d = new Date(ds + 'T00:00:00'); var w = ['日','月','火','水','木','金','土']; return (d.getMonth()+1) + '/' + d.getDate() + ' (' + w[d.getDay()] + ')'; }

document.getElementById('pageTitle').textContent = venueDisplayName(venue) + ' ' + raceNo + 'R ' + fmtDate(date) + ' / オッズ';
document.title = '艇王 - ' + venueDisplayName(venue) + ' ' + raceNo + 'R オッズ';
var badge = document.getElementById('pageBadge');
badge.textContent = vg;
badge.className = 'grade-badge ' + (GRADE_CLASSES[vg] || 'grade-ippan');
if (!vg) badge.style.display = 'none';  // グレード未取込み
document.getElementById('pageDate').textContent = fmtDate(date);

var baseQ = 'venue=' + encodeURIComponent(venue) + '&date=' + date;
// [戻るボタン] パターンB: venue+date を付けてレース一覧へ戻す
document.getElementById('backBtn').href = 'races.php?' + baseQ;

var prevNo = raceNo > 1 ? raceNo - 1 : 1;
var nextNo = raceNo < 12 ? raceNo + 1 : 12;
document.getElementById('btnPrev').href = 'odds.php?' + baseQ + '&race_no=' + prevNo;
document.getElementById('btnNext').href = 'odds.php?' + baseQ + '&race_no=' + nextNo;
if (raceNo <= 1) document.getElementById('btnPrev').style.visibility = 'hidden';
if (raceNo >= 12) document.getElementById('btnNext').style.visibility = 'hidden';

function applyWaku(el, n) {
  el.style.background = WAKU_BG[n] || 'var(--surface)';
  el.style.color = WAKU_FG[n] || 'var(--ink)';
  el.style.border = WAKU_BORDER[n] || 'none';
}

function buildMatrix(oddsData) {
  var oddsMap = {};
  var allVals = [];
  for (var i = 0; i < oddsData.length; i++) {
    var o = oddsData[i];
    var key = o.combo;
    var v = Number(o.odds);
    oddsMap[key] = v;
    // 未成立(0以下)は色分けレンジ(gMin/gMax)の計算対象から除外する
    if (v > 0) allVals.push(v);
  }
  allVals.sort(function(a, b) { return a - b; });
  var gMin = allVals.length > 0 ? allVals[0] : 0;
  var gMax = allVals.length > 0 ? allVals[allVals.length - 1] : 1;
  var range = gMax - gMin + 0.01;

  var wrap = document.createElement('div');
  wrap.className = 'matrix-wrap';
  var table = document.createElement('table');
  table.className = 'odds-matrix';

  var thead = document.createElement('thead');
  var hrow = document.createElement('tr');
  var corner = document.createElement('th');
  corner.className = 'corner';
  corner.textContent = '1着＼2着';
  hrow.appendChild(corner);
  for (var j = 1; j <= 6; j++) {
    var th = document.createElement('th');
    th.className = 'wh';
    applyWaku(th, j);
    th.textContent = j;
    hrow.appendChild(th);
  }
  thead.appendChild(hrow);
  table.appendChild(thead);

  var tbody = document.createElement('tbody');
  for (var first = 1; first <= 6; first++) {
    var row = document.createElement('tr');
    var rh = document.createElement('th');
    rh.className = 'wh';
    applyWaku(rh, first);
    rh.textContent = first;
    row.appendChild(rh);

    for (var second = 1; second <= 6; second++) {
      var td = document.createElement('td');
      if (first === second) {
        td.className = 'matrix-cell diagonal';
        td.textContent = '-';
      } else {
        td.className = 'matrix-cell';
        var cellMin = Infinity;
        for (var third = 1; third <= 6; third++) {
          if (third === first || third === second) continue;
          var key = first + '-' + second + '-' + third;
          var odds = oddsMap[key];
          var line = document.createElement('div');
          line.className = 'cell-odds';
          var badge2 = document.createElement('span');
          badge2.className = 'wm';
          applyWaku(badge2, third);
          badge2.textContent = third;
          line.appendChild(badge2);
          var valSpan = document.createElement('span');
          valSpan.className = 'cell-odds-val';
          if (odds != null && odds > 0) {
            valSpan.textContent = odds.toFixed(1);
            if (odds < cellMin) cellMin = odds;
          } else if (odds != null) {
            valSpan.className = 'cell-odds-val dim';
            valSpan.textContent = '未成立';
          } else {
            valSpan.textContent = '-';
          }
          line.appendChild(valSpan);
          td.appendChild(line);
        }
        if (cellMin < Infinity) {
          var ratio = (cellMin - gMin) / range;
          // 全体最小から15%以内のセルを黄色ハイライト。alphaで距離に応じて濃淡をつける
          if (ratio < 0.15) {
            var alpha = ((1 - ratio / 0.15) * 0.35).toFixed(2);
            td.style.background = 'rgba(255, 235, 59, ' + alpha + ')';
          }
        }
      }
      row.appendChild(td);
    }
    tbody.appendChild(row);
  }
  table.appendChild(tbody);
  wrap.appendChild(table);
  return wrap;
}

function oddsSortValue(v) {
  var n = Number(String(v).split('-')[0]);
  return isNaN(n) ? 0 : n;
}

// オッズ0以下(未成立・欠損の代表値)は実際の倍率ではないため、
// 人気順ソート・最安値ハイライトの対象からは除外する。データ自体は非表示にしない。
function isValidOdds(v) {
  return oddsSortValue(v) > 0;
}

function formatOddsVal(v) {
  if (!isValidOdds(v)) return '未成立';
  var s = String(v);
  var n = Number(s);
  if (!isNaN(n) && s.indexOf('-') === -1) return n.toFixed(1) + '倍';
  return s + '倍';
}

function buildPopularList(oddsData) {
  var valid = oddsData.filter(function(o) { return isValidOdds(o.odds); });
  var invalid = oddsData.filter(function(o) { return !isValidOdds(o.odds); });
  valid.sort(function(a, b) { return oddsSortValue(a.odds) - oddsSortValue(b.odds); });
  // 未成立の組み合わせは人気順の対象にせず、末尾にそのまま残す
  var sorted = valid.concat(invalid);

  var list = document.createElement('div');
  list.className = 'popular-list';

  var hdr = document.createElement('div');
  hdr.className = 'popular-header';
  var hRank = document.createElement('div'); hRank.className = 'popular-header-rank'; hRank.textContent = '人気';
  var hCombo = document.createElement('div'); hCombo.className = 'popular-header-combo'; hCombo.textContent = '組み合わせ';
  var hOdds = document.createElement('div'); hOdds.className = 'popular-header-odds'; hOdds.textContent = 'オッズ';
  hdr.appendChild(hRank); hdr.appendChild(hCombo); hdr.appendChild(hOdds);
  list.appendChild(hdr);

  for (var i = 0; i < sorted.length; i++) {
    var o = sorted[i];
    var isValid = isValidOdds(o.odds);
    var row = document.createElement('div');
    row.className = 'popular-row';

    var rk = document.createElement('div');
    rk.className = 'popular-rank' + (isValid ? '' : ' dim');
    rk.textContent = isValid ? (i + 1) : '-';

    var combo = document.createElement('div');
    combo.className = 'popular-combo';
    var parts = o.combo.split('-');
    var lanes = [];
    for (var p = 0; p < parts.length; p++) lanes.push(Number(parts[p]));
    for (var j = 0; j < lanes.length; j++) {
      var w = document.createElement('span');
      w.className = 'pw';
      applyWaku(w, lanes[j]);
      w.textContent = lanes[j];
      combo.appendChild(w);
      if (j < lanes.length - 1) {
        var sep = document.createElement('span');
        sep.className = 'popular-sep';
        sep.textContent = '-';
        combo.appendChild(sep);
      }
    }

    var val = document.createElement('div');
    val.className = 'popular-odds' + (isValid ? '' : ' dim');
    val.textContent = formatOddsVal(o.odds);

    row.appendChild(rk);
    row.appendChild(combo);
    row.appendChild(val);
    list.appendChild(row);
  }
  return list;
}

var BET_TYPES = [
  { key: '3t',         label: '3連単' },
  { key: 'sanrenfuku', label: '3連複' },
  { key: 'rentan2',    label: '2連単' },
  { key: 'renfuku2',   label: '2連複' },
  { key: 'kakurenku',  label: '拡連複' },
  { key: 'tansho',     label: '単勝' },
  { key: 'fukusho',    label: '複勝' }
];
var currentBetType = '3t';
var currentMode = 'matrix';

function renderBettypeTabs() {
  var wrap = document.getElementById('bettypeTabs');
  wrap.textContent = '';
  for (var i = 0; i < BET_TYPES.length; i++) {
    var bt = BET_TYPES[i];
    var btn = document.createElement('button');
    btn.className = 'bettype-btn' + (bt.key === currentBetType ? ' active' : '');
    btn.textContent = bt.label;
    btn.dataset.betType = bt.key;
    btn.onclick = function() {
      var key = this.dataset.betType;
      if (currentBetType === key) return;
      currentBetType = key;
      renderBettypeTabs();
      loadData();
    };
    wrap.appendChild(btn);
  }
  wrap.style.display = 'flex';
}

function updateModeSwitchVisibility() {
  var modeSwitch = document.getElementById('modeSwitch');
  var matrixView = document.getElementById('matrixView');
  var popularView = document.getElementById('popularView');
  if (currentBetType === '3t') {
    modeSwitch.style.display = 'flex';
    if (currentMode === 'matrix') {
      matrixView.style.display = 'block';
      popularView.style.display = 'none';
    } else {
      matrixView.style.display = 'none';
      popularView.style.display = 'block';
    }
  } else {
    modeSwitch.style.display = 'none';
    matrixView.style.display = 'none';
    popularView.style.display = 'block';
  }
}

async function loadData() {
  var content = document.getElementById('oddsContent');
  content.style.display = 'block';
  content.textContent = '';
  var loading = document.createElement('div');
  loading.className = 'loading';
  var spinner = document.createElement('div');
  spinner.className = 'loading-spinner';
  loading.appendChild(spinner);
  loading.appendChild(document.createTextNode('オッズデータを取得中...'));
  content.appendChild(loading);

  try {
    var url = 'get_odds.php?venue=' + encodeURIComponent(venue) + '&date=' + date + '&race_no=' + raceNo + '&bet_type=' + currentBetType + '&all=1';
    var res = await fetch(url);
    if (!res.ok) throw new Error('HTTP ' + res.status);
    var data = await res.json();

    document.getElementById('raceNoLg').textContent = raceNo + 'R';
    var detail = document.getElementById('raceBarDetail');
    detail.textContent = '';
    var vs = document.createElement('strong');
    vs.textContent = venueDisplayName(venue);
    detail.appendChild(vs);
    detail.appendChild(document.createTextNode(' ' + fmtDate(date) + ' / オッズ'));
    document.getElementById('raceBar').style.display = 'flex';
    renderBettypeTabs();

    var oddsArr = data.odds || [];
    if (data.error || oddsArr.length === 0) {
      content.textContent = '';
      var msg = document.createElement('div');
      msg.className = 'error-msg';
      msg.textContent = 'オッズ未取得';
      content.appendChild(msg);
      document.getElementById('matrixView').style.display = 'none';
      document.getElementById('popularView').style.display = 'none';
      document.getElementById('modeSwitch').style.display = 'none';
      return;
    }

    content.style.display = 'none';

    var matrixView = document.getElementById('matrixView');
    matrixView.textContent = '';
    // マトリクス表示は3連単(120通り)専用。他賭式は組み合わせ数が少なく人気順リストで十分
    if (currentBetType === '3t') {
      matrixView.appendChild(buildMatrix(oddsArr));
    }

    var popularView = document.getElementById('popularView');
    popularView.textContent = '';
    popularView.appendChild(buildPopularList(oddsArr));

    updateModeSwitchVisibility();

  } catch(e) {
    content.textContent = '';
    var err = document.createElement('div');
    err.className = 'error-msg';
    err.textContent = 'データの取得に失敗しました';
    content.appendChild(err);
  }
}

document.getElementById('btnMatrix').onclick = function() {
  currentMode = 'matrix';
  document.getElementById('btnMatrix').className = 'mode-btn active';
  document.getElementById('btnPopular').className = 'mode-btn';
  updateModeSwitchVisibility();
};
document.getElementById('btnPopular').onclick = function() {
  currentMode = 'popular';
  document.getElementById('btnPopular').className = 'mode-btn active';
  document.getElementById('btnMatrix').className = 'mode-btn';
  updateModeSwitchVisibility();
};

loadData();
</script>
</body>
</html>
