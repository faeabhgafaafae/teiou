<?php
$today = date('Y-m-d');
$rawDate = isset($_GET['date']) ? trim($_GET['date']) : $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) || $rawDate > $today) {
    $pageDate = $today;
} else {
    $pageDate = $rawDate;
}
// 当日の出走表がまだ無い時間帯(夜〜朝・非開催日)は、日付指定がなければ直近の開催日を表示する
// (デモや初めての訪問でも中身が見られるように。2026-11-07〜)
$fallbackFromToday = false;
if (!isset($_GET['date'])) {
    require_once __DIR__ . '/race_days_lib.php';
    if (!has_races_on($today)) {
        $lastDay = last_race_day_before($today);
        if ($lastDay !== null) {
            $pageDate = $lastDay;
            $fallbackFromToday = true;
        }
    }
}
$isPast = ($pageDate < $today);
$prevDate = date('Y-m-d', strtotime($pageDate . ' -1 day'));
$nextDate = date('Y-m-d', strtotime($pageDate . ' +1 day'));
// 未来日はデータが存在しないため無効化。当日より先へのナビゲーションを防ぐ
$nextDisabled = ($nextDate > $today);
$weekDays = array('日', '月', '火', '水', '木', '金', '土');
$displayDay  = date('n月j日', strtotime($pageDate));
$displayDow  = $weekDays[date('w', strtotime($pageDate))];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>艇王 - ボートレース予測</title>
  <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
  <style>
    /* ==========================================
       追加: まもなく締切レースカード用のCSS
       ========================================== */
    .urgent-card-box {
      background: var(--card-bg, var(--bg));
      border: 1px solid var(--border-color, var(--line));
      border-radius: 4px;
      margin-bottom: 12px;
      padding: 10px;
    }
    .urgent-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 8px;
    }
    .urgent-venue {
      background: var(--navy);
      color: var(--surface);
      font-weight: bold;
      font-size: 12px;
      padding: 2px 6px;
      border-radius: 4px;
    }
    .urgent-no {
      font-size: 13px;
      font-weight: bold;
      color: var(--text-main, var(--sub));
    }
    .urgent-time {
      font-size: 12px;
      font-weight: bold;
      padding: 2px 6px;
      border-radius: 4px;
    }
    .urgent-time.time-red { color: var(--surface); background: var(--minus); }
    .urgent-time.time-yellow { color: var(--ink); background: var(--gold); }
    .urgent-time.time-green { color: var(--surface); background: var(--navy); }
    .urgent-time.closed { color: var(--surface); background: var(--line); }

    .urgent-players {
      display: flex;
      flex-wrap: wrap;
      gap: 4px;
      background: var(--bg-nest, var(--surface));
      padding: 6px;
      border-radius: 4px;
      border: 1px solid var(--border-color, var(--line));
      margin-bottom: 8px;
    }
    .urgent-player-dot {
      font-size: 12px;
      display: flex;
      align-items: center;
      gap: 3px;
      background: var(--card-bg, var(--bg));
      padding: 1px 4px;
      border-radius: 4px;
      color: var(--text-main, var(--sub));
    }
    .w-dot { width: 6px; height: 6px; border-radius: 50%; display: inline-block; }
    .wd-1 { background: var(--lane1); border: 1px solid var(--ink); }
    .wd-2 { background: var(--lane2); }
    .wd-3 { background: var(--lane3); }
    .wd-4 { background: var(--lane4); }
    .wd-5 { background: var(--lane5); }
    .wd-6 { background: var(--lane6); }

    .urgent-btn-group { display: flex; gap: 4px; }
    .urgent-btn { flex: 1; text-align: center; font-size: 12px; padding: 5px 0; border: 1px solid var(--border-color, var(--line)); border-radius: 4px; color: var(--text-main, var(--sub)); text-decoration: none; background: var(--bg-nest, var(--surface)); }
    .urgent-btn.main-btn { background: var(--navy); color: var(--surface); border-color: var(--navy); }

    /* 等幅に並べる(注目のレース・まもなく締切。今日の的中は 12-06 から上の横スクロール列へ移した) */
    @media (min-width: 992px) {
      .bottom-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; }
      .bottom-card { margin-bottom: 0 !important; }
    }

    /* 日付ナビゲーション */
    .date-nav {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 16px;
      padding: 14px 20px;
      background: var(--card-bg, var(--surface));
      border: 1px solid var(--border-color, var(--line));
      border-radius: 8px;
    }
    .date-nav-arrow {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 38px;
      height: 38px;
      background: var(--bg-nest, var(--bg));
      border: 1px solid var(--border-color, var(--line));
      border-radius: 4px;
      color: var(--navy);
      text-decoration: none;
      font-size: 14px;
      flex-shrink: 0;
    }
    .date-nav-arrow.disabled {
      color: var(--sub);
      cursor: not-allowed;
      pointer-events: none;
    }
    .date-nav-center {
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .date-nav-today-badge {
      background: var(--navy);
      color: var(--surface);
      font-size: 12px;
      font-weight: bold;
      padding: 2px 8px;
      border-radius: 4px;
      letter-spacing: 0.5px;
    }
    .date-nav-date {
      font-size: 20px;
      font-weight: bold;
      color: var(--text-main, var(--ink));
    }
    .date-nav-dow {
      font-size: 14px;
      font-weight: 500;
      color: var(--text-sub, var(--sub));
    }
    .badge-past {
      display: inline-block;
      background: var(--bg);
      color: var(--sub);
      border: 1px solid var(--line);
      font-size: 12px;
      font-weight: bold;
      padding: 2px 8px;
      border-radius: 4px;
      margin-left: 8px;
      vertical-align: middle;
    }

    /* スマホ幅対応 */
    @media (max-width: 600px) {
      .date-nav { padding: 10px 14px; }
      .date-nav-arrow { width: 32px; height: 32px; font-size: 12px; }
      .date-nav-date { font-size: 16px; }
      .date-nav-dow { font-size: 12px; }
      .date-nav-today-badge { font-size: 12px; padding: 2px 6px; }
      .urgent-players { gap: 3px; }
      .urgent-btn { font-size: 12px; padding: 5px 0; }
    }
  </style>
</head>
<body>

  <?php include 'header.php'; ?>

  <div class="dashboard-container">

    <script>var ACTIVE_NAV = 'home';</script><!-- sidebar.php がこの変数を読んでアクティブ項目をハイライトする -->
    <?php include 'sidebar.php'; ?>

    <main class="main-content">

      <div id="contentHome">

        <section id="favoriteVenueSection" style="display: none; margin-bottom: 24px;">
          <div class="section-header">
            <h2 class="section-title"><i class="fas fa-star" style="color: var(--gold); margin-right: 6px;"></i>お気に入りレース場</h2>
          </div>
          <div class="venue-grid" id="favoriteVenueGrid"></div>
        </section>

        <!-- はじめての方へ(艇王について) -->
        <a href="about.php" style="display:flex; align-items:center; gap:8px; background:var(--navy-weak); border:1px solid var(--line); border-radius:8px; padding:10px 14px; margin-bottom:12px; text-decoration:none; color:var(--navy); font-size:13px; font-weight:700;">
          <i class="fas fa-info-circle"></i><span>はじめての方へ: 艇王の使い方と予想の仕組み</span><span style="margin-left:auto;">&rsaquo;</span>
        </a>

        <div class="date-nav">
          <a class="date-nav-arrow" href="?date=<?php echo $prevDate; ?>"><i class="fas fa-chevron-left"></i></a>
          <div class="date-nav-center">
            <i class="fas fa-calendar-alt" style="color:var(--navy); font-size:15px;"></i>
            <?php if ($pageDate === $today): ?><span class="date-nav-today-badge">今日</span><?php endif; ?>
            <span class="date-nav-date"><?php echo htmlspecialchars($displayDay, ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="date-nav-dow">（<?php echo $displayDow; ?>）</span>
          </div>
          <?php if ($nextDisabled): ?>
            <span class="date-nav-arrow disabled"><i class="fas fa-chevron-right"></i></span>
          <?php else: ?>
            <a class="date-nav-arrow" href="?date=<?php echo $nextDate; ?>"><i class="fas fa-chevron-right"></i></a>
          <?php endif; ?>
        </div>

        <?php if ($fallbackFromToday): ?>
        <div style="background:var(--gold-weak); border:1px solid var(--line); border-radius:8px; padding:10px 14px; margin-bottom:12px; font-size:13px; color:var(--gold); line-height:1.6;">
          本日(<?php echo date('n/j', strtotime($today)); ?>)のレース情報はまだありません(非開催、または出走表の取込み前)。
          <b>前回開催日(<?php echo date('n/j', strtotime($pageDate)); ?>)</b>のレースと結果を表示しています。
        </div>
        <?php endif; ?>

        <div class="section-header">
          <h2 class="section-title"><?php /* 今日以外を表示している時は「開催中」ではなく日付で見出しを出す */ echo $pageDate === $today ? '開催中のレース場' : htmlspecialchars(date('n/j', strtotime($pageDate)), ENT_QUOTES, 'UTF-8') . 'のレース場'; ?> <span class="venue-count" id="venueCount">0場 開催中</span><?php if ($isPast): ?><span class="badge-past">開催済み</span><?php endif; ?></h2>
        </div>

        <div class="filter-bar">
          <div class="filter-tabs" id="filterTabs">
            <button class="tab active" data-grade="all">すべて</button>
            <button class="tab" data-grade="G1">G1</button>
            <button class="tab" data-grade="G2">G2</button>
            <button class="tab" data-grade="G3">G3</button>
            <button class="tab" data-grade="一般">一般</button>
            <button class="tab" data-grade="SG">SG</button>
          </div>
          <div class="search-box">
            <input type="text" id="searchInput" placeholder="会場名検索">
          </div>
        </div>

        <div class="venue-grid" id="venueGrid">
          <div class="loading">
            <div class="loading-spinner"></div>
            データを読み込み中...
          </div>
        </div>

        <!-- 今日の的中: 横スクロールのカード列(2026-12-06〜。home-races.js / hit-card.js)。自動では流さない -->
        <section class="hits-strip" aria-labelledby="hitsHeading">
          <h3 class="hits-strip-title"><i class="fas fa-bullseye" aria-hidden="true"></i><span id="hitsHeading">今日の的中</span></h3>
          <div class="hits-rail-wrap">
            <button type="button" class="hits-nav hits-nav-prev" id="hitsPrev" aria-label="前へ" aria-controls="hitsList"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
            <div class="hits-rail" id="hitsList" tabindex="0" aria-label="的中したレース(横にスクロール)">
              <div class="hits-rail-msg">読み込み中...</div>
            </div>
            <button type="button" class="hits-nav hits-nav-next" id="hitsNext" aria-label="次へ" aria-controls="hitsList"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
          </div>
        </section>

        <div class="bottom-row">
          <div class="bottom-card">
            <h3><i class="fas fa-fire" style="color: var(--navy);"></i>注目のレース</h3>
            <div id="featuredBanner">
              <div style="font-size:12px; color:var(--sub);">データを読み込み中...</div>
            </div>
          </div>

          <div class="bottom-card"<?php if ($isPast): ?> style="display:none;"<?php endif; ?>>
            <h3><i class="fas fa-hourglass-half" style="color: var(--gold);"></i>まもなく締切</h3>
            <div id="urgentRaceList">
              <div style="text-align:center; color:var(--sub); font-size:12px; padding:20px 0;">レースを集計中...</div>
            </div>
          </div>
        </div>

      </div>

      <div id="contentMypage" style="display: none; padding: 20px; background: var(--surface); border-radius: 8px; border: 1px solid var(--line);">
        <p>マイページへ遷移します...</p>
      </div>

    </main>
  </div>

  <!-- PHP でサーバー側に確定させた日付を JS に渡す。JS で date を再計算すると timezone ずれが生じるため -->
  <script>var PAGE_DATE = '<?php echo htmlspecialchars($pageDate, ENT_QUOTES, 'UTF-8'); ?>'; var PAGE_IS_TODAY = <?php echo $pageDate === $today ? 'true' : 'false'; ?>;</script>
  <!-- 表示日の開催グレード(races.grade。app.js の会場カード・注目のレースで使う) -->
  <script>var VENUE_GRADES_FOR_DATE = <?php require_once __DIR__ . '/venue_grades_lib.php'; echo venue_grades_json($pageDate); ?>;</script>
  <script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
  <script src="strategy-colors.js?v=<?php echo (int)@filemtime(__DIR__ . '/strategy-colors.js'); ?>"></script>
  <script src="app.js?v=<?= filemtime(__DIR__ . '/app.js') ?>"></script>
  <script src="hit-card.js?v=<?php echo (int)@filemtime(__DIR__ . '/hit-card.js'); ?>" defer></script>
  <!-- get_hits.php の応答形式変更(2026-11-05、レース単位にまとめる)に合わせ、古いキャッシュの JS を使わないよう更新時刻を付ける -->
  <script src="home-races.js?v=<?php echo (int)@filemtime(__DIR__ . '/home-races.js'); ?>" defer></script>
</body>
</html>
