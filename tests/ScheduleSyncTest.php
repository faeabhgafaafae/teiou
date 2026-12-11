<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../schedule_sync_lib.php';
require_once __DIR__ . '/../live_results_lib.php';
require_once __DIR__ . '/../prediction_guard_lib.php';

/**
 * 締切時刻の変更に追いつく(2026-12-12〜。schedule_sync_lib.php / deadline_sync.py)。
 * 12/7 福岡 9R(14:44→14:59)のように当日に締切が遅れたとき、公式ページの締切予定時刻の表で races を直し、
 * 締切前かどうかの判定・日中の結果取り込みが変更後の締切で動くこと。
 */
final class ScheduleSyncTest extends TestCase
{
    private PDO $pdo;
    private const DAY = '2026-12-07';

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)');
        $this->pdo->exec('CREATE TABLE results (race_id INTEGER, lane INTEGER, player_id INTEGER, actual_rank INTEGER, time TEXT,
                          start_timing REAL, course INTEGER, UNIQUE (race_id, lane))');
        // 12/7 福岡(DB は朝の出走表のまま)
        $times = [1 => '10:47', '11:14', '11:43', '12:13', '12:41', '13:14', '13:44', '14:14', '14:44', '15:18', '15:53', '16:30'];
        foreach ($times as $no => $t) $this->race(100 + $no, '福岡', $no, $t);
    }

    private function race(int $id, string $venue, int $no, string $t, string $date = self::DAY): void
    {
        $this->pdo->prepare('INSERT INTO races VALUES (?, ?, ?, ?, ?)')->execute([$id, $date, $venue, $no, $t . ':00']);
    }

    private function time(int $id): string
    {
        return substr((string)$this->pdo->query("SELECT scheduled_time FROM races WHERE id = $id")->fetchColumn(), 0, 5);
    }

    /** 公式の表(12/7 福岡。9R・10R が遅れた後) */
    private function official(): array
    {
        return [1 => '10:47', '11:14', '11:43', '12:13', '12:41', '13:14', '13:44', '14:14', '14:59', '15:28', '15:53', '16:30'];
    }

    public function testNormalizeChecksTheWholeTable(): void
    {
        $this->assertSame([1 => '09:05', 2 => '09:30'], schedule_sync_normalize(['1' => '9:05', '2' => '09:30', '3' => '']));
        $this->assertIsString(schedule_sync_normalize([1 => '10:00', 2 => '09:59']), 'R番号の順に進まない表は使わない');
        $this->assertIsString(schedule_sync_normalize([13 => '10:00']));
        $this->assertIsString(schedule_sync_normalize([]));
        $this->assertIsString(schedule_sync_normalize([1 => '中止']));
        $this->assertIsString(schedule_sync_normalize('10:00'));
    }

    public function testAppliesChangedDeadlinesAndLogsThem(): void
    {
        $res = schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'odds', self::DAY . ' 14:40:00');
        $this->assertNull($res['error']);
        $this->assertSame([9, 10], array_column($res['changes'], 'race_no'));
        $this->assertSame('14:59', $this->time(109));
        $this->assertSame('15:28', $this->time(110));
        $this->assertSame('15:53', $this->time(111));
        $this->assertSame(19 * 60, $res['changes'][0]['seconds_until_deadline']);
        $this->assertSame(4 * 60, $res['changes'][0]['old_seconds_until_deadline']);

        $log = schedule_sync_changes($this->pdo, self::DAY, self::DAY);
        $this->assertCount(2, $log);
        $this->assertSame(['14:44', '14:59', 'odds'], [$log[0]['old_time'], $log[0]['new_time'], $log[0]['source']]);

        // 同じ表をもう一度受け取っても、変更は増えない
        $again = schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'beforeinfo', self::DAY . ' 14:41:00');
        $this->assertSame([], $again['changes']);
        $this->assertCount(2, schedule_sync_changes($this->pdo, self::DAY, self::DAY));
    }

    public function testOnlyTodayIsChangedAutomatically(): void
    {
        $res = schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'beforeinfo', '2026-12-08 10:00:00');
        $this->assertSame([], $res['changes']);
        $this->assertSame('14:44', $this->time(109), '過去の日の締切は fix_schedule_time.php で手で直す');
    }

    public function testBrokenTableChangesNothing(): void
    {
        $bad = $this->official();
        $bad[10] = '14:00';
        $res = schedule_sync_apply($this->pdo, self::DAY, '福岡', $bad, 'beforeinfo', self::DAY . ' 14:40:00');
        $this->assertNotNull($res['error']);
        $this->assertSame('14:44', $this->time(109));
        $this->assertSame('error', is_string(schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'x', self::DAY . ' 14:40:00')['error']) ? 'error' : '');
    }

    public function testRaceIsRevivedWhenTheOldDeadlineHadPassed(): void
    {
        // 14:50 に 10R のページで 9R の遅れを知った(古い締切 14:44 は過ぎていた)
        $res = schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'odds', self::DAY . ' 14:50:00');
        $rev = schedule_sync_revived($this->pdo, $res['changes']);
        $this->assertSame([109], array_column($rev, 'race_id'), '10R はもともと締切前なので対象のまま');
        $this->assertSame(9 * 60, $rev[0]['seconds_until_deadline']);
        $this->assertSame('福岡', $rev[0]['venue']);
        $this->assertTrue($rev[0]['needs_scrape']);

        // 15:00 に知ったときは、新しい締切も過ぎているので戻さない
        $this->pdo->exec("UPDATE races SET scheduled_time = '14:44:00' WHERE id = 109");
        $res = schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'odds', self::DAY . ' 15:00:00');
        $this->assertSame([], schedule_sync_revived($this->pdo, $res['changes']));
    }

    public function testDeadlineChecksUseTheUpdatedDeadline(): void
    {
        $at = self::DAY . ' 14:50:00';
        $this->assertTrue(race_deadline_passed($this->pdo, 109, $at), '古い締切 14:44 では締切後');
        schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'odds', self::DAY . ' 14:45:00');
        $this->assertFalse(race_deadline_passed($this->pdo, 109, $at), '更新後の 14:59 では締切前(予想・買い目を作り直せる)');
        $this->assertTrue(race_deadline_passed($this->pdo, 109, self::DAY . ' 14:59:30'));
    }

    public function testLiveResultsWaitElevenMinutesAfterTheUpdatedDeadline(): void
    {
        $ids = fn(string $now) => array_column(array_filter(live_results_due($this->pdo, $now), fn($r) => $r['race_id'] === 109), 'race_id');
        $this->assertSame([109], $ids(self::DAY . ' 14:56:00'), '古い締切なら 14:55 から取りに行っていた');
        $this->pdo->exec('DELETE FROM live_result_log');
        schedule_sync_apply($this->pdo, self::DAY, '福岡', $this->official(), 'beforeinfo', self::DAY . ' 14:45:00');
        $this->assertSame([], $ids(self::DAY . ' 14:56:00'));
        $this->assertSame([], $ids(self::DAY . ' 15:09:00'));
        $this->assertSame([109], $ids(self::DAY . ' 15:10:00'), '更新後の締切 14:59 の11分後から');
    }

    public function testRecheckTargetsVenuesWithoutUpcomingRaces(): void
    {
        $this->race(201, '桐生', 11, '16:00');
        $this->race(202, '桐生', 12, '16:30');
        // 16:40: 福岡 12R(16:30)・桐生 12R(16:30)が締切を過ぎ、どちらの場にも締切前のレースが無い
        $t = schedule_sync_recheck_targets($this->pdo, self::DAY, self::DAY . ' 16:40:00');
        $ids = array_column($t, 'race_id');
        sort($ids);
        $this->assertSame([112, 202], $ids, '場ごとに最後に締切を過ぎたレースだけ');
        // 結果が入ったレースは見直さない
        $this->pdo->exec('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (202, 1, 4001, 1)');
        $t = schedule_sync_recheck_targets($this->pdo, self::DAY, self::DAY . ' 16:40:00');
        $this->assertSame([112], array_column($t, 'race_id'));
        // 締切から30分を過ぎたら見直さない
        $this->assertSame([], schedule_sync_recheck_targets($this->pdo, self::DAY, self::DAY . ' 17:01:00'));
        // 締切前のレースが60分以内に残っている場は、そのレースのページで分かるので見直さない
        $this->assertSame([], schedule_sync_recheck_targets($this->pdo, self::DAY, self::DAY . ' 15:00:00'));
    }

    public function testEndpointsPassTheTableBeforeTheirOwnDeadlineChecks(): void
    {
        foreach (['import_beforeinfo.php', 'import_odds.php'] as $f) {
            $src = file_get_contents(__DIR__ . '/../' . $f);
            $this->assertStringContainsString("schedule_sync_apply(\$pdo, \$date, \$venue, \$data['deadlines']", $src, $f);
            $this->assertStringContainsString("'schedule' => \$schedule", $src, $f);
        }
        $odds = file_get_contents(__DIR__ . '/../import_odds.php');
        $this->assertLessThan(strpos($odds, 'odds_snapshot_save_last'), strpos($odds, 'schedule_sync_apply'),
            '締切前に最後に取れたオッズの記録は、更新後の締切で判定する');
        $this->assertStringContainsString('schedule_sync_recheck_targets', file_get_contents(__DIR__ . '/../get_pending_races.php'));
        $imp = file_get_contents(__DIR__ . '/../import_schedule.php');
        $this->assertStringContainsString("['raceresult', 'recheck']", $imp);
        $this->assertStringContainsString('API_KEY', $imp);
    }

    public function testScrapersSendTheTableAndUseUpdatedDeadlines(): void
    {
        $root = __DIR__ . '/../';
        $this->assertStringContainsString("'deadlines':        deadline_sync.parse_deadlines(soup)", file_get_contents($root . 'scrape_boatrace.py'));
        $live = file_get_contents($root . 'scrape_live.py');
        $this->assertStringContainsString('ts = deadline_sync.deadline_ts(race)', $live);
        $this->assertStringContainsString("payload['deadlines'] = deadlines", $live);
        $this->assertStringContainsString('revived_n += handle_revived(seen)', $live);
        $this->assertStringContainsString('send_odds(date_str, venue, race_no, odds, deadlines=deadlines)', file_get_contents($root . 'pregenerate_upcoming.py'));
        $this->assertStringContainsString('sync_deadline(r, html)', file_get_contents($root . 'fetch_results_live.py'));
    }
}
