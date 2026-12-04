<?php require_once __DIR__ . '/auth.php'; ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - レース一覧</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<script src="venue-display.js"></script>
<style>
/* グレード badge */
.grade-sg { background: var(--gold-weak); color: var(--gold); }
.grade-g1 { background: var(--navy); color: var(--surface); }
.grade-g2 { background: var(--navy-weak); color: var(--navy); }
.grade-g3 { background: var(--navy-weak); color: var(--navy); }
.grade-ippan { background: var(--bg); color: var(--sub); }

/* R数クイックナビ */
.race-nav-sticky {
  position: sticky;
  top: 0;
  background: var(--surface);
  z-index: 100;
  border-bottom: 2px solid var(--navy);
  padding: 8px 12px;
  margin-bottom: 20px;
  overflow-x: auto;
  white-space: nowrap;
  display: flex;
  gap: 6px;
  box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
}
.race-nav-sticky::-webkit-scrollbar { display: none; }

.race-nav-btn {
  background: var(--bg);
  border: 1px solid var(--line);
  color: var(--navy);
  font-weight: 800;
  padding: 6px 14px;
  border-radius: 20px;
  font-size: 13px;
  cursor: pointer;
  min-width: 52px;
  text-align: center;
  transition: all 0.15s ease;
}
.race-nav-btn:hover { background: var(--navy); color: var(--surface); border-color: var(--navy); }

/* ページトップボタン */
.page-top-btn {
  position: fixed;
  bottom: 24px;
  right: 20px;
  width: 46px;
  height: 46px;
  background: var(--navy);
  color: var(--surface);
  border: none;
  border-radius: 50%;
  font-size: 20px;
  font-weight: bold;
  cursor: pointer;
  box-shadow: 0 4px 10px rgba(0, 0, 0, 0.2);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 2000;
  opacity: 0;
  visibility: hidden;
  transform: scale(0.5);
  transition: opacity 0.3s, visibility 0.3s, transform 0.3s;
}
.page-top-btn.show {
  opacity: 1;
  visibility: visible;
  animation: popInBounce 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275) forwards;
}
@keyframes popInBounce {
  0% { transform: scale(0.5); opacity: 0; }
  70% { transform: scale(1.15); }
  100% { transform: scale(1); opacity: 1; }
}

.loading { text-align: center; padding: 60px 20px; color: var(--sub); }
.loading-spinner { width: 32px; height: 32px; border: 3px solid var(--line); border-top-color: var(--navy); border-radius: 50%; animation: spin 0.8s linear infinite; margin: 0 auto 12px; }
@keyframes spin { to { transform: rotate(360deg); } }
.error-msg { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 10px; padding: 16px; color: var(--minus); font-size: 14px; }

.venue-banner { background: linear-gradient(135deg, var(--navy), var(--navy)); border-radius: 12px; padding: 16px 20px; margin-bottom: 20px; color: var(--surface); display: flex; align-items: center; justify-content: space-between; }
.venue-banner-left h2 { font-size: 18px; font-weight: 700; }
.venue-banner-left p { font-size: 12px; opacity: 0.8; margin-top: 2px; }
.venue-banner-right { text-align: right; }
.venue-banner-right .race-total { font-size: 22px; font-weight: 800; }
.venue-banner-right .race-total-label { font-size: 10px; opacity: 0.7; }

.race-card { background: var(--surface); border: 1px solid var(--line); border-radius: 12px; margin-bottom: 12px; overflow: hidden; }
.race-header { display: flex; align-items: center; justify-content: space-between; padding: 10px 16px; border-bottom: 1px solid var(--line); }
.race-header-left { display: flex; align-items: center; gap: 10px; }
.race-no { font-size: 16px; font-weight: 800; color: var(--navy); min-width: 36px; }
.race-time-block { display: flex; flex-direction: column; gap: 2px; }
.race-time { font-size: 14px; color: var(--ink); font-weight: 700; font-variant-numeric: tabular-nums; }
.race-time-label { font-size: 10px; color: var(--sub); font-weight: 400; margin-right: 2px; }
.time-remaining { font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 4px; display: inline-block; width: fit-content; }
.time-remaining.time-bright-green { color: var(--sub); background: var(--navy); }
.time-remaining.time-light-green { color: var(--navy); background: var(--navy-weak); }
.time-remaining.time-yellow { color: var(--ink); background: var(--gold); }
.time-remaining.time-red { color: var(--surface); background: var(--minus); animation: pulse 1s infinite alternate; }
.time-remaining.closed { color: var(--sub); background: var(--bg); }
@keyframes pulse { 0% { opacity: 0.85; } 100% { opacity: 1; } }

