<?php
require_once __DIR__ . '/auth.php';
$user = current_user();

if (!$user) {
    header('Location: login.html');  // login.php は POST 専用(GET だと 405 の JSON が表示されていた)
    exit;
}

$plan      = $user['plan'] ?? 'free';
$isPremium = ($plan === 'premium');

// URL パラメータ経由でのフォーム事前入力 (ai-predict.php / strategy.php 等からのリンク)
$pre_venue    = htmlspecialchars($_GET['venue']    ?? '', ENT_QUOTES);
$pre_date     = htmlspecialchars($_GET['date']     ?? '', ENT_QUOTES);
$pre_race_no  = (int)($_GET['race_no']  ?? 0);
$pre_bet_type = htmlspecialchars($_GET['bet_type'] ?? '', ENT_QUOTES);
$pre_combo    = htmlspecialchars($_GET['combo']    ?? '', ENT_QUOTES);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - マイ的中トラッカー</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; line-height: 1; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; }
.back-btn:hover { background: var(--navy-weak); }
.page-title-row { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; }
.container { max-width: 900px; margin: 0 auto; padding: 20px 16px; }
.premium-lock { background: var(--surface); border: 1px solid var(--line); border-radius: 8px; text-align: center; padding: 40px 20px; margin: 20px auto; max-width: 500px; }
.premium-lock-icon { font-size: 28px; margin-bottom: 10px; display: block; color: var(--sub); }
.premium-lock p { font-size: 13px; color: var(--sub); margin-bottom: 14px; }
.premium-lock a { display: inline-block; padding: 9px 22px; border-radius: 8px; background: var(--gold); color: var(--surface); font-size: 13px; font-weight: 700; text-decoration: none; }
.note { font-size: 12px; color: var(--gold); background: var(--gold-weak); border: 1px solid var(--line); border-radius: 4px; padding: 8px 12px; margin-bottom: 12px; line-height: 1.6; }
.loading { text-align: center; padding: 24px; color: var(--sub); font-size: 13px; }
.error-msg { background: var(--minus-weak); border: 1px solid var(--line); border-radius: 8px; padding: 12px; color: var(--minus); font-size: 13px; }
.success-msg { background: var(--navy-weak); border: 1px solid var(--line); border-radius: 8px; padding: 12px; color: var(--navy); font-size: 13px; }

/* サマリー */
.summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 10px; }
.summary-box { background: var(--bg); border-radius: 8px; padding: 12px; text-align: center; }
.summary-label { font-size: 12px; color: var(--sub); margin-bottom: 4px; }
.summary-value { font-size: 20px; font-weight: 800; color: var(--navy); }
.summary-value.positive { color: var(--ink); }
.summary-value.negative { color: var(--minus); }
.summary-value.neutral { color: var(--gold); }

/* フォーム */
.controls { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
.controls select, .controls input { padding: 7px 10px; border: 1px solid var(--line); border-radius: 4px; font-size: 13px; color: var(--ink); }
.controls label { font-size: 12px; color: var(--sub); font-weight: 600; }
/* 共通style.cssの.btn-primaryはwidth:100%が既定のため、.controls内のインライン
   ボタン(#findRaceBtn)はここで幅を自動に戻す */
#findRaceBtn { width: auto; }
.btn-record { padding: 9px 22px; border-radius: 4px; background: var(--navy); color: var(--surface); border: none; font-size: 14px; font-weight: 700; cursor: pointer; }
.btn-record:hover { background: var(--navy); }
.divider { border: none; border-top: 1px solid var(--line); margin: 14px 0; }
.race-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.race-chip { padding: 6px 12px; border-radius: 4px; background: var(--bg); border: 1px solid var(--line); font-size: 13px; font-weight: 700; color: var(--navy); cursor: pointer; }
.race-chip:hover, .race-chip.selected { background: var(--navy); color: var(--surface); border-color: var(--navy); }
.race-chip.confirmed { background: var(--navy-weak); border-color: var(--navy); color: var(--navy); }
.race-chip.confirmed:hover, .race-chip.confirmed.selected { background: var(--navy); color: var(--surface); }
.selected-race-badge { display: inline-block; padding: 5px 12px; border-radius: 4px; background: var(--navy); color: var(--surface); font-size: 12px; font-weight: 700; margin-bottom: 12px; }

/* 一覧テーブル */
.table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; border: 1px solid var(--line); }
table.picks-table { width: 100%; border-collapse: collapse; font-size: 13px; min-width: 560px; }
table.picks-table th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 8px 6px; border-bottom: 2px solid var(--line); white-space: nowrap; text-align: center; }
table.picks-table td { padding: 8px 6px; border-bottom: 1px solid var(--line); text-align: center; white-space: nowrap; }
table.picks-table tr:last-child td { border-bottom: none; }
.hit-icon { font-size: 15px; }
.payout-plus { color: var(--ink); font-weight: 700; }
.payout-minus { color: var(--minus); }
.payout-pending { color: var(--sub); }

