<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../db_retry.php';

/**
 * DB の接続が「接続数の上限」などで断られたら、0.3秒・1秒待って2回まで繋ぎ直す(2026-12-15〜。docs/server_500_20261215.md)
 */
final class DbRetryTest extends TestCase
{
    private static function refused(int $errno, string $msg = 'Too many connections'): PDOException
    {
        $e = new PDOException("SQLSTATE[HY000] [$errno] $msg", $errno);
        return $e;
    }

    public function testRetriesConnectionRefusalsTwice(): void
    {
        $calls = 0; $slept = [];
        $pdo = teiou_pdo('sqlite::memory:', null, null, null, function ($d) use (&$calls) {
            if (++$calls < 3) throw self::refused(1040);
            return new PDO($d);
        }, function (int $ms) use (&$slept) { $slept[] = $ms; });
        $this->assertInstanceOf(PDO::class, $pdo);
        $this->assertSame(3, $calls);
        $this->assertSame([300, 1000], $slept);
    }

    public function testGivesUpAfterTwoRetries(): void
    {
        $calls = 0;
        try {
            teiou_pdo('x', null, null, null, function () use (&$calls) { $calls++; throw self::refused(1203, 'max_user_connections'); },
                      function () {});
            $this->fail('例外のまま返す');
        } catch (PDOException $e) {
            $this->assertSame(3, $calls);
            $this->assertSame(1203, teiou_pdo_errno($e));
        }
    }

    public function testOtherErrorsAreNotRetried(): void
    {
        $calls = 0;
        $this->expectException(PDOException::class);
        try {
            teiou_pdo('x', null, null, null, function () use (&$calls) { $calls++; throw self::refused(1045, 'Access denied'); }, function () {});
        } finally {
            $this->assertSame(1, $calls, 'パスワード違いなどは繋ぎ直しても直らない');
        }
    }

    public function testErrnoFromMessageOrCode(): void
    {
        $this->assertSame(2002, teiou_pdo_errno(new PDOException('SQLSTATE[HY000] [2002] Connection refused')));
        $this->assertNull(teiou_pdo_errno(new PDOException('something')));
    }

    public function testEveryEndpointConnectsThroughTheRetry(): void
    {
        $root = dirname(__DIR__);
        $n = 0;
        foreach (glob($root . '/*.php') as $f) {
            $b = basename($f);
            $s = file_get_contents($f);
            if (in_array($b, ['db_retry.php', 'server_diag.php'], true)) continue;   // 調べる窓口は、断られたことをそのまま返す
            $this->assertStringNotContainsString('new PDO(', $s, "$b は teiou_pdo() で繋ぐ");
            if (strpos($s, 'teiou_pdo(') !== false) {
                $n++;
                $this->assertStringContainsString("require_once __DIR__ . '/db_retry.php';", $s, $b);
            }
        }
        $this->assertGreaterThanOrEqual(35, $n);
    }
}
