<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../live_results_lib.php';

/**
 * 日中の結果取り込み(2026-12-06〜。live_results_lib.php / live_results.php / fetch_results_live.py)。
 * 締切を過ぎて結果がまだ無いレースだけを取りに行き、公式の払戻金で清算する。夜の一括取り込みが正。
 */
final class LiveResultsTest extends TestCase
{
    private PDO $pdo;
    private const NOW = '2026-12-06 15:00:00';

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)',
            'CREATE TABLE results (race_id INTEGER, lane INTEGER, player_id INTEGER, actual_rank INTEGER, time TEXT,
                start_timing REAL, course INTEGER, UNIQUE (race_id, lane))',
            'CREATE TABLE strategies (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, strategy_type TEXT, combinations TEXT,
                stakes TEXT, stake_scheme TEXT, model_ref TEXT, created_at TEXT, updated_at TEXT, UNIQUE (race_id, strategy_type))',
            'CREATE TABLE strategy_results (id INTEGER PRIMARY KEY AUTOINCREMENT, strategy_id INTEGER UNIQUE, race_id INTEGER,
                is_hit INTEGER, payout INTEGER, cost INTEGER, stake_scheme TEXT, model_ref TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)',
            'CREATE TABLE race_payouts (race_id INTEGER, bet_type TEXT, combo TEXT, amount INTEGER, popularity INTEGER,
                UNIQUE (race_id, bet_type, combo))',
        ] as $ddl) $this->pdo->exec($ddl);
    }

    private function race(int $id, string $time, string $date = '2026-12-06'): void
    {
        $this->pdo->prepare("INSERT INTO races VALUES (?, ?, '戸田', ?, ?)")->execute([$id, $date, $id, $time]);
    }

    private function strategy(int $race, string $type, array $combos, ?array $stakes, string $created = '2026-12-06 10:00:00'): int
    {
        $this->pdo->prepare("INSERT INTO strategies (race_id, strategy_type, combinations, stakes, stake_scheme, model_ref, created_at)
                             VALUES (?, ?, ?, ?, 'prob', 'v3w', ?)")
            ->execute([$race, $type, json_encode($combos), $stakes !== null ? json_encode($stakes) : null, $created]);
        return (int)$this->pdo->lastInsertId();
    }

    private function sr(int $sid): array
    {
        $st = $this->pdo->prepare('SELECT is_hit, payout, cost FROM strategy_results WHERE strategy_id = ?');
        $st->execute([$sid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** 公式ページから読んだ形(fetch_results_live.py の parse_raceresult と同じ) */
    private function page(array $order = [1, 3, 4, 2, 6], array $statuses = [], array $refund = [], int $tan3 = 660): array
    {
        $recs = [];
        foreach ($order as $i => $lane) {
            $recs[] = ['actual_rank' => $i + 1, 'lane' => $lane, 'player_id' => 4000 + $lane, 'race_time' => '1.49.9',
                       'start_timing' => 0.15, 'course' => $lane];
        }
        $c3 = $order[0] . '-' . $order[1] . '-' . ($order[2] ?? 4);
        return ['records' => $recs, 'statuses' => $statuses, 'refund_lanes' => $refund, 'payouts' => [
            ['bet_type' => '3連単', 'combo' => $c3, 'amount' => $tan3, 'popularity' => 2],
            ['bet_type' => '2連単', 'combo' => $order[0] . '-' . $order[1], 'amount' => 580, 'popularity' => 2],
            ['bet_type' => '単勝', 'combo' => (string)$order[0], 'amount' => 120, 'popularity' => null],
        ]];
    }

    private function due(string $now = self::NOW): array
    {
        return array_column(live_results_due($this->pdo, $now), 'race_id');
    }

    public function test_due_only_today_past_deadline_without_results_with_backoff(): void
    {
        $this->race(1, '14:48:00');               // 締切12分後 → 対象
        $this->race(2, '14:51:00');               // 締切9分後 → まだ(公式に結果が出るのは締切の約12分後から。最初は11分後)
        $this->race(3, '15:20:00');               // 締切前 → 対象外
        $this->race(4, '10:30:00');               // 締切 270分後 → 日中は諦める(夜の一括取り込み)
        $this->race(5, '14:30:00');               // 着順が入っている → 対象外
        $this->pdo->exec("INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (5, 1, 4001, 1)");
        $this->race(6, '14:40:00', '2026-12-05'); // 前日 → 対象外
        $this->race(7, '13:00:00');               // 中止 → 対象外
        live_results_mark($this->pdo, 7, 'cancelled', '2026-12-06 13:10:00');
        $this->assertSame([1], $this->due());

        // まだ結果なし → 締切30分までは1分空ける
        live_results_mark($this->pdo, 1, 'not_yet', self::NOW);
        $this->assertSame([], $this->due('2026-12-06 15:00:30'));
        $this->assertSame([1], $this->due('2026-12-06 15:01:00'));
        $this->assertSame([1], $this->due('2026-12-06 15:01:59'), 'レース2は締切から10分台');
        $this->assertSame([1, 2], $this->due('2026-12-06 15:02:00'), 'レース2は締切11分後から');
        $this->assertSame(11, LIVE_FIRST_TRY_MIN);
        // 締切30〜90分は5分、90分〜は15分空ける
        live_results_mark($this->pdo, 1, 'not_yet', '2026-12-06 15:30:00');
        $this->assertNotContains(1, $this->due('2026-12-06 15:33:00'));
        $this->assertContains(1, $this->due('2026-12-06 15:35:00'));
        $row = $this->pdo->query('SELECT attempts, status, last_not_yet_at FROM live_result_log WHERE race_id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(['attempts' => 2, 'status' => 'not_yet', 'last_not_yet_at' => '2026-12-06 15:30:00'], $row);
        $this->assertSame(1, live_retry_interval_min(10));
        $this->assertSame(5, live_retry_interval_min(45));
        $this->assertSame(15, live_retry_interval_min(120));
    }

    public function test_last_race_of_the_venue_is_tried_from_eight_minutes(): void
    {
        // 戸田: 11R 14:48・12R(最終)14:52。15:00 は 11R の締切12分後、12R の締切8分後
        $this->pdo->exec("INSERT INTO races VALUES (11, '2026-12-06', '戸田', 11, '14:48:00')");
        $this->pdo->exec("INSERT INTO races VALUES (12, '2026-12-06', '戸田', 12, '14:52:00')");
        // 別の場の 6R(その場の最終ではない)は締切8分後でもまだ
        $this->pdo->exec("INSERT INTO races VALUES (21, '2026-12-06', '桐生', 6, '14:52:00')");
        $this->pdo->exec("INSERT INTO races VALUES (22, '2026-12-06', '桐生', 7, '15:30:00')");
        $this->assertSame(8, LIVE_FIRST_TRY_MIN_LAST);
        $this->assertSame([], $this->due('2026-12-06 14:58:59'), '11R は締切11分後から・12R は8分後から');
        $this->assertSame([11, 12], $this->due('2026-12-06 15:00:00'));
        $rows = live_results_due($this->pdo, '2026-12-06 15:00:00');
        $this->assertSame([false, true], array_column($rows, 'is_last'));
        $this->assertSame([11, 12, 21], $this->due('2026-12-06 15:03:00'), '最終でないレースは11分のまま');
    }

    public function test_import_writes_results_payouts_and_settles_before_nightly(): void
    {
        $this->race(1, '14:50:00');
        $a = $this->strategy(1, '的中特化', ['1-3-4', '1-4-3', '2-1-3'], [700, 200, 300]);
        $b = $this->strategy(1, 'バランス', ['3-1-4'], null);
        live_results_mark($this->pdo, 1, 'not_yet', '2026-12-06 14:55:00');

        // 2号艇が欠場(公式ページの「返還」も2)
        $out = live_results_import($this->pdo, 1, $this->page([1, 3, 4, 6, 5], [['lane' => 2, 'player_id' => 4002, 'code' => 'K']], [2]), '2026-12-06 14:57:10');
        $this->assertSame(['status' => 'imported', 'settle' => 'ok'], $out);
        // 1-3-4: 660 × 700 ÷ 100 = 4620、2-1-3: 欠場で返還 300
        $this->assertEquals(['is_hit' => 1, 'payout' => 4920, 'cost' => 1200], $this->sr($a));
        $this->assertEquals(['is_hit' => 0, 'payout' => 0, 'cost' => 100], $this->sr($b));
        $this->assertSame(3, (int)$this->pdo->query('SELECT COUNT(*) FROM race_payouts WHERE race_id = 1')->fetchColumn());
        $this->assertSame(5, (int)$this->pdo->query('SELECT COUNT(*) FROM results WHERE race_id = 1')->fetchColumn());
        $this->assertSame('1.49.9', $this->pdo->query('SELECT time FROM results WHERE race_id = 1 AND lane = 1')->fetchColumn());
        $log = $this->pdo->query('SELECT status, attempts, found_at, settle_status, settled_at, snapshot FROM live_result_log WHERE race_id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['imported', 2, '2026-12-06 14:57:10', 'ok', '2026-12-06 14:57:10'],
            [$log['status'], (int)$log['attempts'], $log['found_at'], $log['settle_status'], $log['settled_at']]);
        $snap = json_decode($log['snapshot'], true);
        $this->assertSame([2], $snap['refund']);
        $this->assertSame([1, 4920, 1200], $snap['settle']['的中特化']);
        // 取り込んだら対象から外れる。二度目は触らない
        $this->assertSame([], $this->due('2026-12-06 15:05:00'));
        $this->assertSame('skipped', live_results_import($this->pdo, 1, $this->page(), '2026-12-06 15:06:00')['status']);
    }

    public function test_import_refuses_bad_or_early_data_and_waits_on_refund_mismatch(): void
    {
        $this->race(1, '14:50:00');
        $this->strategy(1, '的中特化', ['1-3-4'], null);
        $this->assertSame(['status' => 'rejected', 'reason' => '締切前'], live_results_import($this->pdo, 1, $this->page(), '2026-12-06 14:49:00'));
        $this->assertSame('1〜3着がそろっていない', live_results_import($this->pdo, 1, $this->page([1, 3]), self::NOW)['reason']);
        $bad = $this->page(); $bad['payouts'][0]['combo'] = '1-3-9';
        $this->assertSame('payouts の値が不正', live_results_import($this->pdo, 1, $bad, self::NOW)['reason']);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM results')->fetchColumn());

        // 印(F)と公式ページの「返還」が合わない → 取り込むが清算しない(夜の一括取り込みで清算)
        $out = live_results_import($this->pdo, 1, $this->page([1, 3, 4, 2, 6], [['lane' => 5, 'player_id' => 4005, 'code' => 'F']], []), self::NOW);
        $this->assertSame(['status' => 'imported', 'settle' => 'refund_mismatch'], $out);
        $this->assertSame(0, (int)$this->pdo->query('SELECT COUNT(*) FROM strategy_results')->fetchColumn());
        $this->assertSame('no_lane_status', official_settle_race($this->pdo, 1));

        // 夜の一括取り込み済みの日には書かない
        $this->race(2, '14:50:00');
        lane_status_save($this->pdo, '2026-12-06', []);
        $this->assertSame('skipped', live_results_import($this->pdo, 2, $this->page(), self::NOW)['status']);
    }

    public function test_nightly_import_is_authoritative_and_diffs_are_logged(): void
    {
        $this->race(1, '14:50:00');
        $this->race(2, '14:20:00');
        $a = $this->strategy(1, '的中特化', ['1-3-4'], [500]);
        $this->strategy(2, '的中特化', ['1-3-4'], null);
        live_results_import($this->pdo, 1, $this->page([1, 3, 4, 2, 6], [], [], 660), self::NOW);
        live_results_import($this->pdo, 2, $this->page(), self::NOW);
        $this->assertSame(3300, (int)$this->sr($a)['payout']);

        // 夜: 成績ファイルでは 3連単が 670 円、2連単の行は無い(日中に読んだ行は消す)。艇の印は無し
        $this->pdo->exec("UPDATE race_payouts SET amount = 670 WHERE race_id = 1 AND bet_type = '3連単'");
        $pruned = live_results_prune($this->pdo, 'race_payouts', [1 => ['3連単|1-3-4', '単勝|1'],
                                                                   2 => ['3連単|1-3-4', '2連単|1-3', '単勝|1']]);
        $this->assertSame(1, $pruned);
        lane_status_save($this->pdo, '2026-12-06', []);
        official_settle_races($this->pdo, [1, 2]);
        $this->assertSame(3350, (int)$this->sr($a)['payout']);

        $chk = live_results_reconcile($this->pdo, [1, 2, 99], '2026-12-06 21:40:00');
        $this->assertSame(2, $chk['checked']);
        $this->assertSame([1 => ['payouts', 'settle']], $chk['diff']);
        $diff = json_decode($this->pdo->query('SELECT diff FROM live_result_log WHERE race_id = 1')->fetchColumn(), true);
        $this->assertSame([1, 3300, 500], $diff['settle']['live']['的中特化']);
        $this->assertSame([1, 3350, 500], $diff['settle']['official']['的中特化']);
        $this->assertNull($this->pdo->query('SELECT diff FROM live_result_log WHERE race_id = 2')->fetchColumn());

        // 着順の行も成績ファイルが正(成績ファイルに無い枠の行は消す)。日中に取り込んでいないレースには触らない
        $this->assertSame(1, live_results_prune($this->pdo, 'results', [1 => ['1', '2', '3', '4']]));
        $this->assertSame(0, live_results_prune($this->pdo, 'results', [99 => []]));
    }

    public function test_report_counts_requests_and_hit_timing(): void
    {
        $this->race(1, '14:50:00');
        $this->strategy(1, '的中特化', ['1-3-4'], null, '2026-12-06 14:40:00');
        live_results_mark($this->pdo, 1, 'not_yet', '2026-12-06 14:54:00');
        live_results_mark($this->pdo, 1, 'not_yet', '2026-12-06 14:55:00');
        live_results_import($this->pdo, 1, $this->page(), '2026-12-06 14:56:05');
        $rep = live_results_report($this->pdo, '2026-12-06');
        $this->assertSame(3, $rep['requests']);
        $r = $rep['races'][0];
        $this->assertSame(['2026-12-06 14:55:00', '2026-12-06 14:56:05', '2026-12-06 14:56:05', '1.49.9', 1],
            [$r['last_not_yet_at'], $r['found_at'], $r['settled_at'], $r['win_time'], (int)$r['any_hit']]);
    }

    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_wiring_no_odds_and_nightly_checks(): void
    {
        $py = $this->src('fetch_results_live.py');
        $this->assertStringContainsString('/owpc/pc/race/raceresult?', $py);
        $this->assertDoesNotMatchRegularExpression('#/race/odds#', $py, 'オッズは取らない(締切後のオッズは取らない決まり)');
        $this->assertStringContainsString("'mode': 'due'", $py, '対象(締切を過ぎて結果が無いレース)はサーバーが決める');
        $this->assertStringContainsString('if time.monotonic() >= stop_at:', $py, '1回の中でも時間の上限を守る(次の起動に打ち切られない)');
        $yml = $this->src('.github/workflows/live.yml');
        $this->assertStringContainsString('run: python fetch_results_live.py', $yml);
        $this->assertStringContainsString("live_results_prune(\$pdo, 'race_payouts', \$keep)", $this->src('save_payouts.php'));
        $this->assertStringContainsString('live_results_reconcile($pdo, array_values(array_filter($race_id_cache)))', $this->src('save_payouts.php'));
        $this->assertStringContainsString("live_results_prune(\$pdo, 'race_lane_status', \$keep)", $this->src('save_lane_status.php'));
        $this->assertStringContainsString("live_results_prune(\$pdo, 'results',", $this->src('import_results.php'));
        $api = $this->src('live_results.php');
        $this->assertStringContainsString("\$in['api_key'] ?? '') !== API_KEY", $api, 'キーは POST の本文で受け取る');
        $this->assertStringNotContainsString('$_GET', $api);
    }
}
