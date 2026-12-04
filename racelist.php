<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 出走表</title>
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
.race-bar-right { display: flex; gap: 6px; }
.race-tabs-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; white-space: nowrap; margin-bottom: 4px; }
.race-tabs { display: inline-flex; gap: 4px; }
.race-tab { display: inline-block; padding: 7px 10px; border-radius: 4px; background: var(--line); font-size: 12px; font-weight: 600; color: var(--sub); text-decoration: none; transition: all 0.15s; text-align: center; min-width: 38px; }
.race-tab:hover { background: var(--line); color: var(--sub); }
.race-tab.active { background: var(--ink); color: var(--surface); }

.table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; border: 1px solid var(--line); background: var(--surface); }
.entry-table { width: 100%; border-collapse: collapse; min-width: 700px; font-size: 13px; }
.entry-table th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 8px 6px; border-bottom: 2px solid var(--line); white-space: nowrap; text-align: center; }
.entry-table td { padding: 8px 6px; border-bottom: 1px solid var(--line); text-align: center; vertical-align: middle; white-space: nowrap; }
.entry-table tr:last-child td { border-bottom: none; }

.waku { width: 28px; height: 28px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: 14px; }
.waku-1 { background: var(--lane1); color: var(--ink); border: 1px solid var(--ink); }
.waku-2 { background: var(--lane2); color: var(--surface); }
.waku-3 { background: var(--lane3); color: var(--surface); }
.waku-4 { background: var(--lane4); color: var(--surface); }
.waku-5 { background: var(--lane5); color: var(--lane2); }
.waku-6 { background: var(--lane6); color: var(--surface); }

.td-player { text-align: left; padding-left: 10px; }
.player-name { font-size: 14px; font-weight: 700; color: var(--ink); }
.player-sub { font-size: 12px; color: var(--sub); margin-top: 1px; }
.eg { font-size: 12px; font-weight: 700; padding: 1px 5px; border-radius: 4px; margin-left: 4px; }
.eg-A1 { background: var(--gold-weak); color: var(--gold); }
.eg-A2 { background: var(--navy-weak); color: var(--navy); }
.eg-B1 { background: var(--bg); color: var(--sub); }
.eg-B2 { background: var(--bg); color: var(--sub); }
.td-fl { font-size: 12px; color: var(--sub); }
.fl-f { color: var(--minus); font-weight: 700; }
.td-rate { font-size: 13px; font-weight: 600; color: var(--ink); font-variant-numeric: tabular-nums; }
.td-rate.hl-win { background: var(--navy-weak); }
.td-rate.hl-motor { background: var(--gold-weak); }
.td-st { font-size: 13px; font-weight: 600; color: var(--ink); font-variant-numeric: tabular-nums; }

