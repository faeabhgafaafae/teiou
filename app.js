// --- 定数・マスタデータ ---
var ALL_VENUES = [
  '桐生','戸田','江戸川','平和島','多摩川','浜名湖',
  '蒲郡','常滑','津','三国','琵琶湖','住之江',
  '尼崎','鳴門','丸亀','児島','宮島','徳山',
  '下関','若松','芦屋','福岡','唐津','大村'
];

var GRADE_CLASSES = { 'SG': 'grade-sg', 'G1': 'grade-g1', 'G2': 'grade-g2', 'G3': 'grade-g3', '一般': 'grade-ippan' };

// 開催グレードは index.php が表示日の races.grade を埋め込む(未取込みの会場はバッジなし)
var VENUE_GRADES = window.VENUE_GRADES_FOR_DATE || {};

// --- 状態管理用変数 ---
var apiDate = '';
var venueMap = {};
var favoriteVenues = []; // DBから取得したお気に入り会場名配列
var currentFilter = 'all';
var currentSearch = '';

// URLパラメータ or PAGE_DATE グローバルから表示日付を決定
(function() {
  var _n = new Date();
  var _today = _n.getFullYear() + '-' + String(_n.getMonth()+1).padStart(2,'0') + '-' + String(_n.getDate()).padStart(2,'0');
  var _raw = window.PAGE_DATE || '';
  window.PAGE_DATE = (_raw && _raw <= _today) ? _raw : _today;
})();

// --- ユーティリティ関数 ---
function formatDate(dateStr) {
  var d = new Date(dateStr + 'T00:00:00');
  var days = ['日','月','火','水','木','金','土'];
  return d.getFullYear() + '年' + (d.getMonth()+1) + '月' + d.getDate() + '日 (' + days[d.getDay()] + ')';
}

// --- 画面切り替えロジック ---
function switchPage(pageName) {
  var homeContent = document.getElementById('contentHome');
  var mypageContent = document.getElementById('contentMypage');
  var menuHome = document.getElementById('menuHome');
  var menuMypage = document.getElementById('menuMypage');

  if(menuHome) menuHome.classList.remove('active');
  if(menuMypage) menuMypage.classList.remove('active');

  if (pageName === 'mypage') {
    if(homeContent) homeContent.style.display = 'none';
    if(mypageContent) mypageContent.style.display = 'block';
    if(menuMypage) menuMypage.classList.add('active');
  } else {
    if(homeContent) homeContent.style.display = 'block';
    if(mypageContent) mypageContent.style.display = 'none';
    if(menuHome) menuHome.classList.add('active');
    
    // ホームに戻った時にお気に入り表示をリフレッシュ
    renderFavoriteVenuesTop();
    renderVenueGrid();
  }
}

// --- HTML生成・レンダリング関数 ---
function createVenueCard(venueName, venueData) {
  var isActive = !!venueData;
  var grade = VENUE_GRADES[venueName] || '';
  var gradeClass = GRADE_CLASSES[grade];
  var gradeBadge = grade ? '<span class="grade-badge ' + gradeClass + '">' + grade + '</span>' : '';
  var imgSrc = venueName + '.jpg';
  var displayName = venueDisplayName(venueName);

  var isFav = favoriteVenues.indexOf(venueName) !== -1;
  var starStyle = isFav ? 'color: var(--gold); font-weight: 900;' : 'color: var(--sub); font-weight: 400;';

  var starButton = '<span class="fav-star-btn" style="font-size:18px; ' + starStyle + ' cursor:pointer; z-index:10; position:relative; transition: transform 0.1s;" ' +
                   'onclick="event.stopPropagation(); event.preventDefault(); toggleFavoriteVenue(\'' + venueName + '\'); return false;" aria-label="お気に入り"><i class="fa-solid fa-star" aria-hidden="true"></i></span>';

  if (!isActive) {
    return '<div class="venue-card inactive">' +
        '<div style="display:flex; justify-content:space-between; align-items:center;">' +
          '<div><span class="venue-name">' + displayName + '</span>' + gradeBadge + '</div>' +
          starButton +
        '</div>' +
        '<div class="card-main-info">' +
          '<div class="card-text-side">' +
            '<div style="color:var(--sub); font-size:12px; margin-top:4px;">非開催</div>' +
          '</div>' +
          '<img src="' + imgSrc + '" alt="' + displayName + '" class="card-venue-img" style="opacity: 0.5;">' +
        '</div>' +
      '</div>';
  }

  var totalRaces = venueData.race_count;
  var href = 'races.php?venue=' + encodeURIComponent(venueName) + '&date=' + window.PAGE_DATE;

  return '<a href="' + href + '" class="venue-card">' +
      '<div style="display:flex; justify-content:space-between; align-items:center;">' +
        '<div><span class="venue-name">' + displayName + '</span>' + gradeBadge + '</div>' +
        starButton +
      '</div>' +
      '<div class="card-main-info">' +
        '<div class="card-text-side">' +
          '<div class="status-indicator">' + (window.PAGE_IS_TODAY === false ? '開催' : '開催中') + '</div>' +
          '<div class="race-round">全' + totalRaces + 'R</div>' +
        '</div>' +
        '<img src="' + imgSrc + '" alt="' + displayName + '" class="card-venue-img">' +
      '</div>' +
    '</a>';
}