/* フィルタ */
.filter-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
.filter-row select { padding: 6px 10px; border: 1px solid var(--line); border-radius: 4px; font-size: 12px; color: var(--ink); }
.filter-row label { font-size: 12px; color: var(--sub); }

/* グラフ */
.chart-section-title { font-size: 12px; font-weight: 700; color: var(--sub); margin: 10px 0 4px; }
svg.trend-chart { width: 100%; height: auto; }

/* 削除ボタン */
.btn-delete { padding: 3px 8px; border-radius: 4px; background: var(--minus-weak); color: var(--minus); border: 1px solid var(--line); font-size: 12px; font-weight: 700; cursor: pointer; white-space: nowrap; }
.btn-delete:hover { background: var(--minus); color: var(--surface); }

/* CSVエクスポートボタン */
.btn-export { display: inline-flex; align-items: center; gap: 4px; padding: 6px 14px; border-radius: 4px; background: var(--navy); color: var(--surface); border: none; font-size: 12px; font-weight: 700; cursor: pointer; text-decoration: none; white-space: nowrap; }
.btn-export:hover { background: var(--navy); }

@media (max-width: 600px) {
  .controls { flex-direction: column; align-items: stretch; }
  .summary-grid { grid-template-columns: repeat(2, 1fr); }
}
</style>
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
</head>
<body>

  <?php include 'header.php'; ?>

<div class="dashboard-container">

  <script>var ACTIVE_NAV = 'mypage';</script>
  <?php include 'sidebar.php'; ?>

  <main class="main-content">
  <div class="container">

  <div class="page-title-row">
    <a class="back-btn" href="index.php">&larr;</a>
    <h2 class="section-title">マイ的中トラッカー</h2>
  </div>

<?php if (!$isPremium): ?>
<div class="premium-lock">
  <span class="premium-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></span>
  <p>マイ的中トラッカーはPremium会員限定機能です。<br>自分の買い目を記録して的中率・回収率を管理できます。</p>
  <a href="mypage.php#planCardPremium">プランをアップグレード</a>
</div>
<?php else: ?>

  <!-- サマリー -->
  <div class="card">
    <h2>集計サマリー</h2>
    <div id="summaryArea"><div class="loading">読み込み中...</div></div>
  </div>

  <!-- グラフ -->
  <div class="card">
    <h2>推移グラフ</h2>
    <div id="chartsArea"><div class="loading">読み込み中...</div></div>
  </div>

  <!-- 戦略通りに買っていたら(実際との比較) -->
  <div class="card">
    <h2>戦略通りに買っていたら(実際との比較)</h2>
    <div class="note">あなたが購入した「結果確定済み」のレースについて、4戦略それぞれの推奨買い目で購入していた場合の収支を、実際の収支と並べて比較します。</div>
    <div id="strategyCompareArea"><div class="loading">読み込み中...</div></div>
  </div>

  <!-- 買い目記録フォーム -->
  <div class="card">
    <h2>買い目を記録する</h2>

    <div class="note">会場・日付・レース番号を選択してから、賭式・組番・購入額を入力して「記録する」を押してください。</div>

    <!-- レース選択 -->
    <div class="controls">
      <label>会場</label>
      <select id="formVenue"></select>
      <label>日付</label>
      <input type="date" id="formDate">
      <button class="btn-primary" id="findRaceBtn">レース一覧</button>
    </div>

    <div id="raceChipArea" style="display:none; margin-bottom:12px;">
      <div style="font-size:12px; color:var(--sub); margin-bottom:6px; font-weight:600;">レースを選択</div>
      <div id="raceChips" class="race-chips"></div>
    </div>
    <div id="findMsg" style="margin-top:6px;"></div>

    <div id="selectedRaceDisplay" style="display:none; margin-bottom:12px;"></div>

    <div id="pickFormArea" style="display:none;">
      <hr class="divider">
      <div class="controls">
        <label>賭式</label>
        <select id="betType">
          <option value="3連単">3連単</option>
          <option value="3連複">3連複</option>
          <option value="2連単">2連単</option>
          <option value="2連複">2連複</option>
          <option value="拡連複">拡連複</option>
          <option value="単勝">単勝</option>
          <option value="複勝">複勝</option>
        </select>
        <label>組番</label>
        <input type="text" id="combo" placeholder="1-3-2" style="width:90px;">
        <label>購入額(円)</label>
        <input type="number" id="cost" placeholder="100" min="100" step="100" style="width:90px;">
      </div>
      <div style="margin-top:4px;">
        <button class="btn-record" id="savePickBtn">買い目を記録する</button>
      </div>
      <div id="saveMsg" style="margin-top:10px;"></div>
    </div>
  </div>

  <!-- 一覧 -->
  <div class="card">
    <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
      <h2 style="margin-bottom:0;">記録済み買い目</h2>
      <a class="btn-export" href="export_user_picks.php" target="_blank" rel="noopener"><i class="fa-solid fa-download" aria-hidden="true"></i> CSVダウンロード</a>
    </div>
    <div class="filter-row">
      <label>賭式:</label>
      <select id="filterBetType">
        <option value="">すべて</option>
        <option value="3連単">3連単</option>
        <option value="3連複">3連複</option>
        <option value="2連単">2連単</option>
        <option value="2連複">2連複</option>
        <option value="拡連複">拡連複</option>
        <option value="単勝">単勝</option>
        <option value="複勝">複勝</option>
      </select>
      <label>結果:</label>
      <select id="filterHit">
        <option value="">すべて</option>
        <option value="1">的中のみ</option>
        <option value="0">外れのみ</option>
        <option value="null">未確定</option>
      </select>
      <label>期間:</label>
      <select id="filterDateRange">
        <option value="">すべて</option>
        <option value="last_7">直近7日</option>
        <option value="last_30">直近30日</option>
        <option value="this_month">今月</option>
        <option value="this_year">今年</option>
      </select>
      <label>会場:</label>
      <select id="filterVenue">
        <option value="">すべて</option>
      </select>
    </div>
    <div id="picksListArea"><div class="loading">読み込み中...</div></div>
  </div>

