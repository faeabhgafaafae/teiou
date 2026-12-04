<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - レース結果</title>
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
.container { max-width: 960px; margin: 0 auto; padding: 20px 16px; }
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
.race-tabs-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; white-space: nowrap; margin-bottom: 4px; }
.race-tabs { display: inline-flex; gap: 4px; }
.race-tab { display: inline-block; padding: 7px 10px; border-radius: 4px; background: var(--line); font-size: 12px; font-weight: 600; color: var(--sub); text-decoration: none; transition: all 0.15s; text-align: center; min-width: 38px; }
.race-tab:hover { background: var(--line); color: var(--sub); }
.race-tab.active { background: var(--ink); color: var(--surface); }

.section-title { font-size: 14px; font-weight: 700; color: var(--ink); margin: 20px 0 10px; }
.section-title:first-child { margin-top: 0; }

.table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; border: 1px solid var(--line); background: var(--surface); margin-bottom: 16px; }
.result-table, .payout-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.result-table { min-width: 560px; }
.payout-table { min-width: 480px; }
.result-table th, .payout-table th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 8px 6px; border-bottom: 2px solid var(--line); white-space: nowrap; text-align: center; }
.result-table td, .payout-table td { padding: 8px 6px; border-bottom: 1px solid var(--line); text-align: center; vertical-align: middle; white-space: nowrap; }
.result-table tr:last-child td, .payout-table tr:last-child td { border-bottom: none; }

.waku { width: 28px; height: 28px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 14px; }
.waku-1 { background: var(--lane1); color: var(--ink); border: 1px solid var(--ink); }
.waku-2 { background: var(--lane2); color: var(--surface); }
.waku-3 { background: var(--lane3); color: var(--surface); }
.waku-4 { background: var(--lane4); color: var(--surface); }
.waku-5 { background: var(--lane5); color: var(--lane2); }
.waku-6 { background: var(--lane6); color: var(--surface); }

.td-player { text-align: left; padding-left: 10px; }
.player-name { font-size: 14px; font-weight: 700; color: var(--ink); }
.rank-num { font-size: 15px; font-weight: 800; color: var(--navy); }

.bet-type { font-size: 12px; font-weight: 700; color: var(--ink); text-align: left; padding-left: 10px; white-space: nowrap; }
.combo { font-size: 14px; font-weight: 700; color: var(--ink); font-variant-numeric: tabular-nums; }
.amount { font-size: 14px; font-weight: 700; color: var(--navy); font-variant-numeric: tabular-nums; }
.popularity { font-size: 12px; color: var(--sub); }

