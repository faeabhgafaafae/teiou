<?php
use PHPUnit\Framework\TestCase;

/**
 * 見た目の統一(2026-12-05〜)の静的チェック。
 *  - 色は style.css の :root にまとめ、各ページ(インラインの <style>・JS の色指定を含む)は var(--…) だけを使う
 *  - Tailwind の初期色(#16a34a #dc2626 #2563eb など)を使わない
 */
final class DesignTokensTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    private function src(string $f): string
    {
        return file_get_contents($this->root() . '/' . $f);
    }

    /** 画面を作るファイル(PHP・HTML・CSS・JS。tests・vendor・tools は除く) */
    private function uiFiles(): array
    {
        $out = [];
        foreach (glob($this->root() . '/*.{php,html,css,js}', GLOB_BRACE) as $p) {
            $f = basename($p);
            if ($f === 'config.php') continue;
            $out[] = $f;
        }
        $this->assertNotEmpty($out);
        return $out;
    }

    public function test_palette_is_defined_in_root(): void
    {
        $css = $this->src('style.css');
        $expect = [
            'navy' => '#0055a4', 'ink' => '#1d2430', 'sub' => '#5b6472', 'line' => '#d9dee5', 'bg' => '#f4f6f9',
            'surface' => '#ffffff', 'gold' => '#b8860b', 'minus' => '#c0392b',
            'lane1' => '#ffffff', 'lane2' => '#1a1a1a', 'lane3' => '#e60012', 'lane4' => '#0068b7', 'lane5' => '#ffd800', 'lane6' => '#00a040',
        ];
        foreach ($expect as $name => $hex) {
            $this->assertStringContainsString("--$name: $hex;", $css, "--$name");
        }
    }

    public function test_pages_use_variables_not_hex_colors(): void
    {
        foreach ($this->uiFiles() as $f) {
            $s = $this->src($f);
            if ($f === 'style.css') {
                $s = preg_replace('/:root\s*\{[^}]*\}/', '', $s, 1);   // パレットの定義そのものは除く
            }
            // &#128274; のような文字参照・href="#id" は色ではない
            preg_match_all('/(?<![&\w])#(?:[0-9a-fA-F]{6}|[0-9a-fA-F]{3})(?![0-9a-zA-Z_-])/', $s, $m);
            $this->assertSame([], $m[0], "$f に16進の色指定が残っている");
        }
    }

    /** 角丸は 4px(ボタン・タグ・入力欄・R番号タブ)と 8px(カード)だけ。50% は円(スピナー・点・丸アイコン) */
    public function test_radius_shadow_gradient_are_quiet(): void
    {
        foreach ($this->uiFiles() as $f) {
            $s = $this->src($f);
            preg_match_all('/border-radius\s*:\s*([^;"\'}]+)/', $s, $m);
            foreach ($m[1] as $v) {
                foreach (preg_split('/\s+/', trim($v)) as $part) {
                    $this->assertContains($part, ['4px', '8px', '0', '50%'], "$f: border-radius $v");
                }
            }
            $this->assertStringNotContainsString('box-shadow', $s, "$f: 影は使わず罫線で区切る");
            $this->assertStringNotContainsString('linear-gradient', $s, "$f: グラデーションは単色に");
        }
        $css = $this->src('style.css');
        $body = substr($css, strpos($css, "body {"), 300);
        $this->assertStringNotContainsString('data:image/svg', substr($body, 0, strpos($body, '}')), '波模様は body の背景に敷かない');
        $this->assertStringContainsString('header::after', $css, '波模様はヘッダー直下の帯だけ');
        $this->assertStringContainsString('.venue-banner { background: var(--navy);', $this->src('races.php'));
    }

    /** UI に絵文字を使わない(アイコンは Font Awesome)。▶ ◀ ⬇ は iPhone で絵文字表示になるので同じ扱い */
    public function test_no_emoji_in_ui(): void
    {
        $emoji = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}\x{2B00}-\x{2BFF}\x{23E9}-\x{23FA}\x{25B6}\x{25C0}\x{FE0F}]/u';
        foreach ($this->uiFiles() as $f) {
            $s = $this->src($f);
            // &#128274; のような文字参照も実体に戻して調べる
            $decoded = preg_replace_callback('/&#(\d+);|&#x([0-9a-fA-F]+);/', function ($m) {
                return mb_chr($m[1] !== '' ? (int)$m[1] : hexdec($m[2]), 'UTF-8');
            }, $s);
            preg_match_all($emoji, $decoded, $m);
            $this->assertSame([], $m[0], "$f に絵文字が残っている");
        }
        foreach (['ai-predict.php', 'strategy.php'] as $f) {
            $this->assertStringContainsString("var POS_LABELS = ['1着', '2着', '3着'];", $this->src($f));
        }
        foreach (['ai-predict.php', 'predictions.php', 'predict.php', 'strategy.php', 'prediction-factors.js'] as $f) {
            $this->assertStringContainsString('fa-solid fa-lock', $this->src($f), "$f: 鍵は Font Awesome");
        }
        $this->assertStringContainsString('解説を作成中', $this->src('ai-predict.php'));
        $this->assertStringContainsString('fa-spinner fa-spin', $this->src('ai-predict.php'));
        $this->assertStringContainsString('生成AIで作成しています', $this->src('ai-predict.php'), '見出しから AI を外し、本文の注記で伝える');
        foreach (['my-picks.php', 'mypage.php'] as $f) {
            $this->assertDoesNotMatchRegularExpression("/しました！/u", $this->src($f), "$f: 成功メッセージに「！」を付けない");
        }
    }

    public function test_wording_and_auth_pages_match_site(): void
    {
        $idx = $this->src('index.php');
        $this->assertStringContainsString("echo \$pageDate === \$today ? '開催中のレース場' : htmlspecialchars(date('n/j', strtotime(\$pageDate))", $idx,
            '表示日が今日でない時は見出しを日付にする');
        $this->assertStringContainsString("'場 開催 / 該当'", $this->src('app.js'));
        $this->assertStringContainsString('var PAGE_IS_TODAY = ', $idx, '開催中かどうかは見出しと同じくサーバーの日付で決める');
        foreach (['login.html', 'register.html'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('<link rel="stylesheet" href="style.css?v=', $s, "$f: 共通のヘッダー・背景");
            $this->assertStringContainsString('<img src="艇王.jpg"', $s, "$f: ロゴ入りヘッダー");
            $this->assertDoesNotMatchRegularExpression('/^header \{/m', $s, "$f: 独自のヘッダー装飾を持たない");
        }
    }

    /** スマホ(幅375px)の予想ページ・トップ */
    public function test_mobile_prediction_and_top(): void
    {
        $s = $this->src('ai-predict.php');
        $this->assertStringContainsString("var rateLabels = ['3連対率', '1着率', '2着率', '3着率'];", $s, '各艇の数字にスマホでも見出し');
        $mq = substr($s, strpos($s, '@media (max-width: 600px) {'), 1500);   // 見出し行を隠すスマホ幅で、数字ごとの見出しを出す
        $this->assertStringContainsString('.pred-table-header { display: none; }', $mq);
        $this->assertStringContainsString('.pred-rate-label { display: block; }', $mq);
        $this->assertStringContainsString('1着確率と予想の根拠はStandard以上で見られます', $s, '鍵の案内は一覧の上に1回だけ');
        $this->assertMatchesRegularExpression('/if \(!locked\) \{\s*row\.appendChild\(scoreEl\);\s*row\.appendChild\(stackWrap\);/', $s, '未ログイン・無料は各艇の鍵と空のバーを出さない');

        $app = $this->src('app.js');
        $this->assertStringContainsString("var inactive = filteredVenues.filter(function(name) { return !venueMap[name]; });", $app, '非開催の場は後ろにまとめる');
        $this->assertStringContainsString("'非開催の場も表示(' + inactive.length + '場)'", $app);
        $this->assertStringContainsString('var showInactiveVenues = false;', $app, '初期表示では隠す');
    }

    /** 本文は 15px、補足ラベルも最小 12px。確率・オッズ・金額の数字は等幅(tabular-nums) */
    public function test_type_sizes(): void
    {
        $css = $this->src('style.css');
        $body = substr($css, strpos($css, 'body {'), 400);
        $this->assertStringContainsString('font-size: 15px;', $body);
        $this->assertStringContainsString('font-variant-numeric: tabular-nums;', $body);
        foreach ($this->uiFiles() as $f) {
            $s = $this->src($f);
            preg_match_all('/font-size\s*[:=]\s*["\']?(\d+(?:\.\d+)?)(px)?/', $s, $m);
            foreach ($m[1] as $v) {
                $this->assertGreaterThanOrEqual(12, (float)$v, "$f: font-size {$v}px は 12px 未満");
            }
        }
    }

    public function test_lane_colors_follow_the_official_six(): void
    {
        foreach (['ai-predict.php', 'predict.php', 'predictions.php', 'racelist.php', 'races.php', 'result.php'] as $f) {
            $s = $this->src($f);
            for ($n = 1; $n <= 6; $n++) {
                $this->assertMatchesRegularExpression("/\\.waku-$n \\{ background: var\\(--lane$n\\);/", $s, "$f .waku-$n");
            }
        }
    }
}
