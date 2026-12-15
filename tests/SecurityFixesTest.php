<?php
use PHPUnit\Framework\TestCase;

/**
 * セキュリティの修正(2026-12-06〜)
 *  1. ログインの回数制限は REMOTE_ADDR だけで数える(X-Forwarded-For などは偽装できるため使わない)
 *  2. セッションの Cookie に SameSite=Lax・Secure・HttpOnly を明示する
 *  3. ログインが必要な更新の API は、画面の fetch だけが付けるヘッダーの無いリクエストを断る
 *  4. 同じサイトからしか呼ばない API に Access-Control-Allow-Origin: * を付けない
 */
final class SecurityFixesTest extends TestCase
{
    private const WRITE_APIS = [
        'toggle_favorite.php'  => 'app.js',
        'save_user_pick.php'   => 'my-picks.php',
        'delete_user_pick.php' => 'my-picks.php',
        'update_plan.php'      => 'mypage.php',
        'update_password.php'  => 'mypage.php',
    ];

    private function src(string $f): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $f));
    }

    public function test_login_rate_limit_uses_remote_addr_only(): void
    {
        $s = $this->src('login.php');
        $this->assertStringContainsString("\$ip       = \$_SERVER['REMOTE_ADDR'] ?? 'unknown';", $s);
        $this->assertDoesNotMatchRegularExpression('/\$_SERVER\[\'HTTP_(X_FORWARDED_FOR|CLIENT_IP|X_REAL_IP)\'\]/', $s, '偽装できるヘッダーは使わない');
    }

    public function test_session_cookie_flags(): void
    {
        $s = $this->src('auth.php');
        foreach (["'secure'   => true", "'httponly' => true", "'samesite' => 'Lax'"] as $flag) {
            $this->assertStringContainsString($flag, $s);
        }
        $this->assertLessThan(strpos($s, 'session_start();'), strpos($s, 'session_set_cookie_params('), 'session_start の前に設定する');
        foreach (glob(dirname(__DIR__) . '/*.php') as $f) {
            if (basename($f) === 'auth.php') continue;
            $this->assertStringNotContainsString('session_start(', file_get_contents($f), basename($f) . ' は auth.php 経由でセッションを始める');
        }
    }

    public function test_write_apis_require_same_site_header(): void
    {
        $auth = $this->src('auth.php');
        $this->assertStringContainsString("const SAME_SITE_HEADER = 'X-Teiou-Request';", $auth);
        $this->assertStringContainsString("\$_SERVER['HTTP_X_TEIOU_REQUEST'] ?? '') !== '1'", $auth);
        $this->assertStringContainsString("REQUEST_METHOD'] ?? '') !== 'POST'", $auth);
        foreach (self::WRITE_APIS as $api => $page) {
            $s = $this->src($api);
            $this->assertStringContainsString('require_same_site_post();', $s, $api);
            foreach (['get_db()', 'new PDO(', 'teiou_pdo(', 'file_get_contents(\'php://input\')'] as $later) {
                if (($p = strpos($s, $later)) !== false) {
                    $this->assertLessThan($p, strpos($s, 'require_same_site_post();'), "$api: $later より前に確かめる");
                }
            }
            $this->assertMatchesRegularExpression(
                "/fetch\('" . preg_quote($api, '/') . "', \{\s*method: 'POST',\s*headers: \{[^}]*'X-Teiou-Request': '1'/",
                $this->src($page), "$page から $api を呼ぶときにヘッダーを付ける");
        }
    }

    public function test_no_wildcard_cors(): void
    {
        foreach (glob(dirname(__DIR__) . '/*.php') as $f) {
            $this->assertStringNotContainsString('Access-Control-Allow-Origin', file_get_contents($f), basename($f));
        }
    }
}
