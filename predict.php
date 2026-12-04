<?php require_once __DIR__ . '/auth.php'; ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 直前情報</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
<style>
.page-title { font-size: 18px; font-weight: 700; color: var(--ink); margin-bottom: 16px; }

.tabs { display: flex; gap: 6px; margin-bottom: 14px; }
.tab-btn { flex-shrink: 0; padding: 9px 16px; border-radius: 4px; background: var(--surface); border: 1px solid var(--line); font-size: 13px; font-weight: 700; color: var(--sub); cursor: pointer; }
.tab-btn.active { background: var(--navy); color: var(--surface); border-color: var(--navy); }
.panel { display: none; }
.panel.active { display: block; }

.card { background: var(--surface); border: 1px solid var(--line); border-radius: 8px; padding: 14px; margin-bottom: 14px; }
.card h2 { font-size: 13px; font-weight: 700; color: var(--ink); margin-bottom: 10px; }

.note { font-size: 12px; color: var(--gold); background: var(--gold-weak); border: 1px solid var(--line); border-radius: 4px; padding: 8px 12px; margin-top: 10px; line-height: 1.6; }

/* 水面気象情報 */
.wx-top { display: flex; gap: 10px; margin-bottom: 10px; }
.wx-mini-card { flex: 1; min-width: 0; background: var(--navy-weak); border: 1px solid var(--line); border-radius: 4px; padding: 12px 14px; display: flex; align-items: center; gap: 12px; }
.wx-icon-wrap { flex-shrink: 0; }
.wx-vals { flex: 1; min-width: 0; }
.wx-row { display: flex; align-items: baseline; gap: 5px; margin-bottom: 5px; }
.wx-row:last-child { margin-bottom: 0; }
.wx-lbl { font-size: 12px; color: var(--sub); white-space: nowrap; }
.wx-num { font-size: 18px; font-weight: 800; color: var(--navy); }
.wx-num-sm { font-size: 14px; }
.wx-unit { font-size: 12px; color: var(--sub); }
.wx-water-bar { position: relative; background: var(--navy); border-radius: 4px; height: 72px; display: flex; align-items: center; justify-content: space-between; padding: 0 12px; margin-bottom: 10px; overflow: hidden; }
.wx-wave-deco { position: absolute; top: 0; left: 0; width: 100%; height: 22px; }
.wx-water-center { flex: 1; text-align: center; position: relative; z-index: 1; }
.wx-water-row { display: flex; align-items: baseline; justify-content: center; gap: 5px; margin-bottom: 3px; }
.wx-water-row:last-child { margin-bottom: 0; }
.wx-water-lbl { font-size: 12px; color: rgba(255,255,255,0.82); }
.wx-water-num { font-size: 19px; font-weight: 800; color: var(--surface); }
.wx-water-unit { font-size: 12px; color: rgba(255,255,255,0.82); }
@media (max-width: 480px) {
  .wx-mini-card { padding: 10px; gap: 8px; }
  .wx-num { font-size: 15px; }
  .wx-water-num { font-size: 16px; }
}

.pred-table-wrap { overflow-x: auto; }
.pred-table { width: 100%; border-collapse: collapse; background: var(--surface); font-size: 13px; }
.pred-table th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 8px 6px; text-align: center; border-bottom: 2px solid var(--line); white-space: nowrap; }
.pred-table td { padding: 8px 6px; text-align: center; border-bottom: 1px solid var(--line); white-space: nowrap; }
.pred-table tr:last-child td { border-bottom: none; }
.pred-table tr:hover { background: var(--bg); }
.td-name { text-align: left; }
.td-name-inner { font-weight: 600; color: var(--ink); }
.td-grade { font-size: 12px; font-weight: 700; padding: 1px 5px; border-radius: 4px; margin-left: 6px; }
.pg-A1 { background: var(--gold-weak); color: var(--gold); }
.pg-A2 { background: var(--navy-weak); color: var(--navy); }
.pg-B1 { background: var(--bg); color: var(--sub); }
.pg-B2 { background: var(--bg); color: var(--sub); }
.na { color: var(--sub); }

.waku { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 4px; font-weight: 800; font-size: 13px; flex-shrink: 0; }
.waku-1 { background: var(--lane1); color: var(--ink); border: 1px solid var(--ink); }
.waku-2 { background: var(--lane2); color: var(--surface); }
.waku-3 { background: var(--lane3); color: var(--surface); }
.waku-4 { background: var(--lane4); color: var(--surface); }
.waku-5 { background: var(--lane5); color: var(--lane2); }
.waku-6 { background: var(--lane6); color: var(--surface); }