<?php endif; ?>

  </div>
  </main>

</div>

<script src="common-header.js?v=<?= filemtime(__DIR__ . '/common-header.js') ?>"></script>
<script>

var ALL_VENUES = [
  '桐生','戸田','江戸川','平和島','多摩川','浜名湖',
  '蒲郡','常滑','津','三国','琵琶湖','住之江',
  '尼崎','鳴門','高松','丸亀','児島','宮島','徳山',
  '下関','若松','芦屋','福岡','唐津','大村'
];

// URL 事前入力パラメータ
var PREFILL = {
  venue:    '<?php echo $pre_venue; ?>',
  date:     '<?php echo $pre_date; ?>',
  race_no:  <?php echo $pre_race_no; ?>,
  bet_type: '<?php echo $pre_bet_type; ?>',
  combo:    '<?php echo $pre_combo; ?>'
};

<?php if ($isPremium): ?>

// ===== 共通ユーティリティ =====
function showInlineMsg(elId, type, text) {
  var el = document.getElementById(elId);
  el.className = type === 'error' ? 'error-msg' : 'success-msg';
  el.textContent = text;
}
function clearInlineMsg(elId) {
  var el = document.getElementById(elId);
  el.className = '';
  el.textContent = '';
}

function todayStr() {
  var d = new Date();
  return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
function formatDateJP(iso) {
  if (!iso) return '';
  var p = iso.split('-');
  return p[0] + '年' + Number(p[1]) + '月' + Number(p[2]) + '日';
}

// ===== 会場セレクタ初期化 =====
var formVenueEl = document.getElementById('formVenue');
ALL_VENUES.forEach(function(v) {
  var opt = document.createElement('option');
  opt.value = v;
  opt.textContent = venueDisplayName(v);
  formVenueEl.appendChild(opt);
});

document.getElementById('formDate').value = todayStr();

// 事前入力
if (PREFILL.venue) formVenueEl.value = PREFILL.venue;
if (PREFILL.date)  document.getElementById('formDate').value = PREFILL.date;

// ===== 賭式別プレースホルダー(優先度5) =====
// 賭式ごとに入力例が異なるため、選択変更時にプレースホルダーを差し替える
var COMBO_PLACEHOLDER = {
  '3連単': '例) 1-3-2', '3連複': '例) 1-2-3',
  '2連単': '例) 1-3',   '2連複': '例) 1-2',
  '拡連複': '例) 1-2',  '単勝': '例) 1', '複勝': '例) 1'
};
document.getElementById('betType').addEventListener('change', function() {
  document.getElementById('combo').placeholder = COMBO_PLACEHOLDER[this.value] || '例) 1-3-2';
});

// ===== レース一覧取得 =====
var selectedVenue   = PREFILL.venue  || '';
var selectedDate    = PREFILL.date   || '';
var selectedRaceNo  = PREFILL.race_no || 0;

document.getElementById('findRaceBtn').addEventListener('click', findRaces);

async function findRaces() {
  var venue = formVenueEl.value;
  var date  = document.getElementById('formDate').value;
  clearInlineMsg('findMsg');
  if (!date) { showInlineMsg('findMsg', 'error', '日付を選択してください'); return; }

  var chipArea = document.getElementById('raceChipArea');
  var chips    = document.getElementById('raceChips');
  chips.textContent = '';
  chipArea.style.display = 'none';
  document.getElementById('pickFormArea').style.display = 'none';
  document.getElementById('selectedRaceDisplay').style.display = 'none';
  selectedRaceNo = 0;

  try {
    var res = await fetch('api_races.php?date=' + encodeURIComponent(date) + '&venue=' + encodeURIComponent(venue));
    var data = await res.json();
    if (!data.races || data.races.length === 0) {
      showInlineMsg('findMsg', 'error', 'この会場・日付のレースは見つかりませんでした');
      return;
    }
    selectedVenue = venue;
    selectedDate  = date;
    data.races.forEach(function(r) {
      var chip = document.createElement('button');
      chip.type = 'button';
      chip.className = 'race-chip' + (r.has_result ? ' confirmed' : '');
      chip.textContent = r.race_no + 'R' + (r.has_result ? '(結果確定)' : '');
      chip.dataset.raceNo = r.race_no;
      chip.addEventListener('click', function() {
        chips.querySelectorAll('.race-chip').forEach(function(c) { c.classList.remove('selected'); });
        this.classList.add('selected');
        selectRace(Number(this.dataset.raceNo), r.has_result);
      });
      chips.appendChild(chip);
    });
    chipArea.style.display = 'block';
  } catch (e) {
    showInlineMsg('findMsg', 'error', 'レース一覧の取得に失敗しました');
  }
}

function selectRace(raceNo, hasResult) {
  selectedRaceNo = raceNo;
  var disp = document.getElementById('selectedRaceDisplay');
  var venueName = venueDisplayName(selectedVenue);
  disp.innerHTML = '<span class="selected-race-badge">' + venueName + ' ' + formatDateJP(selectedDate) + ' ' + raceNo + 'R' + (hasResult ? ' (結果確定)' : '') + '</span>';
  disp.style.display = 'block';
  document.getElementById('pickFormArea').style.display = 'block';
  document.getElementById('saveMsg').textContent = '';
}

// 事前入力があればレース一覧を自動取得
if (PREFILL.venue && PREFILL.date) {
  findRaces().then(function() {
    if (PREFILL.race_no) {
      var chip = document.querySelector('.race-chip[data-race-no="' + PREFILL.race_no + '"]');
      if (chip) chip.click();
    }
    if (PREFILL.bet_type) document.getElementById('betType').value = PREFILL.bet_type;
    if (PREFILL.combo)    document.getElementById('combo').value    = PREFILL.combo;
  });
}

// ===== 買い目保存 =====
document.getElementById('savePickBtn').addEventListener('click', async function() {
  var msgEl = document.getElementById('saveMsg');
  msgEl.className = '';
  msgEl.textContent = '';
  if (!selectedRaceNo) { showInlineMsg('saveMsg', 'error', 'レースを選択してください'); return; }
  var betType = document.getElementById('betType').value;
  var combo   = document.getElementById('combo').value.trim();
  var cost    = parseInt(document.getElementById('cost').value, 10);

  if (!combo) { showInlineMsg('saveMsg', 'error', '組番を入力してください'); return; }
  if (!cost || cost <= 0) { showInlineMsg('saveMsg', 'error', '購入額を入力してください'); return; }

  this.disabled = true;
  try {
    var res = await fetch('save_user_pick.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Teiou-Request': '1' },
      body: JSON.stringify({
        venue: selectedVenue, date: selectedDate, race_no: selectedRaceNo,
        bet_type: betType, combo: combo, cost: cost
      })
    });
    var data = await res.json();
    if (!res.ok) throw new Error(data.message || data.error || '保存に失敗しました');

    msgEl.className = 'success-msg';
    msgEl.textContent = '記録しました';
    document.getElementById('combo').value = '';
    document.getElementById('cost').value  = '';
    loadPicks();
  } catch (e) {
    msgEl.className = 'error-msg';
    msgEl.textContent = e.message;
  } finally {
    this.disabled = false;
  }
});

