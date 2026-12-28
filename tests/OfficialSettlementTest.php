<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../official_settlement_lib.php';

/**
 * 本番の清算を公式の払戻金で行う(2026-12-06〜。official_settlement_lib.php)。
 * 締切を過ぎたレースのオッズを取りに行かない / 保険の定時実行が遅れたらオッズ取得を飛ばす。
 */
final class OfficialSettlementTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)',
            'CREATE TABLE results (race_id INTEGER, lane INTEGER, player_id INTEGER, actual_rank INTEGER)',
            'CREATE TABLE strategies (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, strategy_type TEXT, combinations TEXT,
                stakes TEXT, stake_scheme TEXT, model_ref TEXT, created_at TEXT, updated_at TEXT, UNIQUE (race_id, strategy_type))',
            'CREATE TABLE strategy_results (id INTEGER PRIMARY KEY AUTOINCREMENT, strategy_id INTEGER UNIQUE, race_id INTEGER,
                is_hit INTEGER, payout INTEGER, cost INTEGER, stake_scheme TEXT, model_ref TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)',
            'CREATE TABLE race_payouts (race_id INTEGER, bet_type TEXT, combo TEXT, amount INTEGER, popularity INTEGER)',
        ] as $ddl) $this->pdo->exec($ddl);
    }

    private function race(int $id, array $finish = [1, 2, 3], string $date = '2026-12-06'): void
    {
        $this->pdo->prepare("INSERT INTO races VALUES (?, ?, '桐生', ?, '10:30')")->execute([$id, $date, $id]);
        foreach ($finish as $rank => $lane) {
            $this->pdo->prepare('INSERT INTO results VALUES (?, ?, ?, ?)')->execute([$id, $lane, 5000 + $lane, $rank + 1]);
        }
    }

    private function strategy(int $race, string $type, array $combos, ?array $stakes): int
    {
        $this->pdo->prepare("INSERT INTO strategies (race_id, strategy_type, combinations, stakes, stake_scheme, model_ref, created_at)
                             VALUES (?, ?, ?, ?, 'prob', 'v3w', '2026-12-06 10:00:00')")
            ->execute([$race, $type, json_encode($combos), $stakes !== null ? json_encode($stakes) : null]);
        return (int)$this->pdo->lastInsertId();
    }

    private function sr(int $sid): array
    {
        $st = $this->pdo->prepare('SELECT is_hit, payout, cost, stake_scheme, model_ref FROM strategy_results WHERE strategy_id = ?');
        $st->execute([$sid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function test_settles_with_official_payout_refund_and_waits_for_data(): void
    {
        $this->race(1);
        $a = $this->strategy(1, '的中特化', ['1-2-3', '1-4-2', '2-1-3'], [700, 200, 300]);
        $b = $this->strategy(1, 'バランス', ['2-1-3'], null);

        // 公式の払戻金がまだ無い → 清算しない
        $this->assertSame('no_official', official_settle_race($this->pdo, 1));
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-2-3', 1050, 3), (1, '単勝', '1', 150, NULL)");
        // 艇の印(返還)がまだ取り込まれていない日 → 清算しない
        $this->assertSame('no_lane_status', official_settle_race($this->pdo, 1));
        $this->assertSame([], $this->sr($a));

        lane_status_save($this->pdo, '2026-12-06', [['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 1, 'lane' => 4, 'code' => 'K0']]);
        $this->assertSame('ok', official_settle_race($this->pdo, 1));
        // 1-2-3: 1050 × 700 ÷ 100 = 7350、1-4-2: 欠場で返還 200
        $this->assertEquals(['is_hit' => 1, 'payout' => 7550, 'cost' => 1200, 'stake_scheme' => 'prob', 'model_ref' => 'v3w'], $this->sr($a));
        $this->assertEquals(['is_hit' => 0, 'payout' => 0, 'cost' => 100, 'stake_scheme' => 'prob', 'model_ref' => 'v3w'], $this->sr($b));

        // 同着: 公式の払戻が2つの組にあれば両方
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '2-1-3', 2000, 8)");
        official_settle_race($this->pdo, 1);
        $this->assertEquals(7550 + 6000, $this->sr($a)['payout']);
        $this->assertEquals(['is_hit' => 1, 'payout' => 2000], array_intersect_key($this->sr($b), ['is_hit' => 0, 'payout' => 0]));
        // 何度清算しても同じ(created_at は最初のまま。締切前の判定に影響しない)
        official_settle_race($this->pdo, 1);
        $this->assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM strategy_results')->fetchColumn());

        // 1〜3着がそろっていない(中止)
        $this->race(2, [1, 2]);
        $this->strategy(2, '的中特化', ['1-2-3'], null);
        $this->assertSame('no_results', official_settle_race($this->pdo, 2));
        $this->assertSame(['ok' => 1, 'no_results' => 1], official_settle_races($this->pdo, [1, 2, 1]));
    }

    public function test_stakes_count_mismatch_falls_back_to_100_yen(): void
    {
        $this->race(1);
        $s = $this->strategy(1, '絞り込み', ['1-2-3', '1-3-2'], [600]);
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-2-3', 830, 2)");
        lane_status_save($this->pdo, '2026-12-06', []);
        official_settle_race($this->pdo, 1);
        $this->assertEquals(['is_hit' => 1, 'payout' => 830, 'cost' => 200], array_intersect_key($this->sr($s), ['is_hit' => 0, 'payout' => 0, 'cost' => 0]));
    }

    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_imports_settle_with_official_payouts_only(): void
    {
        $imp = $this->src('import_results.php');
        $this->assertStringNotContainsString('odds_3t', preg_replace(['#/\*.*?\*/#s', '#//[^
]*#'], '', $imp), '清算に odds_3t を使わない');
        $this->assertStringNotContainsString('calc_settlement(', $imp);
        $this->assertStringContainsString('official_settle_race($pdo, $race_id)', $imp);
        $this->assertStringContainsString('official_settle_races($pdo, array_values(array_filter($race_id_cache)))', $this->src('save_payouts.php'));
        $this->assertStringContainsString('official_settle_races($pdo, $st->fetchAll(PDO::FETCH_COLUMN))', $this->src('save_lane_status.php'));
        $py = $this->src('download_results.py');
        $this->assertLessThan(strpos($py, 'ok_payouts = send_payouts(payouts, current)'), strpos($py, 'ok_status  = send_lane_status(statuses, current)'),
            '艇の印を払戻金より先に送る(払戻金の取込み後に清算するため)');
        $re = $this->src('resettle_official.php');
        $this->assertStringContainsString("in_array(\$mode, ['plan', 'apply'], true)", $re);
        $this->assertStringContainsString('INSERT IGNORE INTO sr_resettle_backup', $re, '元の値を残す');
        $this->assertStringContainsString("if (\$mode === 'diff') {", $re, '清算し直しの内訳(読み取りのみ)');
        $this->assertStringContainsString("'zero_payout_hit_fixed'", $re);
        $this->assertStringContainsString("if (\$mode === 'unsettled') {", $re, '未清算レースの一覧(読み取りのみ)');
        $this->assertStringContainsString("'--payouts-only'", $this->src('download_results.py'));
        $this->assertStringContainsString('if j < n and payout_label_pattern.match(lines[j]):', $this->src('download_results.py'),
            '払戻欄の空行の後の３連単も読む');
        $this->assertStringContainsString("public_exclusion_sql('r.date') . pre_deadline_sql('sr')", $re);
        $this->assertStringContainsString('払戻は公式の払戻金(3連単、同着・返還も公式どおり)で計算しています。', $this->src('performance.php'));
    }

    public function test_scrapers_only_fetch_races_before_deadline(): void
    {
        $api = $this->src('get_pending_races.php');
        $this->assertStringNotContainsString('INTERVAL 5 MINUTE', $api, '締切5分後までの窓をやめた');
        $this->assertStringContainsString('AND CONCAT(r.date, " ", r.scheduled_time) > NOW()', $api);
        $this->assertSame(2, substr_count($api, 'AS seconds_until_deadline'));
        $this->assertDoesNotMatchRegularExpression('/< NOW\(\) - INTERVAL/', $api, '展示タイムが空のレースを締切後も対象にしない');

        $live = $this->src('scrape_live.py');
        $this->assertStringContainsString("if sec is None or int(sec) <= 0:", $live);
        $this->assertSame(2, substr_count($live, 'if not before_deadline(race):'), '直前情報・オッズの両方で取得直前に確かめる');
        $all = $this->src('scrape_odds_all.py');
        $this->assertStringContainsString('races = mark_deadlines(races)', $all);
        $this->assertStringContainsString('if not before_deadline(race):', $all);
        $pre = $this->src('pregenerate_upcoming.py');
        $this->assertStringContainsString("for r in mark_deadlines(data.get('races', [])):", $pre);
        $this->assertStringContainsString('if not before_deadline(r):', $pre);
    }

    public function test_delayed_schedule_skips_odds(): void
    {
        $all = $this->src('scrape_odds_all.py');
        $this->assertStringContainsString("SCHEDULE_JST = {'0 22 * * *': (7, 0), '0 5 * * *': (14, 0)}", $all);
        $this->assertStringContainsString('MAX_SCHEDULE_DELAY_SEC = 2 * 3600', $all);
        $this->assertStringContainsString("if os.environ.get('EVENT_NAME') != 'schedule':", $all, 'cron-job.org からの起動は対象外');
        $this->assertLessThan(strpos($all, 'parser = argparse.ArgumentParser()'), strpos($all, 'skip = delayed_schedule_skip()'));
        $yml = $this->src('.github/workflows/boatrace.yml');
        $this->assertSame(6, substr_count($yml, 'EVENT_SCHEDULE: ${{ github.event.schedule }}'), '朝・夕のオッズ取得の6ジョブ');
        $this->assertSame(6, substr_count($yml, 'run: python scrape_odds_all.py'));
    }
}