@media (max-width: 600px) {
  .header-info h1 { font-size: 16px; }
  .result-table, .payout-table { font-size: 12px; }
  .player-name { font-size: 13px; }
  .waku { width: 24px; height: 24px; font-size: 12px; }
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
      <h1 id="pageTitle">レース結果</h1>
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
  </div>
  <div class="race-tabs-wrap" id="raceTabsWrap" style="display:none">
    <div class="race-tabs" id="raceTabs"></div>
  </div>

  <div id="resultBody">
    <div class="loading"><div class="loading-spinner"></div>結果を取得中...</div>
  </div>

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
var vg = VENUE_GRADES[venue] || '';

document.getElementById('pageTitle').textContent = venueDisplayName(venue) + ' ' + raceNo + 'R 結果';
document.title = '艇王 - ' + venueDisplayName(venue) + ' ' + raceNo + 'R 結果';
var badge = document.getElementById('pageBadge');
badge.textContent = vg;
badge.className = 'grade-badge ' + (GRADE_CLASSES[vg] || 'grade-ippan');
if (!vg) badge.style.display = 'none';  // グレード未取込み

function fmtDate(ds) { var d = new Date(ds + 'T00:00:00'); var w = ['日','月','火','水','木','金','土']; return (d.getMonth()+1) + '/' + d.getDate() + ' (' + w[d.getDay()] + ')'; }
document.getElementById('pageDate').textContent = fmtDate(date);

var baseQ = 'venue=' + encodeURIComponent(venue) + '&date=' + date;
// [戻るボタン] パターンB: venue+date を付けてレース一覧へ戻す
document.getElementById('backBtn').href = 'races.php?' + baseQ;

var tabsEl = document.getElementById('raceTabs');
for (var t = 1; t <= 12; t++) {
  var tab = document.createElement('a');
  tab.className = 'race-tab' + (t === raceNo ? ' active' : '');
  tab.href = 'result.php?' + baseQ + '&race_no=' + t;
  tab.textContent = t + 'R';
  tabsEl.appendChild(tab);
}

function formatName(n) { return n ? n.replace(/[\s　]+/g, ' ').trim() : ''; }

// 払戻表の賭式表示順を明示的に定義。DBの返却順は不定なため
var BET_TYPE_ORDER = ['3連単', '3連複', '2連単', '2連複', '拡連複', '単勝', '複勝'];
// 単勝・複勝は出走順≠人気順のため人気列を表示しない
var NO_POPULARITY_TYPES = { '単勝': true, '複勝': true };

function renderPayoutTable(payouts) {
  var order = {};
  for (var i = 0; i < BET_TYPE_ORDER.length; i++) order[BET_TYPE_ORDER[i]] = i;
  var sorted = payouts.slice().sort(function(a, b) {
    var oa = order[a.bet_type] != null ? order[a.bet_type] : 99;
    var ob = order[b.bet_type] != null ? order[b.bet_type] : 99;
    return oa - ob;
  });

  var wrap = document.createElement('div');
  wrap.className = 'table-wrap';
  var table = document.createElement('table');
  table.className = 'payout-table';

  var thead = document.createElement('thead');
  var hrow = document.createElement('tr');
  var headers = ['式別', '組番', '払戻金', '人気'];
  for (var h = 0; h < headers.length; h++) {
    var th = document.createElement('th');
    th.textContent = headers[h];
    hrow.appendChild(th);
  }
  thead.appendChild(hrow);
  table.appendChild(thead);

  var tbody = document.createElement('tbody');
  for (var i2 = 0; i2 < sorted.length; i2++) {
    var p = sorted[i2];
    var tr = document.createElement('tr');

    var tdType = document.createElement('td');
    tdType.className = 'bet-type';
    tdType.textContent = p.bet_type;
    tr.appendChild(tdType);

    var tdCombo = document.createElement('td');
    var comboSpan = document.createElement('span');
    comboSpan.className = 'combo';
    comboSpan.textContent = p.combo;
    tdCombo.appendChild(comboSpan);
    tr.appendChild(tdCombo);

    var tdAmount = document.createElement('td');
    var amountSpan = document.createElement('span');
    amountSpan.className = 'amount';
    amountSpan.textContent = Number(p.amount).toLocaleString() + '円';
    tdAmount.appendChild(amountSpan);
    tr.appendChild(tdAmount);

    var tdPop = document.createElement('td');
    if (!NO_POPULARITY_TYPES[p.bet_type] && p.popularity != null) {
      var popSpan = document.createElement('span');
      popSpan.className = 'popularity';
      popSpan.textContent = p.popularity + '番人気';
      tdPop.appendChild(popSpan);
    }
    tr.appendChild(tdPop);

    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  wrap.appendChild(table);
  return wrap;
}

function renderResultTable(results) {
  var wrap = document.createElement('div');
  wrap.className = 'table-wrap';
  var table = document.createElement('table');
  table.className = 'result-table';

  var thead = document.createElement('thead');
  var hrow = document.createElement('tr');
  var headers = ['着', '枠', '選手', 'タイム', '進入', 'ST'];
  for (var h = 0; h < headers.length; h++) {
    var th = document.createElement('th');
    th.textContent = headers[h];
    hrow.appendChild(th);
  }
  thead.appendChild(hrow);
  table.appendChild(thead);

  var tbody = document.createElement('tbody');
  for (var i = 0; i < results.length; i++) {
    var r = results[i];
    var tr = document.createElement('tr');

    var tdRank = document.createElement('td');
    var rankSpan = document.createElement('span');
    rankSpan.className = 'rank-num';
    rankSpan.textContent = r.actual_rank != null ? r.actual_rank : '-';
    tdRank.appendChild(rankSpan);
    tr.appendChild(tdRank);

    var tdWaku = document.createElement('td');
    var wakuEl = document.createElement('div');
    wakuEl.className = 'waku waku-' + r.lane;
    wakuEl.textContent = r.lane;
    tdWaku.appendChild(wakuEl);
    tr.appendChild(tdWaku);

    var tdPlayer = document.createElement('td');
    tdPlayer.className = 'td-player';
    var pName = document.createElement('div');
    pName.className = 'player-name';
    pName.textContent = r.name ? formatName(r.name) : '-';
    tdPlayer.appendChild(pName);
    tr.appendChild(tdPlayer);

    var tdTime = document.createElement('td');
    tdTime.textContent = r.time ? r.time : '';
    tr.appendChild(tdTime);

    var tdCourse = document.createElement('td');
    tdCourse.textContent = r.course != null ? r.course : '';
    tr.appendChild(tdCourse);

    var tdSt = document.createElement('td');
    tdSt.textContent = r.start_timing != null ? Number(r.start_timing).toFixed(2) : '';
    tr.appendChild(tdSt);

    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  wrap.appendChild(table);
  return wrap;
}

async function loadResult() {
  var body = document.getElementById('resultBody');
  try {
    var url = 'get_race_result.php?date=' + encodeURIComponent(date) + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo;
    var res = await fetch(url);
    if (!res.ok) throw new Error('HTTP ' + res.status);
    var data = await res.json();

    if (data.error || !data.has_result) {
      body.textContent = '';
      var errDiv = document.createElement('div');
      errDiv.className = 'error-msg';
      errDiv.textContent = data.error || 'このレースはまだ結果が確定していません';
      body.appendChild(errDiv);
      return;
    }

    var bar = document.getElementById('raceBar');
    document.getElementById('raceNoLg').textContent = raceNo + 'R';
    var detail = document.getElementById('raceBarDetail');
    detail.textContent = '';
    var vs = document.createElement('strong');
    vs.textContent = venueDisplayName(venue);
    detail.appendChild(vs);
    detail.appendChild(document.createTextNode(' ' + fmtDate(date)));
    bar.style.display = 'flex';
    document.getElementById('raceTabsWrap').style.display = 'block';
    var activeTab = tabsEl.children[raceNo - 1];
    if (activeTab) activeTab.scrollIntoView({ inline: 'center', block: 'nearest' });

    body.textContent = '';

    var payoutTitle = document.createElement('div');
    payoutTitle.className = 'section-title';
    payoutTitle.textContent = '払戻金';
    body.appendChild(payoutTitle);
    body.appendChild(renderPayoutTable(data.payouts || []));

    var resultTitle = document.createElement('div');
    resultTitle.className = 'section-title';
    resultTitle.textContent = 'レース結果';
    body.appendChild(resultTitle);
    body.appendChild(renderResultTable(data.results || []));
  } catch(e) {
    body.textContent = '';
    var errDiv2 = document.createElement('div');
    errDiv2.className = 'error-msg';
    errDiv2.textContent = 'データの取得に失敗しました';
    body.appendChild(errDiv2);
  }
}

loadResult();
</script>
</body>
</html>