// ===== 一覧・サマリー取得 =====
var allPicks = [];

async function loadPicks() {
  try {
    var res = await fetch('get_user_picks.php');
    if (!res.ok) throw new Error('取得に失敗しました');
    var data = await res.json();
    allPicks = data.picks || [];
    renderSummary(data.summary);
    renderCharts(allPicks);
    updateVenueFilter();
    renderPicksList();
    loadStrategyCompare();
  } catch (e) {
    document.getElementById('picksListArea').innerHTML = '<div class="error-msg">' + e.message + '</div>';
  }
}

// ===== 戦略通りに買っていたら(実際との比較) =====
function compareCell(text, color) {
  var td = document.createElement('td');
  td.style.padding = '8px 6px';
  td.style.borderBottom = '1px solid var(--line)';
  td.style.textAlign = 'center';
  td.style.whiteSpace = 'nowrap';
  if (color) { td.style.color = color; td.style.fontWeight = '700'; }
  td.textContent = text;
  return td;
}
function fmtYen(n) { return (n || 0).toLocaleString() + '円'; }
function fmtSignedYen(n) { return (n > 0 ? '+' : '') + (n || 0).toLocaleString() + '円'; }
function pnlColor(n) { return n < 0 ? 'var(--minus)' : ''; }

function compareRow(label, perf, isActual) {
  var tr = document.createElement('tr');
  if (isActual) { tr.style.background = 'var(--navy-weak)'; }
  var tdLabel = compareCell(label);
  tdLabel.style.fontWeight = '700';
  tdLabel.style.textAlign = 'left';
  tr.appendChild(tdLabel);
  tr.appendChild(compareCell(perf.total_races + '件'));
  tr.appendChild(compareCell(perf.hit_rate === null ? '-' : perf.hit_rate.toFixed(1) + '%'));
  tr.appendChild(compareCell(fmtYen(perf.total_cost)));
  tr.appendChild(compareCell(fmtYen(perf.total_payout)));
  tr.appendChild(compareCell(fmtSignedYen(perf.profit), pnlColor(perf.profit)));
  // 回収率 = roi(損益率) + 100
  var recovery = perf.roi === null ? '-' : (perf.roi + 100).toFixed(1) + '%';
  tr.appendChild(compareCell(recovery, perf.roi === null ? '' : pnlColor(perf.roi)));
  return tr;
}