.score-total { font-size: 15px; font-weight: 700; color: var(--navy); }
.score-cell { font-variant-numeric: tabular-nums; }

/* スタート情報(水面イメージ) */
.start-track-wrap { display: flex; flex-direction: column; gap: 8px; }
.start-track-row { display: flex; align-items: center; gap: 8px; }
.start-track-bar { flex: 1; height: 30px; background: var(--navy-weak); border-radius: 4px; position: relative; overflow: hidden; }
.start-track-line { position: absolute; right: 8px; top: 0; bottom: 0; width: 2px; background: var(--navy); opacity: 0.4; }
.start-track-boat { position: absolute; top: 3px; width: 24px; height: 24px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; transition: left 0.2s; }
.start-track-st { width: 54px; text-align: right; font-size: 12px; font-weight: 700; color: var(--ink); flex-shrink: 0; }
.start-track-st.flying { color: var(--minus); }

/* 同時間帯の他会場レース */
.nearby-scroll { display: flex; gap: 8px; overflow-x: auto; -webkit-overflow-scrolling: touch; padding-bottom: 4px; }
.nearby-card { flex-shrink: 0; background: var(--bg); border: 1px solid var(--line); border-radius: 8px; padding: 10px 14px; text-decoration: none; text-align: center; min-width: 84px; }
.nearby-card:hover { border-color: var(--navy); background: var(--navy-weak); }
.nearby-card-venue { font-size: 12px; font-weight: 700; color: var(--ink); }
.nearby-card-race { font-size: 12px; color: var(--navy); font-weight: 700; margin-top: 2px; }
.nearby-card-time { font-size: 12px; color: var(--sub); margin-top: 2px; }

.loading { text-align: center; padding: 40px; color: var(--sub); font-size: 14px; }
.error-msg { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 8px; padding: 16px; color: var(--minus); font-size: 14px; }

.premium-lock { text-align: center; padding: 30px 16px; }
.premium-lock-icon { font-size: 28px; margin-bottom: 10px; display: block; color: var(--sub); }
.premium-lock p { font-size: 13px; color: var(--sub); margin-bottom: 14px; }
.premium-lock a { display: inline-block; padding: 9px 22px; border-radius: 8px; background: var(--gold); color: var(--surface); font-size: 13px; font-weight: 700; text-decoration: none; }
.premium-lock a:hover { background: var(--gold); }

