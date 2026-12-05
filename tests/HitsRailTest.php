<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../hits_lib.php';

/**
 * トップページの「今日の的中」を横スクロールのカード列にした変更(2026-12-06〜)。見た目と動きだけで、
 * 的中の判定・集計(get_hits.php の WHERE)は変えない。
 *  1. 並び: 新しく的中した順(結果確定の時刻 → 締切時刻)
 *  2. 置き場所: 場の一覧のすぐ下、注目のレースの上。もっと見るボタンは無く、最後に「すべて見る」(hits.php)
 *  3. カード: 全体が予想ページへのリンク、右上の帯(100倍以上は万舟 --gold / それ以外は的中 --navy)
 *  4. 動き: 横スクロール、PC だけ前へ/次へ、自動で流れない
 */
final class HitsRailTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    private function row(int $rid, string $type, ?string $settled, string $time): array
    {
        return ['race_id' => $rid, 'venue' => '桐生', 'date' => '2026-12-06', 'race_no' => $rid,
                'strategy_type' => $type, 'combination' => '1-2-3', 'settled_at' => $settled, 'scheduled_time' => $time];
    }

    public function test_sort_by_settled_time_then_deadline(): void
    {
        $g = hits_group_by_race([
            $this->row(1, '的中特化', '2026-12-06 21:31:00', '10:30:00'),
            $this->row(2, '的中特化', '2026-12-06 21:35:00', '11:00:00'),
            $this->row(2, 'バランス', '2026-12-06 21:36:00', '11:00:00'),   // 同じレースは遅いほうの確定時刻
            $this->row(3, '的中特化', null, '20:30:00'),                      // 確定時刻なし → 後ろ、締切の新しい順
            $this->row(4, '的中特化', null, '20:45:00'),
            $this->row(5, '的中特化', '2026-12-06 21:31:00', '15:00:00'),     // 確定時刻が同じなら締切の新しい順
        ]);
        $this->assertSame('2026-12-06 21:36:00', $g[1]['settled_at']);
        $this->assertSame(['的中特化', 'バランス'], $g[1]['strategies']);
        $this->assertSame([2, 5, 1, 4, 3], array_column(hits_sort_recent($g), 'race_id'));
        $this->assertCount(5, hits_sort_recent($g), '並べ替えだけで件数は変えない');
    }

    public function test_hits_api_keeps_judgement_and_adds_order_fields_only(): void
    {
        $api = $this->src('get_hits.php');
        $this->assertStringContainsString("\$where  = 'sr.is_hit = 1 AND sr.payout > 0' . public_exclusion_sql('r.date') . pre_deadline_sql('sr');", $api,
            '的中の条件(締切後の買い目を除く)は変えない');
        $this->assertStringContainsString('sr.created_at AS settled_at', $api);
        $this->assertStringContainsString('hits_sort_recent(hits_group_by_race(', $api);
    }

    public function test_index_places_rail_below_venue_grid_and_above_featured(): void
    {
        $idx = $this->src('index.php');
        $grid = strpos($idx, 'id="venueGrid"');
        $rail = strpos($idx, 'class="hits-strip"');
        $featured = strpos($idx, '注目のレース</h3>');
        $this->assertNotFalse($rail);
        $this->assertLessThan($rail, $grid);
        $this->assertLessThan($featured, $rail, '注目のレースは的中の列の下');
        $this->assertStringContainsString('<span id="hitsHeading">今日の的中</span>', $idx);
        foreach (['id="hitsPrev"', 'id="hitsNext"', 'class="hits-rail" id="hitsList"'] as $w) $this->assertStringContainsString($w, $idx, $w);
        $this->assertStringNotContainsString('max-height:480px', $idx, '縦スクロールの箱はやめた');
        // js/css は更新時刻の ?v= で読み込む(デプロイで更新される)
        $this->assertStringContainsString("hit-card.js?v=<?php echo (int)@filemtime(__DIR__ . '/hit-card.js'); ?>", $idx);
        $this->assertStringContainsString("style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>", $idx);
    }

    public function test_rail_behaviour_in_js(): void
    {
        $js = $this->src('home-races.js');
        $this->assertStringContainsString('var HITS_RAIL_MAX = 10;', $js);
        $this->assertStringContainsString('hits.slice(0, HITS_RAIL_MAX)', $js);
        $this->assertStringContainsString("'hits.php?date=' + encodeURIComponent(date)", $js, '最後のカードは的中一覧へ');
        $this->assertStringContainsString("'すべて見る'", $js);
        $this->assertStringNotContainsString('もっと見る', $js);
        $this->assertStringContainsString('rail.scrollBy({ left: step()', $js);
        $this->assertStringContainsString('Math.max(w * 2, Math.min(w * 3,', $js, '1回でカード2〜3枚分');
        // 見出しの決め方は前のまま
        $this->assertStringContainsString("'今日の的中 ' + formatMD(", $js);
        $this->assertStringContainsString("formatMD(shownDate) + 'の的中'", $js);
        // 自動で流さない
        foreach ([$js, $this->src('hit-card.js'), $this->src('style.css')] as $s) {
            $this->assertDoesNotMatchRegularExpression('/setInterval\([^)]*scroll|@keyframes[^{]*(hit|rail|marquee)|animation\s*:[^;]*(hit|rail|marquee)/i', $s);
        }
    }

    public function test_card_is_link_with_ribbon(): void
    {
        $c = $this->src('hit-card.js');
        $this->assertStringContainsString("document.createElement('a')", $c);
        $this->assertStringContainsString("'ai-predict.php?venue=' + encodeURIComponent(hit.venue) + '&date=' + encodeURIComponent(hit.date) +", $c);
        $this->assertStringContainsString("'&race_no=' + encodeURIComponent(hit.race_no)", $c);
        $this->assertStringContainsString('var MANSHU_ODDS = 100;', $c);
        $this->assertStringContainsString('Number(hit.odds) >= MANSHU_ODDS', $c);
        $this->assertStringContainsString("manshu ? '万舟' : '的中'", $c);

        $css = $this->src('style.css');
        $this->assertStringContainsString('.hit-card-ribbon.is-hit { background: var(--navy); }', $css);
        $this->assertStringContainsString('.hit-card-ribbon.is-manshu { background: var(--gold); }', $css);
        $this->assertMatchesRegularExpression('/\.hit-card \{[^}]*flex: 0 0 190px; width: 190px;/', $css, '1枚 約190px');
        $this->assertMatchesRegularExpression('/\.hits-rail \{[^}]*overflow-x: auto;/', $css);
        $this->assertMatchesRegularExpression('/\.hits-rail \{[^}]*min-width: 0;/', $css, 'ページ全体を横にずらさない');
        $this->assertStringContainsString('@media (hover: hover) and (pointer: fine) { .hits-nav { display: inline-flex; } }', $css,
            '前へ/次へはマウスのある画面だけ');
        $this->assertDoesNotMatchRegularExpression('/hit-card-ribbon[^}]*--lane/', $css, '帯に枠番の色は使わない');
    }

    public function test_hits_page_lists_all_hits_with_same_cards(): void
    {
        $p = $this->src('hits.php');
        $this->assertStringContainsString("preg_match('/^\\d{4}-\\d{2}-\\d{2}\$/', \$date)", $p);
        $this->assertStringContainsString('HitCard.fetch(date, 500)', $p);
        $this->assertStringContainsString('HitCard.render(hit)', $p);
        $this->assertStringNotContainsString('`', $p);
    }
}
