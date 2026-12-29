// レース画面(ai-predict.php・strategy.php)の結果と払戻の表示(2026-12-29〜)。
// 結果が出たレースの的中の倍率・払戻は、strategy_detail.php が返す公式の払戻金で出す(清算と同じ計算)。
// 公式の払戻がまだ無い間は金額を出さない。外れた組・締切前のレースはオッズからの見込み。
// makeWakuBadge は各ページの関数を使う。per100 = true は1点100円での表示(strategy.php)。

// 買い目がまだ無いレースの文。買い目は締切の35分前から作り始め、95%が締切の20分前までにできる(2026-12-15〜29 の実績)
function noBetsText(deadlinePassed) {
  return deadlinePassed ? 'このレースの買い目はありません' : '買い目は締切の約20分前に表示します';
}

function resultYen(n) { return Number(n).toLocaleString() + '円'; }

// 結果の組と同じ買い目か(成績対象外の買い目は matched)
function isResultCombo(item, isFinished) { return !!(isFinished && (item.is_hit || item.matched)); }

// 倍率。結果の組は公式の払戻から、それ以外はオッズ。無ければ null
function comboMultiple(item, isFinished) {
  if (isResultCombo(item, isFinished) && item.official) return item.official / 100;
  return item.odds === undefined ? null : item.odds;
}

// 買い目の行の「払戻」。無ければ null
function comboPayoutText(item, isFinished, per100) {
  var stake = per100 ? 100 : (item.stake || 100);
  if (isFinished && item.refund) return '返還' + resultYen(stake);
  if (isResultCombo(item, isFinished)) {
    if (!item.official) return '確定待ち';
    return resultYen(per100 ? item.official : item.payout);
  }
  if (item.odds === null || item.odds === undefined) return null;
  return resultYen(Math.floor(item.odds * stake));
}

// 戦略の払戻の合計と、うち返還
function strategyPayout(strat, per100) {
  if (!per100) return { total: strat.payout || 0, refund: strat.refund || 0 };
  var total = 0, refund = 0, items = strat.combinations || [];
  for (var i = 0; i < items.length; i++) {
    if (items[i].refund) { total += 100; refund += 100; }
    else if (items[i].is_hit) { total += items[i].official || 0; }
  }
  return { total: total, refund: refund };
}

// 的中・不的中のバナー
function makeBanner(strat, ctx, per100) {
  function add(parent, cls, text) {
    var el = document.createElement('div'); el.className = cls;
    if (text !== undefined) el.textContent = text;
    parent.appendChild(el);
    return el;
  }
  var isHit = !!strat.is_hit;
  var pending = ctx.payoutStatus !== 'official';
  var banner = document.createElement('div');
  banner.className = 'result-banner ' + (isHit ? 'banner-hit' : 'banner-miss');
  // 的中の時は下の大きな「的中」だけにする(小ラベル「的中！」と二重にしない)
  if (!isHit) add(banner, 'banner-label', '今回の結果');
  var row = add(banner, 'banner-row');
  add(row, 'banner-title', isHit ? '的中' : '不的中');

  // 結果の組(同着なら複数)
  var hits = ctx.hits || [];
  for (var h = 0; h < hits.length; h++) {
    var comboRow = add(row, 'banner-combo-row');
    var parts = hits[h].combo.split('-');
    for (var j = 0; j < parts.length; j++) {
      comboRow.appendChild(makeWakuBadge(Number(parts[j])));
      if (j < parts.length - 1) {
        var sep = document.createElement('span'); sep.className = 'ct-sep'; sep.textContent = '-';
        comboRow.appendChild(sep);
      }
    }
    if (hits[h].amount) {
      if (isHit) add(row, 'banner-odds-txt', (hits[h].amount / 100).toFixed(1) + '倍');
      else       add(row, 'banner-win-payout', (hits[h].amount / 100).toFixed(1) + '倍（100円あたり' + resultYen(hits[h].amount) + '）');
    }
  }

  if (pending) {
    add(row, isHit ? 'banner-payout-txt' : 'banner-win-payout', '払戻は確定待ち');
    return banner;
  }
  var pay = strategyPayout(strat, per100);
  if (isHit) add(row, 'banner-payout-txt', resultYen(pay.total) + (pay.refund > 0 ? '（うち返還' + resultYen(pay.refund) + '）' : ''));
  else if (pay.refund > 0) add(row, 'banner-win-payout', '返還' + resultYen(pay.refund));
  return banner;
}

if (typeof module !== 'undefined') {
  module.exports = { noBetsText: noBetsText, comboMultiple: comboMultiple, comboPayoutText: comboPayoutText, strategyPayout: strategyPayout, makeBanner: makeBanner };
}
