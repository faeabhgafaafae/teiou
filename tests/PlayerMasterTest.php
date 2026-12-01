<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../player_master_lib.php';
require_once __DIR__ . '/../predict_v2_core.php';

/**
 * 新人選手の選手マスタ自動登録(2026-12-01、design_scrape_block_20261130.md 5章)。
 *  1. players に無い登録番号だけを登録し、既存の選手は書き換えない。登録は player_auto_registrations に残る
 *  2. 出走表・成績の取込み API が、行を入れる前に自動登録している(静的チェック)
 *  3. 新人(期別成績・過去の着順なし)でも v3w / v2 の予測が NaN・エラーにならない
 */
final class PlayerMasterTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE players (id INTEGER PRIMARY KEY, name TEXT NOT NULL, name_kana TEXT,
            branch TEXT, grade TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->pdo->exec("INSERT INTO players (id, name, branch, grade) VALUES (4111, '奥田　誠', '広島', 'A2')");
    }

    private function src(string $f): string
    {
        return file_get_contents(__DIR__ . '/../' . $f);
    }

    public function test_registers_only_missing_players_and_logs(): void
    {
        $reg = ensure_players($this->pdo, [
            ['player_id' => 4111, 'name' => '別　名前', 'grade' => 'B2', 'branch' => '東京'],  // 既存 → 変えない
            ['player_id' => 5493, 'name' => ' 松尾　　青波 ', 'grade' => 'B2', 'branch' => '長崎'],
            ['player_id' => 5493, 'name' => null],                                             // 同じ番号の重複
            ['player_id' => 5496, 'name' => null, 'grade' => 'XX', 'branch' => ''],            // 氏名なし・級別不正
            ['player_id' => 0, 'name' => '不正'],
        ], 'racelist', '2026-11-25');

        $this->assertSame([5493, 5496], array_column($reg, 'player_id'));
        $rows = $this->pdo->query('SELECT id, name, branch, grade FROM players ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertEquals([
            ['id' => 4111, 'name' => '奥田　誠', 'branch' => '広島', 'grade' => 'A2'],
            ['id' => 5493, 'name' => '松尾　青波', 'branch' => '長崎', 'grade' => 'B2'],
            ['id' => 5496, 'name' => '登番5496', 'branch' => null, 'grade' => null],
        ], $rows);

        $log = $this->pdo->query('SELECT player_id, source, race_date FROM player_auto_registrations ORDER BY player_id')
                         ->fetchAll(PDO::FETCH_ASSOC);
        $this->assertEquals([
            ['player_id' => 5493, 'source' => 'racelist', 'race_date' => '2026-11-25'],
            ['player_id' => 5496, 'source' => 'racelist', 'race_date' => '2026-11-25'],
        ], $log);

        // 2回目は何も登録しない(冪等)
        $this->assertSame([], ensure_players($this->pdo, [['player_id' => 5493, 'name' => '松尾　青波']], 'results', '2026-11-25'));
        $this->assertStringContainsString('5493(松尾　青波 B2 長崎)', pm_registered_text($reg));
    }

    public function test_fills_grade_and_branch_only_for_auto_registered_players(): void
    {
        // 成績ファイル(級別・支部なし)→ 出走表 の順に入った新人
        ensure_players($this->pdo, [['player_id' => 5493, 'name' => '松尾　青波']], 'results', '2026-11-25');
        $this->assertSame([], ensure_players($this->pdo, [
            ['player_id' => 5493, 'name' => '松尾　青波', 'grade' => 'B2', 'branch' => '長崎'],
            ['player_id' => 4111, 'name' => '奥田　誠', 'grade' => 'B1', 'branch' => '東京'],   // 期別成績の選手は変えない
        ], 'racelist', '2026-11-25'));
        $rows = $this->pdo->query('SELECT id, grade, branch FROM players ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertEquals([
            ['id' => 4111, 'grade' => 'A2', 'branch' => '広島'],
            ['id' => 5493, 'grade' => 'B2', 'branch' => '長崎'],
        ], $rows);
    }

    public function test_normalize_name(): void
    {
        $this->assertSame('奥田　誠', pm_normalize_name("\u{3000}奥田\u{3000}\u{3000}\u{3000}誠 "));
        $this->assertNull(pm_normalize_name("\u{3000} "));
        $this->assertNull(pm_normalize_name(null));
    }

    public function test_imports_register_players_before_inserting_rows(): void
    {
        foreach (['import_racelist.php' => 'INSERT INTO entries', 'import_results.php' => 'INSERT INTO results'] as $f => $insert) {
            $s = $this->src($f);
            $this->assertStringContainsString("require_once __DIR__ . '/player_master_lib.php'", $s, $f);
            $pos = strpos($s, 'ensure_players(');
            $this->assertNotFalse($pos, "$f: 自動登録する");
            $this->assertLessThan(strpos($s, $insert), $pos, "$f: 行を入れる前に登録する");
            $this->assertStringContainsString("'auto_registered' =>", $s, "$f: 応答(Actions のログ)に残す");
        }
        $py = $this->src('scrape_racelist.py');
        $this->assertStringContainsString("'name':        name,", $py, '出走表の氏名・級別・支部を送る');
        $this->assertStringContainsString('[選手マスタに自動登録]', $py);
        $dr = $this->src('download_results.py');
        $this->assertStringContainsString("'player_name':  normalize_k_name(line[13:21])", $dr, '成績ファイルの氏名を送る');
        $this->assertStringContainsString('[選手マスタに自動登録]', $dr);

        // 過去日の出走表の取り直し(refetch_racelist)は締切時刻を送らない(締切前生成の判定を変えない)
        $this->assertMatchesRegularExpression('/if args\.keep_schedule:.*?else:\s+print\(f\'  \[\{venue_name\}\] 締切時刻を取得中/s', $py);
        $yml = $this->src('.github/workflows/boatrace.yml');
        $this->assertStringContainsString('python scrape_racelist.py --date $TARGET --keep-schedule', $yml);
        $this->assertStringContainsString('REFETCH: ${{ github.event.inputs.refetch_racelist }}', $yml, '入力は環境変数で渡す');
        $this->assertStringContainsString('[ "$REFETCH" = "true" ]', $yml);
        $this->assertStringContainsString('python scrape_racelist.py --date $TARGET --keep-schedule --races "$REFETCH"', $yml);
        $this->assertStringContainsString("if not args.rno and only_races is None:", $py, 'レース指定時は開催グレードを送らない');
    }

    // ── 新人の予測 ─────────────────────────────────────

    private function predictionDb(): PDO
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER)');
        $pdo->exec('CREATE TABLE results (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, lane INTEGER,
            player_id INTEGER, actual_rank INTEGER, start_timing REAL)');
        $pdo->exec('CREATE TABLE player_periods (player_id INTEGER, year INTEGER, period INTEGER, grade TEXT,
            win_rate REAL, fukusho_rate REAL, race_count INTEGER, avg_st REAL)');
        // ベテラン(1〜5号艇)は期別成績と過去の着順あり、6号艇の新人 5493 は何もない
        $pdo->exec("INSERT INTO races VALUES (1, '2026-11-01', '大村', 1)");
        for ($pid = 4001; $pid <= 4005; $pid++) {
            $pdo->exec("INSERT INTO player_periods VALUES ($pid, 2026, 2, 'A2', 6.1, 40.0, 100, 0.15)");
            for ($k = 0; $k < 5; $k++) {
                $pdo->exec("INSERT INTO results (race_id, lane, player_id, actual_rank, start_timing) VALUES (1, " . ($pid - 4000) . ", $pid, " . (1 + $k % 6) . ', 0.15)');
            }
        }
        return $pdo;
    }

    private function entries(): array
    {
        $out = [];
        for ($lane = 1; $lane <= 6; $lane++) {
            $out[] = ['player_id' => $lane === 6 ? 5493 : 4000 + $lane, 'lane' => $lane,
                      'exhibit_time' => 6.80, 'start_timing' => 0.12, 'motor_2rate' => 35.0];
        }
        return $out;
    }

    private function assertValidProbabilities(array $res, string $label): void
    {
        $this->assertCount(6, $res, $label);
        $sum = 0.0;
        foreach ($res as $r) {
            $this->assertTrue(is_finite($r['probability']), "$label: 確率が有限");
            $this->assertGreaterThan(0.0, $r['probability'], $label);
            $sum += $r['probability'];
        }
        $this->assertEqualsWithDelta(1.0, $sum, 1e-3, $label);   // 確率は小数4桁に丸められる
        $this->assertEqualsCanonicalizing([1, 2, 3, 4, 5, 6], array_column($res, 'predicted_rank'), $label);
    }

    public function test_rookie_v3w_inputs_are_missing_and_scored_with_medians(): void
    {
        $pdo = $this->predictionDb();
        $inputs = build_v3_inputs($pdo, $this->entries(), '2026-11-25', '大村');
        $rookie = $inputs[5];
        $this->assertSame(5493, $rookie['player_id']);
        foreach (['global_win_rate', 'local_win_rate', 'avg_st', 'grade', 'recent10_avg_rank', 'recent10_win_rate', 'recent10_st_mean'] as $k) {
            $this->assertNull($rookie[$k], "新人の $k は欠損(学習時の中央値で補完される)");
        }
        $this->assertSame(0, $rookie['course_count'], 'コース別成績は件数0(prior に収縮)');

        $res = PredictV3::score_race($inputs, ['wind_speed' => 2, 'wave_height' => 1]);
        $this->assertValidProbabilities($res, 'v3w');

        // 欠損は「中央値の値を入れたとき」と同じ結果になる(既存の欠損値の扱い)
        $filled = $inputs;
        $filled[5] = array_merge($rookie, ['global_win_rate' => 5.3, 'local_win_rate' => 0.1471,
            'recent10_avg_rank' => 3.4, 'recent10_win_rate' => 0.1, 'recent10_st_mean' => 0.158]);
        $res2 = PredictV3::score_race($filled, ['wind_speed' => 2, 'wave_height' => 1]);
        $this->assertEqualsWithDelta($res2[5493]['probability'], $res[5493]['probability'], 1e-9);
    }

    public function test_rookie_v2_scores_without_nan(): void
    {
        // api_predict.php は期別成績が無い選手の全国勝率・2連率を 0、当地成績を null で渡す
        $entries = [];
        foreach ($this->entries() as $e) {
            $rookie = $e['player_id'] === 5493;
            $entries[] = $e + ['global_win_rate' => $rookie ? 0.0 : 6.1, 'global_2rate' => $rookie ? 0.0 : 40.0,
                               'local_win_rate' => null, 'local_2rate' => null];
        }
        $this->assertValidProbabilities(PredictV2::score_race($entries, ['wind_speed' => 2, 'wave_height' => 1, 'temperature' => 10]), 'v2');
    }
}
