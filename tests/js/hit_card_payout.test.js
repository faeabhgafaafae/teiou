// hit-card.js の払戻の判定・並べ替え・最高払戻(node で実行: node tests/js/hit_card_payout.test.js)
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ctx = { window: {}, document: {}, fetch: null, encodeURIComponent };
vm.createContext(ctx);
vm.runInContext(fs.readFileSync(path.join(__dirname, '..', '..', 'hit-card.js'), 'utf8'), ctx);
const H = ctx.window.HitCard;

assert.strictEqual(H.payoutTier({ payout: 9999 }), 'high');
assert.strictEqual(H.payoutTier({ payout: 10000 }), 'manshu');
assert.strictEqual(H.payoutTier({ payout: 3000 }), 'high');
assert.strictEqual(H.payoutTier({ payout: 2990 }), 'normal');
assert.strictEqual(H.payoutTier({ payout: null, odds: 150.0 }), 'normal', '公式の払戻が無ければ目立たせない');
assert.strictEqual(H.payoutTier({}), 'normal');
assert.strictEqual(H.isManshu({ payout: 12340 }), true);
assert.strictEqual(H.formatYen(1550), '1,550円');
assert.strictEqual(H.formatYen(123450), '123,450円');
assert.strictEqual(H.formatYen(980), '980円');

const hits = [
  { id: 'a', payout: 1550 }, { id: 'b', payout: null }, { id: 'c', payout: 24560 },
  { id: 'd', payout: 4200 }, { id: 'e', payout: 24560 }, { id: 'f', payout: 880 },
];
assert.deepStrictEqual(H.sortByPayout(hits).map(h => h.id), ['c', 'e', 'd', 'a', 'f', 'b'],
  '払戻の高い順。同じ額は締切の新しい順のまま、払戻なしは最後');
assert.deepStrictEqual(hits.map(h => h.id), ['a', 'b', 'c', 'd', 'e', 'f'], '元の並びは変えない');
assert.strictEqual(H.bestHit(hits).id, 'c', '同じ額なら先に並んでいる(締切の新しい)方');
assert.strictEqual(H.bestHit([{ payout: null }]), null);
assert.strictEqual(H.bestHit([]), null);
console.log('hit_card_payout: ok');
