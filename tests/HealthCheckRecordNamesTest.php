<?php
use PHPUnit\Framework\TestCase;

/**
 * healthcheck.py が記録に使う項目の名前は、すべて health_check.php の受け付けの一覧(HC_CHECK_NAMES)と
 * 管理画面の表示名($HC_NAMES)に入っていること。
 * 2026-12-13 blocked が受け付けの一覧に無く 400 になり、毎時のヘルスチェックがそこで止まっていた。
 */
final class HealthCheckRecordNamesTest extends TestCase
{
    private static function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    /** healthcheck.py の record(日付, '名前', ...) / handle(日付, '名前', ...) の名前 */
    private static function usedNames(): array
    {
        preg_match_all("/\b(?:record|handle)\(\s*\w+,\s*'([a-z_]+)'/", self::src('healthcheck.py'), $m);
        return array_values(array_unique($m[1]));
    }

    public function testEveryNameUsedByHealthcheckIsAccepted(): void
    {
        $used = self::usedNames();
        sort($used);
        // 抜き出しが空振りしていないこと(今使っている名前は全部見つかる)
        $this->assertSame(['blocked', 'completeness', 'odds', 'racelist', 'results', 'schedule'], $used);

        $this->assertMatchesRegularExpression('/const HC_CHECK_NAMES = \[([^\]]*)\];/', self::src('health_check.php'));
        preg_match('/const HC_CHECK_NAMES = \[([^\]]*)\];/', self::src('health_check.php'), $m);
        preg_match_all("/'([a-z_]+)'/", $m[1], $acc);
        $this->assertStringContainsString('!in_array($check, HC_CHECK_NAMES, true)', self::src('health_check.php'));

        preg_match('/\$HC_NAMES\s*=\s*\[(.*?)\];/s', self::src('admin.php'), $a);
        preg_match_all("/'([a-z_]+)'\s*=>/", $a[1] ?? '', $shown);

        foreach ($used as $name) {
            $this->assertContains($name, $acc[1], "health_check.php の HC_CHECK_NAMES に $name が無い(記録が 400 になる)");
            $this->assertContains($name, $shown[1], "admin.php の \$HC_NAMES に $name が無い");
        }
    }

    public function testRecordFailureDoesNotStopTheRun(): void
    {
        $py = self::src('healthcheck.py');
        $this->assertMatchesRegularExpression('/def record\(.*?try:\s*\n(?:\s*#[^\n]*\n)?\s*api_retry\.request\(\'POST\', HEALTH_URL.*?except Exception as e:.*?RECORD_ERRORS\.append/s', $py);
        $this->assertStringContainsString('return 1 if (ALERTS or RECORD_ERRORS) else 0', $py);
    }
}