@media (max-width: 600px) {
  .pred-table { font-size: 12px; }
  .pred-table th, .pred-table td { padding: 6px 4px; }
  .waku { width: 22px; height: 22px; font-size: 12px; }
  .start-track-bar { height: 26px; }
  .start-track-boat { width: 20px; height: 20px; font-size: 12px; }
}
</style>
</head>
<body>
<?php require_once __DIR__ . '/header.php'; ?>
<div class="dashboard-container">
  <?php require_once __DIR__ . '/sidebar.php'; ?>
  <main class="main-content">
    <h1 class="page-title" id="pageTitle">直前情報</h1>

    <div class="tabs">
      <button class="tab-btn active" data-tab="official">直前情報</button>
      <button class="tab-btn" data-tab="original">オリジナル展示</button>
    </div>

    <div id="loadingArea"><div class="loading">直前情報を取得中...</div></div>
    <div id="errorArea"></div>

    <!-- 直前情報タブ -->
    <div class="panel active" id="panel-official">
      <div id="weatherCard" class="card" style="display:none">
        <h2>水面気象情報</h2>
        <div class="wx-top">
          <div class="wx-mini-card">
            <div class="wx-icon-wrap">
              <svg width="38" height="38" viewBox="0 0 38 38" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="19" cy="19" r="18" fill="var(--navy-weak)"/>
                <path d="M7 14 H22 Q26 14 26 10 Q26 6 22 6 Q18 6 18 10" stroke="var(--navy)" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M7 19 H28" stroke="var(--navy)" stroke-width="2" stroke-linecap="round"/>
                <path d="M7 24 H21 Q25 24 25 28 Q25 32 21 32 Q17 32 17 28" stroke="var(--navy)" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
            </div>
            <div class="wx-vals">
              <div class="wx-row"><span class="wx-lbl">風速</span><strong class="wx-num" id="windSpeed">-</strong><span class="wx-unit">m/s</span></div>
              <div class="wx-row"><span class="wx-lbl">風向</span><strong class="wx-num wx-num-sm" id="windDir">-</strong></div>
            </div>
          </div>
          <div class="wx-mini-card">
            <div class="wx-icon-wrap" id="wxIconWrap">
              <svg width="38" height="38" viewBox="0 0 38 38" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="19" cy="19" r="18" fill="var(--gold-weak)"/>
                <circle cx="19" cy="19" r="7" fill="var(--gold)"/>
                <line x1="19" y1="7" x2="19" y2="4" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>
                <line x1="19" y1="31" x2="19" y2="34" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>
                <line x1="7" y1="19" x2="4" y2="19" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>
                <line x1="31" y1="19" x2="34" y2="19" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>
                <line x1="10.8" y1="10.8" x2="8.7" y2="8.7" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>
                <line x1="27.2" y1="27.2" x2="29.3" y2="29.3" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>
                <line x1="27.2" y1="10.8" x2="29.3" y2="8.7" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>
                <line x1="10.8" y1="27.2" x2="8.7" y2="29.3" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>
              </svg>
            </div>
            <div class="wx-vals">
              <div class="wx-row"><span class="wx-lbl">天候</span><strong class="wx-num wx-num-sm" id="wxWeather">-</strong></div>
              <div class="wx-row"><span class="wx-lbl">気温</span><strong class="wx-num wx-num-sm" id="wxTemp">-</strong><span class="wx-unit">℃</span></div>
            </div>
          </div>
        </div>
        <div class="wx-water-bar">
          <svg class="wx-wave-deco" viewBox="0 0 400 22" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M0 11 Q50 2 100 11 Q150 20 200 11 Q250 2 300 11 Q350 20 400 11 L400 0 L0 0 Z" fill="rgba(255,255,255,0.18)"/>
          </svg>
          <svg width="34" height="48" viewBox="0 0 34 48" fill="none" xmlns="http://www.w3.org/2000/svg" style="position:relative;z-index:1;flex-shrink:0">
            <line x1="17" y1="4" x2="17" y2="30" stroke="rgba(255,255,255,0.9)" stroke-width="2"/>
            <path d="M17 5 L30 28 L17 28 Z" fill="rgba(255,255,255,0.85)"/>
            <path d="M5 31 Q17 37 29 31 L27 41 Q17 45 7 41 Z" fill="rgba(255,255,255,0.8)"/>
          </svg>
          <div class="wx-water-center">
            <div class="wx-water-row"><span class="wx-water-lbl">波高</span><strong class="wx-water-num" id="waveHeight">-</strong><span class="wx-water-unit">cm</span></div>
            <div class="wx-water-row"><span class="wx-water-lbl">水温</span><strong class="wx-water-num" id="wxWaterTemp">-</strong><span class="wx-water-unit">℃</span></div>
          </div>
          <svg width="34" height="48" viewBox="0 0 34 48" fill="none" xmlns="http://www.w3.org/2000/svg" style="position:relative;z-index:1;flex-shrink:0">
            <line x1="17" y1="4" x2="17" y2="30" stroke="rgba(255,255,255,0.9)" stroke-width="2"/>
            <path d="M17 5 L4 28 L17 28 Z" fill="rgba(255,255,255,0.85)"/>
            <path d="M5 31 Q17 37 29 31 L27 41 Q17 45 7 41 Z" fill="rgba(255,255,255,0.8)"/>
          </svg>
        </div>
      </div>

      <div class="card">
        <h2>スタート情報</h2>
        <div class="start-track-wrap" id="startVisual"></div>
        <div class="note">進入コースの実測データがないため、枠番の並び順でスタート展示の目安位置を表しています(実際の進入とは異なる場合があります)。</div>
      </div>

      <div class="card">
        <h2>選手一覧</h2>
        <div class="pred-table-wrap" id="officialTableWrap"></div>
      </div>
    </div>

    <!-- オリジナル展示タブ -->
    <div class="panel" id="panel-original">
      <div class="card">
        <h2>艇王オリジナル展示(予測順位・1着確率)</h2>
        <div class="pred-table-wrap" id="originalTableWrap"></div>
      </div>
    </div>

    <div class="card" id="nearbyCard" style="display:none">
      <h2>発走直前のレース(同時間帯・他会場)</h2>
      <div class="nearby-scroll" id="nearbyRaces"></div>
    </div>
  </main>