async function loadStrategyCompare() {
  var el = document.getElementById('strategyCompareArea');
  if (!el) return;
  el.textContent = '';
  el.appendChild(makeLoadingDiv());
  try {
    var res = await fetch('get_user_picks_strategy_compare.php');
    if (!res.ok) throw new Error('取得に失敗しました');
    var data = await res.json();
    if (data.error) throw new Error(data.message || data.error);

    el.textContent = '';
    if (!data.total_races || data.total_races === 0) {
      var empty = document.createElement('div');
      empty.style.color = 'var(--sub)';
      empty.style.fontSize = '13px';
      empty.textContent = '結果が確定した購入レースがまだありません。レース結果が確定すると比較が表示されます。';
      el.appendChild(empty);
      return;
    }

    var scroll = document.createElement('div');
    scroll.style.overflowX = 'auto';
    var table = document.createElement('table');
    table.style.width = '100%';
    table.style.borderCollapse = 'collapse';
    table.style.fontSize = '13px';

    var thead = document.createElement('thead');
    var hrow = document.createElement('tr');
    ['区分', '対象レース', '的中率', '投資額', '払戻額', '収支', '回収率'].forEach(function(h, i) {
      var th = document.createElement('th');
      th.textContent = h;
      th.style.padding = '8px 6px';
      th.style.borderBottom = '2px solid var(--line)';
      th.style.fontSize = '12px';
      th.style.color = 'var(--sub)';
      th.style.whiteSpace = 'nowrap';
      th.style.textAlign = i === 0 ? 'left' : 'center';
      hrow.appendChild(th);
    });
    thead.appendChild(hrow);
    table.appendChild(thead);

    var tbody = document.createElement('tbody');
    tbody.appendChild(compareRow('実際の購入', data.actual, true));
    data.strategies.forEach(function(s) {
      tbody.appendChild(compareRow(s.strategy_type, s, false));
    });
    table.appendChild(tbody);
    scroll.appendChild(table);
    el.appendChild(scroll);

    var note = document.createElement('div');
    note.style.marginTop = '8px';
    note.style.fontSize = '12px';
    note.style.color = 'var(--sub)';
    note.textContent = '対象は結果確定済みの購入レース ' + data.total_races + '件（うち戦略買い目が生成されていたのは ' + data.strategy_coverage + '件）。戦略側は各戦略の推奨全点購入時の収支です。';
    el.appendChild(note);
  } catch (e) {
    el.textContent = '';
    var err = document.createElement('div');
    err.className = 'error-msg';
    err.textContent = 'データの取得に失敗しました';
    el.appendChild(err);
  }
}

function makeLoadingDiv() {
  var d = document.createElement('div');
  d.className = 'loading';
  d.textContent = '読み込み中...';
  return d;
}

