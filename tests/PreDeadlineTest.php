<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../data_quality.php';

/**
 * 成績は締切前に作られた買い目だけを集計する(2026-12-01、design_scrape_block_20261130.md 6章)。
 *  1. pre_deadline_sql: 作成時刻 <= 締切 の買い目だけ残す(締切ちょうどは含む。締切時刻不明は除く)
 *  2. 公開ページ・管理画面の成績集計がすべてこの条件を使う(静的チェック)
 */
final class PreDeadlineTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(__DIR__ . '/../' . $f);
    }

    public function test_pre_deadline_sql_keeps_only_strategies_created_before_deadline(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, scheduled_time TEXT)');
        $pdo->exec('CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INTEGER, strategy_type TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE strategy_results (id INTEGER PRIMARY KEY, strategy_id INTEGER, race_id INTEGER,
            is_hit INTEGER, payout INTEGER, cost INTEGER)');
        $pdo->exec("INSERT INTO races VALUES (1, '2026-11-30', '10:30'), (2, '2026-11-30', '10:30'),
            (3, '2026-11-30', NULL), (4, '2026-11-30', '20:45'), (5, '2026-12-01', '08:52')");
        $pdo->exec("INSERT INTO strategies (id, race_id, strategy_type, created_at) VALUES
            (1, 1, '的中特化', '2026-11-30 10:05:00'),   -- 締切前
            (2, 1, 'バランス', '2026-11-30 10:30:00'),   -- 締切ちょうど(2026-12-27〜 含めない)
            (3, 2, '的中特化', '2026-11-30 10:30:01'),   -- 締切後
            (4, 3, '的中特化', '2026-11-30 09:00:00'),   -- 締切時刻不明(除く)
            (5, 4, '的中特化', '2026-11-30 20:00:00'),   -- 締切前(夜のレース)
            (6, 5, '的中特化', '2026-11-30 21:30:00')"); // 前日の夜に作られた翌朝のレース(締切前)
        foreach ([1, 2, 3, 4, 5, 6] as $id) {
            $pdo->exec("INSERT INTO strategy_results VALUES ($id, $id, (SELECT race_id FROM strategies WHERE id = $id), 1, 1000, 600)");
        }

        $ids = $pdo->query('SELECT sr.strategy_id FROM strategy_results sr JOIN races r ON r.id = sr.race_id
                            WHERE 1=1' . pre_deadline_sql('sr') . ' ORDER BY sr.strategy_id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([1, 5, 6], array_map('intval', $ids));

        // 別名を変えても使える(strategy_results の別名だけに依存する)
        $n = $pdo->query('SELECT COUNT(*) FROM strategy_results x WHERE 1=1' . pre_deadline_sql('x'))->fetchColumn();
        $this->assertSame(3, (int)$n);
    }

    /** 2026-12-29〜 LAST_BUILT_FROM 以降のレースは、最後に作り直した時刻(updated_at)で「締切前」を判定する */
    public function test_last_built_time_is_used_from_last_built_from(): void
    {
        $this->assertSame('2026-12-29', LAST_BUILT_FROM);
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, scheduled_time TEXT)');
        $pdo->exec('CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INTEGER, strategy_type TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE strategy_results (id INTEGER PRIMARY KEY, strategy_id INTEGER, race_id INTEGER, is_hit INTEGER, payout INTEGER, cost INTEGER)');
        $pdo->exec("INSERT INTO races VALUES (1, '2026-12-28', '10:30'), (2, '2026-12-29', '10:30')");
        $pdo->exec("INSERT INTO strategies (id, race_id, strategy_type, created_at, updated_at) VALUES
            (1, 1, '的中特化', '2026-12-28 09:00:00', '2026-12-28 10:30:00'),   -- 12-28: 最初の時刻で判定(過去は変えない)→ 入る
            (2, 2, '的中特化', '2026-12-29 09:00:00', '2026-12-29 10:29:59'),   -- 締切の1秒前に作り直し → 入る
            (3, 2, 'バランス', '2026-12-29 09:00:00', '2026-12-29 10:30:00'),   -- 締切ちょうどに作り直し → 入らない
            (4, 2, '一撃重視', '2026-12-29 09:00:00', NULL)");                  // 列を足す前の行 → 最初の時刻
        foreach ([1, 2, 3, 4] as $id) {
            $pdo->exec("INSERT INTO strategy_results VALUES ($id, $id, (SELECT race_id FROM strategies WHERE id = $id), 1, 1000, 600)");
        }
        $ids = $pdo->query('SELECT sr.strategy_id FROM strategy_results sr WHERE 1=1' . pre_deadline_sql('sr') . ' ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([1, 2, 4], array_map('intval', $ids));

        // PHP の判定も同じ
        $this->assertTrue(strategy_counted('2026-12-28 09:00:00', '2026-12-28', '10:30', '2026-12-28 10:30:00'));
        $this->assertTrue(strategy_counted('2026-12-29 09:00:00', '2026-12-29', '10:30', '2026-12-29 10:29:59'));
        $this->assertFalse(strategy_counted('2026-12-29 09:00:00', '2026-12-29', '10:30', '2026-12-29 10:30:00'));
        $this->assertTrue(strategy_counted('2026-12-29 09:00:00', '2026-12-29', '10:30', null));

        // 影運用の比較・日中の結果の的中・レース画面・締切時刻の直しも同じ判定を使う
        foreach (['shadow_cal_lib.php' => 4, 'live_results_lib.php' => 1] as $f => $n) {
            $this->assertSame($n, substr_count($this->src($f), 'strategy_built_at_sql('), $f);
            $this->assertDoesNotMatchRegularExpression('/created_at\s*<\s*TIMESTAMP/', $this->src($f), $f);
        }
        $this->assertStringContainsString("\$s['updated_at'] ?? null)", $this->src('strategy_detail.php'));
        $this->assertSame(2, substr_count($this->src('fix_schedule_time.php'), "\$s['updated_at'])"));
    }

    public function test_strategy_counted_matches_pre_deadline_sql(): void
    {
        $this->assertTrue(strategy_counted('2026-11-30 10:05:00', '2026-11-30', '10:30'));
        $this->assertTrue(strategy_counted('2026-11-30 10:29:59', '2026-11-30', '10:30'), '締切の1秒前は対象');
        $this->assertFalse(strategy_counted('2026-11-30 10:30:00', '2026-11-30', '10:30'), '締切ちょうどは対象外(2026-12-27〜 締切より前だけ)');
        $this->assertFalse(strategy_counted('2026-11-30 10:30:01', '2026-11-30', '10:30'));
        $this->assertTrue(strategy_counted('2026-11-30 07:00:00', '2026-11-30', '8:52'), '1桁の時');
        $this->assertTrue(strategy_counted('2026-11-29 21:30:00', '2026-11-30', '08:52'), '前日に作られた翌朝のレース');
        $this->assertFalse(strategy_counted('2026-11-30 07:00:00', '2026-11-30', null), '締切時刻不明は対象外');
        $this->assertFalse(strategy_counted(null, '2026-11-30', '10:30'));
    }

    public function test_uncounted_strategy_is_not_marked_as_hit(): void
    {
        $s = ['strategy_type' => '的中特化', 'is_hit' => true, 'hit_payout' => 3400, 'counted' => true, 'uncounted' => false,
              'combinations' => [['combo' => '1-2-3', 'is_hit' => false], ['combo' => '1-3-2', 'is_hit' => true]]];
        $u = mark_uncounted_strategy($s);
        $this->assertFalse($u['is_hit'], '通常の「的中」にしない');
        $this->assertNull($u['hit_payout']);
        $this->assertTrue($u['uncounted']);
        $this->assertFalse($u['counted']);
        $this->assertSame('締切後に作成（成績対象外）', $u['uncounted_label']);
        $this->assertTrue($u['matched_result'], '結果と一致したことは別の項目で返す');
        $this->assertSame([false, false], array_column($u['combinations'], 'is_hit'));
        $this->assertSame([false, true], array_column($u['combinations'], 'matched'));

        $miss = mark_uncounted_strategy(['is_hit' => false, 'hit_payout' => null,
                                         'combinations' => [['combo' => '1-2-3', 'is_hit' => false]]]);
        $this->assertFalse($miss['matched_result']);
    }

    public function test_race_page_shows_uncounted_label_instead_of_hit(): void
    {
        $api = $this->src('strategy_detail.php');
        $this->assertStringContainsString("require_once __DIR__ . '/data_quality.php'", $api);
        $this->assertStringContainsString("strategy_counted(\$s['created_at'] ?? null, \$date, \$race['scheduled_time'] ?? null, \$s['updated_at'] ?? null)", $api);
        $this->assertStringContainsString("\$s['counted'] ? \$row : mark_uncounted_strategy(\$row)", $api);
        $this->assertStringContainsString('SELECT id, scheduled_time FROM races', $api);
        $this->assertSame(2, substr_count($api, 'stake_scheme, created_at'), 'stakes 列の有無どちらでも作成時刻を取る');

        foreach (['strategy.php', 'ai-predict.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('function makeUncountedBanner(strat, isFinished, hitCombo)', $s, $f);
            $this->assertMatchesRegularExpression('/if \(strat\.uncounted\) \{.*?makeUncountedBanner\(.*?\} else if \(isFinished\) \{\s*body\.appendChild\(makeBanner\(/s', $s,
                "$f: 成績対象外の買い目には的中バナーを出さない");
            $this->assertStringContainsString("'結果と一致（成績対象外）'", $s, $f);
            $this->assertStringContainsString("var isMatched = isFinished && item.matched;", $s, $f);
            $this->assertStringContainsString("mmark.textContent = '結果と一致'", $s, "$f: 一致した買い目は ⭐ ではなく「結果と一致」");
            $this->assertStringContainsString('.ct-row.ct-matched', $s, $f);
            $this->assertStringNotContainsString('`', $s, "$f: WAF 対策でテンプレートリテラルを使わない");
        }
        $this->assertStringContainsString("colUnc.textContent = strat.uncounted_label", $this->src('ai-predict.php'), '共通推奨買い目の表にも表示');
    }

    public function test_all_performance_aggregates_count_only_pre_deadline_strategies(): void
    {
        foreach (['get_performance_summary.php', 'get_performance_daily.php', 'get_performance_venue.php',
                  'get_performance_races.php', 'get_dashboard_comparison.php', 'get_hits.php', 'about.php',
                  'strategy_stats.php', 'admin.php', 'model_status_lib.php'] as $f) {
            $this->assertStringContainsString("pre_deadline_sql('sr')", $this->src($f), "$f: 締切前に作られた買い目だけを集計");
        }
        $this->assertSame(2, substr_count($this->src('get_user_picks_strategy_compare.php'), "pre_deadline_sql('sr')"),
                          '戦略側の成績と coverage の両方');
        $this->assertStringContainsString("require_once __DIR__ . '/data_quality.php'", $this->src('model_status_lib.php'));
        $this->assertStringContainsString('締切前に作られた買い目だけを集計しています', $this->src('performance.php'));
        $this->assertStringNotContainsString('過去分は公開ページの成績から除外していません', $this->src('admin.php'));

        // 影響調査(読み取り専用): 修正前(all)と修正後(pre_deadline)を同じ期間で出す
        $audit = $this->src('audit_late_strategies.php');
        $this->assertStringContainsString("require_admin_or_api_key(", $audit);
        $this->assertStringContainsString("'pre_deadline' => \$perf(\$p, pre_deadline_sql('sr'))", $audit);
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/', $audit, 'DB に書き込まない');
        $this->assertStringContainsString('$reason = hc_late_reason($h);', $audit, '外れた理由はヘルスチェックと同じ判定');
    }
}
