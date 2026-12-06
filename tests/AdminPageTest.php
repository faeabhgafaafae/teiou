<?php
use PHPUnit\Framework\TestCase;

/**
 * 管理画面(admin.php)の見せ方(2026-12-06〜)。数字・判定のロジックは変えず、目次・表の列・注記の折りたたみだけ。
 */
final class AdminPageTest extends TestCase
{
    private function src(): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/admin.php'));
    }

    public function test_toc_links_every_section_and_detail_pages(): void
    {
        $s = $this->src();
        $toc = substr($s, strpos($s, '<nav class="toc"'), strpos($s, '</nav>') - strpos($s, '<nav class="toc"'));
        preg_match_all('/href="#(sec-[a-z]+)"/', $toc, $m);
        $this->assertCount(8, $m[1]);
        foreach ($m[1] as $id) $this->assertStringContainsString('id="' . $id . '"', $s, "目次のリンク先 $id");
        $this->assertStringContainsString('href="shadow_status.php"', $toc, '影運用へのリンクを目次にも');
        $this->assertStringContainsString('href="replay_status.php"', $toc, '再現成績へのリンクを目次にも');
        $this->assertLessThan(strpos($s, 'id="sec-today"'), strpos($s, '<nav class="toc"'), '目次はページの一番上');
    }

    public function test_shadow_strategy_table_is_split_and_names_do_not_wrap(): void
    {
        $s = $this->src();
        $this->assertStringContainsString('<th class="grp" colspan="3">的中率</th><th class="grp" colspan="3">回収率</th>', $s);
        $this->assertStringContainsString('array_slice($cells, 1, 7)', $s, '主の表は 戦略・レース数・的中率(本番・影・差)・回収率(本番・影・差)');
        $this->assertStringContainsString('array_slice($cells, 8)', $s, '参考の列は折りたたみの別の表');
        $this->assertStringContainsString('<summary>参考の列(判定には使わない)', $s);
        $this->assertStringContainsString('td.name, th.name { white-space: nowrap;', $s, '戦略名は折り返さない');
        $this->assertGreaterThanOrEqual(3, substr_count($s, '<td class="name">'), '影運用・戦略ロジック・直近7日の戦略名');
        $this->assertStringNotContainsString('AV_SHADOW_STRAT_COLS', $s);
    }

    public function test_internal_names_are_moved_into_details(): void
    {
        $s = $this->src();
        // 「詳しく」の外の本文(<details> の中を除く)に内部の名前を出さない
        $outside = preg_replace('#<details class="more">.*?</details>#s', '', substr($s, strpos($s, '<body>'), strpos($s, '<!-- ── ツールリンク一覧') - strpos($s, '<body>')));
        $outside = preg_replace(['#<\?(php|=).*?\?>#s', '#<!--.*?-->#s'], '', $outside);   // PHP とコメントは画面に出ない
        foreach (['design_', 'model_ref', 'PUBLIC_SHOW_DATA_NOTES', 'PUBLIC_EXCLUDE_LEAK_PERIODS', 'model_switch.php', 'data_quality.php', 'healthcheck.yml', 'generate_strategies.php', 'predictions_v2'] as $name) {
            $this->assertStringNotContainsString($name, $outside, "$name は「詳しく」へ");
        }
        $this->assertGreaterThanOrEqual(6, substr_count($s, '<details class="more">'));
    }

    public function test_consecutive_issue_days_are_merged(): void
    {
        $s = $this->src();
        preg_match('/function admin_merge_issue_rows\(array \$rows\): array \{.*?\n\}\n/s', $s, $m);
        $this->assertNotEmpty($m);
        if (!function_exists('admin_merge_issue_rows')) eval($m[0]);
        $gap = ['type' => 'gap'];
        $rows = [['date' => '2026-12-01', 't' => ['races' => 1], 'issue' => null]];
        for ($d = 29; $d >= 19; $d--) $rows[] = ['date' => '2026-11-' . $d, 't' => null, 'issue' => $gap];
        $rows[] = ['date' => '2026-11-18', 't' => ['races' => 1], 'issue' => null];
        $out = admin_merge_issue_rows($rows);
        $this->assertCount(3, $out);
        $this->assertSame('2026-11-19〜11-29', $out[1]['date'], '11/19〜11/29 欠損 を1行に');
        $this->assertNull($out[1]['t']);
        $this->assertStringContainsString('$top1_rows = admin_merge_issue_rows($top1_rows);', $s);
    }

    public function test_internal_model_and_file_names_are_hidden_in_table_text(): void
    {
        $s = $this->src();
        preg_match('/function admin_plain\(string \$s\): string \{.*?\n\}\n/s', $s, $m);
        $this->assertNotEmpty($m);
        if (!function_exists('admin_plain')) eval($m[0]);
        $this->assertSame('影 均等配分 / 欠損。', admin_plain('影 均等配分(v3w_cal_a_eq) / 欠損(design_scrape_block_20261130.md)。'));
        $this->assertSame('確率比例 2026-12-06', admin_plain('確率比例(v3w_cal_a) 2026-12-06'));
        $this->assertStringContainsString('htmlspecialchars(admin_plain($iss[\'text\']))', $s, 'データ品質の注意の文');
        $this->assertStringContainsString('<table class="dash judge">', $s, '判定の表は条件の列が縦に崩れない幅');
        $this->assertStringContainsString('htmlspecialchars(admin_plain(av_shadow_choice_text(', $s, '案の選択の一文');
        $this->assertStringContainsString('table.dash.judge td:first-child { min-width: 13em;', $s);
    }
}
