/**
 * 的中カード(トップページの「今日の的中」の横スクロールと、的中一覧 hits.php で共通。2026-12-06〜)
 * 見た目だけの部品。的中の判定・集計は get_hits.php(hits_lib.php)のまま。
 * 先に venue-display.js(venueDisplayName)と strategy-colors.js(strategyColor / strategyBgColor)を読み込むこと。
 * WAF の制約でテンプレートリテラルは使わない。
 */
(function() {
  // 枠番の色(1白・2黒・3赤・4青・5黄・6緑)
  var LANE_BG = ['', 'var(--lane1)', 'var(--lane2)', 'var(--lane3)', 'var(--lane4)', 'var(--lane5)', 'var(--lane6)'];
  var LANE_FG = ['', 'var(--ink)', 'var(--surface)', 'var(--surface)', 'var(--surface)', 'var(--lane2)', 'var(--surface)'];
  // 3連単の100円あたりの払戻(公式の払戻金。get_hits.php の payout)で目立たせる(2026-12-13〜)
  //   万舟   10,000円以上        : 金色の「万舟」の帯 + カード全体を金色の枠・うすい金色の背景、額を金色の太字
  //   高配当  3,000円以上〜1万円未満: 「高配当」の帯、額を太字(万舟より控えめ)
  //   それ以外                     : 「的中」の帯
  var MANSHU_YEN = 10000;
  var HIGH_YEN = 3000;

  // 戦略アイコン(インラインSVG、24x24、currentColor で描画)
  //   的中特化=的 / バランス=天秤 / 一撃重視=稲妻 / 絞り込み=漏斗
  var STRAT_ICON_SVG = {
    '的中特化': '<circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/>' +
                '<circle cx="12" cy="12" r="5" fill="none" stroke="currentColor" stroke-width="2"/>' +
                '<circle cx="12" cy="12" r="1.8" fill="currentColor"/>',
    'バランス':  '<path d="M12 4v16M7 20h10M4 7h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>' +
                '<path d="M6 7l-3 6h6zM18 7l-3 6h6z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/>' +
                '<path d="M3 13a3 2 0 0 0 6 0zM15 13a3 2 0 0 0 6 0z" fill="currentColor"/>',
    '一撃重視': '<path d="M13 2L4 14h7l-1 8 10-13h-7z" fill="currentColor" stroke="currentColor" stroke-width="1" stroke-linejoin="round"/>',
    '絞り込み': '<path d="M3 4h18l-7 8.5V19l-4 2v-8.5z" fill="currentColor" stroke="currentColor" stroke-width="1" stroke-linejoin="round"/>'
  };

  function makeStrategyIcon(type) {
    var chip = document.createElement('span');
    chip.className = 'hit-card-strat';
    chip.setAttribute('title', type);
    chip.setAttribute('aria-label', type);
    chip.setAttribute('role', 'img');
    chip.style.background = strategyBgColor(type);
    chip.style.color = strategyColor(type);
    var inner = STRAT_ICON_SVG[type];
    if (inner) {
      chip.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + inner + '</svg>';
    } else {
      chip.textContent = type.charAt(0);
    }
    return chip;
  }

  function predictUrl(hit) {
    return 'ai-predict.php?venue=' + encodeURIComponent(hit.venue) + '&date=' + encodeURIComponent(hit.date) +
      '&race_no=' + encodeURIComponent(hit.race_no);
  }

  // 100円あたりの払戻(公式の払戻金)。無ければ null
  function payoutYen(hit) {
    var v = hit && hit.payout;
    if (v === null || v === undefined || v === '') return null;
    v = Number(v);
    return isFinite(v) && v > 0 ? v : null;
  }

  // 'manshu' / 'high' / 'normal'
  function payoutTier(hit) {
    var y = payoutYen(hit);
    if (y === null) return 'normal';
    if (y >= MANSHU_YEN) return 'manshu';
    if (y >= HIGH_YEN) return 'high';
    return 'normal';
  }

  function isManshu(hit) {
    return payoutTier(hit) === 'manshu';
  }

  // 1550 → '1,550円'
  function formatYen(y) {
    return String(Math.round(y)).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '円';
  }

  // 払戻の高い順(払戻の無いものは最後)。同じ額なら元の並び(締切の新しい順)のまま
  function sortByPayout(hits) {
    return hits.map(function(h, i) { return { h: h, i: i, y: payoutYen(h) }; })
      .sort(function(a, b) {
        if (a.y === null && b.y === null) return a.i - b.i;
        if (a.y === null) return 1;
        if (b.y === null) return -1;
        return (b.y - a.y) || (a.i - b.i);
      })
      .map(function(x) { return x.h; });
  }

  // その日の的中で払戻が一番大きいもの(同じ額なら締切の新しい方 = 先に並んでいる方)。無ければ null
  function bestHit(hits) {
    var best = null, by = null;
    (hits || []).forEach(function(h) {
      var y = payoutYen(h);
      if (y !== null && (by === null || y > by)) { best = h; by = y; }
    });
    return best;
  }

  // 1枚 = 1レース(同じレースで複数戦略が的中した場合は get_hits.php がまとめて strategies に並べる)。
  // カード全体がそのレースの予想ページへのリンク。
  // opts.bestLabel: カードの上に出す見出し(トップの「今日の最高払戻」)
  function renderHitCard(hit, opts) {
    opts = opts || {};
    var tier = payoutTier(hit);
    var card = document.createElement('a');
    card.className = 'hit-card' + (tier === 'manshu' ? ' is-manshu' : (tier === 'high' ? ' is-high' : '')) +
      (opts.bestLabel ? ' is-best' : '');
    card.href = predictUrl(hit);

    if (opts.bestLabel) {
      var best = document.createElement('div');
      best.className = 'hit-card-best';
      best.textContent = opts.bestLabel;
      card.appendChild(best);
    }

    // 右上の帯: 万舟(--gold)/ 高配当(うすい金色)/ 的中(--navy)
    var ribbon = document.createElement('span');
    ribbon.className = 'hit-card-ribbon ' + (tier === 'manshu' ? 'is-manshu' : (tier === 'high' ? 'is-high' : 'is-hit'));
    ribbon.textContent = tier === 'manshu' ? '万舟' : (tier === 'high' ? '高配当' : '的中');
    card.appendChild(ribbon);

    // 1行目: 会場名+レース番号 / 的中した戦略の印
    var header = document.createElement('div');
    header.className = 'hit-card-head';
    var venueEl = document.createElement('span');
    venueEl.className = 'hit-card-venue';
    venueEl.textContent = venueDisplayName(hit.venue) + ' ' + hit.race_no + 'R';
    header.appendChild(venueEl);
    var icons = document.createElement('span');
    icons.className = 'hit-card-strats';
    var strategies = hit.strategies || (hit.strategy_type ? [hit.strategy_type] : []);
    strategies.forEach(function(t) { icons.appendChild(makeStrategyIcon(t)); });
    icons.setAttribute('aria-label', '的中した戦略: ' + strategies.join('、'));
    header.appendChild(icons);
    card.appendChild(header);

    // 2行目: 3連単の組(枠番の色の箱を線でつなぐ)
    if (hit.combination) {
      var comboRow = document.createElement('div');
      comboRow.className = 'hit-card-combo';
      comboRow.setAttribute('aria-label', '3連単 ' + hit.combination);
      var parts = String(hit.combination).split('-');
      for (var i = 0; i < parts.length; i++) {
        if (i > 0) {
          var line = document.createElement('span');
          line.className = 'hit-card-combo-line';
          comboRow.appendChild(line);
        }
        var ln = parseInt(parts[i], 10);
        var box = document.createElement('span');
        box.className = 'hit-card-lane';
        box.style.background = LANE_BG[ln] || 'var(--line)';
        box.style.color = LANE_FG[ln] || 'var(--ink)';
        box.textContent = parts[i];
        comboRow.appendChild(box);
      }
      card.appendChild(comboRow);
    }

    // 3行目: 払戻額(100円あたり。大きめ)
    var yen = payoutYen(hit);
    var payEl = document.createElement('div');
    payEl.className = 'hit-card-payout' + (yen === null ? ' is-unknown' : '');
    payEl.textContent = yen === null ? '払戻 確定前' : formatYen(yen);
    if (yen !== null) payEl.setAttribute('aria-label', '100円あたりの払戻 ' + formatYen(yen));
    card.appendChild(payEl);

    // 4行目: オッズ(3連単の確定払戻÷100)と人気(小さく添える)
    var oddsEl = document.createElement('div');
    oddsEl.className = 'hit-card-odds';
    var oddsText = (hit.odds !== null && hit.odds !== undefined)
      ? Number(hit.odds).toFixed(1) + '倍'
      : 'オッズ不明';
    if (hit.popularity) oddsText += '(' + hit.popularity + '番人気)';
    oddsEl.textContent = oddsText;
    card.appendChild(oddsEl);

    return card;
  }

  async function fetchHits(date, limit) {
    var res = await fetch('/get_hits.php?date=' + encodeURIComponent(date) + '&limit=' + (limit || 500));
    if (!res.ok) throw new Error('fetch error');
    return await res.json();
  }

  window.HitCard = {
    render: renderHitCard,
    fetch: fetchHits,
    isManshu: isManshu,
    payoutYen: payoutYen,
    payoutTier: payoutTier,
    formatYen: formatYen,
    sortByPayout: sortByPayout,
    bestHit: bestHit,
    MANSHU_YEN: MANSHU_YEN,
    HIGH_YEN: HIGH_YEN
  };
})();
