(function() {
  // 会場一覧はapp.jsのALL_VENUESを共有する(index.phpでapp.js→home-races.jsの順に読み込まれるため参照可能)
  var VENUES = window.ALL_VENUES;
  var _now = new Date();
  var today = _now.getFullYear() + '-' + String(_now.getMonth()+1).padStart(2,'0') + '-' + String(_now.getDate()).padStart(2,'0');
  var currentDate = (window.PAGE_DATE && window.PAGE_DATE <= today) ? window.PAGE_DATE : today;
  var isToday = (currentDate === today);
  var API_HOST = '';  // 同一オリジン。ルート相対パスで叩く

  function getDiffMs(scheduledTime) {
    if (!scheduledTime) return 999999999;
    var now = new Date();
    var p = scheduledTime.split(':').map(Number);
    var target = new Date();
    target.setHours(p[0], p[1], 0, 0);
    return target - now;
  }

  function getCountdownInfo(diffMs) {
    if (diffMs <= 0) return { text: '締切済', cls: 'closed' };
    var mins = Math.floor(diffMs / 60000);
    if (mins <= 10) return { text: 'あと ' + mins + ' 分', cls: 'time-red' };
    if (mins <= 30) return { text: 'あと ' + mins + ' 分', cls: 'time-yellow' };
    return { text: 'あと ' + mins + ' 分', cls: 'time-green' };
  }

  function renderRaceCard(race) {
    var diffMs = getDiffMs(race.scheduled_time);
    var countdown = getCountdownInfo(diffMs);

    var card = document.createElement('div');
    card.className = 'urgent-card-box';

    card.innerHTML =
      '<div class="urgent-header">' +
        '<span class="urgent-venue">' + venueDisplayName(race.venue) + '</span>' +
        '<span class="urgent-no">' + race.race_no + 'R</span>' +
        '<span class="urgent-time ' + countdown.cls + '">' + countdown.text + '</span>' +
      '</div>' +
      '<div class="urgent-players" id="urg-p-' + race.venue + '-' + race.race_no + '">' +
        '<div style="font-size:12px; color:var(--sub);">選手読込中...</div>' +
      '</div>' +
      '<div class="urgent-btn-group">' +
        '<a class="urgent-btn" href="racelist.php?venue=' + encodeURIComponent(race.venue) + '&date=' + currentDate + '&race_no=' + race.race_no + '">出走表</a>' +
        '<a class="urgent-btn main-btn" href="ai-predict.php?venue=' + encodeURIComponent(race.venue) + '&date=' + currentDate + '&race_no=' + race.race_no + '">予想</a>' +
      '</div>';

    return card;
  }

  async function loadPlayers(venue, raceNo) {
    try {
      var res = await fetch(API_HOST + '/api_predict.php?date=' + currentDate + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo);
      if (!res.ok) return;
      var data = await res.json();
      if (!data.predictions) return;

      var sorted = data.predictions.sort(function(a, b) {
        return a.lane - b.lane;
      });

      var pBox = document.getElementById('urg-p-' + venue + '-' + raceNo);
      if (pBox) {
        pBox.innerHTML = '';
        sorted.forEach(function(p) {
          var name = p.name.replace(/[\s ]+/g, '').substring(0,3);
          pBox.innerHTML += '<span class="urgent-player-dot"><span class="w-dot wd-' + p.lane + '"></span>' + name + '</span>';
        });
      }
    } catch(e){}
  }

  async function init() {
    var container = document.getElementById('urgentRaceList');
    if (!container) return;
    if (!isToday) return;

    var allRaces = [];

    await Promise.all(VENUES.map(async function(v) {
      try {
        var res = await fetch(API_HOST + '/api_races.php?date=' + currentDate + '&venue=' + encodeURIComponent(v));
        if (res.ok) {
          var data = await res.json();
          if (data.races) {
            data.races.forEach(function(r) {
              r.venue = v;
              allRaces.push(r);
            });
          }
        }
      } catch(e){}
    }));

    var active = allRaces.filter(function(r) {
      return getDiffMs(r.scheduled_time) > 0;
    }).sort(function(a, b) {
      return getDiffMs(a.scheduled_time) - getDiffMs(b.scheduled_time);
    });

    var top3 = active.slice(0, 3);

    if (top3.length === 0) {
      container.innerHTML = '<div style="text-align:center; color:var(--sub); font-size:12px; padding:20px 0;">投票可能なレースはありません</div>';
      return;
    }

    container.innerHTML = '';
    top3.forEach(function(race) {
      container.appendChild(renderRaceCard(race));
      loadPlayers(race.venue, race.race_no);
    });
  }

  // ─── 的中速報(横スクロールのカード列。2026-12-06〜) ─────────────────
  // カードの部品は hit-card.js(的中一覧 hits.php と共通)。並びは get_hits.php が締切の新しい順で返す。
  // 2026-12-13〜 先頭に、その日の払戻が一番大きい的中を1枚固定で出す(HitCard.bestHit)。
  var HITS_RAIL_MAX = 10;   // トップに並べる件数。続きは「すべて見る」から hits.php へ

  // 'YYYY-MM-DD' → 'MM/DD'
  function formatMD(ymd) {
    var p = String(ymd).split('-');
    return p.length === 3 ? (p[1] + '/' + p[2]) : String(ymd);
  }
  // 'YYYY-MM-DD' の前日(タイムゾーンの影響を受けないよう UTC で計算)
  function prevDate(ymd) {
    var p = String(ymd).split('-');
    var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2]) - 86400000);
    var mm = String(d.getUTCMonth() + 1), dd = String(d.getUTCDate());
    return d.getUTCFullYear() + '-' + (mm.length < 2 ? '0' + mm : mm) + '-' + (dd.length < 2 ? '0' + dd : dd);
  }
  // 見出し: 「今日の的中 11/04」/ 前日分表示時「11/03の的中(本日分は集計前)」/ 過去日付選択時「11/03の的中」
  function setHitsHeading(shownDate, isFallback) {
    var el = document.getElementById('hitsHeading');
    if (!el) return;
    if (isFallback) {
      el.textContent = formatMD(shownDate) + 'の的中(本日分は集計前)';
    } else if (isToday) {
      el.textContent = '今日の的中 ' + formatMD(shownDate);
    } else {
      el.textContent = formatMD(shownDate) + 'の的中';
    }
  }

  function hitsMessage(container, text) {
    container.innerHTML = '';
    var msg = document.createElement('div');
    msg.className = 'hits-rail-msg';
    msg.textContent = text;
    container.appendChild(msg);
  }

  // 列の最後のカード: その日の的中をすべて見る(hits.php)
  function renderAllHitsCard(date, total) {
    var a = document.createElement('a');
    a.className = 'hit-card hit-card-all';
    a.href = 'hits.php?date=' + encodeURIComponent(date);
    var t = document.createElement('span');
    t.className = 'hit-card-all-title';
    t.textContent = 'すべて見る';
    a.appendChild(t);
    var n = document.createElement('span');
    n.className = 'hit-card-all-sub';
    n.textContent = formatMD(date) + 'の的中 ' + total + '件';
    a.appendChild(n);
    return a;
  }

  // PC の「前へ/次へ」: 押すとカード2〜3枚分(列の幅の約6割、最大 3枚)動く。自動では流さない
  function setupHitsNav(rail) {
    var prev = document.getElementById('hitsPrev');
    var next = document.getElementById('hitsNext');
    if (!prev || !next) return;
    function step() {
      var card = rail.querySelector('.hit-card');
      var w = card ? card.getBoundingClientRect().width + 12 : 202;
      return Math.max(w * 2, Math.min(w * 3, rail.clientWidth * 0.6));
    }
    function update() {
      var max = rail.scrollWidth - rail.clientWidth;
      prev.disabled = rail.scrollLeft <= 4;   // 端の数px(カードの位置合わせ・拡大表示の端数)は端とみなす
      next.disabled = rail.scrollLeft >= max - 4;
    }
    prev.onclick = function() { rail.scrollBy({ left: -step(), behavior: 'smooth' }); };
    next.onclick = function() { rail.scrollBy({ left: step(), behavior: 'smooth' }); };
    rail.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
    update();
  }

  async function loadHits() {
    var container = document.getElementById('hitsList');
    if (!container) return;
    setHitsHeading(currentDate, false);
    try {
      var shownDate = currentDate;
      var isFallback = false;
      var data = await HitCard.fetch(currentDate);
      // 当日の結果がまだ取り込まれていない(的中0件)ときは前日分を表示する
      if (isToday && (!data.hits || data.hits.length === 0)) {
        var prev = await HitCard.fetch(prevDate(currentDate));
        if (prev.hits && prev.hits.length > 0) {
          data = prev;
          shownDate = prevDate(currentDate);
          isFallback = true;
        }
      }
      setHitsHeading(shownDate, isFallback);
      var hits = data.hits || [];

      if (hits.length === 0) {
        hitsMessage(container, data.excluded ? 'この期間の的中は表示していません'
          : (isToday ? '本日の的中はまだありません' : 'この日の的中はまだありません'));
        setupHitsNav(container);
        return;
      }

      container.innerHTML = '';
      // 先頭に「今日の最高払戻」を1枚固定(2026-12-13〜)。あとは今までどおり締切の新しい順(最高払戻の1枚は重ねて出さない)
      var best = HitCard.bestHit(hits);
      if (best) {
        var bestLabel = (isToday && !isFallback ? '今日' : formatMD(shownDate) + ' ') + 'の最高払戻';
        container.appendChild(HitCard.render(best, { bestLabel: bestLabel }));
      }
      hits.filter(function(hit) { return hit !== best; }).slice(0, HITS_RAIL_MAX)
        .forEach(function(hit) { container.appendChild(HitCard.render(hit)); });
      container.appendChild(renderAllHitsCard(shownDate, data.total || hits.length));
      container.scrollLeft = 0;
      setupHitsNav(container);
    } catch(e) {
      hitsMessage(container, 'データを取得できませんでした');
    }
  }

  // 過去日付選択時、会場グリッド内のリンクの date= を currentDate で上書きする
  function patchDateLinks(container) {
    if (!container) return;
    var links = container.querySelectorAll('a[href]');
    Array.prototype.forEach.call(links, function(a) {
      var href = a.getAttribute('href');
      if (!href || href.charAt(0) === '#') return;
      if (href.indexOf('date=') !== -1) {
        // app.js が既に付けた date= を currentDate で置換
        a.setAttribute('href', href.replace(/([?&])date=[^&#]*/g, '$1date=' + currentDate));
      } else {
        var sep = href.indexOf('?') !== -1 ? '&' : '?';
        a.setAttribute('href', href + sep + 'date=' + currentDate);
      }
    });
  }

  function watchVenueLinks() {
    var ids = ['venueGrid', 'favoriteVenueGrid', 'featuredBanner'];
    ids.forEach(function(id) {
      var el = document.getElementById(id);
      if (!el) return;
      patchDateLinks(el);
      var obs = new MutationObserver(function() { patchDateLinks(el); });
      obs.observe(el, { childList: true, subtree: true });
    });
  }

  window.addEventListener('DOMContentLoaded', function() {
    loadHits();
    if (!isToday) {
      watchVenueLinks();
      return;
    }
    init();
    setInterval(init, 60000);
  });
})();