</div>

<script>
var params = new URLSearchParams(location.search);
var venue = params.get('venue') || '';
var date = params.get('date') || todayStr();
var raceNo = params.get('race_no') || '1';

function todayStr() {
  var d = new Date();
  return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
}

document.getElementById('pageTitle').textContent = venueDisplayName(venue) + ' ' + raceNo + 'R 直前情報';
document.title = '艇王 - ' + venueDisplayName(venue) + ' ' + raceNo + 'R 直前情報';

// app.js を読み込まないページなので #headerDate・#headerLogo をここで設定する
(function() {
  var _d = new Date(date + 'T00:00:00');
  var _days = ['日','月','火','水','木','金','土'];
  var _dateStr = _d.getFullYear() + '年' + (_d.getMonth()+1) + '月' + _d.getDate() + '日 (' + _days[_d.getDay()] + ')';
  var _headerDateEl = document.getElementById('headerDate');
  if (_headerDateEl) _headerDateEl.textContent = _dateStr;
  var _headerLogoEl = document.getElementById('headerLogo');
  if (_headerLogoEl) _headerLogoEl.addEventListener('click', function() { location.href = 'index.php'; });
})();

// 同一オリジンなのでルート相対パスで叩く(以前は自ドメイン絶対URLだった)
var API_BASE = '';

function formatName(n) { return n.replace(/[\s　]+/g, ''); }
function fmtVal(v, decimals) {
  if (v == null || v === '') return '-';
  return Number(v).toFixed(decimals);
}

// タブ切り替え
var tabButtons = document.querySelectorAll('.tab-btn');
for (var i = 0; i < tabButtons.length; i++) {
  tabButtons[i].addEventListener('click', function() {
    var tab = this.getAttribute('data-tab');
    for (var j = 0; j < tabButtons.length; j++) tabButtons[j].classList.remove('active');
    this.classList.add('active');
    var panels = document.querySelectorAll('.panel');
    for (var k = 0; k < panels.length; k++) panels[k].classList.remove('active');
    document.getElementById('panel-' + tab).classList.add('active');
  });
}

function getWeatherIconSVG(w) {
  if (w.indexOf('雨') !== -1) {
    return '<svg width="38" height="38" viewBox="0 0 38 38" fill="none" xmlns="http://www.w3.org/2000/svg">' +
      '<circle cx="19" cy="19" r="18" fill="var(--navy-weak)"/>' +
      '<ellipse cx="15" cy="19" rx="7" ry="6" fill="var(--navy-weak)" stroke="var(--navy)" stroke-width="1.5"/>' +
      '<ellipse cx="22" cy="17" rx="6" ry="5" fill="var(--navy-weak)" stroke="var(--navy)" stroke-width="1.5"/>' +
      '<rect x="10" y="20" width="16" height="5" rx="2.5" fill="var(--navy-weak)"/>' +
      '<line x1="14" y1="26" x2="12" y2="31" stroke="var(--navy)" stroke-width="1.8" stroke-linecap="round"/>' +
      '<line x1="19" y1="26" x2="17" y2="31" stroke="var(--navy)" stroke-width="1.8" stroke-linecap="round"/>' +
      '<line x1="24" y1="26" x2="22" y2="31" stroke="var(--navy)" stroke-width="1.8" stroke-linecap="round"/>' +
      '</svg>';
  }
  if (w.indexOf('曇') !== -1) {
    return '<svg width="38" height="38" viewBox="0 0 38 38" fill="none" xmlns="http://www.w3.org/2000/svg">' +
      '<circle cx="19" cy="19" r="18" fill="var(--bg)"/>' +
      '<ellipse cx="14" cy="21" rx="7" ry="6" fill="var(--line)" stroke="var(--line)" stroke-width="1.5"/>' +
      '<ellipse cx="22" cy="19" rx="6" ry="5" fill="var(--line)" stroke="var(--line)" stroke-width="1.5"/>' +
      '<rect x="8" y="21" width="20" height="6" rx="3" fill="var(--line)"/>' +
      '</svg>';
  }
  return '<svg width="38" height="38" viewBox="0 0 38 38" fill="none" xmlns="http://www.w3.org/2000/svg">' +
    '<circle cx="19" cy="19" r="18" fill="var(--gold-weak)"/>' +
    '<circle cx="19" cy="19" r="7" fill="var(--gold)"/>' +
    '<line x1="19" y1="7" x2="19" y2="4" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>' +
    '<line x1="19" y1="31" x2="19" y2="34" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>' +
    '<line x1="7" y1="19" x2="4" y2="19" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>' +
    '<line x1="31" y1="19" x2="34" y2="19" stroke="var(--gold)" stroke-width="2.5" stroke-linecap="round"/>' +
    '<line x1="10.8" y1="10.8" x2="8.7" y2="8.7" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>' +
    '<line x1="27.2" y1="27.2" x2="29.3" y2="29.3" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>' +
    '<line x1="27.2" y1="10.8" x2="29.3" y2="8.7" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>' +
    '<line x1="10.8" y1="27.2" x2="8.7" y2="29.3" stroke="var(--gold)" stroke-width="2" stroke-linecap="round"/>' +
    '</svg>';
}

