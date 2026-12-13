<?php
/**
 * hits.php — その日の的中一覧(2026-12-06〜)。トップページの「今日の的中」の列の最後「すべて見る」から開く。
 * 中身は get_hits.php(的中の判定・公開範囲・締切後の買い目を除く規則はそのまま)を hit-card.js のカードで並べるだけ。
 * 2026-12-13〜 並び(締切の新しい順/払戻の高い順)の切り替えと「万舟だけ」の絞り込み。画面の上だけの並べ替え・絞り込みで、
 * 的中の判定・件数は変えない。状態は URL(?sort=payout&manshu=1)に残す。
 */
require_once __DIR__ . '/auth.php';
$today = date('Y-m-d');
$date  = $_GET['date'] ?? $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > $today) $date = $today;
$md = date('n/j', strtotime($date));
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - <?= htmlspecialchars($md, ENT_QUOTES, 'UTF-8') ?>の的中</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
.container { max-width: 1100px; margin: 0 auto; padding: 20px 16px; }
.page-title-row { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
.page-title-row h1 { font-size: 18px; margin: 0; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; }
.hits-count { font-size: 13px; color: var(--sub); margin: 0 0 14px; }
.hits-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin: -6px 0 10px; }
.hits-tools[hidden] { display: none; }
.hits-seg { display: inline-flex; border: 1px solid var(--line); border-radius: 4px; overflow: hidden; }
.hits-seg button { background: var(--surface); color: var(--navy); border: 0; padding: 7px 12px; font-size: 13px; font-weight: 700; cursor: pointer; }
.hits-seg button + button { border-left: 1px solid var(--line); }
.hits-seg button[aria-pressed="true"] { background: var(--navy); color: var(--surface); }
.hits-only { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 700; color: var(--ink); cursor: pointer; }
.hits-only input { width: 16px; height: 16px; accent-color: var(--gold); margin: 0; }
</style>
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
<script src="strategy-colors.js?v=<?php echo (int)@filemtime(__DIR__ . '/strategy-colors.js'); ?>"></script>
<script src="hit-card.js?v=<?php echo (int)@filemtime(__DIR__ . '/hit-card.js'); ?>"></script>
</head>
<body>
<?php include 'header.php'; ?>
<div class="dashboard-container">
  <script>var ACTIVE_NAV = 'home';</script>
  <?php include 'sidebar.php'; ?>
  <main class="main-content">
  <div class="container">
    <div class="page-title-row">
      <a class="back-btn" href="index.php?date=<?= htmlspecialchars($date, ENT_QUOTES, 'UTF-8') ?>" aria-label="トップへ戻る"><i class="fas fa-chevron-left"></i></a>
      <h1><?= htmlspecialchars($md, ENT_QUOTES, 'UTF-8') ?>の的中</h1>
    </div>
    <div class="hits-tools" id="hitsTools" hidden>
      <div class="hits-seg" role="group" aria-label="並び">
        <button type="button" data-sort="deadline" aria-pressed="true">締切の新しい順</button>
        <button type="button" data-sort="payout" aria-pressed="false">払戻の高い順</button>
      </div>
      <label class="hits-only"><input type="checkbox" id="hitsManshuOnly">万舟だけ</label>
    </div>
    <p class="hits-count" id="hitsCount">読み込み中...</p>
    <div class="hits-grid" id="hitsGrid"></div>
  </div>
  </main>
</div>
<script>
(function() {
  var date = '<?= htmlspecialchars($date, ENT_QUOTES, 'UTF-8') ?>';
  var grid = document.getElementById('hitsGrid');
  var count = document.getElementById('hitsCount');
  var tools = document.getElementById('hitsTools');
  var only = document.getElementById('hitsManshuOnly');
  var sortBtns = tools.querySelectorAll('button[data-sort]');
  var q = new URLSearchParams(location.search);
  var state = { sort: q.get('sort') === 'payout' ? 'payout' : 'deadline', manshu: q.get('manshu') === '1' };
  var all = [];

  function saveUrl() {
    var p = new URLSearchParams(location.search);
    if (state.sort === 'payout') p.set('sort', 'payout'); else p.delete('sort');
    if (state.manshu) p.set('manshu', '1'); else p.delete('manshu');
    try { history.replaceState(null, '', location.pathname + '?' + p.toString()); } catch (e) {}
  }

  // 並べ替え・絞り込みは画面の上だけ(get_hits.php は締切の新しい順で全件を返す)
  function draw() {
    for (var i = 0; i < sortBtns.length; i++) {
      sortBtns[i].setAttribute('aria-pressed', sortBtns[i].getAttribute('data-sort') === state.sort ? 'true' : 'false');
    }
    only.checked = state.manshu;
    var list = state.manshu ? all.filter(HitCard.isManshu) : all.slice();
    if (state.sort === 'payout') list = HitCard.sortByPayout(list);
    grid.innerHTML = '';
    var order = state.sort === 'payout' ? '払戻の高い順' : '締切の新しい順';
    if (list.length === 0) {
      count.textContent = 'この日の万舟の的中はありません(的中 ' + all.length + '件)';
      return;
    }
    count.textContent = (state.manshu ? '万舟 ' + list.length + '件 / 的中 ' + all.length + '件' : list.length + '件') +
      '(' + order + ')。カードを押すと、そのレースの予想ページを開きます。';
    list.forEach(function(hit) { grid.appendChild(HitCard.render(hit)); });
  }

  for (var i = 0; i < sortBtns.length; i++) {
    sortBtns[i].addEventListener('click', function() { state.sort = this.getAttribute('data-sort'); saveUrl(); draw(); });
  }
  only.addEventListener('change', function() { state.manshu = only.checked; saveUrl(); draw(); });

  HitCard.fetch(date, 500).then(function(data) {
    var hits = data.hits || [];
    if (data.excluded) { count.textContent = 'この期間の的中は表示していません'; return; }
    if (hits.length === 0) { count.textContent = 'この日の的中はまだありません'; return; }
    all = hits;
    tools.hidden = false;
    draw();
  }).catch(function() {
    count.textContent = 'データを取得できませんでした';
  });
})();
</script>
<script src="common-header.js?v=<?= filemtime(__DIR__ . '/common-header.js') ?>"></script>
</body>
</html>