function renderSummary(s) {
  var el = document.getElementById('summaryArea');
  if (!s || s.total === 0) {
    el.innerHTML = '<div style="color:var(--sub);font-size:13px;">まだ記録がありません。</div>';
    return;
  }
  var hitRate = s.hit_rate !== null ? s.hit_rate + '%' : '-';
  // 回収率(払戻÷投資)。s.roi は損益率なので +100(下の「戦略通りに買っていたら」の表と同じ表示)
  var roi     = s.roi     !== null ? (Number(s.roi) + 100).toFixed(1) + '%' : '-';
  var roiClass = '';  // 回収率は --ink(赤を常用しない)
  el.innerHTML =
    '<div class="summary-grid">' +
    '<div class="summary-box"><div class="summary-label">総記録数</div><div class="summary-value">' + s.total + '<span style="font-size:12px;color:var(--sub);"> 件</span></div></div>' +
    '<div class="summary-box"><div class="summary-label">的中率</div><div class="summary-value ' + (s.hit_rate !== null && s.hit_rate >= 30 ? 'positive' : '') + '">' + hitRate + '</div></div>' +
    '<div class="summary-box"><div class="summary-label">回収率</div><div class="summary-value ' + roiClass + '">' + roi + '</div></div>' +
    '<div class="summary-box"><div class="summary-label">総購入額(確定分)</div><div class="summary-value neutral">' + (s.total_cost || 0).toLocaleString() + '<span style="font-size:12px;color:var(--sub);"> 円</span></div></div>' +
    '<div class="summary-box"><div class="summary-label">総払戻額</div><div class="summary-value ' + (s.total_payout > 0 ? 'positive' : '') + '">' + (s.total_payout || 0).toLocaleString() + '<span style="font-size:12px;color:var(--sub);"> 円</span></div></div>' +
    '</div>' +
    '<div style="margin-top:8px;font-size:12px;color:var(--sub);">未確定 ' + (s.total - s.decided) + '件を除いた ' + s.decided + '件で集計</div>';
}

function isInDateRange(dateStr, range) {
  if (!range) return true;
  var d = new Date(dateStr + 'T00:00:00');
  var now = new Date();
  now.setHours(0, 0, 0, 0);
  if (range === 'this_month') return d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth();
  if (range === 'last_30') { var t30 = new Date(now); t30.setDate(t30.getDate() - 29); return d >= t30; }
  if (range === 'last_7')  { var t7  = new Date(now); t7.setDate(t7.getDate() - 6);   return d >= t7; }
  if (range === 'this_year') return d.getFullYear() === now.getFullYear();
  return true;
}

function updateVenueFilter() {
  var sel = document.getElementById('filterVenue');
  var current = sel.value;
  var venues = [];
  allPicks.forEach(function(p) { if (venues.indexOf(p.venue) === -1) venues.push(p.venue); });
  venues.sort();
  sel.textContent = '';
  var allOpt = document.createElement('option'); allOpt.value = ''; allOpt.textContent = 'すべて'; sel.appendChild(allOpt);
  venues.forEach(function(v) {
    var opt = document.createElement('option'); opt.value = v; opt.textContent = venueDisplayName(v); sel.appendChild(opt);
  });
  if (current && venues.indexOf(current) !== -1) sel.value = current;
}

function buildPnlChart(picks) {
  var decided = picks.filter(function(p) { return p.is_hit !== null; });
  if (decided.length === 0) return null;
  var sorted = decided.slice().sort(function(a, b) {
    return a.date.localeCompare(b.date) || a.created_at.localeCompare(b.created_at);
  });
  var dateMap = {};
  var running = 0;
  sorted.forEach(function(p) {
    running += (p.payout - p.cost);
    dateMap[p.date] = running;
  });
  var dates = Object.keys(dateMap).sort();
  var values = dates.map(function(d) { return dateMap[d]; });

  var W = 640, H = 200, padL = 60, padR = 10, padT = 12, padB = 24;
  var plotW = W - padL - padR, plotH = H - padT - padB;
  var minV = Math.min(0, Math.min.apply(null, values));
  var maxV = Math.max(0, Math.max.apply(null, values));
  var range = maxV - minV || 1;

  function xPos(i) { return padL + (dates.length <= 1 ? plotW / 2 : (i / (dates.length - 1)) * plotW); }
  function yPos(v) { return padT + plotH - ((v - minV) / range) * plotH; }

  var svgParts = [];
  svgParts.push('<svg class="trend-chart" viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg">');
  var zeroY = yPos(0);
  svgParts.push('<line x1="' + padL + '" y1="' + zeroY + '" x2="' + (W - padR) + '" y2="' + zeroY + '" stroke="var(--line)" stroke-width="1" />');
  if (maxV !== 0) svgParts.push('<text x="' + (padL - 4) + '" y="' + (padT + 5) + '" font-size="12" fill="var(--line)" text-anchor="end">' + Math.round(maxV).toLocaleString() + '円</text>');
  if (minV !== 0) svgParts.push('<text x="' + (padL - 4) + '" y="' + (padT + plotH) + '" font-size="12" fill="var(--line)" text-anchor="end">' + Math.round(minV).toLocaleString() + '円</text>');
  svgParts.push('<text x="' + (padL - 4) + '" y="' + (zeroY + 4) + '" font-size="12" fill="var(--line)" text-anchor="end">0</text>');
  var pts = dates.map(function(d, i) { return xPos(i) + ',' + yPos(dateMap[d]); });
  if (pts.length > 1) svgParts.push('<polyline points="' + pts.join(' ') + '" fill="none" stroke="var(--navy)" stroke-width="2" stroke-linejoin="round" />');
  dates.forEach(function(d, i) {
    var v = dateMap[d];
    svgParts.push('<circle cx="' + xPos(i) + '" cy="' + yPos(v) + '" r="3" fill="' + (v >= 0 ? 'var(--navy)' : 'var(--minus)') + '" />');
  });
  svgParts.push('<text x="' + padL + '" y="' + (H - 6) + '" font-size="12" fill="var(--line)">' + dates[0] + '</text>');
  if (dates.length > 1) svgParts.push('<text x="' + (W - padR) + '" y="' + (H - 6) + '" font-size="12" fill="var(--line)" text-anchor="end">' + dates[dates.length - 1] + '</text>');
  svgParts.push('</svg>');
  var wrap = document.createElement('div');
  wrap.innerHTML = svgParts.join('');
  return wrap.firstChild;
}