function gradeSpanFor(grade) {
  var s = document.createElement('span');
  s.className = 'td-grade pg-' + (grade || 'B1').replace(/\s/g, '');
  s.textContent = grade || '-';
  return s;
}

function buildOfficialTable(predictions) {
  var wrap = document.getElementById('officialTableWrap');
  wrap.textContent = '';
  var table = document.createElement('table');
  table.className = 'pred-table';

  var thead = document.createElement('thead');
  var htr = document.createElement('tr');
  var cols = ['枠', '選手名', '調整体重', '展示T', 'チルト', 'プロペラ', '部品交換', 'ST'];
  cols.forEach(function(c) {
    var th = document.createElement('th');
    th.textContent = c;
    htr.appendChild(th);
  });
  thead.appendChild(htr);
  table.appendChild(thead);

  var byLaneOfficial = {};
  predictions.forEach(function(p) { byLaneOfficial[p.lane] = p; });

  var tbody = document.createElement('tbody');
  [1, 2, 3, 4, 5, 6].forEach(function(lane) {
    var p = byLaneOfficial[lane];
    if (!p) return;
    var tr = document.createElement('tr');

    var tdWaku = document.createElement('td');
    var wakuEl = document.createElement('span');
    wakuEl.className = 'waku waku-' + p.lane;
    wakuEl.textContent = p.lane;
    tdWaku.appendChild(wakuEl);
    tr.appendChild(tdWaku);

    var tdName = document.createElement('td');
    tdName.className = 'td-name';
    var nameSpan = document.createElement('span');
    nameSpan.className = 'td-name-inner';
    nameSpan.textContent = formatName(p.name);
    tdName.appendChild(nameSpan);
    tdName.appendChild(gradeSpanFor(p.grade));
    tr.appendChild(tdName);

    var tdAdjWeight = document.createElement('td');
    if (p.adjust_weight != null) {
      tdAdjWeight.textContent = p.adjust_weight + 'kg';
    } else {
      tdAdjWeight.className = 'na';
      tdAdjWeight.textContent = '-';
    }
    tr.appendChild(tdAdjWeight);

    var tdExhibit = document.createElement('td');
    tdExhibit.className = 'score-cell';
    tdExhibit.textContent = fmtVal(p.exhibit_time, 2);
    tr.appendChild(tdExhibit);

    var tdTilt = document.createElement('td');
    if (p.tilt != null) {
      tdTilt.textContent = p.tilt;
    } else {
      tdTilt.className = 'na';
      tdTilt.textContent = '-';
    }
    tr.appendChild(tdTilt);

    var tdProp = document.createElement('td');
    if (p.propeller_mark) {
      tdProp.textContent = p.propeller_mark;
    } else {
      tdProp.className = 'na';
      tdProp.textContent = '-';
    }
    tr.appendChild(tdProp);

    var tdParts = document.createElement('td');
    if (p.parts_exchange) {
      tdParts.style.fontSize = '12px';
      tdParts.textContent = p.parts_exchange;
    } else {
      tdParts.className = 'na';
      tdParts.textContent = '-';
    }
    tr.appendChild(tdParts);

    var tdSt = document.createElement('td');
    tdSt.className = 'score-cell';
    tdSt.textContent = p.is_flying ? 'F' : fmtVal(p.start_timing, 2);
    tr.appendChild(tdSt);

    tbody.appendChild(tr);
  });
  table.appendChild(tbody);
  wrap.appendChild(table);
}