// ホーム画面最上部にお気に入り一覧をレンダリングする
function renderFavoriteVenuesTop() {
  var favSection = document.getElementById('favoriteVenueSection');
  var favGrid = document.getElementById('favoriteVenueGrid');
  if (!favSection || !favGrid) return;

  if (favoriteVenues.length === 0) {
    favSection.style.display = 'none';
    return;
  }

  favSection.style.display = 'block';
  favGrid.innerHTML = favoriteVenues.map(function(name) {
    return createVenueCard(name, venueMap[name]);
  }).join('');
}

function renderFeaturedBanner(venues) {
  var banner = document.getElementById('featuredBanner');
  var featuredVenues = venues.filter(function(v) { 
    var g = VENUE_GRADES[v.venue];
    return g === 'SG' || g === 'G1' || g === 'G2'; 
  }).slice(0, 3);

  if (featuredVenues.length === 0) {
    // 開催0場(深夜・早朝や非開催日)は「読み込み中」のままにせず、開催がないことを表示する
    var jstToday = new Date(Date.now() + 9 * 3600 * 1000).toISOString().slice(0, 10);
    var isTodayPage = !window.PAGE_DATE || window.PAGE_DATE === jstToday;
    var msg = venues.length === 0
      ? (isTodayPage ? '本日の開催はありません。' : 'この日の開催はありません。')
      : (isTodayPage ? '本日の注目レースはありません。' : 'この日の注目レースはありません。');
    banner.innerHTML = '<div style="font-size:12px; color:var(--sub);">' + msg + '</div>';
    return;
  }

  var html = '';
  featuredVenues.forEach(function(featured) {
    var grade = VENUE_GRADES[featured.venue];
    var gradeClass = GRADE_CLASSES[grade];
    var href = 'races.php?venue=' + encodeURIComponent(featured.venue) + '&date=' + window.PAGE_DATE;

    html += '<div class="featured-item">' +
        '<div class="featured-left">' +
          '<span class="venue-name">' + venueDisplayName(featured.venue) + '</span>' +
          '<span class="grade-badge ' + gradeClass + '">' + grade + '</span>' +
          '<span style="font-size:12px; color:var(--sub); font-weight:normal;">' + featured.race_count + 'R開催</span>' +
        '</div>' +
        '<a href="' + href + '" class="btn-predict" style="text-decoration:none;">予測を見る</a>' +
      '</div>';
  });
  
  banner.innerHTML = html;
}

