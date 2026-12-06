<?php
use PHPUnit\Framework\TestCase;

/**
 * 戦略の表示色をサイト全体で1か所(strategy-colors.js)にまとめていることの静的チェック。
 *  - [2026-12-05] 戦略を枠番の赤・緑・青・金で塗り分けない。見出し帯・線は4戦略とも --navy、
 *    グラフの線・凡例だけ strategyChartColor()(style.css の --chart-1〜4。枠番色と似ない落ち着いた4色)
 *  - 戦略色を使うページは strategy-colors.js を読み込み、独自の色定義を持たない
 *  - WAF 制約: テンプレートリテラル不可
 */
final class StrategyColorsTest extends TestCase
{
    private const PAGES = ['ai-predict.php', 'strategy.php', 'performance.php', 'index.php'];

    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_palette_defines_the_four_strategy_colors(): void
    {
        $js = $this->src('strategy-colors.js');
        $types = ['的中特化' => 1, 'バランス' => 2, '一撃重視' => 3, '絞り込み' => 4];
        foreach ($types as $type => $n) {
            $this->assertMatchesRegularExpression("/'" . $type . "':\s*\{\s*main:\s*'var\(--navy\)',\s*bg:\s*'var\(--navy-weak\)',\s*chart:\s*'var\(--chart-$n\)'/u", $js, $type);
        }
        $this->assertStringNotContainsString('--lane', $js, '戦略に枠番の色を使わない');
        $this->assertStringContainsString('function strategyChartColor(', $js);
        // グラフ用の4色は枠番の6色・金と別の色
        $css = $this->src('style.css');
        preg_match_all('/--(lane[1-6]|gold): (#[0-9a-f]{6});/', $css, $lane);
        for ($n = 1; $n <= 4; $n++) {
            $this->assertMatchesRegularExpression("/--chart-$n: #[0-9a-f]{6};/", $css);
            preg_match("/--chart-$n: (#[0-9a-f]{6});/", $css, $c);
            $this->assertNotContains($c[1], $lane[2], "--chart-$n が枠番色と同じ");
        }
        $this->assertDoesNotMatchRegularExpression('/--st-(tokka|balance|ichigeki|shibori):/', $css, '戦略を枠番色で塗る旧定義は撤去');
        // グラフ・凡例だけが色分けを使う
        // 2026-12-06〜 グラフ・凡例の関数は performance-charts.js(管理画面と共通)。既定の色は strategyChartColor
        $charts = $this->src('performance-charts.js');
        $this->assertStringContainsString('var colorOf = opts.colorOf || strategyChartColor;', $charts);
        $this->assertStringContainsString('var color = colorOf(type);', $charts);
        $this->assertStringContainsString('dot.style.background = colorOf(t);', $charts);
        $this->assertStringNotContainsString('`', $charts, 'WAF: テンプレートリテラル不可');
        $this->assertStringContainsString('performance-charts.js', $this->src('performance.php'));
        $this->assertStringContainsString('function strategyColor(', $js);
        $this->assertStringContainsString('function strategyBgColor(', $js);
        $this->assertStringNotContainsString('`', $js, 'WAF: テンプレートリテラル不可');
    }

    public function test_pages_load_palette_and_have_no_own_strategy_colors(): void
    {
        foreach (self::PAGES as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('src="strategy-colors.js', $s, "$f が strategy-colors.js を読み込む");
            // 戦略名の直後に色コードを書く独自定義(例 '的中特化': '#0055a4' / color: '#2563eb')が無い
            $this->assertDoesNotMatchRegularExpression(
                "/(的中特化|バランス|一撃重視|絞り込み)'[^\\n]{0,40}#[0-9a-fA-F]{6}/u", $s, "$f に戦略色の独自定義");
        }
        $home = $this->src('hit-card.js');   // 的中カードの戦略の印(2026-12-06 に home-races.js から移した)
        $this->assertDoesNotMatchRegularExpression("/(的中特化|バランス|一撃重視|絞り込み)'[^\\n]{0,40}#[0-9a-fA-F]{6}/u", $home);
        $this->assertStringContainsString('strategyColor(type)', $home);
    }

    public function test_palette_is_loaded_before_inline_use(): void
    {
        foreach (['ai-predict.php', 'strategy.php', 'performance.php'] as $f) {
            $s = $this->src($f);
            preg_match('/strategy(?:Defs|Color|ChartColor)\(/', $s, $m, PREG_OFFSET_CAPTURE);
            $use = $m[0][1];
            $this->assertLessThan($use, strpos($s, 'src="strategy-colors.js'), "$f: 定義の読み込みが使用より前");
        }
        $idx = $this->src('index.php');
        $this->assertLessThan(strpos($idx, 'src="home-races.js'), strpos($idx, 'src="strategy-colors.js'));
        $this->assertLessThan(strpos($idx, 'src="hit-card.js'), strpos($idx, 'src="strategy-colors.js'));
        $this->assertLessThan(strpos($idx, 'src="home-races.js'), strpos($idx, 'src="hit-card.js'));
        $hits = $this->src('hits.php');
        $this->assertLessThan(strpos($hits, 'src="hit-card.js'), strpos($hits, 'src="strategy-colors.js'));
    }

    public function test_hits_heading_shows_date_and_fallback(): void
    {
        $this->assertStringContainsString('id="hitsHeading"', $this->src('index.php'));
        $js = $this->src('home-races.js');
        $this->assertStringContainsString("'今日の的中 ' + formatMD(", $js);
        $this->assertStringContainsString("'の的中(本日分は集計前)'", $js);
        $this->assertStringNotContainsString('`', $js, 'WAF: テンプレートリテラル不可');
    }
}
