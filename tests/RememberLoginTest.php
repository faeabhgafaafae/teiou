<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MysqlCompatPdo.php';
require_once __DIR__ . '/../remember_login.php';

/** ログインしたままにする(30日間。2026-12-29〜。remember_login.php) */
final class RememberLoginTest extends TestCase
{
    private const T0 = 1798500000;

    private function src(string $f): string { return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $f)); }

    private function db(): PDO
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO users VALUES (7), (8)');
        remember_ensure_table($pdo);
        return $pdo;
    }

    private function rows(PDO $pdo): array { return $pdo->query('SELECT * FROM remember_tokens')->fetchAll(PDO::FETCH_ASSOC); }

    public function test_only_hash_is_stored_and_tokens_are_random(): void
    {
        $pdo = $this->db();
        $a = remember_issue($pdo, 7, self::T0);
        $b = remember_issue($pdo, 7, self::T0);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $a['token']);
        $this->assertNotSame($a['token'], $b['token']);
        $this->assertSame(self::T0 + 30 * 86400, $a['expires']);
        $r = remember_consume($pdo, $a['token'], self::T0 + 10);
        $dump = json_encode($this->rows($pdo));
        foreach ([$a['token'], $b['token'], $r['token']] as $t) $this->assertStringNotContainsString($t, $dump, 'DB にトークンそのものを置かない');
        $this->assertStringContainsString(hash('sha256', $r['token']), $dump);
    }

    public function test_token_is_replaced_on_each_use_without_extending_expiry(): void
    {
        $pdo = $this->db();
        $t = remember_issue($pdo, 7, self::T0);
        $day = 86400;
        $r1 = remember_consume($pdo, $t['token'], self::T0 + 10 * $day);
        $r2 = remember_consume($pdo, $r1['token'], self::T0 + 29 * $day);
        $this->assertSame([7, 7], [$r1['user_id'], $r2['user_id']]);
        $this->assertCount(3, array_unique([$t['token'], $r1['token'], $r2['token']]));
        $this->assertSame([$t['expires'], $t['expires']], [$r1['expires'], $r2['expires']], '期限は延びない');
        $this->assertCount(1, $this->rows($pdo));
        $this->assertNull(remember_consume($pdo, $r2['token'], self::T0 + 30 * $day), '30日で切れる');
        $this->assertSame([], $this->rows($pdo), '期限切れは消す');
    }

    public function test_parallel_requests_with_the_same_token_stay_logged_in(): void
    {
        $pdo = $this->db();
        $t = remember_issue($pdo, 7, self::T0)['token'];
        $first = remember_consume($pdo, $t, self::T0 + 100);
        $second = remember_consume($pdo, $t, self::T0 + 100 + REMEMBER_GRACE_SEC);
        $this->assertSame(7, $second['user_id']);
        $this->assertNull($second['token'], '2つ目には新しいトークンを渡さない');
        $this->assertNotNull(remember_consume($pdo, $first['token'], self::T0 + 200), '1つ目に渡したトークンは使える');
    }

    public function test_replayed_old_token_revokes_the_login(): void
    {
        $pdo = $this->db();
        $t = remember_issue($pdo, 7, self::T0)['token'];
        $other = remember_issue($pdo, 7, self::T0)['token'];
        $new = remember_consume($pdo, $t, self::T0 + 100)['token'];
        $this->assertNull(remember_consume($pdo, $t, self::T0 + 101 + REMEMBER_GRACE_SEC));
        $this->assertNull(remember_consume($pdo, $new, self::T0 + 200), '盗まれた疑いのあるトークンは新しい方も無効');
        $this->assertNotNull(remember_consume($pdo, $other, self::T0 + 200), 'ほかの端末はそのまま');
    }

    public function test_revoke_and_invalid_tokens(): void
    {
        $pdo = $this->db();
        $a = remember_issue($pdo, 7, self::T0)['token'];
        $b = remember_issue($pdo, 7, self::T0)['token'];
        $c = remember_issue($pdo, 8, self::T0)['token'];
        remember_revoke($pdo, $a);   // ログアウト: その端末だけ
        $this->assertNull(remember_consume($pdo, $a, self::T0 + 1));
        $b = remember_consume($pdo, $b, self::T0 + 1)['token'];
        remember_revoke_user($pdo, 7);   // パスワードの変更: その会員の全部
        $this->assertNull(remember_consume($pdo, $b, self::T0 + 2));
        $c = remember_consume($pdo, $c, self::T0 + 2)['token'];
        foreach (['', 'x', str_repeat('0', 64), hash('sha256', $c), $c . "\n"] as $bad) $this->assertNull(remember_consume($pdo, $bad, self::T0 + 3));
        $pdo->exec('DELETE FROM users WHERE id = 8');
        $this->assertNull(remember_consume($pdo, $c, self::T0 + 3), '退会した会員');
    }

    public function test_wiring_and_unchanged_protections(): void
    {
        $lib = $this->src('remember_login.php');
        $this->assertStringContainsString("'secure' => true, 'httponly' => true, 'samesite' => 'Lax'", $lib);
        $this->assertLessThan(strpos($lib, "\$_SESSION['user_id'] = \$r['user_id'];"), strpos($lib, 'session_regenerate_id(true);'));
        $auth = $this->src('auth.php');
        $this->assertStringContainsString("'lifetime' => 0,", $auth, 'チェックしないときは今までどおり');
        $this->assertStringContainsString("session_start();\n    remember_restore_session();", $auth);
        $login = $this->src('login.php');
        // 回数制限 → パスワードの確認 → セッションIDの作り直し → トークン、の順
        $order = array_map(fn($x) => strpos($login, $x), ['>= 10', 'password_verify(', 'session_regenerate_id(true);', 'remember_on_login(']);
        $sorted = $order; sort($sorted);
        $this->assertNotContains(false, $order);
        $this->assertSame($sorted, $order);
        $this->assertStringContainsString("(\$input['remember'] ?? false) === true", $login);
        $out = $this->src('logout.php');
        $this->assertLessThan(strpos($out, 'session_destroy()'), strpos($out, 'remember_forget();'));
        $pw = $this->src('update_password.php');
        $this->assertLessThan(strpos($pw, '$pdo->commit();'), strpos($pw, 'remember_revoke_user('), 'パスワードの更新と同じトランザクション');
        $this->assertStringContainsString('remember_forget();', $this->src('register.php'));
        $html = $this->src('login.html');
        $this->assertStringContainsString('<input type="checkbox" id="remember">ログインしたままにする(30日間)', $html, '初めはチェックなし');
        $this->assertStringContainsString("remember: document.getElementById('remember').checked", $html);
    }
}