function buildStartVisual(predictions) {
  var wrap = document.getElementById('startVisual');
  wrap.textContent = '';

  // exhibit_course が NULL の場合(直前情報未取得)は枠番順にフォールバック
  var hasCourseData = predictions.some(function(p) { return p.exhibit_course != null; });

  var byCourse = {};
  predictions.forEach(function(p) {
    var course = hasCourseData ? (p.exhibit_course || p.lane) : p.lane;
    byCourse[course] = p;
  });

  var MIN_ST = 0.00, MAX_ST = 0.35;

  for (var course = 1; course <= 6; course++) {
    var p = byCourse[course];
    var lane = p ? p.lane : course;
    var row = document.createElement('div');
    row.className = 'start-track-row';

    var wakuEl = document.createElement('span');
    wakuEl.className = 'waku waku-' + lane;
    wakuEl.textContent = lane;
    row.appendChild(wakuEl);

    var bar = document.createElement('div');
    bar.className = 'start-track-bar';
    var line = document.createElement('div');
    line.className = 'start-track-line';
    bar.appendChild(line);

    var boat = document.createElement('div');
    boat.className = 'waku waku-' + lane + ' start-track-boat';
    boat.textContent = lane;

    var st = p ? p.start_timing : null;
    var isFlying = p ? p.is_flying : false;
    var percent = 6;
    if (isFlying) {
      percent = 92;
    } else if (st != null) {
      var clamped = Math.max(MIN_ST, Math.min(MAX_ST, st));
      percent = 6 + (1 - (clamped - MIN_ST) / (MAX_ST - MIN_ST)) * 84;
    }
    boat.style.left = percent + '%';
    bar.appendChild(boat);
    row.appendChild(bar);

    var stLabel = document.createElement('div');
    stLabel.className = 'start-track-st' + (isFlying ? ' flying' : '');
    stLabel.textContent = isFlying ? 'F' : fmtVal(st, 2);
    row.appendChild(stLabel);

    wrap.appendChild(row);
  }

  var note = wrap.nextElementSibling;
  if (note && note.className === 'note') {
    note.textContent = hasCourseData
      ? 'スタート展示の実際の進入コース順・STタイムを表示しています。'
      : '進入コースの実測データがないため、枠番の並び順でスタート展示の目安位置を表しています(実際の進入とは異なる場合があります)。';
  }
}

// 予測順位は全員、1着確率は Standard 以上(aiLocked のときは API が確率を返さない。plan_access.php)
function buildOriginalTable(predictions, aiLocked) {
  var wrap = document.getElementById('originalTableWrap');
  wrap.textContent = '';

  if (aiLocked) {
    // 予測順位は表示し、1着確率だけ鍵をかける
    var lock = document.createElement('div');
    lock.style.cssText = 'font-size:12px; color:var(--gold); background:var(--gold-weak); border:1px solid var(--line); border-radius:4px; padding:8px 12px; margin-bottom:8px;';
    lock.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i> ';
    lock.appendChild(document.createTextNode('1着確率は Standard / Premium 会員限定です。 '));
    var a = document.createElement('a');
    a.href = 'mypage.php#planCardStandard';
    a.textContent = 'プランをアップグレード';
    a.style.cssText = 'color:var(--gold); font-weight:700;';
    lock.appendChild(a);
    wrap.appendChild(lock);
  }
  predictions = predictions.slice().sort(function(x, y) { return x.lane - y.lane; });

  var table = document.createElement('table');
  table.className = 'pred-table';

  var thead = document.createElement('thead');
  var htr = document.createElement('tr');
  var cols = ['枠', '選手名', '展示T', 'ST', '予測順位', '1着確率'];
  cols.forEach(function(c) {
    var th = document.createElement('th');
    th.textContent = c;
    htr.appendChild(th);
  });
  thead.appendChild(htr);
  table.appendChild(thead);

  var tbody = document.createElement('tbody');
  predictions.forEach(function(p) {
    var tr = document.createElement('tr');

    var tdWaku = document.createElement('td');
    var wakuEl = document.createElement('span');
    wakuEl.className = 'waku waku-' + p.lane;
    wakuEl.textContent = p.lane;
    tdWaku.appendChild(wakuEl);
    tr.appendChild(tdWaku);

    var tdName = document.createElement('td');
    tdName.className = 'td-name';
    var nameSpan = document.createElement('span');
    nameSpan.className = 'td-name-inner';
    nameSpan.textContent = formatName(p.name);
    tdName.appendChild(nameSpan);
    tdName.appendChild(gradeSpanFor(p.grade));
    tr.appendChild(tdName);

    var vals = [
      fmtVal(p.exhibit_time, 2),
      p.is_flying ? 'F' : fmtVal(p.start_timing, 2),
      p.predicted_rank ? p.predicted_rank + '位' : '-',
    ];
    vals.forEach(function(v) {
      var td = document.createElement('td');
      td.className = 'score-cell';
      td.textContent = v;
      tr.appendChild(td);
    });

    var tdTotal = document.createElement('td');
    tdTotal.className = 'score-total';
    if (aiLocked) tdTotal.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i>'; else tdTotal.textContent = p.score_total != null ? Number(p.score_total).toFixed(1) + '%' : '-';
    tr.appendChild(tdTotal);

    tbody.appendChild(tr);
  });
  table.appendChild(tbody);
  wrap.appendChild(table);
}

