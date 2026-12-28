<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - 予想</title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }

/* 左：戻るボタン ＆ レース場情報エリア */
.header-left { display: flex; align-items: center; gap: 20px; margin-bottom: 12px; }
.back-btn { color: var(--navy); text-decoration: none; font-size: 20px; line-height: 1; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; flex-shrink: 0; }
.back-btn:hover { background: var(--navy-weak); }

.header-venue-info { display: flex; flex-direction: column; }
.header-venue-row { display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
.header-page-title { font-size: 18px; font-weight: 700; color: var(--ink); }
.gh-badge { font-size: 12px; font-weight: 700; padding: 2px 8px; border-radius: 4px; text-transform: uppercase; }
.header-main-date { font-size: 14px; color: var(--sub); font-weight: 700; font-variant-numeric: tabular-nums; }

/* グレード badge カラーマスタ */
.grade-sg { background: var(--gold-weak); color: var(--gold); }
.grade-g1 { background: var(--navy); color: var(--surface); }
.grade-g2 { background: var(--navy-weak); color: var(--navy); }
.grade-g3 { background: var(--navy-weak); color: var(--navy); }
.grade-ippan { background: var(--bg); color: var(--sub); }

/* --- R数クイックナビ --- */
.race-nav-sticky {
  position: sticky;
  top: 0;
  background: var(--surface);
  z-index: 900;
  border-bottom: 2px solid var(--navy);
  border-radius: 8px 8px 0 0;
  padding: 8px 12px;
  overflow-x: auto;
  white-space: nowrap;
  display: flex;
  gap: 6px;
  margin-bottom: 12px;
}
.race-nav-sticky::-webkit-scrollbar { display: none; }

.race-nav-btn {
  background: var(--bg);
  border: 1px solid var(--line);
  color: var(--navy);
  font-weight: 800;
  padding: 6px 14px;
  border-radius: 4px;
  font-size: 13px;
  cursor: pointer;
  min-width: 52px;
  text-align: center;
  transition: all 0.15s ease;
  text-decoration: none;
  display: inline-block;
}
.race-nav-btn:hover { background: var(--navy); color: var(--surface); border-color: var(--navy); }
.race-nav-btn.active { background: var(--navy); color: var(--surface); border-color: var(--navy); }

.container { max-width: 800px; margin: 0 auto; padding: 20px 16px; }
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
.stats-tabs { display: flex; gap: 4px; margin-bottom: 8px; padding: 4px; background: var(--line); border-radius: 4px; }
.stats-tab { flex: 1; padding: 8px 4px; border: none; border-radius: 4px; background: transparent; font-size: 12px; font-weight: 600; color: var(--sub); cursor: pointer; text-align: center; transition: all 0.15s; }
.stats-tab:hover { color: var(--sub); background: var(--line); }
.stats-tab.active { background: var(--navy); color: var(--surface); }

.pred-table-header { display: flex; align-items: center; padding: 8px 12px; background: var(--bg); border: 1px solid var(--line); border-radius: 8px 8px 0 0; gap: 8px; font-size: 12px; font-weight: 700; color: var(--sub); }
.th-waku { width: 28px; flex-shrink: 0; text-align: center; }
.th-name { width: 90px; flex-shrink: 0; }
.th-score { width: 50px; flex-shrink: 0; text-align: center; }
.th-breakdown { width: 100px; flex-grow: 1; min-width: 80px; }
.th-rates { display: flex; gap: 4px; flex-shrink: 0; }
.th-rates > div { width: 60px; text-align: center; }
.th-top3 { color: var(--navy); }

.pred-card { background: var(--surface); border-left: 1px solid var(--line); border-right: 1px solid var(--line); border-bottom: 1px solid var(--line); }
.pred-card:last-child { border-radius: 0 0 8px 8px; }
.pred-card.rank-1 { border-left: 3px solid var(--gold); }
.pred-card.rank-2 { border-left: 3px solid var(--line); }
.pred-card.rank-3 { border-left: 3px solid var(--gold); }

.pred-row { display: flex; align-items: center; padding: 10px 12px; gap: 8px; cursor: pointer; transition: background 0.1s; }
.pred-row:hover { background: var(--bg); }

.waku { width: 28px; height: 28px; border-radius: 4px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 13px; flex-shrink: 0; }
.waku-1 { background: var(--lane1); color: var(--ink); border: 1px solid var(--ink); }
.waku-2 { background: var(--lane2); color: var(--surface); }
.waku-3 { background: var(--lane3); color: var(--surface); }
.waku-4 { background: var(--lane4); color: var(--surface); }
.waku-5 { background: var(--lane5); color: var(--lane2); }
.waku-6 { background: var(--lane6); color: var(--surface); }

.pred-name-area { width: 90px; flex-shrink: 0; }
.pred-player-name { font-size: 13px; font-weight: 600; color: var(--ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pred-player-sub { display: flex; align-items: center; gap: 4px; margin-top: 2px; }
.pred-player-grade { font-size: 12px; font-weight: 700; padding: 1px 5px; border-radius: 4px; }
.pg-A1 { background: var(--gold-weak); color: var(--gold); }
.pg-A2 { background: var(--navy-weak); color: var(--navy); }
.pg-B1 { background: var(--bg); color: var(--sub); }
.pg-B2 { background: var(--bg); color: var(--sub); }

.pred-score-total { width: 50px; flex-shrink: 0; text-align: center; font-size: 15px; font-weight: 700; color: var(--navy); }

.score-stack-wrap { width: 100px; flex-grow: 1; min-width: 80px; display: flex; align-items: center; gap: 6px; }
.score-stack { flex: 1; display: flex; height: 14px; border-radius: 4px; overflow: hidden; background: var(--line); }
.seg { height: 100%; }
.seg-ability { background: var(--navy); }
.seg-course { background: var(--navy); }
.seg-daily { background: var(--gold); }
.seg-weather { background: var(--navy); }
.accordion-chevron { font-size: 12px; color: var(--sub); flex-shrink: 0; transition: color 0.15s; }
.pred-row:hover .accordion-chevron { color: var(--sub); }

.pred-rates { display: flex; gap: 4px; flex-shrink: 0; }
.pred-rate-box { width: 60px; text-align: center; padding: 4px 2px; border-radius: 4px; background: var(--bg); }
.pred-rate-box.top3 { background: var(--navy-weak); }
.pred-rate-pct { font-size: 14px; font-weight: 700; color: var(--ink); line-height: 1.2; }
.pred-rate-box.top3 .pred-rate-pct { color: var(--navy); }
.pred-rate-count { font-size: 12px; color: var(--sub); margin-top: 1px; white-space: nowrap; }
/* 各数字の見出し。PC は表の見出し行があるので出さず、スマホ(見出し行を隠す幅)だけ出す */
.pred-rate-label { display: none; font-size: 12px; color: var(--sub); line-height: 1.2; margin-bottom: 2px; }
/* 未ログイン・無料会員: 1着確率とバーの列を出さない(鍵は一覧の上に1回だけ) */
.pred-table-header.locked .th-score, .pred-table-header.locked .th-breakdown { display: none; }
.pred-table-header.locked .th-rates, .pred-row.locked .pred-rates { margin-left: auto; }
.pred-row.locked { cursor: default; }
.pred-lock-note { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 13px; color: var(--ink); background: var(--bg); border: 1px solid var(--line); border-radius: 4px; padding: 10px 12px; margin: 8px 0; }
.pred-lock-note i { color: var(--sub); }
.pred-lock-note span { flex: 1; min-width: 12em; }
.pred-lock-note a { color: var(--navy); font-weight: 700; }

.pred-detail { padding: 0 16px 14px 16px; background: var(--bg); border-top: 1px dashed var(--line); }
.score-detail-row { display: flex; align-items: center; gap: 10px; padding: 7px 0; }
.score-detail-row + .score-detail-row { border-top: 1px solid var(--line); }
.score-detail-label { width: 72px; flex-shrink: 0; font-size: 12px; font-weight: 600; color: var(--sub); }
.score-detail-bar-wrap { flex: 1; min-width: 0; }
.score-detail-bar-track { height: 12px; background: var(--line); border-radius: 4px; overflow: hidden; }
.score-detail-bar-fill { height: 100%; border-radius: 4px; transition: width 0.3s ease; }
.fill-ability { background: var(--navy); }
.fill-course { background: var(--navy); }
.fill-daily { background: var(--gold); }
.fill-weather { background: var(--navy); }
.score-detail-value { width: 90px; flex-shrink: 0; font-size: 12px; color: var(--sub); text-align: right; font-variant-numeric: tabular-nums; }

.score-legend { display: flex; gap: 12px; padding: 10px 16px; flex-wrap: wrap; }
.legend-item { display: flex; align-items: center; gap: 4px; font-size: 12px; color: var(--sub); }
.legend-dot { width: 10px; height: 10px; border-radius: 4px; }

.bottom-actions { display: flex; gap: 6px; margin-top: 16px; }
.bottom-btn { flex: 1; }

.pikaichi-bar { margin-bottom: 10px; }
.pikaichi-toggle { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border: 1px solid var(--line); border-radius: 4px; background: var(--surface); font-size: 13px; font-weight: 700; color: var(--sub); cursor: pointer; transition: all 0.15s; }
.pikaichi-toggle:hover { border-color: var(--gold); color: var(--gold); }
.pikaichi-toggle.active { background: var(--gold-weak); border-color: var(--gold); color: var(--gold); }

/* ─── 戦略セクション（strategy.phpから移植） ───────────── */
.note-box { background: var(--navy-weak); border: 1px solid var(--line); border-radius: 4px; padding: 10px 14px; margin-bottom: 14px; font-size: 12px; color: var(--navy); line-height: 1.5; }
.strat-section { background: var(--surface); border: 1px solid var(--line); border-radius: 8px; margin-bottom: 14px; overflow: hidden; }
.strat-hdr { display: flex; align-items: center; padding: 13px 14px; gap: 10px; cursor: pointer; transition: background 0.1s; }
.strat-hdr:hover { background: var(--bg); }
.strat-bar { width: 4px; min-height: 38px; border-radius: 4px; flex-shrink: 0; align-self: stretch; }
.strat-name-wrap { flex: 1; min-width: 0; }
.strat-name { font-size: 15px; font-weight: 800; }
.strat-desc { font-size: 12px; color: var(--sub); margin-top: 2px; }
.strat-stats-name { flex: 0 0 100%; font-size: 12px; color: var(--sub); text-align: right; white-space: nowrap; }
.strat-stats-wrap { display: flex; flex-wrap: wrap; justify-content: flex-end; width: 126px; row-gap: 2px; column-gap: 14px; flex-shrink: 0; }
.strat-stat { text-align: center; }
.strat-stat-lbl { font-size: 12px; color: var(--sub); font-weight: 700; letter-spacing: 0.04em; display: block; }
.strat-stat-val { font-size: 14px; font-weight: 900; display: block; font-variant-numeric: tabular-nums; line-height: 1.2; }
.strat-stat-val.pos { color: var(--ink); }
.strat-stat-val.neg { color: var(--minus); }
.strat-stat-val.neu { color: var(--navy); }
.strat-stat-val.dim { color: var(--sub); }
.strat-toggle { border: 1px solid var(--line); border-radius: 4px; background: var(--surface); font-size: 12px; color: var(--sub); padding: 5px 8px; cursor: pointer; white-space: nowrap; flex-shrink: 0; line-height: 1; }
.strat-toggle:hover { border-color: var(--line); }
.strat-body { border-top: 1px solid var(--line); }
.strat-empty { padding: 20px 16px; text-align: center; color: var(--sub); font-size: 13px; }

.result-banner { padding: 11px 16px 9px; border-bottom: 1px solid rgba(0,0,0,0.07); }
.banner-hit { background: var(--minus-weak); }
.banner-miss { background: var(--bg); }
.banner-label { font-size: 12px; font-weight: 700; letter-spacing: 0.06em; margin-bottom: 5px; }
.banner-hit .banner-label { color: var(--gold); }
.banner-miss .banner-label { color: var(--sub); }
.banner-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.banner-title { font-size: 18px; font-weight: 900; }
.banner-hit .banner-title { color: var(--gold); }
.banner-miss .banner-title { color: var(--sub); }
.banner-combo-row { display: flex; align-items: center; gap: 3px; }
.banner-odds-txt { font-size: 13px; font-weight: 700; color: var(--gold); }
.banner-payout-txt { font-size: 13px; font-weight: 700; color: var(--gold); }
.banner-win-payout { font-size: 12px; color: var(--sub); margin-left: 2px; }

.filter-bar { display: flex; gap: 6px; padding: 7px 12px; background: var(--bg); border-bottom: 1px solid var(--line); flex-wrap: wrap; align-items: center; }
.filter-group { display: flex; align-items: center; gap: 3px; }
.filter-pos-lbl { font-size: 12px; font-weight: 700; color: var(--sub); margin-right: 2px; white-space: nowrap; }
.filter-btn { width: 44px; height: 44px; border-radius: 4px; border: 1px solid var(--line); background: var(--bg); color: var(--sub); font-size: 12px; font-weight: 800; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; padding: 0; flex-shrink: 0; }
.filter-btn:hover { border-color: var(--line); }
.filter-divider { width: 1px; height: 18px; background: var(--line); margin: 0 2px; flex-shrink: 0; }

.ct-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
.ct-table { min-width: 360px; width: 100%; }
.ct-hdr { display: flex; padding: 5px 16px; background: var(--bg); gap: 4px; border-bottom: 1px solid var(--line); }
.ct-row { display: flex; padding: 7px 16px; border-bottom: 1px solid var(--line); gap: 4px; align-items: center; }
.ct-row:last-child { border-bottom: none; }
.ct-row.ct-hl { background: var(--gold-weak); }
.ct-row.ct-hit { background: var(--gold-weak); border-left: 3px solid var(--gold); padding-left: 13px; }
.ct-col-combo  { flex: 1; min-width: 108px; display: flex; align-items: center; gap: 3px; }
.ct-col-odds   { width: 78px; text-align: right; flex-shrink: 0; }
.ct-col-cost   { width: 50px; text-align: right; flex-shrink: 0; }
.ct-col-payout { width: 74px; text-align: right; flex-shrink: 0; }
.ct-col-rate   { width: 52px; text-align: right; flex-shrink: 0; }
.ct-th { font-size: 12px; font-weight: 700; color: var(--sub); }
.ct-sep { font-size: 12px; color: var(--sub); }
.ct-waku { width: 22px; height: 22px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; flex-shrink: 0; }
.ct-odds-val { font-size: 13px; font-weight: 700; color: var(--navy); font-variant-numeric: tabular-nums; }
.ct-odds-val.ct-max { color: var(--gold); }
.ct-odds-none { font-size: 13px; color: var(--sub); }
.ct-icon { font-size: 12px; margin-left: 1px; color: var(--gold); }
.ct-cost-val { font-size: 12px; color: var(--sub); }
.ct-payout-val { font-size: 12px; font-weight: 600; color: var(--ink); font-variant-numeric: tabular-nums; }
.ct-rate-val { font-size: 12px; color: var(--sub); font-variant-numeric: tabular-nums; }
.ct-hit-mark { font-size: 13px; margin-right: 2px; color: var(--gold); }
/* 締切後に作られた買い目(成績対象外)。結果と一致しても「的中」の色・印にしない */
.banner-uncounted { background: var(--bg); border: 1px dashed var(--line); }
.banner-uncounted .banner-label { color: var(--sub); font-weight: 700; }
.banner-uncounted .banner-title { color: var(--sub); font-size: 14px; }
.banner-uncounted .banner-note { font-size: 12px; color: var(--sub); margin-top: 4px; }
.ct-row.ct-matched { background: var(--bg); border-left: 3px dashed var(--line); padding-left: 13px; }
.ct-matched-mark { font-size: 12px; color: var(--sub); border: 1px solid var(--line); border-radius: 4px; padding: 0 3px; margin-right: 4px; }
.ct-pika-mark { font-size: 13px; margin-right: 2px; color: var(--gold); }

.show-all-btn { display: block; width: 100%; padding: 11px 16px; border: none; border-top: 1px solid var(--line); background: var(--bg); font-size: 13px; font-weight: 600; color: var(--navy); cursor: pointer; text-align: center; }
.show-all-btn:hover { background: var(--navy-weak); }

/* ブレークポイントはmax-widthの降順(900→600)で記述し、
   幅が狭くなるほど後段のルールが優先されるようにする */
@media (max-width: 900px) {
  .header-left { gap: 12px; }
  .header-page-title { font-size: 16px; }
  .header-main-date { font-size: 12px; }
}

@media (max-width: 600px) {
  .header-venue-info { flex-direction: row; align-items: center; gap: 8px; }
  .race-nav-btn { min-width: 44px; padding: 6px 10px; font-size: 12px; }
  .race-bar { flex-direction: column; align-items: flex-start; }
  .race-bar-right { width: 100%; }
  .nav-btn { flex: 1; text-align: center; }
  .stats-tab { font-size: 12px; padding: 7px 2px; }
  .pred-table-header { display: none; }
  .pred-row { flex-wrap: wrap; padding: 10px 10px; gap: 6px; }
  .pred-name-area { width: auto; flex: 1; min-width: 0; }
  .pred-score-total { width: auto; font-size: 14px; }
  .score-stack-wrap { width: 100%; order: 10; }
  .score-stack { height: 12px; }
  .pred-rates { width: 100%; order: 11; }
  .pred-rate-box { flex: 1; width: auto; }
  .pred-rate-pct { font-size: 13px; }
  .pred-rate-label { display: block; }
  .waku { width: 24px; height: 24px; font-size: 12px; }
  .pred-detail { padding: 0 10px 10px 10px; }
  .score-detail-label { width: 60px; font-size: 12px; }
  .score-detail-value { width: 80px; font-size: 12px; }
  .strat-stats-wrap { gap: 10px; }
  .strat-stat-val { font-size: 13px; }
  .ct-col-cost { display: none; }
  .filter-bar { gap: 5px; padding: 6px 10px; }
}

/* ─── Premium スコア内訳 ─── */
.bk-section { margin-top: 10px; border-top: 1px dashed var(--line); padding-top: 8px; }
.bk-lock { background: var(--gold-weak); border: 1px solid var(--line); border-radius: 4px; padding: 8px 12px; text-align: center; font-size: 12px; color: var(--gold); }
.bk-lock a { color: var(--gold); font-weight: 700; text-decoration: none; }
.bk-title { font-size: 12px; font-weight: 700; color: var(--sub); margin-bottom: 6px; display: flex; align-items: center; gap: 5px; }
.bk-badge { background: var(--gold); color: var(--surface); font-size: 12px; font-weight: 700; padding: 1px 5px; border-radius: 4px; vertical-align: middle; }
.bk-group-title { font-size: 12px; font-weight: 700; color: var(--sub); letter-spacing: 0.04em; margin: 7px 0 3px; border-left: 2px solid var(--line); padding-left: 5px; }
.bk-row { display: flex; align-items: center; gap: 6px; padding: 2px 0; font-size: 12px; color: var(--ink); }
.bk-label { width: 116px; flex-shrink: 0; color: var(--sub); }
.bk-value { font-weight: 700; color: var(--ink); font-variant-numeric: tabular-nums; }
.bk-sub { color: var(--sub); font-size: 12px; }
.bk-chip { background: var(--navy-weak); color: var(--navy); border-radius: 4px; padding: 1px 7px; font-size: 12px; font-weight: 700; font-variant-numeric: tabular-nums; }

/* ─── 戦略比較ビュー ─── */
.comp-wrap { background:var(--surface); border:1px solid var(--line); border-radius:8px; margin-top:14px; overflow:hidden; }
.comp-hdr { padding:12px 16px; border-bottom:1px solid var(--line); display:flex; align-items:center; gap:10px; }
.comp-hdr-text { flex:1; min-width:0; }
.comp-hdr-title { font-size:14px; font-weight:800; color:var(--ink); }
.comp-hdr-desc { font-size:12px; color:var(--sub); margin-top:2px; }
.comp-prem-badge { background:var(--gold); color:var(--surface); font-size:12px; font-weight:700; padding:2px 6px; border-radius:4px; }
.comp-lock { padding:32px 16px; text-align:center; }
.comp-lock-msg { font-size:13px; color:var(--sub); margin-bottom:12px; }
.comp-lock-btn { display:inline-block; padding:9px 22px; border-radius:4px; background:var(--gold); color:var(--surface); font-size:13px; font-weight:700; text-decoration:none; }
.comp-lock-btn:hover { background:var(--gold); }
.comp-grid { display:grid; grid-template-columns:repeat(4,1fr); gap:6px; padding:10px; }
.comp-col { border:1px solid var(--line); border-radius:8px; overflow:hidden; min-width:0; }
.comp-col-hdr { padding:7px 8px; text-align:center; color:var(--surface); }
.comp-col-name { font-size:12px; font-weight:800; }
.comp-col-sub { font-size:12px; opacity:0.9; display:block; margin-top:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.comp-row { display:flex; align-items:center; justify-content:space-between; padding:4px 6px; border-top:1px solid var(--line); gap:3px; }
.comp-row-hl4 { background:var(--gold-weak); }
.comp-row-hl3 { background:var(--navy-weak); }
.comp-row-hit { background:var(--gold-weak); }
.comp-waku-grp { display:flex; align-items:center; gap:1px; }
.comp-right { display:flex; align-items:center; gap:2px; flex-shrink:0; }
.comp-ov { font-size:12px; font-weight:700; padding:1px 3px; border-radius:4px; }
.comp-ov4 { background:var(--gold-weak); color:var(--gold); }
.comp-ov3 { background:var(--navy-weak); color:var(--navy); }
.comp-ov2 { background:var(--line); color:var(--sub); }
.comp-odds-sm { font-size:12px; font-weight:700; color:var(--navy); font-variant-numeric:tabular-nums; }
.comp-more { padding:3px 8px; font-size:12px; color:var(--sub); text-align:center; border-top:1px solid var(--line); }
.comp-consensus { padding:10px 12px; border-top:1px solid var(--line); background:var(--bg); }
.comp-con-title { font-size:12px; font-weight:700; color:var(--sub); margin-bottom:6px; }
.comp-con-row { display:flex; align-items:center; gap:8px; padding:4px 0; border-bottom:1px dashed var(--line); }
.comp-con-row:last-child { border-bottom:none; }
.comp-cnt { font-size:12px; font-weight:800; padding:2px 7px; border-radius:4px; flex-shrink:0; }
.comp-cnt4 { background:var(--gold); color:var(--surface); }
.comp-cnt3 { background:var(--navy); color:var(--surface); }
.comp-cnt2 { background:var(--line); color:var(--sub); }
.comp-con-combo { display:flex; align-items:center; gap:2px; flex:1; }
.comp-con-odds { font-size:12px; font-weight:700; color:var(--navy); font-variant-numeric:tabular-nums; flex-shrink:0; }
@media (max-width:600px) { .comp-grid { grid-template-columns:repeat(2,1fr); } .comp-col-sub { display:none; } }
</style>
<script src="venue-display.js?v=<?= filemtime(__DIR__ . '/venue-display.js') ?>"></script>
<script src="strategy-colors.js?v=<?php echo (int)@filemtime(__DIR__ . '/strategy-colors.js'); ?>"></script>
<script src="prediction-factors.js?v=<?php echo (int)@filemtime(__DIR__ . '/prediction-factors.js'); ?>"></script>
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
    <a class="back-btn" id="backBtn" href="races.php">&larr;</a>
    <div class="header-venue-info">
      <div class="header-venue-row">
        <h1 id="pageTitle" class="header-page-title"></h1>
        <span id="pageBadge" style="display: none;"></span>
      </div>
      <div class="header-main-date" id="pageDate">--/-- (-)</div>
    </div>
  </div>

  <div id="raceTopNav" class="race-nav-sticky" style="display: none;"></div>

  <div class="race-bar" id="raceBar" style="display:none">
    <div class="race-bar-left">
      <div class="race-no-lg" id="raceNoLg"></div>
      <div class="race-bar-detail" id="raceBarDetail"></div>
    </div>
    <div class="race-bar-right">
      <a class="nav-btn" id="btnPrev"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> 前R</a>
      <a class="nav-btn" id="btnNext">次R <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
    </div>
  </div>

  <div id="predictSection">
    <div class="stats-tabs" id="statsTabs" style="display:none">
      <button class="stats-tab active" data-tab="recent10">直近10走</button>
      <button class="stats-tab" data-tab="recent6m">直近6ヶ月</button>
      <button class="stats-tab" data-tab="local">当地</button>
      <button class="stats-tab" data-tab="current_period">今期</button>
    </div>

    <div class="pred-table-header">
      <div class="th-waku">枠</div>
      <div class="th-name">レーサー</div>
      <div class="th-score">1着確率</div>
      <div class="th-breakdown"></div>
      <div class="th-rates">
        <div class="th-top3">3連対率</div>
        <div>1着率</div>
        <div>2着率</div>
        <div>3着率</div>
      </div>
    </div>

    <div id="predList">
      <div class="loading"><div class="loading-spinner"></div>予想データを取得中...</div>
    </div>

    <div id="aiExplainSection" style="display:none; background:var(--surface); border:1px solid var(--line); border-radius:8px; margin-top:16px; overflow:hidden;">
      <h3 style="font-size:14px; font-weight:700; color:var(--ink); padding:14px 16px; border-bottom:1px solid var(--line); margin:0;">&#35299;&#35500;</h3>
      <div id="aiExplainBody" style="padding:14px 16px; font-size:13px; line-height:1.7; color:var(--ink);">&#35299;&#35500;&#12434;&#29983;&#25104;&#20013;...</div>
      <p style="padding:0 16px 12px; margin:0; font-size:12px; color:var(--sub);">解説文は生成AIで作成しています。数値は予想ページの表と同じものです。</p>
    </div>

  </div>

  <div id="strategySection">
    <div class="note-box">各戦略の全期間実績と今レースの買い目を表示します。</div>
    <div class="pikaichi-bar" id="pikaichiBar" style="display:none">
      <button class="pikaichi-toggle" id="pikaichiToggle"><i class="fa-solid fa-star" style="color:var(--gold)" aria-hidden="true"></i> ピカイチのみを表示</button>
    </div>
    <div id="strategyArea">
      <div class="loading"><div class="loading-spinner"></div>データを取得中...</div>
    </div>
  </div>

  <div id="comparisonSection" style="display:none;"></div>

  <div class="bottom-actions" id="bottomActions" style="display:none">
    <a class="nav-btn bottom-btn" id="btnRacelist">出走表</a>
    <a class="nav-btn bottom-btn" id="btnPredict">直前情報</a>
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
var WAKU_STYLES = { 1:'background:var(--lane1);color:var(--ink);border:1px solid var(--ink)', 2:'background:var(--lane2);color:var(--surface)', 3:'background:var(--lane3);color:var(--surface)', 4:'background:var(--lane4);color:var(--surface)', 5:'background:var(--lane5);color:var(--lane2)', 6:'background:var(--lane6);color:var(--surface)' };
var vg = VENUE_GRADES[venue] || '';

// [戻るボタン] パターンB: venue+date を付けてレース一覧へ戻す
var backBtnEl = document.getElementById('backBtn');
if (backBtnEl) {
  backBtnEl.href = 'races.php?venue=' + encodeURIComponent(venue) + '&date=' + date;
}

function fmtDate(ds) { var d = new Date(ds + 'T00:00:00'); var w = ['日','月','火','水','木','金','土']; return (d.getMonth()+1) + '/' + d.getDate() + ' (' + w[d.getDay()] + ')'; }
function formatName(n) { return n.replace(/[\s　]+/g, ' ').trim(); }

document.getElementById('pageTitle').textContent = venueDisplayName(venue) + ' ' + raceNo + 'R 予想';
document.title = '艇王 - ' + venueDisplayName(venue) + ' ' + raceNo + 'R 予想';
var badge = document.getElementById('pageBadge');
badge.textContent = vg;
badge.className = 'gh-badge ' + (GRADE_CLASSES[vg] || 'grade-ippan');
if (!vg) badge.style.display = 'none';  // グレード未取込み
badge.style.display = 'inline-block';
document.getElementById('pageDate').textContent = fmtDate(date);

var baseQ = 'venue=' + encodeURIComponent(venue) + '&date=' + date;
document.getElementById('btnRacelist').href = 'racelist.php?' + baseQ + '&race_no=' + raceNo;
document.getElementById('btnPredict').href = 'predict.php?' + baseQ + '&race_no=' + raceNo;

var prevNo = raceNo > 1 ? raceNo - 1 : 1;
var nextNo = raceNo < 12 ? raceNo + 1 : 12;
document.getElementById('btnPrev').href = 'ai-predict.php?' + baseQ + '&race_no=' + prevNo;
document.getElementById('btnNext').href = 'ai-predict.php?' + baseQ + '&race_no=' + nextNo;
if (raceNo <= 1) document.getElementById('btnPrev').style.visibility = 'hidden';
if (raceNo >= 12) document.getElementById('btnNext').style.visibility = 'hidden';

var raceNav = document.getElementById('raceTopNav');
raceNav.style.display = 'flex';
for (var rn = 1; rn <= 12; rn++) {
  var navBtn = document.createElement('a');
  navBtn.className = 'race-nav-btn' + (rn === raceNo ? ' active' : '');
  navBtn.href = 'ai-predict.php?' + baseQ + '&race_no=' + rn;
  navBtn.textContent = rn + 'R';
  raceNav.appendChild(navBtn);
}

var rateRefs = {};
var renderedPlayers = [];
var personalExplainCache = null;
var personalExplainLoading = false;
var personalExplainRefs = {};
var currentRaceId = null;
var userPlan = 'free';
var canViewDetails = false;   // get_prediction.php の can_view_details(Standard 以上)
var topScoreValue = 0;

var topScoreLane = null;
var pikaichiOnly = false;
var stratApplyFns = [];

function isPikaichiCombo(combo) {
  if (topScoreLane == null) return false;
  return Number(combo.split('-')[0]) === topScoreLane;
}

function buildResults(predictions) {
  var results = [];
  for (var i = 0; i < predictions.length; i++) {
    var p = predictions[i];
    results.push({
      player_id: p.player_id,
      lane: Number(p.lane),
      name: p.name,
      grade: p.grade,
      score: p.score_total,              // 1着確率(%)。Free・未ログインは null(API が返さない)
      predicted_rank: Number(p.predicted_rank) || 99,
      exhibit_time: p.exhibit_time,
      start_timing: p.start_timing,
      motor_2rate: p.motor_2rate,
      factors: p.factors || null         // 予想の根拠(Standard 以上)
    });
  }
  // 予測順位の順(予測順位は全員に公開。plan_access.php)
  results.sort(function(a, b) { return a.predicted_rank - b.predicted_rank; });
  return results;
}

function renderBreakdownSection(r) {
  var section = document.createElement('div');
  section.className = 'bk-section';
  if (!canViewDetails) {
    section.appendChild(renderFactorsLock());
    return section;
  }
  section.appendChild(renderPredictionFactors(r.factors));
  return section;
}

function renderPredCard(r, rank) {
  var card = document.createElement('div');
  card.className = 'pred-card' + (rank <= 3 ? ' rank-' + rank : '');

  var row = document.createElement('div');
  row.className = 'pred-row';

  var waku = document.createElement('div');
  waku.className = 'waku waku-' + r.lane;
  waku.textContent = r.lane;

  var nameArea = document.createElement('div');
  nameArea.className = 'pred-name-area';
  var nm = document.createElement('div');
  nm.className = 'pred-player-name';
  nm.textContent = formatName(r.name);
  var sub = document.createElement('div');
  sub.className = 'pred-player-sub';
  var gr = document.createElement('span');
  gr.className = 'pred-player-grade pg-' + (r.grade || '').replace(/\s/g, '');
  gr.textContent = r.grade || '';
  sub.appendChild(gr);
  nameArea.appendChild(nm);
  nameArea.appendChild(sub);

  // 未ログイン・無料会員は1着確率が null。鍵・空のバー・開閉は出さない(一覧の上に1回だけ案内する)
  var locked = (r.score == null);
  if (locked) row.className += ' locked';

  var scoreEl = document.createElement('div');
  scoreEl.className = 'pred-score-total';
  // 1着確率(%)。Free・未ログインは鍵(予測順位はカードの並びで公開)
  if (r.score != null) scoreEl.textContent = Number(r.score).toFixed(1) + '%'; else scoreEl.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i>';

  var stackWrap = document.createElement('div');
  stackWrap.className = 'score-stack-wrap';
  var stack = document.createElement('div');
  stack.className = 'score-stack';
  // 1着確率のバー(レース内で最も高い艇を100%として表示)
  if (r.score != null && topScoreValue > 0) {
    var seg = document.createElement('div');
    seg.className = 'seg seg-ability';
    seg.style.width = Math.min(100, Number(r.score) / topScoreValue * 100) + '%';
    stack.appendChild(seg);
  }
  stackWrap.appendChild(stack);
  var chevron = document.createElement('div');
  chevron.className = 'accordion-chevron';
  chevron.innerHTML = '<i class="fa-solid fa-chevron-down" aria-hidden="true"></i>';
  stackWrap.appendChild(chevron);

  var rates = document.createElement('div');
  rates.className = 'pred-rates';
  var rateKeys = ['top3', 'r1', 'r2', 'r3'];
  var rateLabels = ['3連対率', '1着率', '2着率', '3着率'];
  var refs = {};
  for (var b = 0; b < rateKeys.length; b++) {
    var box = document.createElement('div');
    box.className = 'pred-rate-box' + (b === 0 ? ' top3' : '');
    var lbl = document.createElement('div');
    lbl.className = 'pred-rate-label';
    lbl.textContent = rateLabels[b];
    box.appendChild(lbl);
    var pctEl = document.createElement('div');
    pctEl.className = 'pred-rate-pct';
    pctEl.textContent = '-';
    var cntEl = document.createElement('div');
    cntEl.className = 'pred-rate-count';
    cntEl.textContent = '';
    box.appendChild(pctEl);
    box.appendChild(cntEl);
    rates.appendChild(box);
    refs[rateKeys[b] + 'Pct'] = pctEl;
    refs[rateKeys[b] + 'Count'] = cntEl;
  }
  rateRefs[r.player_id] = refs;

  row.appendChild(waku);
  row.appendChild(nameArea);
  if (!locked) {
    row.appendChild(scoreEl);
    row.appendChild(stackWrap);
  }
  row.appendChild(rates);
  if (locked) {
    card.appendChild(row);
    return card;
  }

  var detail = document.createElement('div');
  detail.className = 'pred-detail';
  detail.style.display = 'none';

  detail.appendChild(renderBreakdownSection(r));

  var personalBox = document.createElement('div');
  personalBox.style.cssText = 'background:var(--bg);border-radius:4px;padding:8px;margin-top:8px;font-size:12px;line-height:1.6;color:var(--sub);display:none';
  detail.appendChild(personalBox);
  personalExplainRefs[r.player_id] = personalBox;

  row.onclick = function() {
    if (detail.style.display === 'none') {
      detail.style.display = 'block';
      chevron.innerHTML = '<i class="fa-solid fa-chevron-up" aria-hidden="true"></i>';
      loadPersonalExplain(r.player_id);
    } else {
      detail.style.display = 'none';
      chevron.innerHTML = '<i class="fa-solid fa-chevron-down" aria-hidden="true"></i>';
    }
  };

  card.appendChild(row);
  card.appendChild(detail);
  return card;
}

function updateRateDisplay(playerId, data) {
  var refs = rateRefs[playerId];
  if (!refs) return;
  if (!data || data.error || !data.total) {
    refs.top3Pct.textContent = '-';
    refs.top3Count.textContent = '';
    refs.r1Pct.textContent = '-';
    refs.r1Count.textContent = '';
    refs.r2Pct.textContent = '-';
    refs.r2Count.textContent = '';
    refs.r3Pct.textContent = '-';
    refs.r3Count.textContent = '';
    return;
  }
  var t = data.total;
  var r123 = data.rank1 + data.rank2 + data.rank3;
  refs.top3Pct.textContent = Number(data.rate123).toFixed(1) + '%';
  refs.top3Count.textContent = '(' + r123 + '/' + t + '走)';
  refs.r1Pct.textContent = Number(data.rate1).toFixed(1) + '%';
  refs.r1Count.textContent = '(' + data.rank1 + '/' + t + '走)';
  refs.r2Pct.textContent = Number(data.rate2).toFixed(1) + '%';
  refs.r2Count.textContent = '(' + data.rank2 + '/' + t + '走)';
  refs.r3Pct.textContent = Number(data.rate3).toFixed(1) + '%';
  refs.r3Count.textContent = '(' + data.rank3 + '/' + t + '走)';
}

function loadStats(tab) {
  for (var i = 0; i < renderedPlayers.length; i++) {
    (function(rp) {
      var url = 'get_stats.php?player_id=' + rp.player_id + '&lane=' + rp.lane + '&venue=' + encodeURIComponent(venue) + '&tab=' + tab;
      fetch(url).then(function(res) {
        return res.json();
      }).then(function(data) {
        updateRateDisplay(rp.player_id, data);
      }).catch(function() {
        updateRateDisplay(rp.player_id, null);
      });
    })(renderedPlayers[i]);
  }
}

async function loadData() {
  var list = document.getElementById('predList');
  try {
    var baseParams = 'date=' + encodeURIComponent(date) + '&venue=' + encodeURIComponent(venue) + '&race_no=' + raceNo;

    // まずキャッシュ済み予測(get_prediction.php)を取得
    var data = null;
    try {
      var cachedRes = await fetch('get_prediction.php?' + baseParams);
      if (cachedRes.ok) {
        var cachedData = await cachedRes.json();
        if (cachedData.predictions && cachedData.predictions.length > 0) {
          data = cachedData;
        }
      }
    } catch (e) {}

    // DBに予測がなければ api_predict.php でリアルタイム生成
    if (!data) {
      var freshRes = await fetch('api_predict.php?' + baseParams);
      if (!freshRes.ok) throw new Error('HTTP ' + freshRes.status);
      data = await freshRes.json();
      // 生成・保存できたら get_prediction.php を読み直す(予想の根拠 factors は get_prediction.php が返す)
      try {
        var againRes = await fetch('get_prediction.php?' + baseParams);
        if (againRes.ok) {
          var again = await againRes.json();
          if (again.predictions && again.predictions.length > 0) data = again;
        }
      } catch (e2) {}
      if (data.can_view_details === undefined) data.can_view_details = !data.ai_locked;
    }

    if (!data || data.error || !data.predictions || data.predictions.length === 0) {
      list.textContent = '';
      var err = document.createElement('div');
      err.className = 'error-msg';
      err.textContent = '予想データが見つかりません';
      list.appendChild(err);
      return;
    }

    var bar = document.getElementById('raceBar');
    document.getElementById('raceNoLg').textContent = raceNo + 'R';
    var detail = document.getElementById('raceBarDetail');
    detail.textContent = '';
    var vs = document.createElement('strong');
    vs.textContent = venueDisplayName(venue);
    detail.appendChild(vs);
    detail.appendChild(document.createTextNode(' ' + fmtDate(date) + ' / 予想'));
    bar.style.display = 'flex';
    document.getElementById('statsTabs').style.display = 'flex';
    document.getElementById('bottomActions').style.display = 'flex';
    document.getElementById('pikaichiBar').style.display = 'block';

    var results = buildResults(data.predictions);
    topScoreLane = results.length ? results[0].lane : null;
    list.textContent = '';

    // 並びは予測順位(全員に公開)。1着確率・予想の根拠は Standard 以上(plan_access.php)
    canViewDetails = !!data.can_view_details;
    topScoreValue = results.length && results[0].score != null ? Number(results[0].score) : 0;
    var legend = document.createElement('div');
    legend.className = 'score-legend';
    legend.style.cssText = 'font-size:12px; color:var(--sub);';
    legend.textContent = canViewDetails
      ? '予測順位の順に表示。1着確率は統計モデル(ロジスティック回帰)の計算値で、バーはレース内で最も高い艇を基準にした長さです。各艇をタップすると予想の根拠を表示します。'
      : '予測順位の順に表示しています。1着確率と予想の根拠は Standard / Premium 会員が見られます。';
    list.appendChild(legend);
    var thead = document.querySelector('.pred-table-header');
    if (thead) thead.classList.toggle('locked', !canViewDetails);
    if (!canViewDetails) {
      // 各艇に鍵を並べず、一覧の上に1回だけ案内する
      legend.textContent = '予測順位の順に表示しています。';
      var note = document.createElement('div');
      note.className = 'pred-lock-note';
      note.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i><span>1着確率と予想の根拠はStandard以上で見られます</span>' +
        '<a href="mypage.php#planCardStandard">プランを見る</a>';
      list.appendChild(note);
    }

    renderedPlayers = [];
    rateRefs = {};
    for (var i = 0; i < results.length; i++) {
      list.appendChild(renderPredCard(results[i], i + 1));
      renderedPlayers.push({ player_id: results[i].player_id, lane: results[i].lane });
    }

    loadStats('recent10');

    if (data.race_id) {
      currentRaceId = data.race_id;
      loadExplain(data.race_id);
    }
  } catch(e) {
    list.textContent = '';
    var err2 = document.createElement('div');
    err2.className = 'error-msg';
    err2.textContent = 'データの取得に失敗しました';
    list.appendChild(err2);
  }
}

function applyPersonalExplain(data) {
  if (!data || !data.personals) return;
  personalExplainCache = {};
  for (var i = 0; i < data.personals.length; i++) {
    var p = data.personals[i];
    personalExplainCache[p.player_id] = p.explanation || '';
  }
  var keys = Object.keys(personalExplainRefs);
  for (var k = 0; k < keys.length; k++) {
    var pid = keys[k];
    var box = personalExplainRefs[pid];
    var text = personalExplainCache[pid];
    if (text) {
      box.textContent = text;
      box.style.display = '';
    } else {
      box.style.display = 'none';
    }
  }
}

function loadPersonalExplain(playerId) {
  var box = personalExplainRefs[playerId];
  if (!box) return;
  if (userPlan === 'free') {
    box.style.cssText = 'background:var(--bg);border-radius:4px;padding:8px;margin-top:8px;font-size:12px;line-height:1.6;color:var(--sub);display:block;text-align:center';
    box.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i> 個別解説はStandardプラン以上で利用できます';
    return;
  }
  if (personalExplainCache) {
    var text = personalExplainCache[playerId];
    if (text) {
      box.textContent = text;
      box.style.display = '';
    }
    return;
  }
  if (personalExplainLoading) {
    box.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> 解説を作成中';
    box.style.display = '';
    return;
  }
  personalExplainLoading = true;
  box.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> 解説を作成中';
  box.style.display = '';
  var raceId = currentRaceId;
  var url = 'gemini_explain.php?race_id=' + raceId + '&type=personal';
  fetch(url).then(function(res) {
    return res.json();
  }).then(function(data) {
    personalExplainLoading = false;
    applyPersonalExplain(data);
  }).catch(function() {
    personalExplainLoading = false;
    box.textContent = '解説を取得できませんでした';
  });
}

// AI解説はログインが必要(gemini_explain.php)。未ログインはログイン・新規登録へ誘導する
function showExplainLoginPrompt(body) {
  body.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i> ';
  body.appendChild(document.createTextNode('解説はログインすると読めます(無料の会員登録で利用できます)。 '));
  var login = document.createElement('a');
  login.href = 'login.html';
  login.textContent = 'ログイン';
  login.style.cssText = 'color:var(--navy); font-weight:700; margin-right:8px;';
  var reg = document.createElement('a');
  reg.href = 'register.html';
  reg.textContent = '新規登録';
  reg.style.cssText = 'color:var(--navy); font-weight:700;';
  body.appendChild(login);
  body.appendChild(reg);
}

async function loadExplain(raceId) {
  var section = document.getElementById('aiExplainSection');
  var body = document.getElementById('aiExplainBody');
  section.style.display = '';
  var me = await window.getMe();  // sidebar.php(ページ内で1回だけ取得)
  if (!me || !me.user) {
    showExplainLoginPrompt(body);
    return;
  }
  body.textContent = '解説を生成中...';
  try {
    var url = 'gemini_explain.php?race_id=' + raceId;
    var res = await fetch(url);
    if (res.status === 401) {
      showExplainLoginPrompt(body);
      return;
    }
    if (res.status === 403) {
      body.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i> ';
      body.appendChild(document.createTextNode('解説は Standard / Premium 会員限定です。 '));
      var up = document.createElement('a');
      up.href = 'mypage.php#planCardStandard';
      up.textContent = 'プランをアップグレード';
      up.style.cssText = 'color:var(--gold); font-weight:700;';
      body.appendChild(up);
      return;
    }
    if (!res.ok) {
      body.textContent = '解説を取得できませんでした';
      return;
    }
    var data = await res.json();
    if (data.error) {
      body.textContent = '解説を取得できませんでした';
      return;
    }
    body.textContent = data.explanation;
  } catch(e) {
    body.textContent = '解説を取得できませんでした';
  }
}

var tabBtns = document.querySelectorAll('.stats-tab');
for (var t = 0; t < tabBtns.length; t++) {
  (function(btn) {
    btn.onclick = function() {
      for (var i = 0; i < tabBtns.length; i++) {
        tabBtns[i].className = 'stats-tab';
      }
      btn.className = 'stats-tab active';
      loadStats(btn.getAttribute('data-tab'));
    };
  })(tabBtns[t]);
}

/* ─── ピカイチのみ表示トグル ────────────────────────── */
document.getElementById('pikaichiToggle').onclick = function() {
  pikaichiOnly = !pikaichiOnly;
  this.className = 'pikaichi-toggle' + (pikaichiOnly ? ' active' : '');
  for (var s = 0; s < stratApplyFns.length; s++) { stratApplyFns[s](); }
};

/* ─── 戦略タブ（strategy.phpから移植） ─────────────── */
var COMBO_LIMIT = 10;
// 説明はレース日(date)に使われていたロジック(strategy-colors.js の STRATEGY_LOGIC_HISTORY)
var STRAT_DEFS = strategyDefs(date);   // strategy-colors.js(ai-predict.php と strategy.php で共通)

function makeWakuBadge(lane) {
  var el = document.createElement('span');
  el.className = 'ct-waku';
  el.style.cssText = WAKU_STYLES[lane] || 'background:var(--line);color:var(--ink)';
  el.textContent = lane;
  return el;
}

function makeTh(cls, text) {
  var el = document.createElement('div');
  el.className = cls + ' ct-th';
  el.textContent = text;
  return el;
}

function makeBanner(stratIsHit, hitCombo, hitOdds, hitPayout) {
  var banner = document.createElement('div');
  banner.className = 'result-banner ' + (stratIsHit ? 'banner-hit' : 'banner-miss');

  // 的中の時は下の大きな「的中」だけにする(小ラベル「的中！」と二重にしない)
  if (!stratIsHit) {
    var lbl = document.createElement('div'); lbl.className = 'banner-label';
    lbl.textContent = '今回の結果';
    banner.appendChild(lbl);
  }

  var row = document.createElement('div'); row.className = 'banner-row';

  var title = document.createElement('div'); title.className = 'banner-title';
  title.textContent = stratIsHit ? '的中' : '不的中';
  row.appendChild(title);

  if (hitCombo) {
    var comboRow = document.createElement('div'); comboRow.className = 'banner-combo-row';
    var parts = hitCombo.split('-');
    for (var j = 0; j < parts.length; j++) {
      comboRow.appendChild(makeWakuBadge(Number(parts[j])));
      if (j < parts.length - 1) {
        var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
        comboRow.appendChild(sep);
      }
    }
    row.appendChild(comboRow);
  }

  if (stratIsHit) {
    if (hitOdds !== null && hitOdds !== undefined) {
      var oddsEl = document.createElement('div'); oddsEl.className = 'banner-odds-txt';
      oddsEl.textContent = Number(hitOdds).toFixed(1) + '倍';
      row.appendChild(oddsEl);
    }
    if (hitPayout !== null && hitPayout !== undefined) {
      var payEl = document.createElement('div'); payEl.className = 'banner-payout-txt';
      payEl.textContent = Number(hitPayout).toLocaleString() + '円';
      row.appendChild(payEl);
    }
  } else {
    if (hitPayout !== null && hitPayout !== undefined) {
      var missPayEl = document.createElement('div'); missPayEl.className = 'banner-win-payout';
      missPayEl.textContent = Number(hitPayout).toLocaleString() + '円';
      row.appendChild(missPayEl);
    }
  }

  banner.appendChild(row);
  return banner;
}

// ─── 締切後に作られた買い目(成績対象外)のバナー ───────────────
// 結果と一致しても通常の「的中」表示にしない(strategy_detail.php が is_hit を立てず matched_result で返す)
function makeUncountedBanner(strat, isFinished, hitCombo) {
  var banner = document.createElement('div');
  banner.className = 'result-banner banner-uncounted';
  var lbl = document.createElement('div'); lbl.className = 'banner-label';
  lbl.textContent = strat.uncounted_label || '締切後に作成（成績対象外）';
  banner.appendChild(lbl);
  if (isFinished) {
    var row = document.createElement('div'); row.className = 'banner-row';
    var title = document.createElement('div'); title.className = 'banner-title';
    title.textContent = strat.matched_result ? '結果と一致（成績対象外）' : '結果と不一致（成績対象外）';
    row.appendChild(title);
    if (hitCombo) {
      var comboRow = document.createElement('div'); comboRow.className = 'banner-combo-row';
      var parts = hitCombo.split('-');
      for (var j = 0; j < parts.length; j++) {
        comboRow.appendChild(makeWakuBadge(Number(parts[j])));
        if (j < parts.length - 1) {
          var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
          comboRow.appendChild(sep);
        }
      }
      row.appendChild(comboRow);
    }
    banner.appendChild(row);
  }
  var note = document.createElement('div'); note.className = 'banner-note';
  note.textContent = '締切前に買い目がなく、締切後に作成したため、的中率・回収率などの成績には含めていません。';
  banner.appendChild(note);
  return banner;
}

function makeComboRow(item, maxOdds, isFinished) {
  var isMax = maxOdds !== null && item.odds !== null && item.odds === maxOdds;
  var isHit = isFinished && item.is_hit;
  var isMatched = isFinished && item.matched;   // 成績対象外の買い目で結果と一致(的中扱いにしない)
  var isPika = isPikaichiCombo(item.combo);

  var rowClass = 'ct-row';
  if (isHit)          { rowClass += ' ct-hit'; }
  else if (isMatched) { rowClass += ' ct-matched'; }
  else if (isMax)     { rowClass += ' ct-hl'; }

  var row = document.createElement('div'); row.className = rowClass;

  var comboCell = document.createElement('div'); comboCell.className = 'ct-col-combo';
  if (isPika) {
    var pikaMark = document.createElement('span'); pikaMark.className = 'ct-pika-mark'; pikaMark.innerHTML = '<i class="fa-solid fa-star" aria-hidden="true"></i>';
    comboCell.appendChild(pikaMark);
  }
  if (isHit) {
    var mark = document.createElement('span'); mark.className = 'ct-hit-mark'; mark.innerHTML = '<i class="fa-solid fa-star" aria-hidden="true"></i>';
    comboCell.appendChild(mark);
  }
  if (isMatched) {
    var mmark = document.createElement('span'); mmark.className = 'ct-matched-mark'; mmark.textContent = '結果と一致';
    comboCell.appendChild(mmark);
  }
  var parts = item.combo.split('-');
  for (var j = 0; j < parts.length; j++) {
    comboCell.appendChild(makeWakuBadge(Number(parts[j])));
    if (j < parts.length - 1) {
      var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
      comboCell.appendChild(sep);
    }
  }

  var oddsCell = document.createElement('div'); oddsCell.className = 'ct-col-odds';
  if (item.odds !== null) {
    var oddsVal = document.createElement('span');
    oddsVal.className = 'ct-odds-val' + (isMax && !isHit ? ' ct-max' : '');
    oddsVal.textContent = Number(item.odds).toFixed(1) + '倍';
    oddsCell.appendChild(oddsVal);
    if (isMax && !isHit) {
      var icon = document.createElement('span'); icon.className = 'ct-icon'; icon.innerHTML = '<i class="fa-solid fa-star" aria-hidden="true"></i>';
      oddsCell.appendChild(icon);
    }
  } else {
    var oddsNone = document.createElement('span'); oddsNone.className = 'ct-odds-none'; oddsNone.textContent = '-';
    oddsCell.appendChild(oddsNone);
  }

  var costCell = document.createElement('div'); costCell.className = 'ct-col-cost';
  var costVal = document.createElement('span'); costVal.className = 'ct-cost-val';
  costVal.textContent = (item.stake || 100).toLocaleString() + '円';
  costCell.appendChild(costVal);

  var payoutCell = document.createElement('div'); payoutCell.className = 'ct-col-payout';
  if (item.odds !== null) {
    var payoutVal = document.createElement('span'); payoutVal.className = 'ct-payout-val';
    payoutVal.textContent = Math.floor(item.odds * (item.stake || 100)).toLocaleString() + '円';
    payoutCell.appendChild(payoutVal);
  } else {
    var payoutNone = document.createElement('span'); payoutNone.className = 'ct-odds-none'; payoutNone.textContent = '-';
    payoutCell.appendChild(payoutNone);
  }

  var rateCell = document.createElement('div'); rateCell.className = 'ct-col-rate';
  if (item.odds !== null && item.odds > 0) {
    var rateVal = document.createElement('span'); rateVal.className = 'ct-rate-val';
    var pct = 100 / item.odds;
    rateVal.textContent = pct < 1 ? pct.toFixed(2) + '%' : pct.toFixed(1) + '%';
    rateCell.appendChild(rateVal);
  } else {
    var rateNone = document.createElement('span'); rateNone.className = 'ct-odds-none'; rateNone.textContent = '-';
    rateCell.appendChild(rateNone);
  }

  row.appendChild(comboCell); row.appendChild(oddsCell); row.appendChild(costCell);
  row.appendChild(payoutCell); row.appendChild(rateCell);
  return row;
}

function renderStrategySection(strat, def, statRow, ctx) {
  var isFinished     = ctx ? ctx.isFinished     : false;
  var hitCombination = ctx ? ctx.hitCombination : null;
  var hitOdds        = ctx ? ctx.hitOdds        : null;
  // 傾斜配分がある場合はper-strategyの払戻を優先、なければctxの払戻(100円ベース)を使用
  var hitPayout      = (strat.hit_payout !== undefined && strat.hit_payout !== null)
      ? strat.hit_payout : (ctx ? ctx.hitPayout : null);
  var color          = def ? def.color : 'var(--sub)';

  var section = document.createElement('div'); section.className = 'strat-section';

  var hdr = document.createElement('div'); hdr.className = 'strat-hdr';

  var bar = document.createElement('div'); bar.className = 'strat-bar';
  bar.style.background = color;
  hdr.appendChild(bar);

  var nameWrap = document.createElement('div'); nameWrap.className = 'strat-name-wrap';
  var nameEl = document.createElement('div'); nameEl.className = 'strat-name'; nameEl.style.color = color;
  nameEl.textContent = strat.strategy_type;
  var descEl = document.createElement('div'); descEl.className = 'strat-desc';
  var pts = strat.combo_count || (strat.combinations ? strat.combinations.length : 0) || 0;
  if (pts > 0 && strat.total_cost) {
    descEl.textContent = pts + '点 / 合計' + strat.total_cost.toLocaleString() + '円';
  } else {
    descEl.textContent = def ? def.desc : '';
  }
  nameWrap.appendChild(nameEl); nameWrap.appendChild(descEl);
  hdr.appendChild(nameWrap);

  var statsWrap = document.createElement('div'); statsWrap.className = 'strat-stats-wrap';
  var statsName = document.createElement('span'); statsName.className = 'strat-stats-name'; statsName.textContent = '現行モデルの再現成績';  // 成績ページと同じ数字・名前
  statsWrap.appendChild(statsName);

  var hitRate = statRow && statRow.total_races > 0 ? Number(statRow.hit_rate) : null;
  var roi     = statRow && statRow.total_races > 0 ? Number(statRow.roi)      : null;

  var hrStat = document.createElement('div'); hrStat.className = 'strat-stat';
  var hrLbl  = document.createElement('span'); hrLbl.className = 'strat-stat-lbl'; hrLbl.textContent = '的中率';
  var hrVal  = document.createElement('span');
  hrVal.className = 'strat-stat-val ' + (hitRate === null ? 'dim' : hitRate >= 20 ? 'pos' : 'neu');
  hrVal.textContent = hitRate !== null ? hitRate.toFixed(1) + '%' : '---';
  hrStat.appendChild(hrLbl); hrStat.appendChild(hrVal);
  statsWrap.appendChild(hrStat);

  var roiStat = document.createElement('div'); roiStat.className = 'strat-stat';
  var roiLbl  = document.createElement('span'); roiLbl.className = 'strat-stat-lbl'; roiLbl.textContent = '回収率';
  var roiVal  = document.createElement('span');
  roiVal.className = 'strat-stat-val ' + (roi === null ? 'dim' : 'pos');  // 回収率は赤を常用しない
  roiVal.textContent = roi !== null ? (roi + 100).toFixed(1) + '%' : '---';
  roiStat.appendChild(roiLbl); roiStat.appendChild(roiVal);
  statsWrap.appendChild(roiStat);

  hdr.appendChild(statsWrap);

  var toggleBtn = document.createElement('button'); toggleBtn.className = 'strat-toggle';
  toggleBtn.innerHTML = '閉じる <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>';
  hdr.appendChild(toggleBtn);

  section.appendChild(hdr);

  var body = document.createElement('div'); body.className = 'strat-body';
  var expanded = true;

  hdr.onclick = function() {
    if (expanded) {
      body.style.display = 'none'; toggleBtn.innerHTML = '開く <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>'; expanded = false;
    } else {
      body.style.display = ''; toggleBtn.innerHTML = '閉じる <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>'; expanded = true;
    }
  };

  var combos = strat.combinations || [];
  if (!combos.length) {
    var empty = document.createElement('div'); empty.className = 'strat-empty';
    empty.textContent = '買い目が生成されていません（予想画面を開くと生成されます）';
    body.appendChild(empty);
    section.appendChild(body);
    return section;
  }

  if (strat.uncounted) {
    // 締切後に作られた買い目: 結果の前後にかかわらず「成績対象外」と表示し、的中バナーは出さない
    body.appendChild(makeUncountedBanner(strat, isFinished, hitCombination));
  } else if (isFinished) {
    body.appendChild(makeBanner(strat.is_hit, hitCombination, hitOdds, hitPayout));
  }

  if (strat.stake_scheme === 'prob') {
    var tiltNote = document.createElement('div');
    tiltNote.style.cssText = 'font-size:12px;color:var(--navy);background:var(--navy-weak);padding:5px 14px;border-bottom:1px solid var(--line);';
    tiltNote.textContent = '予測確率(統計モデル)に応じて賭け金を配分しています';
    body.appendChild(tiltNote);
  }

  var maxOdds = null;
  for (var i = 0; i < combos.length; i++) {
    var o = combos[i].odds;
    if (o !== null && (maxOdds === null || o > maxOdds)) { maxOdds = o; }
  }

  var rowEls    = [];
  var combosArr = [];
  for (var i = 0; i < combos.length; i++) {
    rowEls.push(makeComboRow(combos[i], maxOdds, isFinished));
    combosArr.push(combos[i].combo);
  }

  var filterSel     = [[], [], []];
  var showAllExpanded = false;

  function applyVisibility() {
    for (var ri = 0; ri < rowEls.length; ri++) {
      var passFilter = true;
      var passLimit  = showAllExpanded || ri < COMBO_LIMIT;
      var passPika   = !pikaichiOnly || isPikaichiCombo(combosArr[ri]);
      var pts = combosArr[ri].split('-');
      for (var pi = 0; pi < 3; pi++) {
        if (filterSel[pi].length > 0) {
          var ln = parseInt(pts[pi], 10);
          var found = false;
          for (var si = 0; si < filterSel[pi].length; si++) {
            if (filterSel[pi][si] === ln) { found = true; break; }
          }
          if (!found) { passFilter = false; break; }
        }
      }
      rowEls[ri].style.display = (passFilter && passPika && passLimit) ? '' : 'none';
    }
  }
  stratApplyFns.push(applyVisibility);

  var filterBar = document.createElement('div'); filterBar.className = 'filter-bar';
  var POS_LABELS = ['1着', '2着', '3着'];

  for (var pi = 0; pi < 3; pi++) {
    (function(posIdx) {
      if (posIdx > 0) {
        var dvd = document.createElement('div'); dvd.className = 'filter-divider';
        filterBar.appendChild(dvd);
      }
      var grp = document.createElement('div'); grp.className = 'filter-group';
      var plbl = document.createElement('span'); plbl.className = 'filter-pos-lbl';
      plbl.textContent = POS_LABELS[posIdx];
      grp.appendChild(plbl);
      for (var lane = 1; lane <= 6; lane++) {
        (function(laneNum) {
          var fbtn = document.createElement('button'); fbtn.className = 'filter-btn';
          fbtn.textContent = laneNum;
          fbtn.onclick = function() {
            var idx = -1;
            for (var si = 0; si < filterSel[posIdx].length; si++) {
              if (filterSel[posIdx][si] === laneNum) { idx = si; break; }
            }
            if (idx >= 0) {
              filterSel[posIdx].splice(idx, 1);
              fbtn.style.cssText = ''; fbtn.className = 'filter-btn';
            } else {
              filterSel[posIdx].push(laneNum);
              fbtn.style.cssText = WAKU_STYLES[laneNum] || ''; fbtn.className = 'filter-btn active';
            }
            applyVisibility();
          };
          grp.appendChild(fbtn);
        })(lane);
      }
      filterBar.appendChild(grp);
    })(pi);
  }
  body.appendChild(filterBar);

  var wrap = document.createElement('div'); wrap.className = 'ct-wrap';
  var table = document.createElement('div'); table.className = 'ct-table';
  var thdr = document.createElement('div'); thdr.className = 'ct-hdr';
  thdr.appendChild(makeTh('ct-col-combo', '3連単'));
  thdr.appendChild(makeTh('ct-col-odds',  'オッズ'));
  thdr.appendChild(makeTh('ct-col-cost',  '購入'));
  thdr.appendChild(makeTh('ct-col-payout','払戻'));
  thdr.appendChild(makeTh('ct-col-rate',  '的中率'));
  table.appendChild(thdr);
  for (var i = 0; i < rowEls.length; i++) { table.appendChild(rowEls[i]); }
  wrap.appendChild(table);
  body.appendChild(wrap);

  if (combos.length > COMBO_LIMIT) {
    var showBtn = document.createElement('button'); showBtn.className = 'show-all-btn';
    showBtn.textContent = 'すべての買い目を表示する（全 ' + combos.length + ' 件）';
    (function(btn) {
      btn.onclick = function() {
        if (!showAllExpanded) {
          showAllExpanded = true;
          applyVisibility();
          btn.textContent = '折りたたむ';
        } else {
          showAllExpanded = false;
          applyVisibility();
          btn.textContent = 'すべての買い目を表示する（全 ' + combos.length + ' 件）';
        }
      };
    })(showBtn);
    body.appendChild(showBtn);
  }

  applyVisibility();

  section.appendChild(body);
  return section;
}

function renderStrategySections(comboData, statsMap) {
  var area = document.getElementById('strategyArea');
  area.textContent = '';
  stratApplyFns = [];

  var ctx = null;
  var comboMap = {};
  if (comboData) {
    ctx = {
      isFinished:     comboData.is_finished     || false,
      hitCombination: comboData.hit_combination || null,
      hitOdds:        comboData.hit_odds        || null,
      hitPayout:      comboData.hit_payout      || null,
    };
    var strats = comboData.strategies || [];
    for (var i = 0; i < strats.length; i++) { comboMap[strats[i].strategy_type] = strats[i]; }
  }

  for (var i = 0; i < STRAT_DEFS.length; i++) {
    var def      = STRAT_DEFS[i];
    var statRow  = statsMap[def.type] || null;
    var strat    = comboMap[def.type] || { strategy_type: def.type, combinations: [], combo_count: 0, total_cost: 0, is_hit: false };
    area.appendChild(renderStrategySection(strat, def, statRow, ctx));
  }
}

async function fetchStrategyStats() {
  try {
    var res = await fetch('strategy_stats.php');
    if (!res.ok) return {};
    var data = await res.json();
    var map = {};
    var rows = data.stats || [];
    for (var i = 0; i < rows.length; i++) { map[rows[i].strategy_type] = rows[i]; }
    return map;
  } catch(e) { return {}; }
}

async function fetchStrategyCombos() {
  if (!venue || !raceNo) return null;
  try {
    var url = 'strategy_detail.php?venue=' + encodeURIComponent(venue) + '&date=' + date + '&race_no=' + raceNo;
    var res = await fetch(url);
    if (!res.ok) return null;
    return await res.json();
  } catch(e) { return null; }
}

function renderComparisonView(comboData, statsMap) {
  var section = document.getElementById('comparisonSection');
  section.textContent = '';
  section.style.display = '';

  var wrap = document.createElement('div');
  wrap.className = 'comp-wrap';

  var hdr = document.createElement('div');
  hdr.className = 'comp-hdr';
  var hdrText = document.createElement('div');
  hdrText.className = 'comp-hdr-text';
  var hdrTitle = document.createElement('div');
  hdrTitle.className = 'comp-hdr-title';
  hdrTitle.textContent = '戦略比較ビュー';
  var hdrDesc = document.createElement('div');
  hdrDesc.className = 'comp-hdr-desc';
  hdrDesc.textContent = '複数の戦略が同じ買い目を推奨 = 信頼度が高い';
  hdrText.appendChild(hdrTitle);
  hdrText.appendChild(hdrDesc);
  var hdrBadge = document.createElement('span');
  hdrBadge.className = 'comp-prem-badge';
  hdrBadge.textContent = 'PREMIUM';
  hdr.appendChild(hdrText);
  hdr.appendChild(hdrBadge);
  wrap.appendChild(hdr);

  if (userPlan !== 'premium') {
    var lockDiv = document.createElement('div');
    lockDiv.className = 'comp-lock';
    var lockMsg = document.createElement('div');
    lockMsg.className = 'comp-lock-msg';
    lockMsg.innerHTML = '<i class="fa-solid fa-lock" aria-hidden="true"></i> 戦略比較ビューはPremium限定です';
    var lockBtn = document.createElement('a');
    lockBtn.className = 'comp-lock-btn';
    lockBtn.href = 'plan.php';
    lockBtn.textContent = 'プランをアップグレード';
    lockDiv.appendChild(lockMsg);
    lockDiv.appendChild(lockBtn);
    wrap.appendChild(lockDiv);
    section.appendChild(wrap);
    return;
  }

  if (!comboData || !(comboData.strategies && comboData.strategies.length)) {
    var emptyEl = document.createElement('div');
    emptyEl.style.cssText = 'padding:20px;text-align:center;color:var(--sub);font-size:13px;';
    emptyEl.textContent = '戦略データがありません（予想を生成すると表示されます）';
    wrap.appendChild(emptyEl);
    section.appendChild(wrap);
    return;
  }

  var strats = comboData.strategies;

  // 各コンボが何戦略に含まれるかカウント
  var overlapMap = {};
  for (var i = 0; i < strats.length; i++) {
    var seenC = {};
    var csArr = strats[i].combinations || [];
    for (var j = 0; j < csArr.length; j++) {
      var ck = csArr[j].combo;
      if (!seenC[ck]) { seenC[ck] = true; overlapMap[ck] = (overlapMap[ck] || 0) + 1; }
    }
  }

  var MAX_ROWS = 6;
  var grid = document.createElement('div');
  grid.className = 'comp-grid';

  for (var si = 0; si < strats.length; si++) {
    var strat = strats[si];
    var color = strategyColor(strat.strategy_type);  // strategy-colors.js
    var statRow = statsMap[strat.strategy_type] || null;

    var col = document.createElement('div');
    col.className = 'comp-col';

    var colHdr = document.createElement('div');
    colHdr.className = 'comp-col-hdr';
    colHdr.style.background = color;
    var colName = document.createElement('div');
    colName.className = 'comp-col-name';
    colName.textContent = strat.strategy_type;
    var colSub = document.createElement('span');
    colSub.className = 'comp-col-sub';
    var hrTxt = statRow && statRow.total_races > 0 ? Number(statRow.hit_rate).toFixed(1) + '%' : '---';
    var roiTxt = statRow && statRow.total_races > 0 ? (Number(statRow.roi) + 100).toFixed(1) + '%' : '---';
    colSub.title = '現行モデルの再現成績';
    colSub.textContent = '再現成績 的中 ' + hrTxt + ' 回収率 ' + roiTxt;
    colHdr.appendChild(colName);
    colHdr.appendChild(colSub);
    if (strat.uncounted) {
      // 締切後に作られた買い目(成績対象外)。一致しても的中の色にしない(is_hit は立たない)
      var colUnc = document.createElement('div');
      colUnc.className = 'comp-col-sub';
      colUnc.textContent = strat.uncounted_label || '締切後に作成（成績対象外）';
      colHdr.appendChild(colUnc);
    }
    col.appendChild(colHdr);

    var combos = strat.combinations || [];
    var shown = Math.min(combos.length, MAX_ROWS);

    for (var ci = 0; ci < shown; ci++) {
      var combo = combos[ci];
      var isHit = comboData.is_finished && combo.is_hit;
      var ov = overlapMap[combo.combo] || 1;
      var rowCls = 'comp-row' + (isHit ? ' comp-row-hit' : ov >= 4 ? ' comp-row-hl4' : ov >= 3 ? ' comp-row-hl3' : '');

      var comboRow = document.createElement('div');
      comboRow.className = rowCls;

      var wakuGrp = document.createElement('div');
      wakuGrp.className = 'comp-waku-grp';
      var parts = combo.combo.split('-');
      for (var pi = 0; pi < parts.length; pi++) {
        var wk = document.createElement('span');
        wk.className = 'ct-waku';
        wk.style.cssText = (WAKU_STYLES[Number(parts[pi])] || 'background:var(--line);color:var(--ink)') + ';width:18px;height:18px;font-size:12px;border-radius:4px;';
        wk.textContent = parts[pi];
        wakuGrp.appendChild(wk);
        if (pi < parts.length - 1) {
          var spEl = document.createElement('span');
          spEl.style.cssText = 'font-size:12px;color:var(--sub);';
          spEl.textContent = '-';
          wakuGrp.appendChild(spEl);
        }
      }
      comboRow.appendChild(wakuGrp);

      var rightEl = document.createElement('div');
      rightEl.className = 'comp-right';
      if (ov >= 2) {
        var ovBadge = document.createElement('span');
        ovBadge.className = 'comp-ov ' + (ov >= 4 ? 'comp-ov4' : ov >= 3 ? 'comp-ov3' : 'comp-ov2');
        ovBadge.textContent = ov + '/4';
        rightEl.appendChild(ovBadge);
      }
      if (combo.odds !== null && combo.odds !== undefined) {
        var oddsEl = document.createElement('span');
        oddsEl.className = 'comp-odds-sm';
        oddsEl.textContent = Number(combo.odds).toFixed(1);
        rightEl.appendChild(oddsEl);
      }
      comboRow.appendChild(rightEl);
      col.appendChild(comboRow);
    }

    if (combos.length > MAX_ROWS) {
      var moreEl = document.createElement('div');
      moreEl.className = 'comp-more';
      moreEl.textContent = '他 ' + (combos.length - MAX_ROWS) + '点';
      col.appendChild(moreEl);
    }
    grid.appendChild(col);
  }
  wrap.appendChild(grid);

  // 共通推奨リスト（2戦略以上一致）
  var consList = [];
  for (var comboKey in overlapMap) {
    if (overlapMap[comboKey] >= 2) {
      var oddsV = null;
      for (var sj = 0; sj < strats.length && oddsV === null; sj++) {
        var sc = strats[sj].combinations || [];
        for (var cj = 0; cj < sc.length; cj++) {
          if (sc[cj].combo === comboKey) { oddsV = sc[cj].odds; break; }
        }
      }
      consList.push({ combo: comboKey, count: overlapMap[comboKey], odds: oddsV });
    }
  }
  consList.sort(function(a, b) { return b.count !== a.count ? b.count - a.count : (a.combo < b.combo ? -1 : 1); });

  if (consList.length > 0) {
    var conSec = document.createElement('div');
    conSec.className = 'comp-consensus';
    var conTitle = document.createElement('div');
    conTitle.className = 'comp-con-title';
    conTitle.textContent = '共通推奨買い目（複数戦略が一致）';
    conSec.appendChild(conTitle);

    for (var xi = 0; xi < consList.length; xi++) {
      var cc = consList[xi];
      var cRow = document.createElement('div');
      cRow.className = 'comp-con-row';

      var cntBadge = document.createElement('span');
      cntBadge.className = 'comp-cnt ' + (cc.count >= 4 ? 'comp-cnt4' : cc.count >= 3 ? 'comp-cnt3' : 'comp-cnt2');
      cntBadge.textContent = cc.count + '/4一致';
      cRow.appendChild(cntBadge);

      var cCombo = document.createElement('div');
      cCombo.className = 'comp-con-combo';
      var cparts = cc.combo.split('-');
      for (var cpi = 0; cpi < cparts.length; cpi++) {
        var cwk = document.createElement('span');
        cwk.className = 'ct-waku';
        cwk.style.cssText = WAKU_STYLES[Number(cparts[cpi])] || 'background:var(--line);color:var(--ink)';
        cwk.textContent = cparts[cpi];
        cCombo.appendChild(cwk);
        if (cpi < cparts.length - 1) {
          var csp = document.createElement('span');
          csp.style.cssText = 'font-size:12px;color:var(--sub);';
          csp.textContent = '-';
          cCombo.appendChild(csp);
        }
      }
      cRow.appendChild(cCombo);

      if (cc.odds !== null && cc.odds !== undefined) {
        var cOdds = document.createElement('span');
        cOdds.className = 'comp-con-odds';
        cOdds.textContent = Number(cc.odds).toFixed(1) + '倍';
        cRow.appendChild(cOdds);
      }
      conSec.appendChild(cRow);
    }
    wrap.appendChild(conSec);
  }

  section.appendChild(wrap);
}

async function loadStrategyTab() {
  var results = await Promise.all([fetchStrategyStats(), fetchStrategyCombos()]);
  renderStrategySections(results[1], results[0]);
  renderComparisonView(results[1], results[0]);
}

async function init() {
  try {
    var meData = await window.getMe();  // sidebar.php(ページ内で1回だけ取得)
    if (meData && meData.user && meData.user.plan) { userPlan = meData.user.plan; }
  } catch (e) {}

  loadData();

  if (userPlan === 'free') {
    document.getElementById('strategySection').style.display = 'none';
    return;
  }

  loadStrategyTab();
}
init();
</script>
</body>
</html>
