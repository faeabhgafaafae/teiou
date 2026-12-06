/**
 * performance-charts.js — 成績・回収率(performance.php)の推移のグラフと凡例(2026-12-06 に performance.php から移した)。
 * 管理画面の一部のページでも同じ関数を使う。strategy-colors.js の strategyChartColor() が先に読まれていること。
 *
 * opts を渡さなければ、移す前の performance.php と同じ SVG・凡例を返す(移したときに同じ入力で出力の一致を確かめた)。
 * opts(管理画面で使う。省略可):
 *   seriesKey  … 線を分けるキー(既定 'strategy_type')
 *   colorOf    … 線の名前 → 色(既定 strategyChartColor)
 *   dashed     … 線の名前 → true なら破線(本番の実績を重ねるとき)
 *   dots       … true なら点を打ち、点にカーソルを合わせると値が出る(<title>)
 *   labelOf    … 線の名前 → 凡例・値の表示名
 * WAF 制約によりテンプレートリテラルは使わない。
 */
function buildTrendChart(daily, metricKey, metricSuffix, opts) {
  opts = opts || {};
  var key = opts.seriesKey || 'strategy_type';
  var colorOf = opts.colorOf || strategyChartColor;
  var strategies = {};
  daily.forEach(function(d) {
    if (!strategies[d[key]]) strategies[d[key]] = [];
    strategies[d[key]].push(d);
  });

  var dates = [];
  daily.forEach(function(d) { if (dates.indexOf(d.date) === -1) dates.push(d.date); });
  dates.sort();
  if (opts.dateOrder) dates = opts.dateOrder.filter(function(x) { return dates.indexOf(x) !== -1; });

  var W = 640, H = 220, padL = 40, padR = 10, padT = 10, padB = 24;
  var plotW = W - padL - padR, plotH = H - padT - padB;

  var values = daily.map(function(d) { return d[metricKey]; });
  var minV = Math.min(0, Math.min.apply(null, values));
  var maxV = Math.max(10, Math.max.apply(null, values));
  var range = maxV - minV || 1;

  function xPos(i) { return padL + (dates.length <= 1 ? 0 : (i / (dates.length - 1)) * plotW); }
  function yPos(v) { return padT + plotH - ((v - minV) / range) * plotH; }

  var svgParts = [];
  svgParts.push('<svg class="trend-chart" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg">');
  // 0ライン
  var zeroY = yPos(0);
  svgParts.push('<line x1="' + padL + '" y1="' + zeroY + '" x2="' + (W - padR) + '" y2="' + zeroY + '" stroke="var(--line)" stroke-width="1" />');

  Object.keys(strategies).forEach(function(type) {
    var color = colorOf(type);   // グラフは落ち着いた4色(枠番色とは別)
    var points = [];
    var dots = [];
    dates.forEach(function(date, i) {
      var row = strategies[type].filter(function(d) { return d.date === date; })[0];
      if (row) {
        points.push(xPos(i) + ',' + yPos(row[metricKey]));
        if (opts.dots) {
          var name = opts.labelOf ? opts.labelOf(type) : type;
          var shown = (opts.valueOf ? opts.valueOf(row[metricKey]) : row[metricKey].toFixed(1)) + (metricSuffix || '');
          dots.push('<circle cx="' + xPos(i) + '" cy="' + yPos(row[metricKey]) + '" r="3" fill="' + color + '"><title>' +
            name + ' ' + date + ' ' + shown + '</title></circle>');
        }
      }
    });
    if (points.length > 0) {
      var dash = (opts.dashed && opts.dashed(type)) ? ' stroke-dasharray="6 4"' : '';
      svgParts.push('<polyline points="' + points.join(' ') + '" fill="none" stroke="' + color + '" stroke-width="2"' + dash + ' />');
    }
    dots.forEach(function(d) { svgParts.push(d); });
  });

  // x軸ラベル(先頭・末尾のみ)
  if (dates.length > 0) {
    svgParts.push('<text x="' + padL + '" y="' + (H - 6) + '" font-size="12" fill="var(--line)">' + dates[0] + '</text>');
    svgParts.push('<text x="' + (W - padR) + '" y="' + (H - 6) + '" font-size="12" fill="var(--line)" text-anchor="end">' + dates[dates.length - 1] + '</text>');
  }

  svgParts.push('</svg>');

  var wrap = document.createElement('div');
  wrap.innerHTML = svgParts.join('');
  return wrap.firstChild;
}

function buildLegend(types, opts) {
  opts = opts || {};
  var colorOf = opts.colorOf || strategyChartColor;
  var legend = document.createElement('div');
  legend.className = 'chart-legend';
  types.forEach(function(t) {
    var item = document.createElement('div');
    item.className = 'chart-legend-item';
    var dot = document.createElement('span');
    dot.className = 'chart-legend-dot';
    dot.style.background = colorOf(t);
    var label = document.createElement('span');
    label.textContent = opts.labelOf ? opts.labelOf(t) : t;
    item.appendChild(dot); item.appendChild(label);
    legend.appendChild(item);
  });
  return legend;
}