@media (max-width: 600px) {
  .race-bar { flex-direction: column; align-items: flex-start; }
  .race-tab { padding: 6px 8px; min-width: 34px; font-size: 12px; }
  .header-info h1 { font-size: 16px; }
  .entry-table { font-size: 12px; }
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
      <h1 id="pageTitle">出走表</h1>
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
    <a class="nav-btn predict-btn" id="btnPredict">予想</a>
  </div>
  <div class="race-tabs-wrap" id="raceTabsWrap" style="display:none">
    <div class="race-tabs" id="raceTabs"></div>
  </div>

  <div id="entryList">
    <div class="loading"><div class="loading-spinner"></div>出走表を取得中...</div>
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

document.getElementById('pageTitle').textContent = venueDisplayName(venue) + ' ' + raceNo + 'R 出走表';
document.title = '艇王 - ' + venueDisplayName(venue) + ' ' + raceNo + 'R 出走表';
var badge = document.getElementById('pageBadge');
badge.textContent = vg;
badge.className = 'grade-badge ' + (GRADE_CLASSES[vg] || 'grade-ippan');
if (!vg) badge.style.display = 'none';  // グレード未取込み

function fmtDate(ds) { var d = new Date(ds + 'T00:00:00'); var w = ['日','月','火','水','木','金','土']; return (d.getMonth()+1) + '/' + d.getDate() + ' (' + w[d.getDay()] + ')'; }
document.getElementById('pageDate').textContent = fmtDate(date);

var baseQ = 'venue=' + encodeURIComponent(venue) + '&date=' + date;
// [戻るボタン] パターンB: venue+date を付けてレース一覧へ戻す
document.getElementById('backBtn').href = 'races.php?' + baseQ;
document.getElementById('btnPredict').href = 'ai-predict.php?' + baseQ + '&race_no=' + raceNo;

var tabsEl = document.getElementById('raceTabs');
for (var t = 1; t <= 12; t++) {
  var tab = document.createElement('a');
  tab.className = 'race-tab' + (t === raceNo ? ' active' : '');
  tab.href = 'racelist.php?' + baseQ + '&race_no=' + t;
  tab.textContent = t + 'R';
  tabsEl.appendChild(tab);
}

function fmt(v, dec) {
  if (v == null || v === '' || v === 0) return '-';
  return Number(v).toFixed(dec != null ? dec : 2);
}
function formatName(n) { return n.replace(/[\s　]+/g, ' ').trim(); }

function findTopN(entries, key, n) {
  var vals = [];
  for (var i = 0; i < entries.length; i++) {
    var v = entries[i][key] != null ? Number(entries[i][key]) : -1;
    vals.push({ idx: i, v: v });
  }
  vals.sort(function(a, b) { return b.v - a.v; });
  var result = {};
  for (var j = 0; j < Math.min(n, vals.length); j++) {
    if (vals[j].v > 0) result[vals[j].idx] = true;
  }
  return result;
}

function renderTable(entries) {
  var winRate = function(e) { return e.pp_win_rate != null ? Number(e.pp_win_rate) : (e.win_rate_national != null ? Number(e.win_rate_national) : -1); };
  var motorRate = function(e) { return e.motor_2rate != null ? Number(e.motor_2rate) : -1; };

  var topWin = findTopN(entries, '_winSort', 2);
  var topMotor = findTopN(entries, '_motorSort', 2);

  var wrap = document.createElement('div');
  wrap.className = 'table-wrap';
  var table = document.createElement('table');
  table.className = 'entry-table';

  var thead = document.createElement('thead');
  var hrow = document.createElement('tr');
  var headers = ['枠', '選手', 'F/L', '全国勝率', '全国2連率', '当地勝率', '当地2連率', 'モーター', 'ボート', 'ST'];
  for (var h = 0; h < headers.length; h++) {
    var th = document.createElement('th');
    th.textContent = headers[h];
    hrow.appendChild(th);
  }
  thead.appendChild(hrow);
  table.appendChild(thead);

  var tbody = document.createElement('tbody');
  for (var i = 0; i < entries.length; i++) {
    var e = entries[i];
    var tr = document.createElement('tr');

    var tdWaku = document.createElement('td');
    var wakuEl = document.createElement('div');
    wakuEl.className = 'waku waku-' + e.waku;
    wakuEl.textContent = e.waku;
    tdWaku.appendChild(wakuEl);
    tr.appendChild(tdWaku);

    var tdPlayer = document.createElement('td');
    tdPlayer.className = 'td-player';
    var pName = document.createElement('div');
    pName.className = 'player-name';
    pName.textContent = e.name ? formatName(e.name) : e.player_id;
    var grSpan = document.createElement('span');
    grSpan.className = 'eg eg-' + (e.grade || 'B1').replace(/\s/g, '');
    grSpan.textContent = e.grade || '-';
    pName.appendChild(grSpan);
    var pSub = document.createElement('div');
    pSub.className = 'player-sub';
    pSub.textContent = e.player_id;
    tdPlayer.appendChild(pName);
    tdPlayer.appendChild(pSub);
    tr.appendChild(tdPlayer);

    var tdFL = document.createElement('td');
    tdFL.className = 'td-fl';
    var fVal = e.f_count != null ? e.f_count : 0;
    var lVal = e.l_count != null ? e.l_count : 0;
    var fSpan = document.createElement('span');
    if (fVal > 0) fSpan.className = 'fl-f';
    fSpan.textContent = 'F' + fVal;
    tdFL.appendChild(fSpan);
    tdFL.appendChild(document.createTextNode(' L' + lVal));
    tr.appendChild(tdFL);

    var wrNat = e.pp_win_rate != null ? fmt(e.pp_win_rate) : fmt(e.win_rate_national);
    var tdWinNat = document.createElement('td');
    tdWinNat.className = 'td-rate' + (topWin[i] ? ' hl-win' : '');
    tdWinNat.textContent = wrNat;
    tr.appendChild(tdWinNat);

    var frNat = e.pp_fukusho_rate != null ? fmt(e.pp_fukusho_rate) : fmt(e.fukusho_national);
    var tdFukNat = document.createElement('td');
    tdFukNat.className = 'td-rate';
    tdFukNat.textContent = frNat;
    tr.appendChild(tdFukNat);

    var tdWinLoc = document.createElement('td');
    tdWinLoc.className = 'td-rate';
    tdWinLoc.textContent = fmt(e.win_rate_local);
    tr.appendChild(tdWinLoc);

    var tdFukLoc = document.createElement('td');
    tdFukLoc.className = 'td-rate';
    tdFukLoc.textContent = fmt(e.fukusho_local);
    tr.appendChild(tdFukLoc);

    var tdMotor = document.createElement('td');
    tdMotor.className = 'td-rate' + (topMotor[i] ? ' hl-motor' : '');
    var mRate = fmt(e.motor_2rate, 1);
    tdMotor.textContent = e.motor_no != null ? (e.motor_no + ' ' + (mRate !== '-' ? mRate + '%' : '-')) : (mRate !== '-' ? mRate + '%' : '-');
    tr.appendChild(tdMotor);

    var tdBoat = document.createElement('td');
    tdBoat.className = 'td-rate';
    var bRate = fmt(e.boat_2rate, 1);
    tdBoat.textContent = e.boat_no != null ? (e.boat_no + ' ' + (bRate !== '-' ? bRate + '%' : '-')) : (bRate !== '-' ? bRate + '%' : '-');
    tr.appendChild(tdBoat);

    var tdST = document.createElement('td');
    tdST.className = 'td-st';
    tdST.textContent = fmt(e.avg_st);
    tr.appendChild(tdST);

    tbody.appendChild(tr);
  }
  table.appendChild(tbody);
  wrap.appendChild(table);
  return wrap;
}

async function loadEntry() {
  var list = document.getElementById('entryList');
  try {
    var url = 'get_racelist.php?date=' + encodeURIComponent(date) + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo;
    var res = await fetch(url);
    var data = null;
    var useFallback = false;

    if (res.ok) {
      data = await res.json();
      if (data.error || !data.entries || data.entries.length === 0) {
        useFallback = true;
      }
    } else {
      useFallback = true;
    }

    if (useFallback) {
      var url2 = 'api_predict.php?date=' + encodeURIComponent(date) + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo;
      var res2 = await fetch(url2);
      if (!res2.ok) throw new Error('HTTP ' + res2.status);
      var pData = await res2.json();
      if (pData.error || !pData.predictions || pData.predictions.length === 0) {
        list.textContent = '';
        var errDiv = document.createElement('div');
        errDiv.className = 'error-msg';
        errDiv.textContent = '出走表データが見つかりません';
        list.appendChild(errDiv);
        return;
      }
      data = {
        date: pData.date,
        venue: pData.venue,
        race_no: pData.race_no,
        scheduled_time: null,
        entries: pData.predictions.map(function(p) {
          return {
            waku: p.lane, player_id: p.player_id, name: p.name, grade: p.grade,
            f_count: p.is_flying ? 1 : 0, l_count: null, avg_st: null,
            win_rate_national: p.win_rate_national, fukusho_national: null,
            win_rate_local: p.win_rate_local, fukusho_local: null,
            motor_no: null, motor_2rate: p.motor_2rate, boat_no: null, boat_2rate: null,
            pp_win_rate: null, pp_fukusho_rate: null
          };
        })
      };
    }

    var bar = document.getElementById('raceBar');
    document.getElementById('raceNoLg').textContent = raceNo + 'R';
    var detail = document.getElementById('raceBarDetail');
    detail.textContent = '';
    var vs = document.createElement('strong');
    vs.textContent = venueDisplayName(venue);
    detail.appendChild(vs);
    var timeText = data.scheduled_time ? '  締切 ' + data.scheduled_time : '';
    detail.appendChild(document.createTextNode(' ' + fmtDate(date) + timeText));
    bar.style.display = 'flex';
    document.getElementById('raceTabsWrap').style.display = 'block';
    var activeTab = tabsEl.children[raceNo - 1];
    if (activeTab) activeTab.scrollIntoView({ inline: 'center', block: 'nearest' });

    var sorted = data.entries.slice().sort(function(a, b) {
      return (a.waku || 0) - (b.waku || 0);
    });

    var winKey = sorted[0] && sorted[0].pp_win_rate != null ? 'pp_win_rate' : 'win_rate_national';
    for (var k = 0; k < sorted.length; k++) {
      sorted[k]._winSort = sorted[k][winKey] != null ? Number(sorted[k][winKey]) : -1;
      sorted[k]._motorSort = sorted[k].motor_2rate != null ? Number(sorted[k].motor_2rate) : -1;
    }

    list.textContent = '';
    list.appendChild(renderTable(sorted));
  } catch(e) {
    list.textContent = '';
    var errDiv = document.createElement('div');
    errDiv.className = 'error-msg';
    errDiv.textContent = 'データの取得に失敗しました';
    list.appendChild(errDiv);
  }
}

loadEntry();
</script>
</body>
</html>