.race-header-right { display: flex; align-items: center; gap: 8px; }
.status-badge { font-size: 10px; font-weight: 700; padding: 3px 8px; border-radius: 4px; }
.status-yosen { background: var(--navy-weak); color: var(--navy); }
.status-kakutei { background: var(--bg); color: var(--sub); }
.status-live { background: var(--navy-weak); color: var(--navy); }

.tab-panel { display: none; }
.tab-panel.active { display: block; }

/* 選手一覧 */
.player-row { display: flex; align-items: center; padding: 7px 16px; border-bottom: 1px solid var(--line); gap: 8px; }
.player-row:last-child { border-bottom: none; }
.player-row:hover { background: var(--bg); }
.waku { width: 26px; height: 26px; border-radius: 4px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 13px; flex-shrink: 0; }
.waku-1 { background: var(--lane1); color: var(--ink); border: 1px solid var(--ink); }
.waku-2 { background: var(--lane2); color: var(--surface); }
.waku-3 { background: var(--lane3); color: var(--surface); }
.waku-4 { background: var(--lane4); color: var(--surface); }
.waku-5 { background: var(--lane5); color: var(--lane2); }
.waku-6 { background: var(--lane6); color: var(--surface); }
.player-id { font-size: 11px; color: var(--sub); min-width: 36px; flex-shrink: 0; }
.player-name { flex: 1; font-size: 14px; font-weight: 600; color: var(--ink); min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.player-grade { font-size: 10px; font-weight: 700; padding: 2px 6px; border-radius: 3px; flex-shrink: 0; }
.pg-A1 { background: var(--gold-weak); color: var(--gold); }
.pg-A2 { background: var(--navy-weak); color: var(--navy); }
.pg-B1 { background: var(--bg); color: var(--sub); }
.pg-B2 { background: var(--bg); color: var(--sub); }
.player-stats { display: flex; gap: 12px; flex-shrink: 0; }
.player-stat { font-size: 11px; color: var(--sub); text-align: right; }
.player-stat strong { color: var(--ink); font-weight: 600; }
.player-stat-label { font-size: 9px; color: var(--sub); display: block; }
.player-loading { padding: 24px 16px; text-align: center; color: var(--sub); font-size: 13px; }

/* アクションボタン */
.race-actions { display: flex; gap: 6px; padding: 8px 16px; border-top: 1px solid var(--line); }
.action-btn { flex: 1; padding: 8px 2px; border: 1px solid var(--line); border-radius: 8px; background: var(--surface); font-size: 11px; font-weight: 600; color: var(--sub); cursor: pointer; text-align: center; text-decoration: none; transition: all 0.15s; }
.action-btn:hover { border-color: var(--navy); color: var(--navy); background: var(--navy-weak); }
.action-btn.primary { background: var(--navy); color: var(--surface); border-color: var(--navy); }
.action-btn.primary:hover { background: var(--navy); }
.action-btn.result { background: var(--navy); color: var(--surface); border-color: var(--navy); }
.action-btn.result:hover { background: var(--navy); }

@media (max-width: 600px) {
  .venue-banner { flex-direction: column; align-items: flex-start; gap: 8px; padding: 14px 16px; }
  .venue-banner-right { text-align: left; }
  .player-row { padding: 6px 12px; gap: 6px; }
  .player-name { font-size: 13px; }
  .player-id, .player-stats { display: none; }
  .race-actions { gap: 4px; padding: 8px 12px; }
  .action-btn { font-size: 10px; padding: 7px 1px; }
  .page-top-btn { bottom: 16px; right: 16px; width: 40px; height: 40px; font-size: 16px; }
  .race-nav-btn { min-width: 44px; padding: 6px 10px; font-size: 12px; }
}
</style>
</head>
<body>
<?php require_once __DIR__ . '/header.php'; ?>
<div class="dashboard-container">
  <?php require_once __DIR__ . '/sidebar.php'; ?>
  <main class="main-content">
    <div id="raceTopNav" class="race-nav-sticky" style="display: none;"></div>

    <div class="venue-banner" id="venueBanner" style="display:none">
      <div class="venue-banner-left">
        <h2 id="bannerTitle"></h2>
        <p id="bannerSub"></p>
      </div>
      <div class="venue-banner-right">
        <div class="race-total" id="bannerTotal">-</div>
        <div class="race-total-label">レース</div>
      </div>
    </div>

    <div id="raceList">
      <div class="loading"><div class="loading-spinner"></div>レース情報を取得中...</div>
    </div>
  </main>
</div>

<button id="scrollToTopBtn" class="page-top-btn" onclick="scrollToTop()">▲</button>

<script>
var params = new URLSearchParams(location.search);
var venue = params.get('venue') || '';
var date  = params.get('date')  || today();
function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0'); }

// グレードはDBに持たないため静的マップで管理。年に数回変動するが更新コストは低い
// 開催グレードは races.grade(boatrace.jp から取込み)。未取込みの会場はバッジを出さない(venue_grades_lib.php)
var VENUE_GRADES = <?php require_once __DIR__ . '/venue_grades_lib.php'; echo venue_grades_json(); ?>;
var GRADE_CLASSES = { 'SG':'grade-sg','G1':'grade-g1','G2':'grade-g2','G3':'grade-g3','一般':'grade-ippan' };
var venueGrade = VENUE_GRADES[venue] || '';

var activeRaces = [];

window.addEventListener('DOMContentLoaded', function() {
  document.title = '艇王 - ' + venueDisplayName(venue) + ' レース一覧';
  // app.js を読み込まないページなので #headerDate・#headerLogo をここで設定する
  var _d = new Date(date + 'T00:00:00');
  var _days = ['日','月','火','水','木','金','土'];
  var _dateStr = _d.getFullYear() + '年' + (_d.getMonth()+1) + '月' + _d.getDate() + '日 (' + _days[_d.getDay()] + ')';
  var _headerDateEl = document.getElementById('headerDate');
  if (_headerDateEl) _headerDateEl.textContent = _dateStr;
  var _headerLogoEl = document.getElementById('headerLogo');
  if (_headerLogoEl) _headerLogoEl.addEventListener('click', function() { location.href = 'index.php'; });
});

function formatDateJP(ds) { var d = new Date(ds + 'T00:00:00'); var w = ['日','月','火','水','木','金','土']; return (d.getMonth()+1) + '/' + d.getDate() + ' (' + w[d.getDay()] + ')'; }
function formatName(n) { return n.replace(/[\s ]+/g, ' ').trim(); }

function getCountdownInfo(race) {
  var scheduledTime = race.scheduled_time;

  if (race.has_result) {
    return { text: '', cls: 'closed', hide: true };
  }
  if (!scheduledTime) return { text: '時間未定', cls: 'closed', hide: false };

  var todayDate = today();
  if (date < todayDate) {
    return { text: '終了', cls: 'closed', hide: false };
  }
  if (date > todayDate) {
    return { text: '締切 ' + scheduledTime, cls: 'time-bright-green', hide: false };
  }

  var now = new Date();
  var p = scheduledTime.split(':').map(Number);
  var targetTime = new Date();
  targetTime.setHours(p[0], p[1], 0, 0);
  var diffMs = targetTime - now;

  if (diffMs <= 0) return { text: '締切済', cls: 'closed', hide: false };

  var diffMins = Math.floor(diffMs / 60000);

  if (diffMins <= 10) {
    return { text: 'まもなく締切！あと ' + diffMins + ' 分', cls: 'time-red', hide: false };
  } else if (diffMins <= 30) {
    return { text: 'あと ' + diffMins + ' 分', cls: 'time-yellow', hide: false };
  } else if (diffMins <= 60) {
    return { text: 'あと ' + diffMins + ' 分', cls: 'time-light-green', hide: false };
  } else {
    var hours = Math.floor(diffMins / 60);
    var mins = diffMins % 60;
    return { text: 'あと ' + hours + '時間 ' + mins + '分', cls: 'time-bright-green', hide: false };
  }
}

function updateAllCountdowns() {
  activeRaces.forEach(function(race) {
    var badgeEl = document.getElementById('countdown-' + race.race_no);
    var statusEl = document.getElementById('status-' + race.race_no);
    if (!badgeEl) return;

    var info = getCountdownInfo(race);
    badgeEl.textContent = info.text;
    badgeEl.className = 'time-remaining ' + info.cls;
    badgeEl.style.display = info.hide ? 'none' : '';

    if (statusEl) {
      if (race.has_result) {
        statusEl.textContent = '結果確定';
        statusEl.className = 'status-badge status-kakutei';
      } else if (info.cls === 'time-red') {
        statusEl.textContent = '締切間近';
        statusEl.className = 'status-badge status-live';
      } else {
        statusEl.textContent = '予選';
        statusEl.className = 'status-badge status-yosen';
      }
    }
  });
}
// 1分ごとに再計算。締切まで秒単位の精度は不要なのでこの間隔で十分
setInterval(updateAllCountdowns, 60000);

function buildApiUrl(ep, pr) { var qs=Object.keys(pr).map(function(k){return k+'='+encodeURIComponent(pr[k]);}).join('&'); return ep+'?'+qs; }

function renderPlayerRow(p) {
  var row = document.createElement('div');
  row.className = 'player-row';
  var waku = document.createElement('div');
  waku.className = 'waku waku-' + p.lane;
  waku.textContent = p.lane;
  var pid = document.createElement('span');
  pid.className = 'player-id';
  pid.textContent = p.player_id;
  var nameEl = document.createElement('div');
  nameEl.className = 'player-name';
  nameEl.textContent = formatName(p.name);
  var gradeEl = document.createElement('span');
  gradeEl.className = 'player-grade pg-' + p.grade.replace(/\s/g,'');
  gradeEl.textContent = p.grade;
  var statsEl = document.createElement('div');
  statsEl.className = 'player-stats';
  var s1 = document.createElement('div'); s1.className = 'player-stat';
  var l1 = document.createElement('span'); l1.className = 'player-stat-label'; l1.textContent = '全国';
  var v1 = document.createElement('strong'); v1.textContent = p.win_rate_national != null ? p.win_rate_national.toFixed(2) : '-';
  s1.appendChild(l1); s1.appendChild(v1);
  var s2 = document.createElement('div'); s2.className = 'player-stat';
  var l2 = document.createElement('span'); l2.className = 'player-stat-label'; l2.textContent = '当地';
  var v2 = document.createElement('strong'); v2.textContent = p.win_rate_local != null ? Number(p.win_rate_local).toFixed(2) : '-';
  s2.appendChild(l2); s2.appendChild(v2);
  statsEl.appendChild(s1); statsEl.appendChild(s2);
  row.appendChild(waku); row.appendChild(pid); row.appendChild(nameEl); row.appendChild(gradeEl); row.appendChild(statsEl);
  return row;
}

function renderRaceCard(race) {
  var timeStr = race.scheduled_time || '--:--';
  var rno = race.race_no;
  var countdown = getCountdownInfo(race);

  var card = document.createElement('div');
  card.className = 'race-card';
  card.id = 'race-' + rno;

  var hdr = document.createElement('div'); hdr.className = 'race-header';
  var hdrL = document.createElement('div'); hdrL.className = 'race-header-left';
  var noEl = document.createElement('span'); noEl.className = 'race-no'; noEl.textContent = rno + 'R';

  var timeBlock = document.createElement('div');
  timeBlock.className = 'race-time-block';
  var tEl = document.createElement('span'); tEl.className = 'race-time';
  var tLbl = document.createElement('span'); tLbl.className = 'race-time-label'; tLbl.textContent = '締切';
  tEl.appendChild(tLbl); tEl.appendChild(document.createTextNode(timeStr));

  var remEl = document.createElement('span');
  remEl.id = 'countdown-' + rno;
  remEl.className = 'time-remaining ' + countdown.cls;
  remEl.textContent = countdown.text;
  if (countdown.hide) remEl.style.display = 'none';

  timeBlock.appendChild(tEl);
  timeBlock.appendChild(remEl);
  hdrL.appendChild(noEl); hdrL.appendChild(timeBlock);

  var hdrR = document.createElement('div'); hdrR.className = 'race-header-right';
  var sb = document.createElement('span');
  sb.id = 'status-' + rno;
  if (race.has_result) {
    sb.className = 'status-badge status-kakutei'; sb.textContent = '結果確定';
  } else if (countdown.cls === 'time-red') {
    sb.className = 'status-badge status-live'; sb.textContent = '締切間近';
  } else {
    sb.className = 'status-badge status-yosen'; sb.textContent = '予選';
  }

  hdrR.appendChild(sb);
  hdr.appendChild(hdrL); hdr.appendChild(hdrR);

  var panel1 = document.createElement('div'); panel1.className = 'tab-panel active'; panel1.id = 'players-' + rno;
  var ld = document.createElement('div'); ld.className = 'player-loading'; ld.textContent = '選手データを読み込み中...';
  panel1.appendChild(ld);

  var actions = document.createElement('div'); actions.className = 'race-actions';
  function fill(v){ return encodeURIComponent(v); }
  var b1 = document.createElement('a'); b1.className = 'action-btn'; b1.href = 'racelist.php?venue=' + fill(venue) + '&date=' + date + '&race_no=' + rno; b1.textContent = '出走表';
  var b2 = document.createElement('a'); b2.className = 'action-btn'; b2.href = 'predict.php?venue=' + fill(venue) + '&date=' + date + '&race_no=' + rno; b2.textContent = '直前情報';
  var b3 = document.createElement('a'); b3.className = 'action-btn'; b3.href = 'odds.php?venue=' + fill(venue) + '&date=' + date + '&race_no=' + rno; b3.textContent = 'オッズ';
  var b4 = document.createElement('a'); b4.className = 'action-btn primary'; b4.href = 'ai-predict.php?venue=' + fill(venue) + '&date=' + date + '&race_no=' + rno; b4.textContent = '予想';
  actions.appendChild(b1); actions.appendChild(b2); actions.appendChild(b3); actions.appendChild(b4);
  if (race.has_result) {
    var b5 = document.createElement('a'); b5.className = 'action-btn result'; b5.href = 'result.php?venue=' + fill(venue) + '&date=' + date + '&race_no=' + rno; b5.textContent = '結果';
    actions.appendChild(b5);
  }

  card.appendChild(hdr); card.appendChild(panel1); card.appendChild(actions);
  return card;
}

function renderRaceNavigation(races) {
  var nav = document.getElementById('raceTopNav');
  if (!nav) return;
  if (!races || races.length === 0) { nav.style.display = 'none'; return; }
  nav.style.display = 'flex';
  nav.innerHTML = races.map(function(r) { return '<button class="race-nav-btn" onclick="jumpToRace(' + r.race_no + ')">' + r.race_no + 'R</button>'; }).join('');
}

function jumpToRace(raceNo) {
  var target = document.getElementById('race-' + raceNo);
  if (target) {
    var nav = document.getElementById('raceTopNav');
    var navH = nav ? nav.offsetHeight : 60;
    var offsetPosition = target.getBoundingClientRect().top + window.pageYOffset - navH - 8;
    window.scrollTo({ top: offsetPosition, behavior: 'smooth' });
  }
}

window.addEventListener('scroll', function() {
  var topBtn = document.getElementById('scrollToTopBtn');
  if (!topBtn) return;
  if (window.pageYOffset > 300) { topBtn.classList.add('show'); } else { topBtn.classList.remove('show'); }
});
function scrollToTop() { window.scrollTo({ top: 0, behavior: 'smooth' }); }

async function loadPlayerData(raceNo) {
  try {
    var url = buildApiUrl('api_predict.php', { date: date, venue: venue, race_no: raceNo });
    var res = await fetch(url); if (!res.ok) return;
    var data = await res.json();
    if (data.error || !data.predictions || data.predictions.length === 0) return;
    var sorted = data.predictions.slice().sort(function(a, b) { return a.lane - b.lane; });
    var el = document.getElementById('players-' + raceNo);
    if (el) { el.textContent = ''; sorted.forEach(function(p) { el.appendChild(renderPlayerRow(p)); }); }
  } catch(e) {}
}

async function loadRaces() {
  var list = document.getElementById('raceList');
  try {
    var url = buildApiUrl('api_races.php', { date: date, venue: venue });
    var res = await fetch(url); if (!res.ok) throw new Error('HTTP ' + res.status);
    var data = await res.json();
    if (!data.races || data.races.length === 0) {
      list.textContent = '';
      var err = document.createElement('div'); err.className = 'error-msg'; err.textContent = 'レース情報が見つかりません';
      list.appendChild(err); return;
    }

    activeRaces = data.races;

    document.getElementById('bannerTitle').textContent = venueDisplayName(venue);
    document.getElementById('bannerSub').textContent = formatDateJP(date) + ' 開催';
    document.getElementById('bannerTotal').textContent = data.races.length + 'R';
    document.getElementById('venueBanner').style.display = 'flex';
    list.textContent = '';

    data.races.forEach(function(r) { list.appendChild(renderRaceCard(r)); });
    renderRaceNavigation(data.races);

    updateAllCountdowns();

    // 全レースの選手データを並列フェッチ。直列にすると12レース×待機時間が積算される
    await Promise.all(data.races.map(function(r) { return loadPlayerData(r.race_no); }));
  } catch(e) {
    list.textContent = '';
    var err = document.createElement('div'); err.className = 'error-msg'; err.textContent = 'データの取得に失敗しました';
    list.appendChild(err);
  }
}
loadRaces();
</script>
</body>
</html>
