<?php
// 未ログインならログイン画面へ(2026-11-05〜。以前は JS 側のチェックだけで、未ログインでも
// 見本データ(email@example.com 等)とパスワード変更・プラン変更フォームが表示されていた)
require_once __DIR__ . '/auth.php';
if (!current_user()) {
    header('Location: login.html');
    exit;
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>マイページ - 艇王</title>
  <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
  <script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
  <script src="plan-features.js?v=<?= filemtime(__DIR__ . '/plan-features.js') ?>"></script>
  <style>
    /* マイページ固有のスタイル */
    .profile-section { display: flex; align-items: center; gap: 20px; margin-bottom: 24px; padding-bottom: 20px; border-bottom: 1px solid var(--line); }
    .profile-avatar { width: 64px; height: 64px; background: var(--navy); color: var(--surface); font-size: 24px; font-weight: bold; display: flex; align-items: center; justify-content: center; border-radius: 50%; }
    .form-group { margin-bottom: 16px; }
    .form-group label { display: block; font-size: 13px; font-weight: 600; color: var(--sub); margin-bottom: 6px; }
    .form-group input[type="password"] { width: 100%; max-width: 400px; padding: 8px 12px; border: 1px solid var(--line); border-radius: 4px; font-size: 14px; }
    .alert-msg { padding: 10px 12px; border-radius: 4px; font-size: 13px; margin-bottom: 16px; display: none; }
    /* プランカード */
    .plan-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-top: 8px; }
    .plan-card { border: 2px solid var(--line); border-radius: 8px; padding: 20px 16px; text-align: center; position: relative; transition: border-color 0.2s; }
    .plan-card.current { border-color: var(--navy); background: var(--navy-weak); }
    .plan-card.premium-card { border-color: var(--gold); }
    .plan-card.premium-card.current { background: var(--gold-weak); }
    .plan-card-name { font-size: 18px; font-weight: 800; color: var(--ink); margin-bottom: 4px; }
    .plan-card-price { font-size: 22px; font-weight: 900; color: var(--navy); margin-bottom: 12px; }
    .plan-card-price span { font-size: 13px; font-weight: 500; color: var(--sub); }
    .plan-card-price.price-premium { color: var(--gold); }
    .plan-card-features { list-style: none; padding: 0; margin: 0 0 16px; text-align: left; font-size: 13px; color: var(--sub); }
    .plan-card-features li { padding: 3px 0; }
    .plan-card-features li::before { content: '\f00c'; font-family: 'Font Awesome 6 Free'; font-weight: 900; margin-right: 6px; color: var(--navy); }
    .plan-card-features li.disabled { color: var(--sub); }
    .plan-card-features li.disabled::before { content: '\f00d'; color: var(--sub); }
    .plan-current-badge { display: inline-block; background: var(--navy); color: var(--surface); font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 4px; margin-bottom: 8px; }
    .plan-current-badge.badge-premium { background: var(--gold); }
    .btn-plan-change { width: 100%; padding: 9px 0; border-radius: 4px; border: none; font-size: 13px; font-weight: 700; cursor: pointer; background: var(--navy); color: var(--surface); transition: background 0.2s; }
    .btn-plan-change:hover { background: var(--navy); }
    .btn-plan-change.btn-premium { background: var(--gold); }
    .btn-plan-change.btn-premium:hover { background: var(--gold); }
    .btn-plan-change:disabled { background: var(--line); color: var(--sub); cursor: default; }
    .plan-alert-msg { padding: 10px 12px; border-radius: 4px; font-size: 13px; margin-bottom: 12px; display: none; }

    /* スマホ幅対応 */
    @media (max-width: 600px) {
      .profile-section { gap: 12px; margin-bottom: 16px; padding-bottom: 16px; }
      .profile-avatar { width: 48px; height: 48px; font-size: 18px; }
      .plan-cards { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>

  <?php include 'header.php'; ?>

  <div class="dashboard-container">
    <script>var ACTIVE_NAV = 'mypage';</script>
    <?php include 'sidebar.php'; ?>

    <main class="main-content">
      
      <div class="section-header">
        <h2 class="section-title">マイページ</h2>
      </div>

      <div class="card">
        <div class="profile-section">
          <div class="profile-avatar" id="userAvatar">-</div>
          <div>
            <h3 style="font-size: 18px; font-weight: 800; color: var(--ink); margin-bottom: 4px;" id="profileName">ユーザー名</h3>
            <p style="font-size: 13px; color: var(--sub);" id="profileEmail">email@example.com</p>
          </div>
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px;">
          <div>
            <span style="font-size: 12px; color: var(--sub); display: block; margin-bottom: 2px;">現在のプラン</span>
            <span style="font-size: 15px; font-weight: bold; color: var(--navy);" id="profilePlan">- 会員</span>
          </div>
          <div>
            <span style="font-size: 12px; color: var(--sub); display: block; margin-bottom: 2px;">登録日</span>
            <span style="font-size: 15px; font-weight: bold; color: var(--ink);" id="profileDate">----年--月--日</span>
          </div>
        </div>
      </div>

      <div class="card">
        <h3 style="font-size: 15px; font-weight: 800; color: var(--ink); margin-bottom: 16px;"><i class="fas fa-lock" style="margin-right: 8px; color: var(--sub);"></i>パスワードの変更</h3>
        <div class="alert-msg" id="passwordMessage"></div>
        <div class="form-group">
          <label for="newPasswordInput">新しいパスワード (8文字以上)</label>
          <input type="password" id="newPasswordInput" autocomplete="new-password" placeholder="••••••••">
        </div>
        <div class="form-group">
          <label for="confirmPasswordInput">新しいパスワード (確認用)</label>
          <input type="password" id="confirmPasswordInput" autocomplete="new-password" placeholder="••••••••">
        </div>
        <button class="btn-primary" id="btnUpdatePassword" style="max-width: 200px; margin-top: 8px; padding: 10px;">パスワードを更新</button>
      </div>

      <div class="card">
        <h3 style="font-size: 15px; font-weight: 800; color: var(--ink); margin-bottom: 4px;"><i class="fas fa-crown" style="margin-right: 8px; color: var(--gold);"></i>プランの変更</h3>
        <p style="font-size: 13px; color: var(--sub); margin-bottom: 16px;">現在のプランを変更できます。</p>
        <div class="plan-alert-msg" id="planMessage"></div>
        <div class="plan-cards">

          <div class="plan-card" id="planCardFree">
            <div class="plan-card-name">Free</div>
            <div class="plan-card-price">¥0 <span>/ 月</span></div>
            <ul class="plan-card-features" id="featuresFree"></ul>
            <button class="btn-plan-change" id="btnSelectFree" disabled>現在のプラン</button>
          </div>

          <div class="plan-card" id="planCardStandard">
            <div class="plan-card-name">Standard</div>
            <div class="plan-card-price">¥980 <span>/ 月</span></div>
            <ul class="plan-card-features" id="featuresStandard"></ul>
            <button class="btn-plan-change" id="btnSelectStandard">このプランに変更</button>
          </div>

          <div class="plan-card premium-card" id="planCardPremium">
            <div class="plan-card-name">Premium</div>
            <div class="plan-card-price price-premium">¥1,980 <span>/ 月</span></div>
            <ul class="plan-card-features" id="featuresPremium"></ul>
            <button class="btn-plan-change btn-premium" id="btnSelectPremium">このプランに変更</button>
          </div>

        </div>
      </div>

      <div class="card">
        <h3 style="font-size: 15px; font-weight: 800; color: var(--ink); margin-bottom: 4px;"><i class="fas fa-trophy" style="margin-right: 8px; color: var(--gold);"></i>マイ的中トラッカー <span class="nav-premium-badge">Premium</span></h3>
        <p style="font-size: 13px; color: var(--sub); margin-bottom: 16px;">自分の買い目を登録して、的中実績を記録・管理できます。</p>
        <a href="my-picks.php" class="btn-primary" style="display: inline-block; width: auto; max-width: 220px; padding: 10px 20px; text-align: center; text-decoration: none;">マイ的中トラッカーを開く</a>
      </div>

      <div class="section-header" id="favoritesSection" style="margin-top: 32px;">
        <h2 class="section-title"><i class="fas fa-star" style="color: var(--gold); margin-right: 6px;"></i>お気に入りのレース場</h2>
      </div>
      <div id="mypageFavoriteList" class="venue-grid"></div>

    </main>
  </div>

  <script>
    var apiDate = '';
    var favoriteVenues = [];
    var venueMap = {};
    // checkAuth() 完了後に上書きされる。プラン変更API応答後も更新するため変数で保持
    var currentUserPlan = 'free';

    function formatDate(dateStr) {
      var d = new Date(dateStr + 'T00:00:00');
      var days = ['日','月','火','水','木','金','土'];
      return d.getFullYear() + '年' + (d.getMonth()+1) + '月' + d.getDate() + '日 (' + days[d.getDay()] + ')';
    }

    async function loadHeaderStats() {
      try {
        var res = await fetch('venues.php');
        if (res.ok) {
          var data = await res.json();
          apiDate = data.date;
          document.getElementById('headerDate').textContent = formatDate(data.date);
          // 「本日のレース数」は sidebar.php が表示する
        }
      } catch (e) { console.error(e); }
    }

    function renderMypageFavorites() {
      var container = document.getElementById('mypageFavoriteList');
      if (!container) return;
      if (favoriteVenues.length === 0) {
        container.style.display = 'block'; 
        container.innerHTML = '<span style="color:var(--sub); font-size:13px;">登録されているお気に入りはありません。</span>';
        return;
      }
      container.style.display = 'grid';
      container.innerHTML = favoriteVenues.map(function(name) {
        var imgSrc = name + '.jpg';
        var displayName = venueDisplayName(name);
        return '<div style="background: var(--surface); border: 1px solid var(--line); border-radius: 8px; overflow: hidden; text-align: center; position: relative;">' +
                 '<img src="' + imgSrc + '" alt="' + displayName + '" style="width: 100%; height: 110px; object-fit: cover; display: block;">' +
                 '<div style="padding: 8px 6px; font-size: 13px; font-weight: bold; color: var(--ink); background: var(--surface); border-top: 1px solid var(--line);">' +
                   '<i class="fa-solid fa-star" style="color:var(--gold)" aria-hidden="true"></i> ' + displayName +
                 '</div>' +
               '</div>';
      }).join('');
    }

    async function fetchFavoriteVenues() {
      try {
        var res = await fetch('get_favorites.php');
        if (res.ok) {
          favoriteVenues = await res.json();
          renderMypageFavorites();
        }
      } catch (e) { console.error(e); }
    }

    async function checkAuth() {
      var authEl = document.getElementById('headerAuth');
      try {
        var data = await window.getMe();  // sidebar.php(ページ内で1回だけ取得)
        if (!data || !data.user) {
          location.href = 'login.html';  // セッション切れ
          return;
        }
        var user = data.user;
        var planLabel = { free: 'Free', standard: 'Standard', premium: 'Premium' };
        var planClass = user.plan !== 'free' ? user.plan : '';

        currentUserPlan = user.plan;

        if (document.getElementById('profileName')) document.getElementById('profileName').textContent = user.name;
        if (document.getElementById('userAvatar')) document.getElementById('userAvatar').textContent = user.name.charAt(0);
        if (document.getElementById('profileEmail')) document.getElementById('profileEmail').textContent = user.email;
        if (document.getElementById('profilePlan')) document.getElementById('profilePlan').textContent = planLabel[user.plan] + ' 会員';
        if (document.getElementById('profileDate') && user.created_at) {
          var d = new Date(user.created_at);
          document.getElementById('profileDate').textContent = d.getFullYear() + '年' + (d.getMonth()+1) + '月' + d.getDate() + '日';
        }

        updatePlanCards(user.plan);

        authEl.innerHTML = '<div class="user-menu">' +
            '<button class="user-btn" id="userBtn">' +
              '<span>' + user.name + '</span>' +
              '<span class="plan-badge ' + planClass + '">' + (planLabel[user.plan] || 'Free') + '</span>' +
            '</button>' +
            '<div class="dropdown" id="userDropdown">' +
              '<button class="dropdown-item" onclick="location.href=\'mypage.php\'"><i class="fas fa-user-cog" style="margin-right: 8px; color: var(--sub);"></i>マイページ</button>' +
              '<button class="dropdown-item logout" id="logoutBtn" style="border-top: 1px solid var(--line); color: var(--sub);"><i class="fas fa-sign-out-alt" style="margin-right: 8px; color: var(--minus);"></i>ログアウト</button>' +
            '</div>' +
          '</div>';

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
          location.href = 'index.php';
        });
      } catch(err) {
        authEl.innerHTML = '<a class="auth-link" href="login.html">ログイン</a><a class="auth-link register" href="register.html">新規登録</a>';
      }
    }

    function updatePlanCards(plan) {
      var cards = { free: 'planCardFree', standard: 'planCardStandard', premium: 'planCardPremium' };
      var btns  = { free: 'btnSelectFree', standard: 'btnSelectStandard', premium: 'btnSelectPremium' };

      Object.keys(cards).forEach(function(p) {
        var card = document.getElementById(cards[p]);
        var btn  = document.getElementById(btns[p]);
        if (!card || !btn) return;

        var existingBadge = card.querySelector('.plan-current-badge');
        if (existingBadge) existingBadge.remove();

        if (p === plan) {
          card.classList.add('current');
          var badge = document.createElement('div');
          badge.className = 'plan-current-badge' + (p === 'premium' ? ' badge-premium' : '');
          badge.textContent = '現在のプラン';
          card.insertBefore(badge, card.firstChild);
          btn.disabled = true;
          btn.textContent = '現在のプラン';
        } else {
          card.classList.remove('current');
          btn.disabled = false;
          btn.textContent = 'このプランに変更';
        }
      });
    }

    function setupPlanChange() {
      var btnIds = { free: 'btnSelectFree', standard: 'btnSelectStandard', premium: 'btnSelectPremium' };
      ['free', 'standard', 'premium'].forEach(function(plan) {
        var btnId = btnIds[plan];
        var btn = document.getElementById(btnId);
        if (!btn) return;
        btn.addEventListener('click', async function() {
          var msgEl = document.getElementById('planMessage');
          btn.disabled = true;
          btn.textContent = '変更中...';
          try {
            var res = await fetch('update_plan.php', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json', 'X-Teiou-Request': '1' },
              body: JSON.stringify({ plan: plan })
            });
            var data = await res.json();
            msgEl.style.display = 'block';
            if (res.ok && data.success) {
              currentUserPlan = plan;
              var planLabel = { free: 'Free', standard: 'Standard', premium: 'Premium' };
              msgEl.style.background = 'var(--navy-weak)'; msgEl.style.color = 'var(--navy)';
              msgEl.textContent = 'プランを ' + planLabel[plan] + ' に変更しました';
              if (document.getElementById('profilePlan')) {
                document.getElementById('profilePlan').textContent = planLabel[plan] + ' 会員';
              }
              updatePlanCards(plan);
            } else {
              msgEl.style.background = 'var(--minus-weak)'; msgEl.style.color = 'var(--minus)';
              msgEl.textContent = data.error || 'プランの変更に失敗しました。';
              updatePlanCards(currentUserPlan);
            }
          } catch (err) {
            var msgEl2 = document.getElementById('planMessage');
            msgEl2.style.display = 'block';
            msgEl2.style.background = 'var(--minus-weak)'; msgEl2.style.color = 'var(--minus)';
            msgEl2.textContent = '通信エラーが発生しました。';
            updatePlanCards(currentUserPlan);
          }
        });
      });
    }

    function setupPasswordUpdate() {
      var btn = document.getElementById('btnUpdatePassword');
      if (!btn) return;
      btn.addEventListener('click', async function() {
        var passwordInput = document.getElementById('newPasswordInput');
        var confirmInput = document.getElementById('confirmPasswordInput');
        var messageEl = document.getElementById('passwordMessage');
        var password = passwordInput.value.trim();
        var confirmPassword = confirmInput.value.trim();

        messageEl.style.display = 'block';
        if (!password || password.length < 8) {
          messageEl.style.background = 'var(--minus-weak)'; messageEl.style.color = 'var(--minus)';
          messageEl.textContent = 'パスワードは8文字以上で入力してください。'; return;
        }
        if (password !== confirmPassword) {
          messageEl.style.background = 'var(--minus-weak)'; messageEl.style.color = 'var(--minus)';
          messageEl.textContent = '入力されたパスワードが一致しません。'; return;
        }

        try {
          var res = await fetch('update_password.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Teiou-Request': '1' },
            body: JSON.stringify({ password: password })
          });
          var data = await res.json();
          if (res.ok) {
            messageEl.style.background = 'var(--navy-weak)'; messageEl.style.color = 'var(--navy)';
            messageEl.textContent = 'パスワードを変更しました';
            passwordInput.value = ''; confirmInput.value = '';
          } else {
            messageEl.style.background = 'var(--minus-weak)'; messageEl.style.color = 'var(--minus)';
            messageEl.textContent = data.error || '変更に失敗しました。';
          }
        } catch (err) {
          messageEl.style.background = 'var(--minus-weak)'; messageEl.style.color = 'var(--minus)';
          messageEl.textContent = '通信エラーが発生しました。';
        }
      });
    }

    // プラン特典リストはplan-features.jsから描画する
    function renderPlanFeatures(ulId, tierKey) {
      var ul = document.getElementById(ulId);
      if (!ul) return;
      ul.textContent = '';
      PLAN_FEATURES.forEach(function(f) {
        var val = f.tiers[tierKey];
        var li = document.createElement('li');
        if (val === false) {
          li.className = 'disabled';
          li.textContent = f.label;
        } else if (typeof val === 'string') {
          li.textContent = f.label + ' (' + val + ')';
        } else {
          li.textContent = f.label;
        }
        ul.appendChild(li);
      });
    }
    renderPlanFeatures('featuresFree', 'free');
    renderPlanFeatures('featuresStandard', 'standard');
    renderPlanFeatures('featuresPremium', 'premium');

    document.getElementById('headerLogo').addEventListener('click', function() { location.href = 'index.php'; });
    loadHeaderStats();
    checkAuth();
    fetchFavoriteVenues();
    setupPasswordUpdate();
    setupPlanChange();
  </script>
</body>
</html>