function renderVenueGrid() {
  var grid = document.getElementById('venueGrid');
  var filteredVenues = ALL_VENUES.filter(function(name) {
    var grade = VENUE_GRADES[name] || '';
    var matchesGrade = (currentFilter === 'all' || grade === currentFilter);
    var matchesSearch = name.indexOf(currentSearch) !== -1;
    return matchesGrade && matchesSearch;
  });

  var activeCount = filteredVenues.filter(function(name) {
    return !!venueMap[name];
  }).length;

  // 今日以外の日は「開催中」ではなく「開催」(見出しも日付になる。index.php)
  var _countLabel = (window.PAGE_IS_TODAY === false) ? '場 開催 / 該当' : '場 開催中 / 該当';
  document.getElementById('venueCount').textContent = activeCount + _countLabel + filteredVenues.length + '場';

  if (filteredVenues.length === 0) {
    grid.innerHTML = '<div style="grid-column: 1/-1; text-align:center; color:var(--sub); padding:40px;">該当するレース場が見つかりません。</div>';
  } else {
    // 開催中の場を先に並べ、非開催の場は後ろにまとめる。非開催は初期表示では隠し「非開催の場も表示」で開く
    // (検索中・開催0場の日は全場を出す)
    var active = filteredVenues.filter(function(name) { return !!venueMap[name]; });
    var inactive = filteredVenues.filter(function(name) { return !venueMap[name]; });
    var showAll = showInactiveVenues || currentSearch !== '' || active.length === 0;
    var html = active.map(function(name) { return createVenueCard(name, venueMap[name]); }).join('');
    if (inactive.length > 0) {
      if (active.length > 0 && currentSearch === '') {
        html += '<button type="button" class="inactive-toggle" onclick="toggleInactiveVenues()" aria-expanded="' + (showAll ? 'true' : 'false') + '">' +
          (showAll ? '非開催の場を隠す' : '非開催の場も表示(' + inactive.length + '場)') +
          ' <i class="fa-solid fa-chevron-' + (showAll ? 'up' : 'down') + '" aria-hidden="true"></i></button>';
      }
      if (showAll) html += inactive.map(function(name) { return createVenueCard(name, null); }).join('');
    }
    grid.innerHTML = html;
  }
}

var showInactiveVenues = false;
function toggleInactiveVenues() {
  showInactiveVenues = !showInactiveVenues;
  renderVenueGrid();
}

// --- 非同期通信 (API・DBデータ処理) ---
async function loadVenues() {
  var grid = document.getElementById('venueGrid');
  try {
    var res = await fetch('venues.php?date=' + window.PAGE_DATE);
    if (!res.ok) throw new Error('HTTP ' + res.status);
    var data = await res.json();

    apiDate = data.date;
    document.getElementById('headerDate').textContent = formatDate(data.date);

    venueMap = {};
    if (data.venues) {
      data.venues.forEach(function(v) { venueMap[v.venue] = v; });
    }

    // サイドバーの「本日のレース数」は sidebar.php が当日分を表示する(表示中の日付に関係なく本日)
    renderFeaturedBanner(data.venues || []);

    // お気に入りデータの読み込み
    await fetchFavoriteVenues();

    // レンダリング実行
    renderVenueGrid();
    renderFavoriteVenuesTop();
    setupFilterEvents();

  } catch (e) {
    grid.innerHTML = '<div class="error-msg">データの取得に失敗しました<br><small>' + e.message + '</small></div>';
  }
}

// DBからお気に入りリストを配列で引っ張ってくる関数
async function fetchFavoriteVenues() {
  try {
    var res = await fetch('get_favorites.php');
    if (res.ok) {
      favoriteVenues = await res.json();
    }
  } catch (e) {
    console.error('お気に入りデータの取得に失敗:', e);
  }
}

// お気に入り(星)ボタンを押したときにDBと通信して切り替える関数
async function toggleFavoriteVenue(venueName) {
  try {
    var res = await fetch('toggle_favorite.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Teiou-Request': '1' },
      body: JSON.stringify({ venue: venueName })
    });

    if (res.status === 401) {
      alert('お気に入り機能を利用するにはログインが必要です。');
      return;
    }

    var data = await res.json();
    if (data.success) {
      await fetchFavoriteVenues();
      renderVenueGrid();
      renderFavoriteVenuesTop();
    } else if (data.error === 'favorite_limit') {
      if (confirm('Freeプランはお気に入り登録が3件までです。プランをアップグレードしますか？')) {
        location.href = 'mypage.php#planCardStandard';
      }
    }
  } catch (e) {
    alert('通信エラーが発生しました。');
  }
}

