<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../scrape_blocks_lib.php';

/**
 * 公式サイトの 403 で止まった回の記録・やり直し(2026-12-13〜。docs/scrape_403_20261213.md)。
 */
final class ScrapeBlocksTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    private function add(string $kind, string $job, int $attempt, string $at, string $region = 'us-east-1'): ?string
    {
        return scrape_blocks_add($this->pdo, ['kind' => $kind, 'job' => $job, 'attempt' => $attempt, 'run_id' => '48963504208',
                                              'region' => $region], '2026-12-13 ' . $at);
    }

    private static function yml(): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/.github/workflows/live.yml'));
    }

    public function testSummaryCountsStoppedRecoveredAndUnrecovered(): void
    {
        $this->assertNull($this->add('blocked', 'scrape_live', 1, '09:45:30'));
        $this->assertNull($this->add('recovered', 'scrape_live', 2, '09:58:00', 'eastus2'));
        $this->assertNull($this->add('blocked', 'fetch_results_live', 1, '12:00:20'));
        $this->assertNull($this->add('blocked', 'fetch_results_live', 2, '12:01:40', 'us-west-2'));
        $this->assertNull($this->add('blocked', 'pregenerate_upcoming', 1, '16:39:00'));
        $this->assertNull($this->add('skipped', 'pregenerate_upcoming', 1, '16:39:05'));
        $s = scrape_blocks_summary($this->pdo, '2026-12-13');
        $this->assertSame([3, 1, 2, 1, 1], [$s['stopped'], $s['recovered'], $s['unrecovered'], $s['retry_blocked'], $s['skipped']]);
        $this->assertTrue($s['alert'], 'やり直しでも取れなかった回があるので警告');
        $this->assertSame(['stopped' => 1, 'recovered' => 1, 'unrecovered' => 0], $s['by_job']['scrape_live']);
        $this->assertSame('09:45 scrape_live blocked(最初) us-east-1', $s['events'][0]);
        $this->assertStringContainsString('403 で止まった 3回 / やり直しで取れた 1回 / 取れなかった 2回', scrape_blocks_detail($s));
        $this->assertSame([], scrape_blocks_summary($this->pdo, '2026-12-12')['by_job']);
    }

    /** 2026-12-13〜 警告は、やり直しでも取れなかった回(やり直しも403・やり直す時間なし)があるときだけ。止まった回数では警告しない */
    public function testAlertOnlyWhenARetryDidNotRecover(): void
    {
        foreach (['09:45:30', '11:00:30', '13:15:30', '19:30:30'] as $t) {
            $this->add('blocked', 'scrape_live', 1, $t);
            $this->add('recovered', 'scrape_live', 2, substr($t, 0, 3) . '55:00', 'eastus2');
        }
        $s = scrape_blocks_summary($this->pdo, '2026-12-13');
        $this->assertSame([4, 4, 0], [$s['stopped'], $s['recovered'], $s['unrecovered']]);
        $this->assertFalse($s['alert'], '4回止まっても、全部やり直しで取れていれば警告しない');
        $this->assertStringNotContainsString('取れなかった回あり', scrape_blocks_detail($s));

        $this->add('blocked', 'pregenerate_upcoming', 1, '16:39:00');
        $this->add('skipped', 'pregenerate_upcoming', 1, '16:39:05');
        $s = scrape_blocks_summary($this->pdo, '2026-12-13');
        $this->assertTrue($s['alert'], 'やり直す時間がなかった回が1回でもあれば警告');
        $this->assertStringEndsWith('。やり直しでも取れなかった回あり', scrape_blocks_detail($s));

        scrape_blocks_add($this->pdo, ['kind' => 'blocked', 'job' => 'fetch_results_live', 'attempt' => 2], '2026-12-14 12:01:40');
        $this->assertTrue(scrape_blocks_summary($this->pdo, '2026-12-14')['alert'], 'やり直しも 403 なら1回で警告');
        $this->assertSame('403 で止まった回なし', scrape_blocks_detail(scrape_blocks_summary($this->pdo, '2026-12-15')));
    }

    public function testRejectsBadInput(): void
    {
        $this->assertIsString($this->add('oops', 'scrape_live', 1, '09:00:00'));
        $this->assertIsString($this->add('blocked', 'scrape live; drop', 1, '09:00:00'));
        $this->assertIsString($this->add('blocked', 'scrape_live', 3, '09:00:00'));
        $this->assertSame(0, scrape_blocks_summary($this->pdo, '2026-12-13')['stopped']);
    }

    public function testWiredIntoHealthCheckAndAdmin(): void
    {
        $root = dirname(__DIR__) . '/';
        $this->assertStringContainsString("scrape_blocks_summary(\$pdo, \$date)", file_get_contents($root . 'health_check.php'));
        $hc = file_get_contents($root . 'healthcheck.py');
        $this->assertStringContainsString("record(date, 'blocked', 'alert' if sb.get('alert') else 'ok'", $hc);
        $this->assertStringContainsString("'blocked' => '公式サイトの403で止まった回'", file_get_contents($root . 'admin.php'));
        $ep = file_get_contents($root . 'scrape_blocks.php');
        $this->assertStringContainsString('API_KEY', $ep);
    }

    public function testEachLiveJobStopsAtTheFirst403AndRetriesOnceOnAnotherRunner(): void
    {
        $y = self::yml();
        foreach (['scrape_live' => ['live-scrape', 'scrape_live.py', 'LIVE_BUDGET_SEC'],
                  'pregenerate_upcoming' => ['live-pregen', 'pregenerate_upcoming.py', 'PREGEN_BUDGET_SEC'],
                  'fetch_results_live' => ['live-results', 'fetch_results_live.py', 'LIVE_RESULTS_BUDGET_SEC']] as $job => [$group, $py, $budget]) {
            $this->assertMatchesRegularExpression('/\n  ' . $job . ":\n(?:    .*\n)*?    concurrency:\n      group: $group\n      cancel-in-progress: false\n/", $y);
            $this->assertStringContainsString("python scrape_block_report.py decide $job >> \"\$GITHUB_OUTPUT\"", $y);
            // やり直しは1回だけ(やり直しのジョブの後には、やり直しが無い)・同じ順番待ちのグループ・持ち時間つき
            $this->assertMatchesRegularExpression('/\n  ' . $job . "_retry:\n    needs: $job\n    if: \\$\\{\\{ always\\(\\) && needs\\.$job\\.outputs\\.retry == 'true' \\}\\}\n    concurrency:\n      group: $group\n      cancel-in-progress: false\n/", $y);
            $this->assertStringContainsString("python scrape_block_report.py budget $job", $y);
            $this->assertStringContainsString("$budget: \${{ steps.budget.outputs.budget }}", $y);
            $this->assertStringNotContainsString("needs: {$job}_retry", $y);
            $this->assertSame(1, substr_count($y, "\n  {$job}_retry:\n"));
        }
        $this->assertStringNotContainsString('cancel-in-progress: true', $y, '順番待ちを打ち切らない');
        foreach (['scrape_live.py', 'fetch_results_live.py', 'pregenerate_upcoming.py'] as $f) {
            $this->assertStringContainsString('boatrace_http.abort_after_blocks = 1', file_get_contents(dirname(__DIR__) . '/' . $f), $f);
        }
    }
}
