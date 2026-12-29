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
        $this->assertCount(9, $m[1]);
        foreach ($m[1] as $id) $this->assertStringContainsString('id="' . $id . '"', $s, "目次のリンク先 $id");
        $this->assertStringContainsString('href="shadow_status.php"', $toc, '影運用へのリンクを目次にも');
        $this->assertStringContainsString('href="performance_admin.php"', $toc, '成績の内訳へのリンクを目次にも');
        $this->assertLessThan(strpos($s, 'id="sec-today"'), strpos($s, '<nav class="toc"'));
        $this->assertLessThan(strpos($s, '<nav class="toc"'), strpos($s, 'id="sec-now"'), '「いまの状態」がページの一番上');
    }

    public function test_waiting_jobs_are_shown_as_waiting(): void
    {
        $src = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../admin.php'));
        $this->assertStringContainsString("return status === 'pending' || status === 'waiting' || status === 'requested';", $src);
        $this->assertStringContainsString("if (isWaiting(status)) return '<span class=\"job-badge waiting\">待機中</span>';", $src);
        $this->assertStringContainsString("var t = isWaiting(r.status) ? '待機中' :", $src);
    }

    public function test_strategy_names_do_not_wrap(): void
    {
        $s = $this->src();
        $this->assertStringContainsString('td.name, th.name { white-space: nowrap;', $s, '戦略名は折り返さない');
        $this->assertGreaterThanOrEqual(2, substr_count($s, '<td class="name">'), '戦略ロジック・直近7日の戦略名');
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
        $this->assertSame('確率を補正版 v3wに変更', admin_plain('確率を較正済み v3wに変更'));
        $this->assertSame('確率比例 2026-12-06', admin_plain('確率比例(v3w_cal_a) 2026-12-06'));
        $this->assertStringContainsString('htmlspecialchars(admin_plain($iss[\'text\']))', $s, 'データ品質の注意の文');
        foreach (['§', '本番の買い目には使っていません', '再現成績 &rarr;', '、、', '(2026-09-29〜)', 'リーク込み期間を含みます'] as $old) {
            $this->assertStringNotContainsString($old, $s, "古い説明: $old");
        }
        $this->assertStringContainsString('href="race_payout_check.php"', $s);
    }
}