// --- イベントリスナー設定 ---
function setupFilterEvents() {
  var tabs = document.querySelectorAll('#filterTabs .tab');
  tabs.forEach(function(tab) {
    tab.addEventListener('click', function() {
      tabs.forEach(function(t) { t.classList.remove('active'); });
      tab.classList.add('active');
      currentFilter = tab.getAttribute('data-grade');
      renderVenueGrid();
    });
  });

  var searchInput = document.getElementById('searchInput');
  if (searchInput) {
    searchInput.addEventListener('input', function(e) {
      currentSearch = e.target.value.trim();
      renderVenueGrid();
    });
  }
}

// --- 認証状態チェック & ヘッダーデータ流し込み ---
async function checkAuth() {
  var authEl = document.getElementById('headerAuth');
  try {
    var data = await window.getMe();  // sidebar.php(ページ内で1回だけ取得)
    if (!data || !data.user) {
      authEl.innerHTML = '<a class="auth-link" href="login.html">ログイン</a>' +
        '<a class="auth-link register" href="register.html">新規登録</a>';
      return;
    }
    var user = data.user;
    var planLabel = { free: 'Free', standard: 'Standard', premium: 'Premium' };
    var planClass = user.plan !== 'free' ? user.plan : '';

    authEl.innerHTML = '<div class="user-menu">' +
        '<button class="user-btn" id="userBtn">' +
          '<span>' + user.name + '</span>' +
          '<span class="plan-badge ' + planClass + '">' + (planLabel[user.plan] || 'Free') + '</span>' +
        '</button>' +
        '<div class="dropdown" id="userDropdown">' +
          '<button class="dropdown-item" id="dropMypageBtn"><i class="fas fa-user-cog" style="margin-right: 8px; color: var(--sub);"></i>マイページ</button>' +
          '<button class="dropdown-item logout" id="logoutBtn" style="border-top: 1px solid var(--line); color: var(--sub);"><i class="fas fa-sign-out-alt" style="margin-right: 8px; color: var(--minus);"></i>ログアウト</button>' +
        '</div>' +
      '</div>';

    // ドロップダウンの「マイページ」をクリックしたら直接ページ移動
    document.getElementById('dropMypageBtn').addEventListener('click', function() {
      location.href = 'mypage.php';
    });

    document.getElementById('userBtn').addEventListener('click', function(e) {
      e.stopPropagation();
      document.getElementById('userDropdown').classList.toggle('open');
    });
    document.addEventListener('click', function() {
      var dropdown = document.getElementById('userDropdown');
      if(dropdown) dropdown.classList.remove('open');
    });
    document.getElementById('logoutBtn').addEventListener('click', async function() {
      await fetch('logout.php');
      location.reload();
    });

    var promoBtn = document.getElementById('sidebarPromoBtn');
    if (promoBtn && user.plan === 'premium') {
      promoBtn.textContent = '現在プレミアム会員です';
      promoBtn.removeAttribute('href');
      promoBtn.style.background = 'var(--line)';
      promoBtn.style.color = 'var(--sub)';
      promoBtn.style.border = '1px solid var(--line)';
      promoBtn.style.cursor = 'default';
      promoBtn.style.pointerEvents = 'none';
    }
  } catch(err) {
    authEl.innerHTML = '<a class="auth-link" href="login.html">ログイン</a>' +
      '<a class="auth-link register" href="register.html">新規登録</a>';
  }
}

// --- ナビゲーションのクリックイベント紐付け ---
function setupNavigation() {
  var menuHome = document.getElementById('menuHome');
  var headerLogo = document.getElementById('headerLogo');

  if(menuHome) menuHome.addEventListener('click', function(e) { e.preventDefault(); switchPage('home'); });
  if(headerLogo) headerLogo.addEventListener('click', function() { switchPage('home'); });
}

// --- 準備中メニュー用 ---
// --- 初期実行 ---
loadVenues();
checkAuth();
setupNavigation();