function buildBetTypeChart(picks) {
  var decided = picks.filter(function(p) { return p.is_hit !== null; });
  if (decided.length === 0) return null;
  var byType = {};
  decided.forEach(function(p) {
    if (!byType[p.bet_type]) byType[p.bet_type] = { total: 0, hit: 0 };
    byType[p.bet_type].total++;
    if (p.is_hit === 1) byType[p.bet_type].hit++;
  });
  var types = Object.keys(byType).sort(function(a, b) {
    return (byType[b].hit / byType[b].total) - (byType[a].hit / byType[a].total);
  });
  if (types.length === 0) return null;

  var BAR_H = 22, GAP = 8, padL = 54, padR = 110, W = 640;
  var H = GAP + types.length * (BAR_H + GAP);
  var plotW = W - padL - padR;

  var svgParts = [];
  svgParts.push('<svg class="trend-chart" viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg">');
  types.forEach(function(type, i) {
    var y = GAP + i * (BAR_H + GAP);
    var d = byType[type];
    var rate = d.total > 0 ? d.hit / d.total : 0;
    var barW = Math.max(2, rate * plotW);
    var color = 'var(--navy)';
    svgParts.push('<rect x="' + padL + '" y="' + y + '" width="' + plotW + '" height="' + BAR_H + '" rx="4" fill="var(--bg)" />');
    svgParts.push('<rect x="' + padL + '" y="' + y + '" width="' + barW + '" height="' + BAR_H + '" rx="4" fill="' + color + '" />');
    svgParts.push('<text x="' + (padL - 6) + '" y="' + (y + BAR_H / 2 + 4) + '" font-size="12" fill="var(--line)" text-anchor="end">' + type + '</text>');
    svgParts.push('<text x="' + (padL + barW + 6) + '" y="' + (y + BAR_H / 2 + 4) + '" font-size="12" fill="var(--line)">' + Math.round(rate * 100) + '% (' + d.hit + '/' + d.total + '件)</text>');
  });
  svgParts.push('</svg>');
  var wrap = document.createElement('div');
  wrap.innerHTML = svgParts.join('');
  return wrap.firstChild;
}

function renderCharts(picks) {
  var el = document.getElementById('chartsArea');
  var decided = picks.filter(function(p) { return p.is_hit !== null; });
  if (decided.length === 0) {
    el.innerHTML = '<div style="color:var(--sub);font-size:13px;">確定済みの記録がないため、グラフを表示できません。</div>';
    return;
  }
  el.textContent = '';

  var t1 = document.createElement('div');
  t1.className = 'chart-section-title';
  t1.textContent = '累計損益の推移 (確定済みのみ、単位: 円)';
  el.appendChild(t1);
  var pnlChart = buildPnlChart(picks);
  if (pnlChart) el.appendChild(pnlChart);

  var t2 = document.createElement('div');
  t2.className = 'chart-section-title';
  t2.style.marginTop = '20px';
  t2.textContent = '賭式別 的中率 (確定済みのみ)';
  el.appendChild(t2);
  var betChart = buildBetTypeChart(picks);
  if (betChart) el.appendChild(betChart);
}

