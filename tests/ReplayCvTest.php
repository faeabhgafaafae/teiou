<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MysqlCompatPdo.php';
require_once __DIR__ . '/../generate_strategies.php';
require_once __DIR__ . '/../replay_cv_lib.php';

/** 現行モデルの再現成績(2026-12-29〜。replay_cv_lib.php・docs/replay_cv_20261229.md) */
final class ReplayCvTest extends TestCase
{
    private function src(string $f): string { return file_get_contents(dirname(__DIR__) . '/' . $f); }

    private function db(): MysqlCompatPdo
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INT, scheduled_time TEXT)',
                  'CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INT, strategy_type TEXT, model_ref TEXT, created_at TEXT, updated_at TEXT)',
                  'CREATE TABLE strategy_results (id INTEGER PRIMARY KEY, strategy_id INT, race_id INT, is_hit INT, cost INT, payout INT)',
                  'CREATE TABLE shadow_predictions (race_id INT, model TEXT, tokka_combos TEXT, tokka_stakes TEXT, strat_json TEXT, created_at TEXT, updated_at TEXT)',
                  'CREATE TABLE race_payouts (race_id INT, bet_type TEXT, combo TEXT, amount INT)',
                  'CREATE TABLE race_lane_status (race_id INT, lane INT, code TEXT)',
                  'CREATE TABLE lane_status_days (date TEXT)'] as $q) $pdo->exec($q);
        return $pdo;
    }

    private function race(PDO $pdo, int $id, string $date, string $venue = '大村'): void
    {
        $pdo->exec("INSERT INTO races VALUES ($id, '$date', '$venue', 1, '12:00')");
        $pdo->exec("INSERT INTO race_payouts VALUES ($id, '3連単', '1-2-3', 1000)");
    }

    private function shadow(PDO $pdo, int $id, string $date, string $time = '11:00:00', string $model = 'v3w_cal_a'): void
    {
        $x = json_encode(['バランス' => ['combos' => ['1-3-2'], 'stakes' => [600]], '絞り込み' => ['combos' => ['1-2-3', '1-4-2'], 'stakes' => [500, 100]],
                          '一撃重視' => ['combos' => ['1-2-3'], 'stakes' => [600]]], JSON_UNESCAPED_UNICODE);
        $pdo->prepare('INSERT INTO shadow_predictions VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $model, '["1-2-3","2-1-3"]', '[700,300]', $x, "$date $time", "$date $time"]);
    }

    private function published(PDO $pdo, int $id, string $date, string $type, int $hit, int $cost, int $pay): void
    {
        $pdo->exec("INSERT INTO strategies (race_id, strategy_type, created_at, updated_at) VALUES ($id, '$type', '$date 11:00:00', '$date 11:00:00')");
        $sid = $pdo->lastInsertId();
        $pdo->exec("INSERT INTO strategy_results (strategy_id, race_id, is_hit, cost, payout) VALUES ($sid, $id, $hit, $cost, $pay)");
    }

    public function test_static_data_covers_only_before_saved_period(): void
    {
        $dates = array_keys(REPLAY_CV_DATA);
        $this->assertSame(REPLAY_CV_FROM, $dates[0]);
        $this->assertSame('2026-12-05', end($dates));
        foreach (['2026-08-08', '2026-10-05', '2026-10-22', '2026-11-19', '2026-11-29'] as $gap) $this->assertArrayNotHasKey($gap, REPLAY_CV_DATA, "欠損日 $gap");
        foreach (REPLAY_CV_DATA as $d => $venues) foreach ($venues as $v => $list) {
            $this->assertCount(4, $list);
            $this->assertFalse(race_is_mislabeled($d, $v), "$d $v は場の取り違え");
            foreach ($list as [$n, $h, $c, $p]) $this->assertTrue($h <= $n && $n <= 12 && $c > 0 && $p >= 0, "$d $v");
        }
    }

    public function test_saved_bets_are_settled_officially_and_cached(): void
    {
        $pdo = $this->db();
        $this->race($pdo, 1, '2026-12-06'); $this->shadow($pdo, 1, '2026-12-06');
        $this->race($pdo, 2, '2026-12-06'); $this->shadow($pdo, 2, '2026-12-06', '12:00:00');               // 締切ちょうど
        $this->race($pdo, 3, '2026-12-06'); $this->shadow($pdo, 3, '2026-12-06', '11:00:00', 'v3w_blend');   // 別の案
        $this->race($pdo, 4, '2026-12-28'); $this->shadow($pdo, 4, '2026-12-28');                            // 公開した買い目を使う期間
        $this->race($pdo, 5, '2026-12-06'); $this->shadow($pdo, 5, '2026-12-06'); $pdo->exec('DELETE FROM race_payouts WHERE race_id = 5');   // 中止
        $this->race($pdo, 6, '2026-12-07'); $this->shadow($pdo, 6, '2026-12-07'); $pdo->exec("INSERT INTO race_lane_status VALUES (6, 4, 'F')");
        $rows = replay_cv_saved_rows($pdo);
        $by = [];
        foreach ($rows as $r) $by[$r['date']][$r['strategy_type']] = [$r['n'], $r['hits'], $r['cost'], $r['payout']];
        $this->assertSame([1, 1, 1000, 7000], $by['2026-12-06']['的中特化']);
        $this->assertSame([1, 0, 600, 0], $by['2026-12-06']['バランス']);
        $this->assertSame([1, 1, 600, 5100], $by['2026-12-07']['絞り込み'], '4号艇を含む組 100円は返還');
        $this->assertSame(['2026-12-06', '2026-12-07'], array_keys($by));
        foreach ($by as $t) $this->assertArrayNotHasKey('一撃重視', $t, '影の一撃重視は出さない');
        $pdo->exec('DELETE FROM shadow_predictions');
        $this->assertEquals($rows, replay_cv_saved_rows($pdo), '2回目は置いた集計を使う');
        $this->assertSame([], replay_cv_saved_rows($pdo, true), '計算し直し');
        $this->assertEquals($rows, replay_cv_saved_rows($pdo), '空のときは置いた集計を消さない');
    }

    public function test_sources_switch_by_date_and_strategy(): void
    {
        $pdo = $this->db();
        foreach ([[1, '2026-12-06'], [2, '2026-12-28'], [3, '2026-11-10']] as [$id, $d]) {
            $this->race($pdo, $id, $d);
            foreach (REPLAY_CV_TYPES as $t) $this->published($pdo, $id, $d, $t, 1, 600, 900);
        }
        $this->shadow($pdo, 1, '2026-12-06');
        $rows = array_values(array_filter(replay_cv_rows($pdo), fn($r) => $r['date'] >= REPLAY_CV_SAVED_FROM));
        $g = [];
        foreach ($rows as $r) $g[$r['date']][$r['strategy_type']] = $r['payout'];
        $this->assertSame(900, $g['2026-12-06']['一撃重視'], '公開した買い目');
        $this->assertSame(7000, $g['2026-12-06']['的中特化'], '影運用の保存(公開した v3w の買い目は二重に数えない)');
        $this->assertSame(4, count($g['2026-12-28']));
        $this->assertCount(8, $rows);
        // 清算が足されると成績も足される
        $before = perf_totals(replay_cv_rows($pdo))[0];
        $this->race($pdo, 9, '2026-12-29'); $this->published($pdo, 9, '2026-12-29', '的中特化', 0, 9000, 0);
        $after = perf_totals(replay_cv_rows($pdo))[0];
        $this->assertSame([1, 9000], [$after['total_races'] - $before['total_races'], $after['total_cost'] - $before['total_cost']]);
    }

    public function test_grouping_and_range(): void
    {
        $r = fn($d, $v, $t, $n, $h, $c, $p) => ['date' => $d, 'venue' => $v, 'strategy_type' => $t, 'n' => $n, 'hits' => $h, 'cost' => $c, 'payout' => $p];
        $rows = [$r('2026-12-28', '大村', '的中特化', 2, 1, 1000, 500), $r('2026-12-29', '大村', '的中特化', 1, 1, 1000, 2500), $r('2026-12-29', '大村', 'バランス', 2, 0, 600, 0)];
        $t = perf_totals($rows);
        $this->assertSame(['的中特化', 'バランス'], array_column($t, 'strategy_type'));
        $this->assertSame([3, 66.7, 1000, 50.0], [$t[0]['total_races'], $t[0]['hit_rate'], $t[0]['profit'], $t[0]['roi']]);
        $this->assertSame(['min_date' => '2026-12-28', 'max_date' => '2026-12-29', 'race_count' => 4], perf_range($rows));
        $this->assertSame(['2026-12-28', '2026-12-29', '2026-12-29'], array_column(perf_group($rows, 'date', fn($x) => $x['date']), 'date'));
    }

    public function test_trend_chart_starts_weekly_and_can_switch_to_daily(): void
    {
        $s = $this->src('performance.php');
        $this->assertStringContainsString('<option value="weekly" selected>週次(月曜起点)</option>', $s);
        $this->assertStringContainsString('<option value="daily">日次</option>', $s);
        $this->assertStringContainsString("(s && s.value === 'daily') ? 'daily' : 'weekly'", $s);
    }

    public function test_pages_use_the_same_numbers_without_the_name(): void
    {
        foreach (['get_performance_summary.php', 'get_performance_daily.php', 'get_performance_venue.php', 'get_dashboard_comparison.php',
                  'strategy_stats.php', 'about.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('replay_cv_rows(', $s, $f);
            $this->assertStringNotContainsString('strategy_results', $s, "$f は独自に集計しない");
            $this->assertStringNotContainsString("\$_GET['from']", $s, "$f は古い期間の指定を使わない");
        }
        // 公開ページに名前・説明を出さない(PHP のコメントは表示されないので除く)
        foreach (['performance.php', 'about.php', 'get_performance_summary.php', 'strategy_stats.php', 'ai-predict.php', 'strategy.php'] as $f) {
            $shown = '';
            foreach (token_get_all($this->src($f)) as $t) if (!is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) $shown .= is_array($t) ? $t[1] : $t;
            $this->assertStringNotContainsString('REPLAY_CV_NAME', $shown, $f);
            $this->assertStringNotContainsString(REPLAY_CV_NAME, $shown, $f);
        }
        // レース画面の戦略カード・比較表示は strategy_stats.php の数字を期間を絞らずに使う
        foreach (['ai-predict.php', 'strategy.php'] as $f) $this->assertStringContainsString("fetch('strategy_stats.php')", $this->src($f), $f);
        foreach (['ai-predict.php', 'strategy.php'] as $f) $this->assertStringContainsString('各戦略の成績と今レースの買い目を表示します。', $this->src($f), $f);
        $this->assertStringContainsString('レース後は「結果」と「今日の的中」で、', $this->src('about.php'));
        // 公開した買い目だけのまま
        foreach (['get_hits.php', 'hits_lib.php', 'get_performance_races.php', 'strategy_detail.php', 'get_user_picks_strategy_compare.php'] as $f) {
            $this->assertStringNotContainsString('replay_cv', $this->src($f), $f);
        }
        // 影の一撃重視・v3w_blend は公開ページに出さない
        $this->assertNotContains('一撃重視', REPLAY_CV_SAVED_TYPES);
        $this->assertStringNotContainsString("'v3w_blend'", $this->src('replay_cv_lib.php'));
        $this->assertStringContainsString("require_admin_or_api_key(", $this->src('performance_admin.php'));
        $this->assertStringContainsString('performance_admin.php', $this->src('admin.php'));
    }
}
