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

    private function add(string $kind, string $job, int $attempt, string $at, string $region = 'us-east-1',
                         ?string $run_at = null, string $date = '2026-12-13'): ?string
    {
        $in = ['kind' => $kind, 'job' => $job, 'attempt' => $attempt, 'run_id' => '48963504208', 'region' => $region];
        if ($run_at !== null) $in['run_at'] = "$date $run_at";
        return scrape_blocks_add($this->pdo, $in, "$date $at");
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
        $this->assertFalse($s['alert'], '取れなかった回はあるが、同じジョブで2回続けてではない');
        $this->assertSame(['stopped' => 1, 'recovered' => 1, 'unrecovered' => 0, 'unreachable' => 0, 'no_retry' => 0], $s['by_job']['scrape_live']);
        $this->assertSame('09:45 scrape_live blocked(最初) us-east-1', $s['events'][0]);
        $this->assertSame('403 で止まった 3回 / やり直しで取れた 1回 / 取れなかった 2回(やり直しも403 1・やり直す時間なし 1)', scrape_blocks_detail($s));
        $this->assertSame([], scrape_blocks_summary($this->pdo, '2026-12-12')['by_job']);
    }

    /** 2026-12-15〜 警告は、同じジョブで続く2回の起動がどちらも取れなかったときだけ */
    public function testAlertOnlyWhenTheSameJobFailsTwoRunsInARow(): void
    {
        // 12/14 と同じ形: 16:30 の回はやり直しも 403、16:45 の回で取れた → 警告にしない
        $this->add('blocked', 'fetch_results_live', 1, '16:36:52', 'us-west-2', '16:30:26', '2026-12-14');
        $this->add('blocked', 'fetch_results_live', 2, '16:37:19', 'us-west-2', '16:30:26', '2026-12-14');
        $s = scrape_blocks_summary($this->pdo, '2026-12-14');
        $this->assertSame([1, 0, 1], [$s['stopped'], $s['recovered'], $s['unrecovered']]);
        $this->assertFalse($s['alert'], '1回取れなくても、次の回で取れていれば回数を残すだけ');
        $this->assertSame([], $s['repeated']);

        // 次の回(16:45)も取れなかった → 警告
        $this->add('blocked', 'fetch_results_live', 1, '16:45:40', 'us-west-2', '16:45:16', '2026-12-14');
        $this->add('skipped', 'fetch_results_live', 1, '16:56:10', 'us-west-2', '16:45:16', '2026-12-14');
        $s = scrape_blocks_summary($this->pdo, '2026-12-14');
        $this->assertTrue($s['alert']);
        $this->assertSame([['job' => 'fetch_results_live', 'first' => '16:30', 'second' => '16:45']], $s['repeated']);
        $this->assertStringEndsWith('。同じジョブで2回続けて取れなかった: 16:30・16:45 の回 fetch_results_live', scrape_blocks_detail($s));
    }

    public function testRunsThatAreNotNextToEachOtherOrOtherJobsAreNotAnAlert(): void
    {
        // 16:30 と 17:00 の回(間の 16:45 は取れた)
        $this->add('blocked', 'fetch_results_live', 2, '16:37:00', 'us-west-2', '16:30:20');
        $this->add('blocked', 'fetch_results_live', 2, '17:02:00', 'us-west-2', '17:00:30');
        // 別のジョブが続く回で取れなかった
        $this->add('skipped', 'pregenerate_upcoming', 1, '17:16:00', 'us-west-2', '17:15:16');
        $s = scrape_blocks_summary($this->pdo, '2026-12-13');
        $this->assertSame(3, $s['unrecovered']);
        $this->assertFalse($s['alert']);
        // 4回止まっても、全部やり直しで取れていれば警告しない
        foreach (['09:45', '11:00', '13:15', '19:30'] as $t) {
            $this->add('blocked', 'scrape_live', 1, "$t:30", 'us-east-1', "$t:16", '2026-12-15');
            $this->add('recovered', 'scrape_live', 2, "$t:59", 'eastus2', "$t:16", '2026-12-15');
        }
        $this->assertFalse(scrape_blocks_summary($this->pdo, '2026-12-15')['alert']);
    }

    public function testOldRowsWithoutRunAtUseTheRecordedTime(): void
    {
        // run_at の無い行(12/14 以前)は記録した時刻で代用する
        $this->add('blocked', 'scrape_live', 2, '12:46:00');
        $this->add('blocked', 'scrape_live', 2, '13:01:30');
        $this->assertTrue(scrape_blocks_summary($this->pdo, '2026-12-13')['alert']);
        $this->add('blocked', 'scrape_live', 2, '14:10:00', 'x', null, '2026-12-14');
        $this->add('blocked', 'scrape_live', 2, '14:40:00', 'x', null, '2026-12-14');
        $this->assertFalse(scrape_blocks_summary($this->pdo, '2026-12-14')['alert'], '30分あいている');
    }

    public function testHealthcheckBlocksAreCountedAndTheStreakIsTracked(): void
    {
        $this->assertSame(0, scrape_blocks_streak($this->pdo));
        $this->add('blocked', 'healthcheck', 1, '14:45:21', 'us-west-2', '14:45:00', '2026-12-14');
        $this->assertSame(1, scrape_blocks_streak($this->pdo));
        $this->add('blocked', 'scrape_live', 1, '15:00:30', 'us-east-1', '15:00:16', '2026-12-14');
        $this->assertSame(1, scrape_blocks_streak($this->pdo), 'ほかのジョブは数えない');
        $this->add('blocked', 'healthcheck', 1, '15:20:40', 'us-west-2', '15:20:21', '2026-12-14');
        $this->assertSame(2, scrape_blocks_streak($this->pdo));
        $this->add('cleared', 'healthcheck', 1, '16:20:40', 'eastus', '16:20:21', '2026-12-14');
        $this->assertSame(0, scrape_blocks_streak($this->pdo), '確認できたら 0 に戻す');
        // 日をまたいで数える
        $this->add('blocked', 'healthcheck', 1, '19:20:40', 'us-west-2', '19:20:21', '2026-12-14');
        $this->add('blocked', 'healthcheck', 1, '08:20:40', 'us-west-2', '08:20:21', '2026-12-15');
        $this->assertSame(2, scrape_blocks_streak($this->pdo));

        $s = scrape_blocks_summary($this->pdo, '2026-12-14');
        $this->assertSame([4, 3, 0], [$s['stopped'], $s['healthcheck'], $s['unrecovered']]);
        $this->assertFalse($s['alert'], 'ヘルスチェックの 403 は healthcheck.py が判定する');
        $this->assertSame(['stopped' => 3, 'recovered' => 0, 'unrecovered' => 0, 'unreachable' => 0, 'no_retry' => 0], $s['by_job']['healthcheck']);
        $this->assertStringStartsWith('403 で止まった 4回(うちヘルスチェック 3回) / やり直しで取れた 0回', scrape_blocks_detail($s));
        $this->assertIsString($this->add('cleared', 'scrape_live', 1, '10:00:00'), 'cleared はヘルスチェックだけ');
    }

    public function testRunAtColumnIsAddedToAnExistingTable(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE scrape_blocks (id INTEGER PRIMARY KEY AUTOINCREMENT, date DATE NOT NULL, at DATETIME NOT NULL,
                    job VARCHAR(32) NOT NULL, attempt INT NOT NULL, kind VARCHAR(16) NOT NULL, run_id VARCHAR(24) NULL, region VARCHAR(32) NULL)');
        $pdo->exec("INSERT INTO scrape_blocks (date, at, job, attempt, kind) VALUES ('2026-12-14', '2026-12-14 16:37:19', 'fetch_results_live', 2, 'blocked')");
        $this->assertNull(scrape_blocks_add($pdo, ['kind' => 'blocked', 'job' => 'fetch_results_live', 'attempt' => 2,
                                                   'run_at' => '2026-12-14 16:45:16'], '2026-12-14 16:52:00'));
        $s = scrape_blocks_summary($pdo, '2026-12-14');
        $this->assertSame(2, $s['unrecovered']);
        $this->assertTrue($s['alert'], '古い行(記録した時刻)と新しい行が 15分あいている');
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
        $this->assertStringContainsString("\$out['healthcheck_403_streak'] = scrape_blocks_streak(\$pdo);", file_get_contents($root . 'health_check.php'));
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
            $this->assertStringContainsString("python scrape_block_report.py decide $job blocked >> \"\$GITHUB_OUTPUT\"", $y);
            // やり直しは1回だけ(やり直しのジョブの後には、やり直しが無い)・同じ順番待ちのグループ・持ち時間つき
            $this->assertMatchesRegularExpression('/\n  ' . $job . "_retry:\n    needs: $job\n    if: \\$\\{\\{ always\\(\\) && needs\\.$job\\.outputs\\.retry == 'true' \\}\\}\n    concurrency:\n      group: $group\n      cancel-in-progress: false\n/", $y);
            $this->assertStringContainsString("python scrape_block_report.py budget $job", $y);
            $this->assertStringContainsString("$budget: \${{ steps.budget.outputs.budget }}\n          LIVE_RUN_AT: \${{ steps.budget.outputs.run_at }}\n", $y);
            $this->assertStringNotContainsString("needs: {$job}_retry", $y);
            $this->assertSame(1, substr_count($y, "\n  {$job}_retry:\n"));
        }
        $this->assertStringNotContainsString('cancel-in-progress: true', $y, '順番待ちを打ち切らない');
        foreach (['scrape_live.py', 'fetch_results_live.py', 'pregenerate_upcoming.py'] as $f) {
            $this->assertStringContainsString('boatrace_http.abort_after_blocks = 1', file_get_contents(dirname(__DIR__) . '/' . $f), $f);
        }
    }

    /** 2026-12-27〜 こちらのサーバーに繋がらなかった回(unreachable)は 403 と分けて数える */
    public function testUnreachableIsCountedApartFrom403(): void
    {
        $this->assertNull($this->add('unreachable', 'scrape_live', 1, '12:28:10', 'eastus', '2026-12-13 12:15:00'));
        $this->assertNull($this->add('recovered', 'scrape_live', 2, '12:29:30', 'westus', '2026-12-13 12:15:00'));
        $s = scrape_blocks_summary($this->pdo, '2026-12-13');
        $this->assertSame([0, 1, 0, 1], [$s['stopped'], $s['recovered'], $s['unrecovered'], $s['unreachable']]);
        $this->assertSame(['stopped' => 0, 'recovered' => 1, 'unrecovered' => 0, 'unreachable' => 1, 'no_retry' => 0], $s['by_job']['scrape_live']);
        $this->assertFalse($s['alert']);
        $this->assertSame('403 で止まった回なし。こちらのサーバーに繋がらず止まった 1回(別のランナーでやり直した)', scrape_blocks_detail($s));
    }

    public function testEachLiveJobRetriesOnceWhenTheServerIsUnreachable(): void
    {
        $y = self::yml();
        foreach (['scrape_live', 'pregenerate_upcoming', 'fetch_results_live'] as $job) {
            $this->assertStringContainsString("elif [ \"\$rc\" -eq 3 ]; then
            python scrape_block_report.py decide $job unreachable >> \"\$GITHUB_OUTPUT\"", $y);
            $this->assertStringContainsString("SCRAPE_JOB: $job
          UNREACHABLE_EXIT: '1'", $y);
            $this->assertStringContainsString("FIRST_CAUSE: \${{ needs.$job.outputs.cause }}", $y);
        }
        $this->assertSame(3, substr_count($y, "      cause: \${{ steps.main.outputs.cause }}
"));
        $this->assertSame(6, substr_count($y, "UNREACHABLE_EXIT: '1'"), '最初のジョブとやり直しのジョブの両方');
    }

    /** 2026-12-15 送り直し(api_retry.py)で同じ記録が2回届いたら、2回目は残さない */
    public function testResentRecordIsStoredOnce(): void
    {
        $in = ['kind' => 'blocked', 'job' => 'scrape_live', 'attempt' => 1, 'run_id' => '1', 'send_id' => str_repeat('d4', 16)];
        $this->assertNull(scrape_blocks_add($this->pdo, $in, '2026-12-15 10:00:00'));
        $this->assertNull(scrape_blocks_add($this->pdo, $in, '2026-12-15 10:00:20'));
        $this->assertNull(scrape_blocks_add($this->pdo, ['send_id' => str_repeat('e5', 16)] + $in, '2026-12-15 10:00:30'));
        $this->assertNull(scrape_blocks_add($this->pdo, ['send_id' => null] + $in, '2026-12-15 10:00:40'));
        $n = (int)$this->pdo->query('SELECT COUNT(*) FROM scrape_blocks')->fetchColumn();
        $this->assertSame(3, $n, '同じ send_id の2回目だけ残さない(別の印・印なしは残す)');
    }

    public function testOldTableGetsTheSendIdColumn(): void
    {
        $this->pdo->exec('CREATE TABLE scrape_blocks (id INTEGER PRIMARY KEY AUTOINCREMENT, date DATE NOT NULL, at DATETIME NOT NULL,
                          job VARCHAR(32) NOT NULL, attempt INT NOT NULL, kind VARCHAR(16) NOT NULL, run_id VARCHAR(24) NULL,
                          region VARCHAR(32) NULL)');
        $in = ['kind' => 'blocked', 'job' => 'scrape_live', 'attempt' => 1, 'send_id' => str_repeat('f6', 16)];
        $this->assertNull(scrape_blocks_add($this->pdo, $in, '2026-12-15 10:00:00'));
        $this->assertNull(scrape_blocks_add($this->pdo, $in, '2026-12-15 10:00:20'));
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM scrape_blocks')->fetchColumn());
    }

    /** やり直さないジョブの 403(2026-12-29〜。朝・夜のオッズ取得と締切直前の取り直し。12/27 に3回あったが記録されていなかった) */
    public function test_no_retry_jobs_are_recorded(): void
    {
        foreach ([['scrape_odds_b', '2026-12-27 08:26:33'], ['scrape_odds_evening_c', '2026-12-27 14:01:17'],
                  ['prefinal_refetch', '2026-12-27 16:03:01']] as [$job, $at]) {
            $this->assertNull(scrape_blocks_add($this->pdo, ['kind' => 'noretry', 'job' => $job, 'attempt' => 1], $at));
        }
        $s = scrape_blocks_summary($this->pdo, '2026-12-27');
        $this->assertSame(3, $s['stopped'], '403 で止まった回に数える');
        $this->assertSame(3, $s['no_retry']);
        $this->assertSame(0, $s['unrecovered']);
        $this->assertFalse($s['alert'], '続く2回の起動の警告には入れない');
        $this->assertSame(['stopped' => 1, 'recovered' => 0, 'unrecovered' => 0, 'unreachable' => 0, 'no_retry' => 1], $s['by_job']['prefinal_refetch']);
        $d = scrape_blocks_detail($s);
        $this->assertStringStartsWith('403 で止まった 3回(うちやり直しなしのジョブ 3回: scrape_odds_b・scrape_odds_evening_c・prefinal_refetch)', $d);
        $this->assertStringContainsString('08:26 scrape_odds_b noretry(やり直しなし)', implode("
", $s['events']));
    }

    public function test_no_retry_env_is_set_on_the_three_jobs(): void
    {
        $root = dirname(__DIR__);
        $boat = file_get_contents($root . '/.github/workflows/boatrace.yml');
        foreach (['scrape_odds_a', 'scrape_odds_b', 'scrape_odds_c', 'scrape_odds_evening_a', 'scrape_odds_evening_b', 'scrape_odds_evening_c'] as $job) {
            $this->assertMatchesRegularExpression("/
  {$job}:.*?SCRAPE_JOB: {$job}
\s+SCRAPE_BLOCK_REPORT: '1'
\s+SCRAPE_NO_RETRY: '1'/s", $boat, $job);
        }
        $live = file_get_contents($root . '/.github/workflows/live.yml');
        $this->assertMatchesRegularExpression("/
  prefinal_refetch:.*?SCRAPE_JOB: prefinal_refetch
\s+SCRAPE_BLOCK_REPORT: '1'
\s+SCRAPE_NO_RETRY: '1'/s", $live);
    }
}
