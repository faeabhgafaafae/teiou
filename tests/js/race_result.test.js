// race-result.js(レース画面の払戻の表示。node で実行: node tests/js/race_result.test.js)
'use strict';
const assert = require('assert');
function El() { this.children = []; this.className = ''; this._t = ''; }
El.prototype.appendChild = function (c) { this.children.push(c); return c; };
Object.defineProperty(El.prototype, 'textContent', { get() { return this._t + this.children.map(c => c.textContent).join(' '); }, set(v) { this._t = String(v); } });
global.document = { createElement: () => new El() };
global.makeWakuBadge = n => { const e = new El(); e.textContent = n; return e; };
const R = require('../../race-result.js');

const hit = { combo: '1-3-4', odds: 141.5, stake: 500, is_hit: true, official: 17360, payout: 86800, refund: false };
const miss = { combo: '1-4-3', odds: 50, stake: 700, is_hit: false, official: null, payout: 0, refund: false };
const back = { combo: '2-1-3', odds: 30, stake: 600, is_hit: false, official: null, payout: 600, refund: true };
const wait = { combo: '1-3-4', odds: 141.5, stake: 500, is_hit: true, official: null, payout: null, refund: false };

assert.strictEqual(R.comboPayoutText(hit, true, false), '86,800円');
assert.strictEqual(R.comboPayoutText(hit, true, true), '17,360円', 'strategy.php は100円あたり');
assert.strictEqual(R.comboMultiple(hit, true), 173.6);
assert.strictEqual(R.comboPayoutText(wait, true, false), '確定待ち');
assert.strictEqual(R.comboPayoutText(miss, true, false), '35,000円', '外れた組はオッズの見込み');
assert.strictEqual(R.comboPayoutText(hit, false, false), '70,750円', '結果の前はオッズの見込み');
assert.strictEqual(R.comboPayoutText(back, true, false), '返還600円');
assert.strictEqual(R.comboPayoutText({ combo: '1-2-3', odds: null, stake: 100 }, false, false), null);
assert.strictEqual(R.comboPayoutText({ combo: '1-3-4', odds: 141.5, stake: 500, matched: true, is_hit: false, official: 17360, payout: 86800 }, true, false), '86,800円');

const strat = { is_hit: true, payout: 87400, refund: 600, combinations: [hit, miss, back] };
const ctx = { payoutStatus: 'official', hits: [{ combo: '1-3-4', amount: 17360 }] };
let t = R.makeBanner(strat, ctx, false).textContent;
assert.ok(t.includes('173.6倍') && t.includes('87,400円（うち返還600円）') && !t.includes('141.5'), t);
t = R.makeBanner(strat, ctx, true).textContent;
assert.ok(t.includes('17,460円（うち返還100円）'), t);
t = R.makeBanner({ is_hit: false, payout: 0, refund: 0, combinations: [miss] }, ctx, false).textContent;
assert.ok(t.includes('不的中') && t.includes('173.6倍（100円あたり17,360円）'), t);
for (const h of [true, false]) {
  t = R.makeBanner({ is_hit: h, payout: null, refund: 0, combinations: [wait] }, { payoutStatus: 'pending', hits: [{ combo: '1-3-4', amount: null }] }, false).textContent;
  assert.ok(t.includes('払戻は確定待ち') && !t.includes('円') && !t.includes('倍'), t);
}
assert.strictEqual(R.noBetsText(false), '買い目は締切の約20分前に表示します');
assert.strictEqual(R.noBetsText(true), 'このレースの買い目はありません');
console.log('race_result: OK');
