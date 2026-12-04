/**
 * 4戦略の表示色と説明(サイト全体で共通。色・説明を変えるときはここだけを直す)
 * [2026-12-05] 戦略を枠番と同じ赤・緑・青・金で塗り分けるのをやめた(枠番の6色は艇番の表示だけに使う)。
 *   - 見出し帯・左の線・名前・アイコンなど: 4戦略とも --navy の1色(見分けは戦略名で行う)
 *   - グラフの線・凡例: strategyChartColor() の落ち着いた4色(style.css の --chart-1〜4)
 * 参照: ai-predict.php・strategy.php(戦略カード)、performance.php(グラフ・凡例)、
 *       home-races.js(今日の的中のアイコン)
 * WAF 制約によりテンプレートリテラルは使わない。
 */
var STRATEGY_PALETTE = {
  '的中特化': { main: 'var(--navy)', bg: 'var(--navy-weak)', chart: 'var(--chart-1)' },
  'バランス':  { main: 'var(--navy)', bg: 'var(--navy-weak)', chart: 'var(--chart-2)' },
  '一撃重視': { main: 'var(--navy)', bg: 'var(--navy-weak)', chart: 'var(--chart-3)' },
  '絞り込み': { main: 'var(--navy)', bg: 'var(--navy-weak)', chart: 'var(--chart-4)' }
};
var STRATEGY_PALETTE_DEFAULT = { main: 'var(--sub)', bg: 'var(--line)', chart: 'var(--sub)' };

/** グラフの線・凡例の色(4戦略を色で見分ける必要がある所だけ) */
function strategyChartColor(type) {
  return (STRATEGY_PALETTE[type] || STRATEGY_PALETTE_DEFAULT).chart;
}

/** 戦略の見出し・線の色(4戦略とも --navy。未知の戦略は灰色) */
function strategyColor(type) {
  return (STRATEGY_PALETTE[type] || STRATEGY_PALETTE_DEFAULT).main;
}

/**
 * 戦略の説明(ロジックの変更履歴。レース日に応じて、その日に使われていたロジックの説明を返す)
 * 変更日はレース日基準。generate_strategies.php の冒頭コメント・定数(TOKKA_FROM_DATE 等)と合わせる
 */
var STRATEGY_LOGIC_HISTORY = {
  '的中特化': [
    { from: '2026-11-05', desc: '上位5艇から確率上位15点' },
    { from: '2026-09-17', desc: '上位4艇から確率上位9点' },
    { from: '2026-09-09', desc: '上位4艇から確率上位6点' },
    { from: '',           desc: '上位3艇の全順列(最大6点)' }
  ],
  'バランス': [
    { from: '',           desc: '上位2艇固定×上位4艇流し（最大12点）' }
  ],
  '一撃重視': [
    { from: '',           desc: '1位固定・中穴狙い（最大6点）' }
  ],
  '絞り込み': [
    { from: '2026-09-09', desc: '上位3艇から確率上位3点' },
    { from: '',           desc: '上位3艇を枠番順に1点' }
  ]
};

/** レース日('YYYY-MM-DD')に使われていた戦略ロジックの説明。日付省略時は現行 */
function strategyDescription(type, raceDate) {
  var hist = STRATEGY_LOGIC_HISTORY[type] || [];
  for (var i = 0; i < hist.length; i++) {
    if (!raceDate || raceDate >= hist[i].from) return hist[i].desc;
  }
  return '';
}

/**
 * 4戦略の表示定義(表示順・色・レース日の説明)。ai-predict.php と strategy.php で同じ定義を使う
 * (2026-11-07 に両ページの同一の STRAT_DEFS をここへ移動)
 */
function strategyDefs(raceDate) {
  return ['的中特化', 'バランス', '一撃重視', '絞り込み'].map(function(t) {
    return { type: t, color: strategyColor(t), desc: strategyDescription(t, raceDate) };
  });
}

/** 戦略の淡色(背景用) */
function strategyBgColor(type) {
  return (STRATEGY_PALETTE[type] || STRATEGY_PALETTE_DEFAULT).bg;
}
