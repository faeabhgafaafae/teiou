<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../odds_snapshot_lib.php';
require_once __DIR__ . '/../shadow_cal_lib.php';
require_once __DIR__ . '/../admin_views.php';
require_once __DIR__ . '/../admin_status_lib.php';

/**
 * 2026-12-05〜
 *  1. 締切前オッズの保存(odds_snapshot_lib.php): 買い目を作った時点(pred)と締切前の最終(last)を1回分ずつ
 *  2. 較正済み v3w(実験の案A)の影運用(shadow_cal_lib.php): 計算・保存規則・本番との比較集計
 *  3. どちらも本番の買い目・公開の成績・表示を変えないこと
 */
final class OddsSnapshotShadowTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER,
            scheduled_time TEXT, odds_updated_at TEXT)');
        $this->pdo->exec('CREATE TABLE results (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, lane INTEGER,
            player_id INTEGER, actual_rank INTEGER, UNIQUE (race_id, lane))');
        $this->pdo->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, lane INTEGER, player_id INTEGER)');
        $this->pdo->exec('CREATE TABLE predictions (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, player_id INTEGER,
            predicted_rank INTEGER, score_total REAL, score_ability REAL, score_course REAL, score_today REAL,
            score_weather REAL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (race_id, player_id))');
        $this->pdo->exec('CREATE TABLE predictions_v2 (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, player_id INTEGER,
            predicted_rank INTEGER, win_probability REAL, created_at TEXT, UNIQUE (race_id, player_id))');
        $this->pdo->exec('CREATE TABLE strategies (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, strategy_type TEXT,
            combinations TEXT NOT NULL, stakes TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, UNIQUE (race_id, strategy_type))');
        $this->pdo->exec('CREATE TABLE strategy_results (id INTEGER PRIMARY KEY AUTOINCREMENT, strategy_id INTEGER, race_id INTEGER,
            is_hit INTEGER, payout INTEGER, cost INTEGER)');
        $this->pdo->exec('CREATE TABLE odds_3t (race_id INTEGER, combo TEXT, odds REAL)');
        // 公式の払戻金(§5 追記3。影運用の比較は本番・影ともこれで計算する)
        $this->pdo->exec('CREATE TABLE race_payouts (race_id INTEGER, bet_type TEXT, combo TEXT, amount INTEGER, popularity INTEGER)');
    }

    private function addRace(int $id, string $date = '2026-12-05', string $hhmm = '10:30'): void
    {
        $this->pdo->prepare("INSERT INTO races (id, date, venue, race_no, scheduled_time, odds_updated_at) VALUES (?, ?, '桐生', 1, ?, ?)")
            ->execute([$id, $date, $hhmm, "$date 09:55:00"]);
        for ($lane = 1; $lane <= 6; $lane++) {
            $this->pdo->prepare('INSERT INTO entries (race_id, lane, player_id) VALUES (?, ?, ?)')->execute([$id, $lane, 5000 + $lane]);
        }
    }

    private function allOdds(): array
    {
        $o = [];
        $k = 0;
        foreach (range(1, 6) as $a) foreach (range(1, 6) as $b) foreach (range(1, 6) as $c) {
            if ($a !== $b && $b !== $c && $a !== $c) $o["$a-$b-$c"] = 5.0 + $k++;
        }
        return $o;
    }

    private function v3Results(array $probs): array
    {
        $out = [];
        arsort($probs);
        $rank = 1;
        foreach ($probs as $lane => $p) {
            $out[5000 + $lane] = ['lane' => $lane, 'player_id' => 5000 + $lane, 'probability' => $p, 'predicted_rank' => $rank++];
        }
        return $out;
    }

    // ── 1. 締切前オッズ ───────────────────────────────────────

    public function test_last_snapshot_saved_only_before_deadline_and_overwritten(): void
    {
        $this->addRace(1);
        $this->assertTrue(odds_snapshot_save_last($this->pdo, 1, ['1-2-3' => 12.3, '1-3-2' => '20.5'], '2026-12-05 10:00:00'));
        $this->assertTrue(odds_snapshot_save_last($this->pdo, 1, $this->allOdds(), '2026-12-05 10:29:00'));
        $s = odds_snapshot_get($this->pdo, 1, 'last');
        $this->assertSame(120, $s['n_combos'], '最後に取れた分で上書き(1レース1行)');
        $this->assertSame('2026-12-05 10:29:00', $s['odds_fetched_at']);
        $this->assertEquals(5.0, $s['odds']['1-2-3']);

        // 締切後の取得は残さない(締切前の最終が残る)
        $this->assertFalse(odds_snapshot_save_last($this->pdo, 1, ['1-2-3' => 99.9], '2026-12-05 10:31:00'));
        $this->assertSame(120, odds_snapshot_get($this->pdo, 1, 'last')['n_combos']);
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM odds_snapshots')->fetchColumn());
        $this->assertFalse(odds_snapshot_save_last($this->pdo, 1, [], '2026-12-05 10:00:00'), '空なら何もしない');
    }

    public function test_normalize_drops_invalid_entries(): void
    {
        $n = odds_snapshot_normalize(['1-3-2' => '20.55', '1-2-3' => 12, 'x' => 3, '1-2-7' => 3, '2-1-3' => null, '2-1-4' => '-']);
        $this->assertSame(['1-2-3' => 12.0, '1-3-2' => 20.6], $n);
        $this->assertSame('{"1-2-3":12.0,"1-3-2":20.6}', odds_snapshot_encode($n), '小数1桁で書く(serialize_precision に左右されない)');
        $this->assertSame('{}', odds_snapshot_encode([]));
        $this->assertSame(['1-2-3' => 12.0, '1-3-2' => 20.6], json_decode(odds_snapshot_encode($n), true));
    }

    public function test_pred_snapshot_saved_with_strategies_and_strategies_unchanged(): void
    {
        $this->addRace(1, '2999-01-01');
        foreach ($this->allOdds() as $c => $o) {
            $this->pdo->prepare('INSERT INTO odds_3t VALUES (1, ?, ?)')->execute([$c, $o]);
        }
        $probs = [1 => 0.40, 2 => 0.20, 3 => 0.15, 4 => 0.12, 5 => 0.08, 6 => 0.05];
        $scores = [];
        foreach ([1, 2, 3, 4, 5, 6] as $i => $lane) {
            $scores[] = ['lane' => $lane, 'player_id' => 5000 + $lane, 'predicted_rank' => $i + 1, 'score_total' => $probs[$lane] * 100,
                         'score_ability' => 0, 'score_course' => 0, 'score_today' => 0, 'score_weather' => 0];
        }
        persist_predictions($this->pdo, 1, $scores);
        $saved = generate_and_save_strategies($this->pdo, 1);
        $this->assertCount(4, $saved);

        // 買い目は保存の有無に関係なく、同じ入力の build_strategies と同じ
        $expect = build_strategies([1, 2, 3, 4, 5, 6], $probs, true, $this->allOdds(), '2999-01-01');
        foreach ($saved as $s) {
            $this->assertSame($expect[$s['strategy_type']]['combinations'], $s['combinations'], $s['strategy_type']);
        }
        $snap = odds_snapshot_get($this->pdo, 1, 'pred');
        $this->assertSame(120, $snap['n_combos'], '買い目生成が読んだオッズをそのまま残す');
        $this->assertSame('2999-01-01 09:55:00', $snap['odds_fetched_at'], '取得時刻は races.odds_updated_at');
    }

    public function test_daily_counts_and_projection(): void
    {
        $this->addRace(1);
        $this->addRace(2);
        odds_snapshot_save($this->pdo, 1, 'pred', $this->allOdds(), null);
        odds_snapshot_save($this->pdo, 2, 'pred', [], null);
        odds_snapshot_save_last($this->pdo, 1, $this->allOdds(), '2026-12-05 10:00:00');
        $c = odds_snapshot_daily_counts($this->pdo, '2026-12-05', '2026-12-05')['2026-12-05'];
        $this->assertSame(['races' => 2, 'pred' => 2, 'pred_with_odds' => 1, 'last' => 1, 'last_120' => 1], $c);
        $p = odds_snapshot_projection(3000, 350);
        $this->assertSame(1.0, $p['per_day_mb']);
        $this->assertSame(365.5, $p['per_year_mb']);
    }

    // ── 2. 影運用 ─────────────────────────────────────────────

    public function test_calibration_matches_formula(): void
    {
        $p = [1 => 0.28, 2 => 0.18, 3 => 0.17, 4 => 0.15, 5 => 0.12, 6 => 0.10];
        $q = shadow_cal_probs($p);
        $this->assertEqualsWithDelta(1.0, array_sum($q), 1e-12);
        // p^γ × exp(c_枠) を合計1にしたもの
        $w = [];
        foreach ($p as $l => $v) $w[$l] = pow($v, SHADOW_CAL_PARAMS[0]) * exp($l === 1 ? 0.0 : SHADOW_CAL_PARAMS[$l - 1]);
        $s = array_sum($w);
        foreach ($p as $l => $v) $this->assertEqualsWithDelta($w[$l] / $s, $q[$l], 1e-12, "枠$l");
        $this->assertGreaterThan(0.5, $q[1], '平たすぎる v3w の1号艇を実際の水準(約55%)へ寄せる');
        // 欠場で5艇でも合計1
        unset($p[4]);
        $this->assertEqualsWithDelta(1.0, array_sum(shadow_cal_probs($p)), 1e-12);
        $this->assertArrayNotHasKey(4, shadow_cal_probs($p));
        // 係数は最終確認で使った値(final_output.txt)
        $this->assertSame(2.015070425398903, SHADOW_CAL_PARAMS[0]);
        $this->assertSame('v3w_cal_a', SHADOW_CAL_MODEL);
    }

    public function test_calibration_can_reorder_and_tokka_uses_production_rules(): void
    {
        // 2号艇がわずかに上でも、枠別係数で1号艇が1位になる
        $sh = shadow_cal_build($this->v3Results([1 => 0.20, 2 => 0.21, 3 => 0.17, 4 => 0.16, 5 => 0.14, 6 => 0.12]), [], '2026-12-05');
        $this->assertSame(1, $sh['lanes'][0]);
        $this->assertCount(TOKKA_POINTS, $sh['combos']);
        $this->assertSame('prob', $sh['stake_scheme']);
        $this->assertSame(TOKKA_POINTS * STAKE_UNIT, array_sum($sh['stakes']), '本番と同じ確率比例の傾斜配分');
        $expect = build_strategies($sh['lanes'], $sh['probs'], true, [], '2026-12-05')['的中特化'];
        $this->assertSame($expect['combinations'], $sh['combos']);
        $this->assertSame($expect['stakes'], $sh['stakes']);
        foreach ($sh['combos'] as $c) {
            foreach (explode('-', $c) as $l) $this->assertContains((int)$l, array_slice($sh['lanes'], 0, TOKKA_POOL_SIZE));
        }
        $this->assertNull(shadow_cal_build($this->v3Results([1 => 0.6, 2 => 0.4])));
    }

    public function test_shadow_persist_follows_production_freeze_rules(): void
    {
        $this->addRace(1);
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]));
        $this->assertTrue(shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-05 10:00:00'));
        $sh2 = shadow_cal_build($this->v3Results([2 => 0.5, 1 => 0.2, 3 => 0.1, 4 => 0.1, 5 => 0.05, 6 => 0.05]));
        $this->assertTrue(shadow_persist($this->pdo, 1, $sh2, SHADOW_CAL_MODEL, '2026-12-05 10:20:00'), '締切前は上書き');
        $row = $this->pdo->query('SELECT * FROM shadow_predictions')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('2026-12-05 10:00:00', $row['created_at'], '作成時刻は最初の保存');
        $this->assertSame('2026-12-05 10:20:00', $row['updated_at']);
        $this->assertSame(2, json_decode($row['lanes'], true)[0]);

        $this->assertFalse(shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-05 10:31:00'), '締切後は上書きしない');
        $this->assertSame(2, json_decode($this->pdo->query('SELECT lanes FROM shadow_predictions')->fetchColumn(), true)[0]);

        // 締切前に作れなかったレースは締切後(結果取込み前)に補完する(本番の夜バッチと同じ)
        $this->addRace(2);
        $this->assertTrue(shadow_persist($this->pdo, 2, $sh, SHADOW_CAL_MODEL, '2026-12-05 21:00:00'));
        // 結果確定済みには書かない
        $this->addRace(3);
        $this->pdo->exec('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (3, 1, 5001, 1)');
        $this->assertFalse(shadow_persist($this->pdo, 3, $sh, SHADOW_CAL_MODEL, '2026-12-05 10:00:00'));
        $this->assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM shadow_predictions')->fetchColumn());
    }

    public function test_compare_race_and_summary(): void
    {
        $r = [
            'finish' => [1 => 1, 2 => 2, 3 => 3], 'win_odds' => 8.5,
            'prod' => ['top_lane' => 2, 'p_winner' => 0.25, 'tokka_hit' => 0, 'tokka_cost' => 9000, 'tokka_payout' => 0],
            'shadow' => ['lanes' => [1, 2, 3, 4, 5, 6], 'probs' => [1 => 0.5, 2 => 0.2, 3 => 0.1, 4 => 0.1, 5 => 0.05, 6 => 0.05],
                         'combos' => ['1-2-3', '1-3-2'], 'stakes' => [600, 400]],
        ];
        $c = shadow_compare_race($r);
        $this->assertSame(['top1' => 1, 'hit' => 1, 'cost' => 1000, 'payout' => 5100], array_diff_key($c['shadow'], ['ll' => 0]));
        $this->assertEqualsWithDelta(-log(0.5), $c['shadow']['ll'], 1e-12);
        $this->assertSame(0, $c['prod']['top1']);
        $this->assertEqualsWithDelta(-log(0.25), $c['prod']['ll'], 1e-12);

        $s = shadow_summarize([$c, $c], 'shadow');
        $this->assertSame(2, $s['races']);
        $this->assertSame(100.0, $s['top1']);
        $this->assertSame(510.0, $s['roi']);
        $this->assertSame(null, shadow_summarize([], 'prod')['roi']);
    }

    public function test_report_compares_same_races_created_before_deadline(): void
    {
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]));
        foreach ([1, 2] as $id) {
            $this->addRace($id);
            // 影運用は結果確定前に保存される。レース1は締切前、レース2は締切後に作成 → 比較から除く
            shadow_persist($this->pdo, $id, $sh, SHADOW_CAL_MODEL, $id === 1 ? '2026-12-05 10:00:00' : '2026-12-05 11:00:00');
            foreach ([1, 2, 3] as $rk) {
                $this->pdo->prepare('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (?, ?, ?, ?)')->execute([$id, $rk, 5000 + $rk, $rk]);
            }
            foreach ([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1] as $lane => $p) {
                $this->pdo->prepare('INSERT INTO predictions_v2 (race_id, player_id, predicted_rank, win_probability) VALUES (?, ?, ?, ?)')
                    ->execute([$id, 5000 + $lane, $lane, $p]);
            }
            $this->pdo->prepare("INSERT INTO strategies (id, race_id, strategy_type, combinations, created_at) VALUES (?, ?, '的中特化', '[\"1-3-2\"]', ?)")
                ->execute([$id, $id, '2026-12-05 10:00:00']);
            $this->pdo->prepare('INSERT INTO strategy_results (strategy_id, race_id, is_hit, payout, cost) VALUES (?, ?, 1, 9000, 9000)')->execute([$id, $id]);
            $this->pdo->prepare("INSERT INTO odds_3t VALUES (?, '1-2-3', 7.0)")->execute([$id]);
            $this->pdo->prepare("INSERT INTO race_payouts VALUES (?, '3連単', '1-2-3', 700, 1)")->execute([$id]);
        }

        $rep = shadow_report($this->pdo, '2026-12-05', '2026-12-05');
        $this->assertSame(1, $rep['total']['prod']['races']);
        $this->assertSame(1, $rep['total']['shadow']['races']);
        $this->assertSame(0.0, $rep['total']['prod']['roi'], '本番も公式の払戻金で計算し直す(保存された清算 9000円は使わない。§5 追記3)');
        $this->assertSame(100.0, $rep['total']['prod']['top1']);
        $this->assertSame(['saved' => 2, 'pre_deadline' => 1, 'with_strategies' => 2], $rep['saved']['2026-12-05']);
        $this->assertSame('2026-12-05 10:00:00', $rep['started_at']);
        $this->assertContains('1-2-3', $sh['combos']);
        $this->assertSame(100.0, $rep['total']['shadow']['hit']);
    }

    // ── 3. 本番を変えない(静的) ──────────────────────────────

    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_shadow_is_not_used_by_public_pages_or_production_strategies(): void
    {
        $allowed = ['shadow_cal_lib.php', 'shadow_status.php', 'admin.php', 'admin_views.php', 'api_predict.php',
                    'admin_status_lib.php',  // 管理画面のデータ(判定前の期間は集まったレース数だけ)
                    'admin_timing.php',      // 管理者用の読み取り専用(管理画面の集計の秒数だけを返す)
                    'schedule_audit.php',    // 管理者用の読み取り専用(締切時刻の洗い出しで影運用の保存の有無を数える)
                    'data_completeness.php',    // 管理者用の読み取り専用(欠損日に影運用の予想が無いことを数える)
                    'server_diag_lib.php',      // API キーの読み取り専用(サーバーの 500 で影運用の予想が抜けたか数える)
                    'export_odds_payouts_v3.php',   // API キーの読み取り専用(影運用の保存の時刻を本番と比べる。mode=shadow_pred)
                    'shadow_blend_lib.php',     // 混ぜた確率の影運用(docs/blend_odds_20261217.md。shadow_cal_lib を使う)
                    'replay_cv_lib.php',        // 公開の再現成績の 12-06〜12-27(v3w_cal_a で締切前に保存した3戦略だけ。tests/ReplayCvTest.php)
                    'generate_strategies.php']; // 2026-12-28〜 較正済み v3w は本番。単独エンドポイントだけ保存済みの v3w_cal_a の確率を読む
        foreach (glob(dirname(__DIR__) . '/*.{php,js,html}', GLOB_BRACE) as $p) {
            $f = basename($p);
            if (in_array($f, $allowed, true)) continue;
            $s = file_get_contents($p);
            $this->assertDoesNotMatchRegularExpression('/\bshadow_predictions\b/', $s, $f);   // save_shadow_predictions(v3w の保存)は別物
            $this->assertStringNotContainsString('shadow_cal', $s, $f);
            $this->assertStringNotContainsString('shadow_status', $s, $f);
        }
        $this->assertStringContainsString("require_admin_or_api_key(\$_GET['api_key'] ?? '')", $this->src('shadow_status.php'));
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/', $this->src('shadow_status.php'), 'DB に書き込まない');

        // api_predict.php: 影運用は本番の保存の後に呼ぶだけで、応答には入れない
        $api = $this->src('api_predict.php');
        $this->assertStringContainsString("} catch (Throwable \$e) { /* 影運用の失敗は本番に影響させない */ }", $api);
        $this->assertStringContainsString('PredictV3::score_race($v3_inputs, V3W_CAL_WEATHER);', $api);
        $this->assertSame(['wind_speed' => null, 'wave_height' => null], V3W_CAL_WEATHER, '風速・波高を学習時の中央値に固定');
        $this->assertStringContainsString('shadow_cal_build($cal_v3, $odds_map, $date)', $api, '影は本番の買い目と同じ結果から作る');
        $resp = substr($api, strrpos($api, 'echo json_encode(['));
        $this->assertStringNotContainsString('shadow', $resp);
        $this->assertSame(2, substr_count($api, '$save_shadow();'));
        $this->assertLessThan(strpos($api, '$save_shadow();'), strpos($api, 'generate_and_save_strategies($pdo, (int)$race_id, $strategy_given);'));
    }

    public function test_snapshot_hooks_do_not_block_production(): void
    {
        $gs = $this->src('generate_strategies.php');
        $this->assertStringContainsString("try { odds_snapshot_save_pred(\$pdo, \$race_id, \$odds_map); } catch (Exception \$e)", $gs);
        $io = $this->src('import_odds.php');
        $this->assertStringContainsString('$snapshot_last = odds_snapshot_save_last($pdo, (int)$race_id, $odds);', $io);
        $this->assertStringContainsString('} catch (Throwable $e) { /* 無視 */ }', $io);
        $this->assertLessThan(strpos($io, 'odds_snapshot_save_last'), strpos($io, 'UPDATE races SET odds_updated_at'),
            'オッズの取込みが終わってから保存する');
    }
    /** 期間が終わった1回目の判定(admin_judge_plans + 結果)の形 */
    private function firstPlan(array $report, ?array $j = null, ?array $je = null): array
    {
        $none = fn($m) => ['from' => '2026-12-06', 'to' => '2026-12-19', 'model' => $m, 'started' => false];
        $j = $j ?? $none(SHADOW_CAL_MODEL); $je = $je ?? $none(SHADOW_CAL_EQ_MODEL);
        $p = admin_judge_plans('2026-12-29')[0];
        return $p + ['text' => $p['result'], 'data' => ['j' => $j, 'je' => $je, 'choice' => shadow_judge_choose($j, $je), 'report' => $report, 'report_eq' => $report]];
    }

    public function test_status_view_renders_comparison_counts_and_sizes(): void
    {
        $sum = fn($top1, $roi, $ll) => ['races' => 140, 'top1' => $top1, 'hit' => 55.0, 'cost' => 1260000, 'payout' => 1000000, 'roi' => $roi, 'll' => $ll];
        $rep = ['model' => 'v3w_cal_a', 'started_at' => '2026-12-05 12:00:00', 'from' => '2026-12-05', 'to' => '2026-12-06',
                         'total' => ['prod' => $sum(54.3, 76.9, 1.4397), 'shadow' => $sum(57.1, 78.2, 1.2182)],
                         'daily' => ['2026-12-05' => ['prod' => $sum(54.3, 76.9, 1.4397), 'shadow' => $sum(57.1, 78.2, 1.2182)]],
                         'saved' => []];
        $d = [
            'plans' => [$this->firstPlan($rep)], 'saved' => ['2026-12-05' => ['saved' => 150, 'pre_deadline' => 148]],
            'odds_snapshots_daily' => ['2026-12-05' => ['races' => 152, 'pred' => 150, 'pred_with_odds' => 149, 'last' => 151, 'last_120' => 150]],
            'db' => ['total_mb' => 812.4, 'tables' => ['odds_3t' => ['rows' => 900000, 'data_mb' => 60.0, 'index_mb' => 40.0, 'total_mb' => 100.0]],
                     'projection' => ['odds_snapshots' => ['bytes_per_row' => 3000, 'rows_per_day' => 301.0, 'per_day_mb' => 0.86,
                                                           'per_month_mb' => 25.8, 'per_year_mb' => 314.0], 'odds_snapshots_json_avg_bytes' => 1700]],
        ];
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', av_view_shadow_status($d))), ENT_QUOTES, 'UTF-8');
        foreach (['12/28 から補正版 v3w に切り替え', '影 補正版 v3w(確率比例)', '本番 v3w', '+2.8pt', '+1.3pt', '-0.2215', '57.1%', '148',
                  '締切前最終', '1年 314.0MB', 'DB 全体 812.4MB', 'odds_3t'] as $w) {
            $this->assertStringContainsString($w, $text, $w);
        }
        $this->assertStringNotContainsString('pred_with_odds', $text, '英語のキーを出さない');
        $this->assertStringNotContainsString('`', $this->src('shadow_status.php'));
    }
    // ── 4. バランス・絞り込みの影運用と、切り替えの判定(2026-12-05 夜〜) ─────────────

    public function test_build_makes_balance_and_shiborikomi_with_production_function(): void
    {
        $odds = $this->allOdds();
        $odds['1-2-3'] = 500.0;   // BALANCE_MAX_ODDS 超はバランスから除かれる(本番と同じフィルタ)
        $sh = shadow_cal_build($this->v3Results([1 => 0.40, 2 => 0.2, 3 => 0.15, 4 => 0.12, 5 => 0.08, 6 => 0.05]), $odds, '2026-12-06');
        $ref = build_strategies($sh['lanes'], $sh['probs'], true, $odds, '2026-12-06');
        $this->assertSame(['バランス', '絞り込み', '一撃重視'], array_keys($sh['strategies']));
        foreach (['バランス', '絞り込み', '一撃重視'] as $t) {
            $this->assertSame($ref[$t]['combinations'], $sh['strategies'][$t]['combos'], $t);
            $this->assertSame($ref[$t]['stakes'], $sh['strategies'][$t]['stakes'], $t);
            $this->assertSame($ref[$t]['total_cost'], $sh['strategies'][$t]['total_cost'], $t);
        }
        $this->assertNotContains('1-2-3', $sh['strategies']['バランス']['combos']);
        $this->assertCount(3, $sh['strategies']['絞り込み']['combos']);
        $this->assertSame(3 * STAKE_UNIT, array_sum($sh['strategies']['絞り込み']['stakes']));
        // 一撃重視: 影の確率の1位を1着に固定し、ICHIGEKI_MIN_ODDS 未満は除く(本番と同じフィルタ)
        $this->assertNotEmpty($sh['strategies']['一撃重視']['combos']);
        foreach ($sh['strategies']['一撃重視']['combos'] as $c) {
            $this->assertSame($sh['lanes'][0], (int)$c[0]);
            $this->assertGreaterThanOrEqual(ICHIGEKI_MIN_ODDS, $odds[$c]);
        }
        $this->assertSame(count($sh['strategies']['一撃重視']['combos']) * STAKE_UNIT, array_sum($sh['strategies']['一撃重視']['stakes']));
    }

    public function test_persist_adds_strat_json_column_to_existing_table(): void
    {
        // 12-05 13:01 に作られた strat_json の無いテーブル
        $this->pdo->exec('CREATE TABLE shadow_predictions (race_id INT NOT NULL, model VARCHAR(20) NOT NULL, base_probs TEXT NOT NULL,
            probs TEXT NOT NULL, lanes VARCHAR(40) NOT NULL, tokka_combos TEXT NOT NULL, tokka_stakes TEXT NULL, stake_scheme VARCHAR(10) NULL,
            total_cost INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (race_id, model))');
        $this->addRace(1);
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]), [], '2026-12-06');
        $this->assertTrue(shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-05 10:00:00'));
        $j = json_decode($this->pdo->query('SELECT strat_json FROM shadow_predictions')->fetchColumn(), true);
        $this->assertSame($sh['strategies']['バランス']['combos'], $j['バランス']['combos']);
        $this->assertSame($sh['strategies']['絞り込み']['stakes'], $j['絞り込み']['stakes']);
    }

    public function test_report_compares_each_strategy_on_races_where_both_exist(): void
    {
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]), [], '2026-12-06');
        foreach ([1, 2] as $id) {
            $this->addRace($id, '2026-12-06');
            shadow_persist($this->pdo, $id, $sh, SHADOW_CAL_MODEL, '2026-12-06 10:00:00');
            foreach ([1, 2, 3] as $rk) {
                $this->pdo->prepare('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (?, ?, ?, ?)')->execute([$id, $rk, 5000 + $rk, $rk]);
            }
            foreach ([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1] as $lane => $p) {
                $this->pdo->prepare('INSERT INTO predictions_v2 (race_id, player_id, predicted_rank, win_probability) VALUES (?, ?, ?, ?)')
                    ->execute([$id, 5000 + $lane, $lane, $p]);
            }
            // 本番: 的中特化は両レース、絞り込みはレース1だけ、バランスはレース2が締切後の作成(比較から除く)
            $types = ['的中特化' => '10:00:00', '絞り込み' => $id === 1 ? '10:00:00' : null, 'バランス' => $id === 1 ? '10:00:00' : '11:00:00',
                      '一撃重視' => '10:00:00'];
            foreach ($types as $t => $hms) {
                if ($hms === null) continue;
                $this->pdo->prepare("INSERT INTO strategies (race_id, strategy_type, combinations, created_at) VALUES (?, ?, '[\"1-3-2\"]', ?)")
                    ->execute([$id, $t, "2026-12-06 $hms"]);
                $sid = (int)$this->pdo->lastInsertId();
                $this->pdo->prepare('INSERT INTO strategy_results (strategy_id, race_id, is_hit, payout, cost) VALUES (?, ?, 0, 0, 1800)')->execute([$sid, $id]);
            }
            $this->pdo->prepare("INSERT INTO odds_3t VALUES (?, '1-2-3', 7.0)")->execute([$id]);
            $this->pdo->prepare("INSERT INTO race_payouts VALUES (?, '3連単', '1-2-3', 700, 1)")->execute([$id]);
        }
        $this->assertSame(['saved' => 2, 'pre_deadline' => 2, 'with_strategies' => 2], shadow_report($this->pdo, '2026-12-06', '2026-12-06')['saved']['2026-12-06']);
        $st = shadow_report($this->pdo, '2026-12-06', '2026-12-06')['total']['strategies'];
        $this->assertSame(2, $st['的中特化']['races']);
        $this->assertSame(1, $st['絞り込み']['races']);
        $this->assertSame(1, $st['バランス']['races']);
        $this->assertSame(2, $st['一撃重視']['races'], '一撃重視も本番(v2)と同じレースで比べる');
        $this->assertSame(0.0, $st['一撃重視']['prod']['roi']);
        $this->assertSame(0.0, $st['絞り込み']['prod']['roi']);
        // 影の絞り込み: 1-2-3 が入っていれば 7.0 × 賭け金で払戻
        $k = array_search('1-2-3', $sh['strategies']['絞り込み']['combos'], true);
        $this->assertNotFalse($k);
        $this->assertSame((int)floor(7.0 * $sh['strategies']['絞り込み']['stakes'][$k]), $st['絞り込み']['shadow']['payout']);
        $this->assertSame(100.0, $st['絞り込み']['shadow']['hit']);

        // 判定(期間は固定): 12-06 は1回目の期間に入る。途中経過
        $j = shadow_judge($this->pdo, '2026-12-07');
        $this->assertSame(['2026-12-06', '2026-12-19'], [$j[0]['from'], $j[0]['to']]);
        $this->assertFalse($j[0]['final']);
        $this->assertSame(14, $j[0]['n_days']);
        $this->assertSame(['2026-12-06'], $j[0]['days_used']);
        $this->assertSame(2, $j[0]['races']);
        $this->assertFalse($j[1]['started']);
        $this->assertTrue(shadow_judge($this->pdo, '2026-12-20')[0]['final']);
    }

    /** 判定用の1レース分(shadow_compare_race の戻り値の形) */
    private function cmpRow(float $llp, float $lls, int $hp, int $hs, array $roi = []): array
    {
        $strat = [];
        foreach (SHADOW_COMPARE_STRATEGIES as $t) {
            [$pp, $ps] = $roi[$t] ?? [$t === '的中特化' ? $hp * 10000 : 900, $t === '的中特化' ? $hs * 10000 : 900];
            $strat[$t] = ['prod' => ['hit' => $t === '的中特化' ? $hp : 0, 'cost' => 1000, 'payout' => $pp],
                          'shadow' => ['hit' => $t === '的中特化' ? $hs : 0, 'cost' => 1000, 'payout' => $ps]];
        }
        return ['prod' => ['top1' => $hp, 'hit' => $hp, 'cost' => 1000, 'payout' => 0, 'll' => $llp],
                'shadow' => ['top1' => $hs, 'hit' => $hs, 'cost' => 1000, 'payout' => 0, 'll' => $lls], 'strat' => $strat];
    }

    public function test_judge_core_conditions_bootstrap_and_missing_days(): void
    {
        $days = [];
        for ($d = 6; $d <= 19; $d++) {
            $cmp = [];
            for ($i = 0; $i < 10; $i++) $cmp[] = $this->cmpRow(1.5 + ($d % 3) * 0.1, 1.4 + ($d % 3) * 0.1, $i < 5 ? 1 : 0, $i < 6 ? 1 : 0);
            $days[sprintf('2026-12-%02d', $d)] = ['settled' => 12, 'cmp' => $cmp];
        }
        $days['2026-12-10']['settled'] = 30;   // 比較 10R / 確定 30R → 欠損日
        $days['2026-12-11']['cmp'] = [];
        $j = shadow_judge_core($days, 500);
        $this->assertCount(12, $j['days_used']);
        $this->assertSame(['2026-12-10', '2026-12-11'], array_keys($j['days_excluded']));
        $this->assertSame(120, $j['races']);
        $this->assertEqualsWithDelta(-0.1, $j['metrics']['ll']['point'], 1e-9);
        $this->assertEqualsWithDelta(10.0, $j['metrics']['hit']['point'], 1e-9);
        $this->assertLessThan(0, $j['metrics']['ll']['hi']);
        $this->assertGreaterThan(0, $j['metrics']['hit']['lo']);
        $this->assertSame(['a' => true, 'b' => true, 'c' => true], $j['conditions']);
        $this->assertTrue($j['met']);
        $this->assertTrue($j['ichigeki_met'], '一撃重視: a を満たし回収率差 0pt');
        $this->assertSame($j, shadow_judge_core($days, 500), '種を固定しているので同じ区間');

        // 一撃重視(§5 追記): 回収率差 -3pt なら v2 のまま。3戦略の判定は変わらない
        $ich = $days;
        foreach ($ich as &$x) foreach ($x['cmp'] as &$c) $c['strat']['一撃重視']['shadow']['payout'] = 870;
        unset($x, $c);
        $ji = shadow_judge_core($ich, 200);
        $this->assertFalse($ji['ichigeki_met']);
        $this->assertTrue($ji['met']);
        $this->assertEqualsWithDelta(-3.0, $ji['metrics']['roi.一撃重視']['point'], 1e-9);
        $this->assertNotNull($ji['metrics']['roi.一撃重視']['lo']);
        // 条件 a を満たさない(log loss が悪化)と、回収率差が良くても v2 のまま
        $worse = $days;
        foreach ($worse as &$x) foreach ($x['cmp'] as &$c) $c['shadow']['ll'] = $c['prod']['ll'] + 0.1;
        unset($x, $c);
        $jw = shadow_judge_core($worse, 200);
        $this->assertFalse($jw['conditions']['a']);
        $this->assertFalse($jw['ichigeki_met']);

        // 絞り込みの回収率が -2pt を下回る(90% → 87%)と c を満たさない。-2pt ちょうどは満たす
        $mk = function (int $ps) use ($days) {
            foreach ($days as &$x) foreach ($x['cmp'] as &$c) $c['strat']['絞り込み']['shadow']['payout'] = $ps;
            return $days;
        };
        $this->assertFalse(shadow_judge_core($mk(870), 200)['conditions']['c']);
        $this->assertFalse(shadow_judge_core($mk(870), 200)['met']);
        $this->assertTrue(shadow_judge_core($mk(880), 200)['conditions']['c']);

        // 的中率の差が日によって +/- で区間が0をまたぐ → b を満たさない
        $mixed = $days;
        foreach ($mixed as $d => &$x) {
            $sign = ((int)substr($d, -2)) % 2;
            foreach ($x['cmp'] as $i => &$c) { $c['shadow']['hit'] = $c['strat']['的中特化']['shadow']['hit'] = $sign ? ($i < 7 ? 1 : 0) : ($i < 4 ? 1 : 0); }
        }
        unset($x, $c);
        $jm = shadow_judge_core($mixed, 500);
        $this->assertLessThan(0, $jm['metrics']['hit']['lo']);
        $this->assertFalse($jm['conditions']['b']);
        $this->assertFalse($jm['met']);
        $this->assertNull(shadow_judge_core([], 100)['met'], 'データなしは判定しない');
    }

    public function test_status_view_renders_strategies_and_judgement(): void
    {
        $sm = fn($hp, $hs, $rp, $rs) => ['races' => 100, 'prod' => ['hit' => $hp, 'cost' => 1, 'payout' => 1, 'roi' => $rp],
                                                 'shadow' => ['hit' => $hs, 'cost' => 1, 'payout' => 1, 'roi' => $rs]];
        $rows = av_shadow_strat_rows(['的中特化' => $sm(55.0, 58.0, 76.0, 77.5), 'バランス' => $sm(40.0, 41.0, 80.0, 74.0)]);
        $text = html_entity_decode(strip_tags(implode(' ', array_map(fn($r) => implode(' ', $r), $rows))), ENT_QUOTES, 'UTF-8');
        $rows = array_merge($rows, av_shadow_strat_rows(['一撃重視' => $sm(10.0, 12.0, 70.0, 75.0)]));
        $text = html_entity_decode(strip_tags(implode(' ', array_map(fn($r) => implode(' ', $r), $rows))), ENT_QUOTES, 'UTF-8');
        foreach (['的中特化', '+3.0pt', '+1.5pt', 'バランス', '-6.0pt', '一撃重視(本番は v2)', '+5.0pt'] as $w) $this->assertStringContainsString($w, $text, $w);

        $days = [];
        for ($d = 6; $d <= 8; $d++) $days["2026-12-0$d"] = ['settled' => 2, 'cmp' => [$this->cmpRow(1.5, 1.4, 0, 1), $this->cmpRow(1.6, 1.5, 1, 1)]];
        $j = ['from' => '2026-12-06', 'to' => '2026-12-19', 'final' => false, 'n_days' => 14, 'started' => true] + shadow_judge_core($days, 100);
        $html = implode(' ', array_map(fn($r) => implode(' ', $r), av_shadow_judge_rows($j)));
        $this->assertStringNotContainsString('< 0', $html, '不等号はエスケープする');
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        foreach (['一撃重視の回収率(影 − 本番 v2)', '1着確率の正確さの条件を満たし、かつ点推定 ≥ -2.0pt', '1着確率の正確さ(log loss', '-0.1000', '+50.0pt', '差 < 0 かつ区間の上端 < 0', '的中特化の回収率', '絞り込みの回収率', '点推定 ≥ -2.0pt', '満たす'] as $w) {
            $this->assertStringContainsString($w, $text, $w);
        }
        $title = av_shadow_judge_title($j);
        $this->assertStringContainsString('途中経過', $title);
        $this->assertStringContainsString('使った日 3/14日・6R', $title);
        $this->assertStringContainsString('3戦略: 全条件を満たす / 一撃重視: この案に切り替えられる', $title);
        $this->assertStringContainsString('未開始', av_shadow_judge_title(['from' => '2026-12-20', 'to' => '2027-01-02', 'started' => false]));

        // 一撃重視だけの判定(2回目)は、1着確率の正確さと一撃重視の回収率の2行だけ
        $only = av_shadow_judge_rows($j, true);
        $this->assertCount(2, $only);
        $this->assertStringContainsString('一撃重視', html_entity_decode($only[1][0]));
        $this->assertStringNotContainsString('3戦略', av_shadow_judge_title($j, true));

        $page = av_view_shadow_status(['plans' => [$this->firstPlan(['model' => 'v3w_cal_a', 'started_at' => null, 'from' => '2026-12-06', 'to' => '2026-12-06',
            'total' => ['prod' => shadow_summarize([], 'prod'), 'shadow' => shadow_summarize([], 'shadow'), 'strategies' => shadow_summarize_strategies([])],
            'daily' => [], 'saved' => []], $j)], 'saved' => [], 'odds_snapshots_daily' => [], 'db' => ['total_mb' => 0, 'tables' => [], 'projection' => []]]);
        $this->assertStringContainsString('戦略別(期間合計)', $page);
        $this->assertStringContainsString('2026-12-06〜2026-12-19', $page);
        $this->assertStringNotContainsString('§', $page);
    }
    // ── 5. 参考の列(判定には使わない。2026-12-06〜) ───────────────────────

    public function test_bet_profile_weighted_odds_and_top_share(): void
    {
        $odds = ['1-2-3' => 5.0, '1-3-2' => 10.0, '2-1-3' => 20.0];
        $b = shadow_bet_profile(['1-2-3', '1-3-2', '2-1-3', '3-2-1'], [600, 300, 100, 200], $odds);
        // オッズのある組だけで重みづけ: (600*5 + 300*10 + 100*20) / 1000 = 8.0。最多の1点 600 / 合計 1200
        $this->assertEqualsWithDelta(8.0, $b['odds_num'] / $b['odds_den'], 1e-12);
        $this->assertEqualsWithDelta(0.5, $b['top_share'], 1e-12);
        $flat = shadow_bet_profile(['1-2-3', '1-3-2'], null, $odds);   // stakes なし = 均等100円
        $this->assertEqualsWithDelta(7.5, $flat['odds_num'] / $flat['odds_den'], 1e-12);
        $this->assertEqualsWithDelta(0.5, $flat['top_share'], 1e-12);
        $this->assertNull(shadow_bet_profile([], null, $odds)['top_share']);
    }

    public function test_reference_columns_in_strategy_summary(): void
    {
        $odds = ['1-2-3' => 8.5, '1-3-2' => 12.0, '2-1-3' => 30.0];
        $r = [
            'finish' => [1 => 1, 2 => 2, 3 => 3], 'win_odds' => 8.5, 'odds' => $odds,
            'prod' => ['top_lane' => 1, 'p_winner' => 0.4, 'tokka_hit' => 1, 'tokka_cost' => 1200, 'tokka_payout' => 3400,
                       'tokka_combos' => ['1-2-3', '1-3-2', '2-1-3'], 'tokka_stakes' => [400, 400, 400]],
            'shadow' => ['lanes' => [1, 2, 3, 4, 5, 6], 'probs' => [1 => 0.5, 2 => 0.2, 3 => 0.1, 4 => 0.1, 5 => 0.05, 6 => 0.05],
                         'combos' => ['1-2-3', '1-3-2', '2-1-3'], 'stakes' => [900, 200, 100]],
            'strats' => ['一撃重視' => ['prod' => ['hit' => 0, 'cost' => 200, 'payout' => 0, 'combos' => ['2-1-3', '1-3-2'], 'stakes' => null],
                                        'shadow' => ['combos' => ['1-3-2'], 'stakes' => [600]]]],
        ];
        $c = shadow_compare_race($r);
        $tk = $c['strat']['的中特化'];
        $this->assertEqualsWithDelta((400 * 8.5 + 400 * 12 + 400 * 30) / 1200, $tk['prod']['odds_num'] / $tk['prod']['odds_den'], 1e-9);
        $this->assertEqualsWithDelta(900 / 1200, $tk['shadow']['top_share'], 1e-12, '影は本命に寄せた賭け方');
        $this->assertEqualsWithDelta(7650 / 1200, $tk['shadow']['hit_mult'], 1e-12, '払戻 floor(8.5×900) ÷ 賭け金');
        $this->assertNull($c['strat']['一撃重視']['prod']['hit_mult'], '外れは的中時の倍率に入れない');

        $st = shadow_summarize_strategies([$c, $c]);
        $this->assertSame(16.8, $st['的中特化']['prod']['avg_odds']);
        $this->assertSame(10.9, $st['的中特化']['shadow']['avg_odds']);   // (900*8.5+200*12+100*30)/1200
        $this->assertSame(33.3, $st['的中特化']['prod']['top_share']);
        $this->assertSame(75.0, $st['的中特化']['shadow']['top_share']);
        $this->assertSame(2.83, $st['的中特化']['prod']['hit_mult']);
        $this->assertSame(6.38, $st['的中特化']['shadow']['hit_mult']);
        $this->assertSame(21.0, $st['一撃重視']['prod']['avg_odds']);
        $this->assertSame(50.0, $st['一撃重視']['prod']['top_share']);
        $this->assertSame(100.0, $st['一撃重視']['shadow']['top_share']);
        $this->assertNull($st['一撃重視']['prod']['hit_mult']);
        $this->assertSame(0, $st['バランス']['races']);
        $this->assertNull($st['バランス']['prod']['avg_odds']);

        // 判定には使わない: 参考の値を変えても判定の数値は同じ
        $c2 = $c;
        $c2['strat']['的中特化']['shadow']['top_share'] = 0.01;
        $c2['strat']['的中特化']['shadow']['odds_num'] = 0.0;
        $days = ['2026-12-06' => ['settled' => 1, 'cmp' => [$c]]];
        $days2 = ['2026-12-06' => ['settled' => 1, 'cmp' => [$c2]]];
        $this->assertSame(shadow_judge_core($days, 50), shadow_judge_core($days2, 50));
    }

    public function test_reference_columns_from_db_and_views(): void
    {
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]), [], '2026-12-06');
        $this->addRace(1, '2026-12-06');
        shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-06 10:00:00');
        foreach ([1, 2, 3] as $rk) {
            $this->pdo->prepare('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (1, ?, ?, ?)')->execute([$rk, 5000 + $rk, $rk]);
        }
        foreach ([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1] as $lane => $p) {
            $this->pdo->prepare('INSERT INTO predictions_v2 (race_id, player_id, predicted_rank, win_probability) VALUES (1, ?, ?, ?)')
                ->execute([5000 + $lane, $lane, $p]);
        }
        $this->pdo->exec("INSERT INTO strategies (race_id, strategy_type, combinations, stakes, created_at)
                          VALUES (1, '的中特化', '[\"1-2-3\",\"2-1-3\"]', '[700,500]', '2026-12-06 10:00:00')");
        $this->pdo->prepare('INSERT INTO strategy_results (strategy_id, race_id, is_hit, payout, cost) VALUES (?, 1, 1, 7000, 1200)')
            ->execute([(int)$this->pdo->lastInsertId()]);
        foreach ($this->allOdds() as $combo => $o) $this->pdo->prepare('INSERT INTO odds_3t VALUES (1, ?, ?)')->execute([$combo, $o]);
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-2-3', 1000, 1)");   // 1-2-3 に 700円 → 7000円
        $odds = $this->allOdds();

        $rep = shadow_report($this->pdo, '2026-12-06', '2026-12-06');
        $p = $rep['total']['strategies']['的中特化']['prod'];
        $this->assertSame(round((700 * $odds['1-2-3'] + 500 * $odds['2-1-3']) / 1200, 1), $p['avg_odds']);
        $this->assertSame(58.3, $p['top_share']);
        $this->assertSame(5.83, $p['hit_mult']);
        $this->assertNotNull($rep['total']['strategies']['的中特化']['shadow']['avg_odds']);
        $this->assertArrayHasKey('avg_odds', $rep['daily']['2026-12-06']['strategies']['的中特化']['shadow']);

        $html = av_view_shadow_status(['plans' => [$this->firstPlan($rep)], 'saved' => [], 'odds_snapshots_daily' => [],
                                       'db' => ['total_mb' => 0, 'tables' => [], 'projection' => []]]);
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES, 'UTF-8');
        foreach (['日別・戦略別', '参考: 平均オッズ 本番', '参考: 最多の1点の割合 影', '参考: 的中時の払戻倍率 本番', '58.3%', '5.83倍',
                  '参考の列は判定には使わない'] as $w) {
            $this->assertStringContainsString($w, $text, $w);
        }
        $this->assertCount(14, AV_SHADOW_STRAT_COLS);
        $this->assertCount(14, av_shadow_strat_rows($rep['total']['strategies'])[0]);
    }
    // ── 6. 均等配分案 v3w_cal_a_eq(§5 追記2。2026-12-06〜) ─────────────────

    public function test_equalize_keeps_combos_and_total_and_splits_evenly(): void
    {
        $sh = shadow_cal_build($this->v3Results([1 => 0.40, 2 => 0.2, 3 => 0.15, 4 => 0.12, 5 => 0.08, 6 => 0.05]), $this->allOdds(), '2026-12-06');
        $eq = shadow_cal_equalize($sh);
        $this->assertSame($sh['combos'], $eq['combos']);
        $this->assertSame($sh['probs'], $eq['probs']);
        $this->assertSame($sh['total_cost'], $eq['total_cost'], '合計額は確率比例と同じ');
        $this->assertSame(array_fill(0, count($sh['combos']), STAKE_UNIT), $eq['stakes'], '各点に均等(本番の規則で 600円)');
        $this->assertNotSame($sh['stakes'], $eq['stakes']);
        $this->assertSame('equal', $eq['stake_scheme']);
        foreach (['バランス', '絞り込み', '一撃重視'] as $t) {
            $a = $sh['strategies'][$t]; $e = $eq['strategies'][$t];
            $this->assertSame($a['combos'], $e['combos'], $t);
            $this->assertSame($a['total_cost'], $e['total_cost'], $t);
            if ($e['combos']) $this->assertCount(1, array_unique($e['stakes']), "$t: 均等");
        }
        // 均等100円(stakes = null)の買い目はそのまま
        $flat = shadow_cal_equalize(['combos' => ['1-2-3'], 'stakes' => null, 'stake_scheme' => 'flat', 'total_cost' => 100, 'strategies' => []]);
        $this->assertNull($flat['stakes']);
        $this->assertSame(100, $flat['total_cost']);
        // 割り切れない合計も100円単位で、合計は変えない
        $odd = shadow_cal_equalize(['combos' => ['1-2-3', '1-3-2', '2-1-3'], 'stakes' => [500, 300, 200], 'stake_scheme' => 'prob',
                                    'total_cost' => 1000, 'strategies' => []]);
        $this->assertSame(1000, array_sum($odd['stakes']));
        $this->assertLessThanOrEqual(100, max($odd['stakes']) - min($odd['stakes']));
    }

    public function test_api_saves_both_shadow_models_after_production(): void
    {
        $api = $this->src('api_predict.php');
        $this->assertStringContainsString('shadow_persist($pdo, (int)$race_id, $sh);', $api);
        $this->assertStringContainsString('shadow_persist($pdo, (int)$race_id, shadow_cal_equalize($sh), SHADOW_CAL_EQ_MODEL);', $api);
        $this->assertLessThan(strpos($api, 'SHADOW_CAL_EQ_MODEL);'), strpos($api, 'shadow_persist($pdo, (int)$race_id, $sh);'));
        $this->assertSame('v3w_cal_a_eq', SHADOW_CAL_EQ_MODEL);
        $this->assertSame('v3w_cal_a', SHADOW_CAL_MODEL, '確率比例の案はそのまま');
    }

    public function test_eq_model_report_shares_hits_and_differs_in_payout(): void
    {
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]), [], '2026-12-06');
        $this->addRace(1, '2026-12-06');
        shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-06 10:00:00');
        shadow_persist($this->pdo, 1, shadow_cal_equalize($sh), SHADOW_CAL_EQ_MODEL, '2026-12-06 10:00:00');
        foreach ([1, 2, 3] as $rk) {
            $this->pdo->prepare('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (1, ?, ?, ?)')->execute([$rk, 5000 + $rk, $rk]);
        }
        foreach ([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1] as $lane => $p) {
            $this->pdo->prepare('INSERT INTO predictions_v2 (race_id, player_id, predicted_rank, win_probability) VALUES (1, ?, ?, ?)')
                ->execute([5000 + $lane, $lane, $p]);
        }
        $this->pdo->exec("INSERT INTO strategies (race_id, strategy_type, combinations, created_at) VALUES (1, '的中特化', '[]', '2026-12-06 10:00:00')");
        $this->pdo->prepare('INSERT INTO strategy_results (strategy_id, race_id, is_hit, payout, cost) VALUES (?, 1, 0, 0, 9000)')->execute([(int)$this->pdo->lastInsertId()]);
        $this->pdo->exec("INSERT INTO odds_3t VALUES (1, '1-2-3', 7.0)");
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-2-3', 700, 1)");

        $a = shadow_report($this->pdo, '2026-12-06', '2026-12-06');
        $e = shadow_report($this->pdo, '2026-12-06', '2026-12-06', SHADOW_CAL_EQ_MODEL);
        $this->assertSame(1, $e['total']['shadow']['races']);
        $this->assertSame($a['total']['shadow']['hit'], $e['total']['shadow']['hit'], '買い目が同じなので的中も同じ');
        $this->assertSame($a['total']['shadow']['ll'], $e['total']['shadow']['ll']);
        $this->assertSame($a['total']['shadow']['cost'], $e['total']['shadow']['cost'], '合計額も同じ');
        $k = array_search('1-2-3', $sh['combos'], true);
        $this->assertSame((int)floor(7.0 * $sh['stakes'][$k]), $a['total']['shadow']['payout']);
        $this->assertSame((int)floor(7.0 * STAKE_UNIT), $e['total']['shadow']['payout'], '均等配分の払戻');
        $this->assertSame(['saved' => 1, 'pre_deadline' => 1, 'with_strategies' => 1], $e['saved']['2026-12-06']);
        $this->assertSame(SHADOW_CAL_EQ_MODEL, shadow_judge($this->pdo, '2026-12-07', SHADOW_CAL_EQ_MODEL)[0]['model']);
    }

    public function test_choose_between_two_plans(): void
    {
        $j = fn(?bool $met, ?bool $im, ?float $r3, ?float $ri) => ['met' => $met, 'ichigeki_met' => $im,
            'metrics' => ['roi3_s' => ['point' => $r3], 'roi_s.一撃重視' => ['point' => $ri]]];
        $this->assertSame(['three' => SHADOW_CAL_EQ_MODEL, 'ichigeki' => SHADOW_CAL_MODEL],
            shadow_judge_choose($j(true, true, 80.0, 75.0), $j(true, true, 82.5, 74.0)), '両方満たせば回収率の高い方');
        $this->assertSame(['three' => SHADOW_CAL_MODEL, 'ichigeki' => SHADOW_CAL_MODEL],
            shadow_judge_choose($j(true, true, 80.0, 75.0), $j(true, true, 80.0, 75.0)), '同じなら確率比例');
        $this->assertSame(['three' => SHADOW_CAL_EQ_MODEL, 'ichigeki' => null],
            shadow_judge_choose($j(false, false, 90.0, 99.0), $j(true, false, 70.0, 99.0)), '片方だけならその案、どちらも満たさなければ本番のまま');
        $this->assertSame(['three' => null, 'ichigeki' => null], shadow_judge_choose($j(null, null, null, null), $j(null, null, null, null)));

        // 判定のコア: 3戦略をまとめた影の回収率
        $days = [];
        for ($d = 6; $d <= 8; $d++) $days["2026-12-0$d"] = ['settled' => 2, 'cmp' => [$this->cmpRow(1.5, 1.4, 0, 1), $this->cmpRow(1.6, 1.5, 1, 1)]];
        $core = shadow_judge_core($days, 50);
        // 1レースあたり 的中特化 影 10000×hit、バランス・絞り込み 影 900、各 cost 1000 → (20000 + 1800×2) / 6000
        $this->assertEqualsWithDelta((20000 + 1800 * 2) / 6000 * 100, $core['metrics']['roi3_s']['point'], 1e-9);
        $this->assertEqualsWithDelta(90.0, $core['metrics']['roi_s.一撃重視']['point'], 1e-9);
    }

    public function test_views_show_eq_rows_and_choice(): void
    {
        $sum = fn($roi) => ['races' => 100, 'top1' => 58.0, 'hit' => 52.0, 'cost' => 1, 'payout' => 1, 'roi' => $roi, 'll' => 1.22];
        $rows = av_shadow_rows(['prod' => $sum(82.0), 'shadow' => $sum(62.0)], ['prod' => $sum(82.0), 'shadow' => $sum(79.5)]);
        $this->assertCount(5, $rows);
        $text = html_entity_decode(strip_tags(implode(' ', array_map(fn($r) => implode(' ', $r['cells'] ?? $r), $rows))), ENT_QUOTES, 'UTF-8');
        foreach (['影 補正版 v3w(均等配分)', '差(均等配分 − 本番)', '-2.5pt', '-20.0pt'] as $w) $this->assertStringContainsString($w, $text, $w);
        $this->assertCount(3, av_shadow_rows(['prod' => $sum(82.0), 'shadow' => $sum(62.0)]), '均等配分のデータが無ければ前のまま');

        $sm = fn($rp, $rs) => ['races' => 10, 'prod' => ['hit' => 50.0, 'roi' => $rp], 'shadow' => ['hit' => 52.0, 'roi' => $rs]];
        $sr = av_shadow_strat_rows(['的中特化' => $sm(82.0, 62.0), '一撃重視' => $sm(70.0, 71.0)],
                                   ['的中特化' => $sm(82.0, 79.0), '一撃重視' => $sm(70.0, 75.0)]);
        $this->assertSame(['的中特化', '的中特化 均等配分', '一撃重視(本番は v2)', '一撃重視(本番は v2) 均等配分'],
                          array_map(fn($r) => html_entity_decode($r[0], ENT_QUOTES, 'UTF-8'), $sr));
        $this->assertCount(14, $sr[1]);

        $this->assertSame('案の選択: 3戦略 → 補正版 v3w(均等配分) に切り替え / 一撃重視 → 本番のまま(両方が条件を満たしたら回収率の点推定が高い方)',
            av_shadow_choice_text(['three' => SHADOW_CAL_EQ_MODEL, 'ichigeki' => null], true));
        $this->assertStringStartsWith('(途中経過・参考)', av_shadow_choice_text(['three' => null, 'ichigeki' => null], false));
        $this->assertStringStartsWith('補正版 v3w(均等配分) 2026-12-06〜2026-12-19',
            av_shadow_judge_title(['model' => SHADOW_CAL_EQ_MODEL, 'from' => '2026-12-06', 'to' => '2026-12-19', 'started' => false]));

        // shadow_status の表示: 均等配分の判定表と案の選択
        $days = [];
        for ($d = 6; $d <= 8; $d++) $days["2026-12-0$d"] = ['settled' => 2, 'cmp' => [$this->cmpRow(1.5, 1.4, 0, 1), $this->cmpRow(1.6, 1.5, 1, 1)]];
        $base = ['from' => '2026-12-06', 'to' => '2026-12-19', 'final' => false, 'n_days' => 14, 'started' => true] + shadow_judge_core($days, 50);
        $empty = ['model' => 'v3w_cal_a', 'started_at' => null, 'from' => '2026-12-06', 'to' => '2026-12-06',
                  'total' => ['prod' => shadow_summarize([], 'prod'), 'shadow' => shadow_summarize([], 'shadow'), 'strategies' => shadow_summarize_strategies([])],
                  'daily' => [], 'saved' => []];
        $base['final'] = true;
        $page = av_view_shadow_status(['plans' => [$this->firstPlan($empty, $base + ['model' => SHADOW_CAL_MODEL], $base + ['model' => SHADOW_CAL_EQ_MODEL])],
            'saved' => [], 'odds_snapshots_daily' => [], 'db' => ['total_mb' => 0, 'tables' => [], 'projection' => []]]);
        $text = html_entity_decode(strip_tags($page), ENT_QUOTES, 'UTF-8');
        foreach (['判定 補正版 v3w(確率比例) 2026-12-06〜2026-12-19', '判定 補正版 v3w(均等配分) 2026-12-06〜2026-12-19',
                  '案の選択: 3戦略 →', '影 補正版 v3w(均等配分)'] as $w) {
            $this->assertStringContainsString($w, $text, $w);
        }
    }
    // ── 7. 公式の払戻金で比べる(§5 追記3。2026-12-06〜) ─────────────────────

    public function test_official_settle_dead_heat_and_refund(): void
    {
        // 通常: 公式払戻金 × 賭け金 ÷ 100(切り捨て)
        $this->assertSame(['is_hit' => 1, 'cost' => 1000, 'payout' => 4235, 'refund' => 0],
            official_settle(['1-2-3', '1-3-2'], [700, 300], ['1-2-3' => 605], []));
        // 同着: 公式の払戻が2つの組にあれば両方払う
        $this->assertSame(['is_hit' => 1, 'cost' => 1000, 'payout' => 5950 + 2400, 'refund' => 0],
            official_settle(['1-2-3', '1-3-2'], [700, 300], ['1-2-3' => 850, '1-3-2' => 800], []));
        // 返還: 欠場・F・L の艇を含む組は賭け金を返す(払戻に含め、的中には数えない)
        $this->assertSame(['is_hit' => 0, 'cost' => 900, 'payout' => 600, 'refund' => 600],
            official_settle(['1-4-2', '4-1-2', '1-2-3'], [300, 300, 300], ['2-1-3' => 900], [4]));
        // stakes なしは1点100円
        $this->assertSame(['is_hit' => 1, 'cost' => 200, 'payout' => 1230, 'refund' => 0],
            official_settle(['1-2-3', '2-1-3'], null, ['2-1-3' => 1230], []));
    }

    public function test_lane_status_saved_and_refund_codes(): void
    {
        $this->addRace(1, '2026-12-06');
        $r = lane_status_save($this->pdo, '2026-12-06', [
            ['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 1, 'lane' => 4, 'player_id' => 5004, 'code' => 'K0'],
            ['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 1, 'lane' => 5, 'player_id' => 5005, 'code' => 'S1'],
            ['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 1, 'lane' => 6, 'player_id' => 5006, 'code' => 'F'],
            ['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 9, 'lane' => 1, 'player_id' => 5001, 'code' => 'K0'],   // レースなし
            ['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 1, 'lane' => 2, 'player_id' => 5002, 'code' => '失'],   // 不正
        ], '2026-12-06 21:40:00');
        $this->assertSame(['ok' => 3, 'skip' => 2, 'date' => '2026-12-06'], $r);
        lane_status_save($this->pdo, '2026-12-07', []);   // 印0件の日も取り込み済みにする
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-2-3', 1500, 3)");
        $d = official_payout_data($this->pdo, [1]);
        $this->assertSame(['1-2-3' => 1500], $d['official'][1]);
        $this->assertSame([4, 6], $d['refund'][1], 'K・F は返還、S は返還しない');
        $this->assertSame(['2026-12-06' => true, '2026-12-07' => true], $d['days']);
    }

    public function test_shadow_comparison_uses_official_payouts_for_both_sides(): void
    {
        $sh = shadow_cal_build($this->v3Results([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1]), [], '2026-12-06');
        foreach ([1, 2] as $id) {
            $this->addRace($id, '2026-12-06');
            shadow_persist($this->pdo, $id, $sh, SHADOW_CAL_MODEL, '2026-12-06 10:00:00');
            foreach ([1, 2, 3] as $rk) {
                $this->pdo->prepare('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (?, ?, ?, ?)')->execute([$id, $rk, 5000 + $rk, $rk]);
            }
            foreach ([1 => 0.3, 2 => 0.2, 3 => 0.15, 4 => 0.15, 5 => 0.1, 6 => 0.1] as $lane => $p) {
                $this->pdo->prepare('INSERT INTO predictions_v2 (race_id, player_id, predicted_rank, win_probability) VALUES (?, ?, ?, ?)')
                    ->execute([$id, 5000 + $lane, $lane, $p]);
            }
            $this->pdo->prepare("INSERT INTO strategies (race_id, strategy_type, combinations, stakes, created_at) VALUES (?, '的中特化', '[\"1-2-3\",\"1-4-2\"]', '[600,600]', '2026-12-06 10:00:00')")->execute([$id]);
            // 保存された清算(清算時の odds_3t)は 1-2-3 を 9.9倍で 5940円。比較では使わない
            $this->pdo->prepare('INSERT INTO strategy_results (strategy_id, race_id, is_hit, payout, cost) VALUES (?, ?, 1, 5940, 1200)')
                ->execute([(int)$this->pdo->lastInsertId(), $id]);
            $this->pdo->prepare("INSERT INTO odds_3t VALUES (?, '1-2-3', 12.5)")->execute([$id]);   // 清算後に上書きされたオッズ
        }
        // レース1だけ公式の払戻金がある(レース2は特払い・未取込みなどで比較から外す)。レース1は4号艇が欠場
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-2-3', 1050, 2)");
        lane_status_save($this->pdo, '2026-12-06', [['date' => '2026-12-06', 'venue' => '桐生', 'race_no' => 1, 'lane' => 4, 'code' => 'K0']]);

        $rep = shadow_report($this->pdo, '2026-12-06', '2026-12-06');
        $p = $rep['total']['prod'];
        $this->assertSame(1, $p['races']);
        $this->assertSame(1200, $p['cost']);
        $this->assertSame(6300 + 600, $p['payout'], '1-2-3 は 1050 × 600 ÷ 100、1-4-2 は欠場で返還');
        $k = array_search('1-2-3', $sh['combos'], true);
        $refund = 0;
        foreach ($sh['combos'] as $i => $c) if (in_array('4', explode('-', $c), true)) $refund += $sh['stakes'][$i];
        $this->assertSame((int)floor(1050 * $sh['stakes'][$k] / 100) + $refund, $rep['total']['shadow']['payout'], 'オッズ 12.5 ではなく公式の払戻金');
        $this->assertSame(1, $rep['excluded_no_official_payout']);
        $this->assertSame([], $rep['lane_status_missing_days']);
        $this->assertStringContainsString('公式の3連単の払戻が無く比較から外したレース: 1R', av_shadow_payout_note($rep));

        // 艇の印が未取込みの日は分かるようにする
        $this->pdo->exec('DELETE FROM lane_status_days');
        $this->assertSame(['2026-12-06'], shadow_report($this->pdo, '2026-12-06', '2026-12-06')['lane_status_missing_days']);
    }

    public function test_downloader_and_audit_static(): void
    {
        $py = $this->src('download_results.py');
        $this->assertStringContainsString("status_code_pattern = re.compile(r'^[A-Z]\\d?$')", $py);
        $this->assertStringContainsString("'--lane-status-only'", $py);
        $this->assertStringContainsString('return records, payouts, statuses', $py);
        $this->assertStringContainsString('send_lane_status(statuses, current)', $py);
        $au = $this->src('payout_audit.php');
        $this->assertStringContainsString("require_admin_or_api_key(\$_GET['api_key'] ?? '')", $au);
        $this->assertStringContainsString("public_exclusion_sql('r.date') . pre_deadline_sql('sr')", $au, '公開の成績と同じ範囲');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/', $au, 'DB に書き込まない');
        $this->assertStringNotContainsString('strategy_results', $this->src('lane_status_lib.php'),
            '計算の関数は本番の清算の表に書かない(清算は 2026-12-06〜 official_settlement_lib.php が行う)');
    }
}