function renderPicksList() {
  var area          = document.getElementById('picksListArea');
  var filterBet     = document.getElementById('filterBetType').value;
  var filterHit     = document.getElementById('filterHit').value;
  var filterDate    = document.getElementById('filterDateRange').value;
  var filterVenueV  = document.getElementById('filterVenue').value;

  var filtered = allPicks.filter(function(p) {
    if (filterBet       && p.bet_type !== filterBet)          return false;
    if (filterHit === '1'    && p.is_hit !== 1)               return false;
    if (filterHit === '0'    && p.is_hit !== 0)               return false;
    if (filterHit === 'null' && p.is_hit !== null)            return false;
    if (filterDate      && !isInDateRange(p.date, filterDate)) return false;
    if (filterVenueV    && p.venue !== filterVenueV)          return false;
    return true;
  });

  if (filtered.length === 0) {
    area.innerHTML = '<div style="color:var(--sub);font-size:13px;padding:12px;">表示する記録がありません。</div>';
    return;
  }

  var wrap  = document.createElement('div');
  wrap.className = 'table-wrap';
  var table = document.createElement('table');
  table.className = 'picks-table';

  var thead = document.createElement('thead');
  var hrow  = document.createElement('tr');
  ['日付', '会場', 'R', '賭式', '組番', '購入額', '結果', '払戻額', ''].forEach(function(h) {
    var th = document.createElement('th');
    th.textContent = h;
    hrow.appendChild(th);
  });
  thead.appendChild(hrow);
  table.appendChild(thead);

  var tbody = document.createElement('tbody');
  filtered.forEach(function(p) {
    var tr = document.createElement('tr');

    var hitIcon, payoutText, payoutClass;
    if (p.is_hit === 1) {
      hitIcon    = '<span class="hit-icon" title="的中"><i class="fa-solid fa-circle-check" style="color:var(--gold)" aria-hidden="true"></i></span>';
      payoutText = p.payout.toLocaleString() + '円';
      payoutClass = 'payout-plus';
    } else if (p.is_hit === 0) {
      hitIcon    = '<span class="hit-icon" title="不的中"><i class="fa-solid fa-xmark" style="color:var(--sub)" aria-hidden="true"></i></span>';
      payoutText = '0円';
      payoutClass = 'payout-minus';
    } else {
      hitIcon    = '<span class="hit-icon" title="レース結果未入力"><i class="fa-regular fa-clock" style="color:var(--sub)" aria-hidden="true"></i></span>';
      payoutText = '-';
      payoutClass = 'payout-pending';
    }

    var cells = [
      formatDateJP(p.date),
      venueDisplayName(p.venue),
      p.race_no + 'R',
      p.bet_type,
      p.combo,
      p.cost.toLocaleString() + '円',
      hitIcon,
      payoutText
    ];
    cells.forEach(function(v, i) {
      var td = document.createElement('td');
      if (i === 6) { td.innerHTML = v; }
      else if (i === 7) { td.className = payoutClass; td.textContent = v; }
      else { td.textContent = v; }
      tr.appendChild(td);
    });

    var tdDel = document.createElement('td');
    var btnDel = document.createElement('button');
    btnDel.className = 'btn-delete';
    btnDel.textContent = '削除';
    btnDel.dataset.pickId = p.id;
    btnDel.addEventListener('click', function() { deletePick(Number(this.dataset.pickId)); });
    tdDel.appendChild(btnDel);
    tr.appendChild(tdDel);

    tbody.appendChild(tr);
  });
  table.appendChild(tbody);
  wrap.appendChild(table);

  area.textContent = '';
  area.appendChild(wrap);
}

async function deletePick(id) {
  if (!confirm('この買い目を削除しますか？\nこの操作は元に戻せません。')) return;
  try {
    var res = await fetch('delete_user_pick.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Teiou-Request': '1' },
      body: JSON.stringify({ id: id })
    });
    var data = await res.json();
    if (!res.ok) throw new Error(data.message || '削除に失敗しました');
    loadPicks();
  } catch (e) {
    var listArea = document.getElementById('picksListArea');
    var errDiv = document.createElement('div');
    errDiv.className = 'error-msg';
    errDiv.style.marginBottom = '8px';
    errDiv.textContent = '削除エラー: ' + e.message;
    listArea.insertBefore(errDiv, listArea.firstChild);
  }
}

document.getElementById('filterBetType').addEventListener('change', renderPicksList);
document.getElementById('filterHit').addEventListener('change', renderPicksList);
document.getElementById('filterDateRange').addEventListener('change', renderPicksList);
document.getElementById('filterVenue').addEventListener('change', renderPicksList);

// 初期ロード
loadPicks();

<?php endif; ?>
</script>
</body>
</html>
