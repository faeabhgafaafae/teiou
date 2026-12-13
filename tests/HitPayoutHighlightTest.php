<?php
use PHPUnit\Framework\TestCase;

/**
 * 払戻の大きい的中を目立たせる(2026-12-13〜。トップの「今日の的中」の帯と hits.php)。
 * 見た目と並びだけで、的中の判定・予想・買い目・成績の計算は変えない。
 * 判定の動き(額の区切り・並べ替え・最高払戻)は tests/js/hit_card_payout.test.js(node)でも確かめる。
 */
final class HitPayoutHighlightTest extends TestCase
{
    private function src(string $f): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $f));
    }

    public function test_tiers_use_official_payout_per_100_yen(): void
    {
        $c = $this->src('hit-card.js');
        $this->assertStringContainsString('var v = hit && hit.payout;', $c, '公式の払戻金(get_hits.php の payout)で判定');
        $this->assertStringContainsString('if (y >= MANSHU_YEN) return \'manshu\';', $c);
        $this->assertStringContainsString('if (y >= HIGH_YEN) return \'high\';', $c);
        $this->assertStringNotContainsString('hit.odds) >= ', $c, 'オッズ(倍率)では判定しない');
        $this->assertStringContainsString("payEl.textContent = yen === null ? '払戻 確定前' : formatYen(yen);", $c);
        $this->assertStringContainsString("oddsEl.className = 'hit-card-odds';", $c, 'オッズ・人気は小さく添える');
        $this->assertStringNotContainsString('`', $c);
        $api = $this->src('get_hits.php');
        $this->assertStringContainsString("\$where  = 'sr.is_hit = 1 AND sr.payout > 0' . public_exclusion_sql('r.date') . pre_deadline_sql('sr');", $api, '的中の判定は変えない');
    }

    public function test_card_styles_use_site_colors_without_effects(): void
    {
        $css = $this->src('style.css');
        $this->assertStringContainsString('.hit-card.is-manshu { border: 2px solid var(--gold); background: var(--gold-weak);', $css);
        $this->assertStringContainsString('.hit-card.is-manshu .hit-card-payout { color: var(--gold); font-weight: 800; }', $css);
        $this->assertStringContainsString('.hit-card.is-high .hit-card-payout { color: var(--navy); font-weight: 800; }', $css);
        $this->assertStringContainsString('.hit-card-ribbon.is-high { background: var(--gold-weak); color: var(--gold); border-left: 1px solid var(--gold);', $css);
        $this->assertMatchesRegularExpression('/\.hit-card-payout \{[^}]*font-size: 20px;[^}]*font-weight: 600;/', $css, '額は大きめ、通常は太字にしない');
        $this->assertMatchesRegularExpression('/\.hit-card-odds \{[^}]*font-size: 12px;/', $css);
        // 新しい色・光る・動く演出を足さない
        preg_match_all('/\.hit-card[^{]*\{[^}]*\}/', $css, $m);
        $block = implode("\n", $m[0]);
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,6}\b|rgba?\((?!0, 0, 0, 0\.15)|animation|@keyframes|glow|text-shadow|filter:/', $block);
    }

    public function test_top_band_pins_best_payout_first(): void
    {
        $js = $this->src('home-races.js');
        $this->assertStringContainsString('var best = HitCard.bestHit(hits);', $js);
        $this->assertStringContainsString("var bestLabel = (isToday && !isFallback ? '今日' : formatMD(shownDate) + ' ') + 'の最高払戻';", $js);
        $this->assertStringContainsString('hits.filter(function(hit) { return hit !== best; }).slice(0, HITS_RAIL_MAX)', $js, 'あとは締切の新しい順、同じカードは重ねない');
        $this->assertLessThan(strpos($js, 'hits.filter(function(hit) { return hit !== best; })'), strpos($js, "HitCard.render(best, { bestLabel: bestLabel })"));
    }

    public function test_hits_page_has_sort_toggle_and_manshu_filter(): void
    {
        $p = $this->src('hits.php');
        $this->assertStringContainsString('<button type="button" data-sort="deadline" aria-pressed="true">締切の新しい順</button>', $p);
        $this->assertStringContainsString('<button type="button" data-sort="payout" aria-pressed="false">払戻の高い順</button>', $p);
        $this->assertStringContainsString('<input type="checkbox" id="hitsManshuOnly">万舟だけ', $p);
        $this->assertStringContainsString('all.filter(HitCard.isManshu)', $p);
        $this->assertStringContainsString('HitCard.sortByPayout(list)', $p);
        $this->assertStringContainsString('.hits-tools[hidden] { display: none; }', $p);
        $this->assertStringContainsString('HitCard.fetch(date, 500)', $p, '全件を受け取って画面の上で並べ替える');
        $this->assertStringNotContainsString('`', $p);
    }
}
