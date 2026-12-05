<?php
/**
 * hits.php — その日の的中一覧(2026-12-06〜)。トップページの「今日の的中」の列の最後「すべて見る」から開く。
 * 中身は get_hits.php(的中の判定・公開範囲・締切後の買い目を除く規則はそのまま)を hit-card.js のカードで並べるだけ。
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
.hits-count { font-size: 13px; color: var(--sub); margin: -8px 0 14px; }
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
  HitCard.fetch(date, 500).then(function(data) {
    var hits = data.hits || [];
    if (data.excluded) { count.textContent = 'この期間の的中は表示していません'; return; }
    if (hits.length === 0) { count.textContent = 'この日の的中はまだありません'; return; }
    count.textContent = hits.length + '件(新しく的中した順)。カードを押すと、そのレースの予想ページを開きます。';
    hits.forEach(function(hit) { grid.appendChild(HitCard.render(hit)); });
  }).catch(function() {
    count.textContent = 'データを取得できませんでした';
  });
})();
</script>
<script src="common-header.js?v=<?= filemtime(__DIR__ . '/common-header.js') ?>"></script>
</body>
</html>