async function loadNearbyRaces() {
  try {
    var url = API_BASE + '/get_nearby_races.php?date=' + date + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo;
    var res = await fetch(url);
    var data = await res.json();
    if (!data.nearby || data.nearby.length === 0) return;

    var card = document.getElementById('nearbyCard');
    var scroll = document.getElementById('nearbyRaces');
    scroll.textContent = '';
    data.nearby.forEach(function(r) {
      var a = document.createElement('a');
      a.className = 'nearby-card';
      a.href = 'predict.php?venue=' + encodeURIComponent(r.venue) + '&date=' + date + '&race_no=' + r.race_no;
      var v = document.createElement('div');
      v.className = 'nearby-card-venue';
      v.textContent = venueDisplayName(r.venue);
      var rno = document.createElement('div');
      rno.className = 'nearby-card-race';
      rno.textContent = r.race_no + 'R';
      var t = document.createElement('div');
      t.className = 'nearby-card-time';
      t.textContent = r.scheduled_time || '';
      a.appendChild(v); a.appendChild(rno); a.appendChild(t);
      scroll.appendChild(a);
    });
    card.style.display = 'block';
  } catch (e) {}
}

async function loadPrediction() {
  try {
    var url = API_BASE + '/api_predict.php?date=' + date + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo;
    var res = await fetch(url);
    var data = await res.json();

    document.getElementById('loadingArea').textContent = '';

    if (data.error || !data.predictions || data.predictions.length === 0) {
      var err = document.createElement('div');
      err.className = 'error-msg';
      err.textContent = data.error || '直前情報が見つかりません';
      document.getElementById('errorArea').appendChild(err);
      return;
    }

    if (data.weather) {
      var wx = data.weather;
      document.getElementById('windDir').textContent = wx.wind_dir || '-';
      document.getElementById('windSpeed').textContent = wx.wind_speed != null ? wx.wind_speed : '-';
      document.getElementById('waveHeight').textContent = wx.wave_height != null ? wx.wave_height : '-';
      document.getElementById('wxWeather').textContent = wx.weather || '-';
      document.getElementById('wxTemp').textContent = wx.temperature != null ? wx.temperature : '-';
      document.getElementById('wxWaterTemp').textContent = wx.water_temperature != null ? wx.water_temperature : '-';
      var iconWrap = document.getElementById('wxIconWrap');
      if (iconWrap) { iconWrap.innerHTML = getWeatherIconSVG(wx.weather || ''); }
      document.getElementById('weatherCard').style.display = 'block';
    }

    buildStartVisual(data.predictions);
    buildOfficialTable(data.predictions);
    // !! で boolean に強制変換。ai_locked は free プラン時に api_predict.php が返すフラグ
    buildOriginalTable(data.predictions, !!data.ai_locked);
  } catch(e) {
    document.getElementById('loadingArea').textContent = '';
    var err2 = document.createElement('div');
    err2.className = 'error-msg';
    err2.textContent = 'データの取得に失敗しました';
    document.getElementById('errorArea').appendChild(err2);
  }
}

loadPrediction();
loadNearbyRaces();
</script>
</body>
</html>
