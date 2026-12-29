<?php
use PHPUnit\Framework\TestCase;

/**
 * 静的ファイル(js/css)のキャッシュ対策(2026-12-05〜)。
 * 更新した js/css がブラウザのキャッシュで古いまま使われないよう、ローカルの読み込みには必ず ?v= を付ける。
 *  - PHP のページ: ?v=<?= filemtime(...) ?>(ファイルの更新時刻)
 *  - 静的 HTML(login / register / upload): PHP にできない(login.php・register.php は API 名)ので、
 *    style.css の内容ハッシュ(md5 の先頭8桁)を手で書く。style.css を変えたらこのテストが落ちるので書き換える
 */
final class CacheBustingTest extends TestCase
{
    private const STATIC_HTML = ['login.html', 'register.html', 'upload.html'];

    private function root(): string
    {
        return dirname(__DIR__);
    }

    public function test_every_local_js_css_include_has_version(): void
    {
        $files = glob($this->root() . '/*.{php,html}', GLOB_BRACE);
        $this->assertNotEmpty($files);
        foreach ($files as $path) {
            $s = file_get_contents($path);
            preg_match_all('/<(?:script[^>]*\bsrc|link[^>]*\bhref)\s*=\s*"([^"]+\.(?:js|css)(?:\?[^"]*)?)"/i', $s, $m);
            foreach ($m[1] as $url) {
                if (preg_match('#^(https?:)?//#', $url)) continue;   // CDN は版番号付きの URL
                $this->assertMatchesRegularExpression('/\?v=/', $url, basename($path) . ": $url に ?v= が無い");
            }
        }
    }

    public function test_php_pages_use_file_mtime(): void
    {
        foreach (glob($this->root() . '/*.php') as $path) {
            $s = file_get_contents($path);
            preg_match_all('/(?:src|href)="([A-Za-z0-9_.-]+\.(?:js|css))\?v=([^"]*)"/', $s, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $this->assertStringContainsString('filemtime(__DIR__ . \'/' . $hit[1] . '\')', $hit[2],
                    basename($path) . ": {$hit[1]} の ?v= はそのファイルの更新時刻にする");
            }
        }
    }

    /** マイページのパスワード変更欄に、ブラウザが保存済みパスワードを自動入力しない */
    public function test_password_change_fields_are_new_password(): void
    {
        $s = file_get_contents($this->root() . '/mypage.php');
        foreach (['newPasswordInput', 'confirmPasswordInput'] as $id) {
            $this->assertMatchesRegularExpression('/<input type="password" id="' . $id . '"[^>]*autocomplete="new-password"/', $s, $id);
        }
    }

    /** 予想ページの結果欄で「的中！」の小ラベルと「的中」を二重に出さない。プラン名は Premium / Standard 表記 */
    public function test_small_wording_fixes(): void
    {
        foreach (['ai-predict.php', 'strategy.php'] as $f) {
            $s = file_get_contents($this->root() . '/' . $f);
            $this->assertStringNotContainsString("'的中！'", $s, "$f: 小ラベルの「的中！」は出さない");
            $this->assertStringContainsString('makeBanner(strat, ctx,', $s, "$f: バナーは race-result.js(2026-12-29〜)");
        }
        $js = file_get_contents($this->root() . '/race-result.js');
        $this->assertStringNotContainsString("'的中！'", $js);
        $this->assertStringContainsString("isHit ? '的中' : '不的中'", $js);
        foreach (['analysis.php', 'mypage.php', 'sidebar.php'] as $f) {
            $this->assertDoesNotMatchRegularExpression('/>[^<>;=]*(PREMIUM|STANDARD)[^<>;=]*</', file_get_contents($this->root() . '/' . $f), "$f: プラン名を大文字で出さない");
        }
    }

    public function test_static_html_style_version_matches_style_css(): void
    {
        $css = str_replace("\r\n", "\n", file_get_contents($this->root() . '/style.css'));
        $v = substr(md5($css), 0, 8);
        foreach (self::STATIC_HTML as $f) {
            $this->assertStringContainsString('href="style.css?v=' . $v . '"', file_get_contents($this->root() . '/' . $f),
                "$f: style.css を変えたら ?v=$v に書き換える");
        }
    }
}
