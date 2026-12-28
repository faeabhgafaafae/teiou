<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../data_quality.php';

/**
 * 場の取り違え(2026-06-18〜07-06、会場コードのずれ。commit 6d98807)のレースを、公開の成績と学習・実験から外す(2026-12-06〜)。
 * 締切時刻を公式の値に直す管理用API(fix_schedule_time.php)。
 */
final class DataExclusionTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_mislabel_issue_and_sql(): void
    {
        $m = array_values(array_filter(DATA_QUALITY_ISSUES, fn($i) => $i['type'] === 'mislabel'));
        $this->assertCount(1, $m);
        $this->assertSame(['2026-06-18', '2026-07-06'], [$m[0]['from'], $m[0]['to']]);
        foreach (['下関', '児島', '唐津', '福岡', '芦屋', '若松'] as $v) $this->assertContains($v, $m[0]['venues'], "成績に入っていた場 $v");
        $this->assertNotContains('大村', $m[0]['venues'], '大村は出走表が保存されていない(成績・結果は正しい)');
        $this->assertTrue(PUBLIC_EXCLUDE_MISLABELED);
        $this->assertSame(" AND NOT (x.date BETWEEN '2026-06-18' AND '2026-07-06' AND x.venue IN ('丸亀','児島','宮島','徳山','下関','若松','芦屋','福岡','唐津'))",
                          training_exclusion_sql('x.date'));
        $this->assertSame('', mislabel_exclusion_sql('date'), '別名の無い列には付けない');
        $this->assertTrue(race_is_mislabeled('2026-07-01', '下関'));
        $this->assertFalse(race_is_mislabeled('2026-07-07', '下関'));
        $this->assertFalse(race_is_mislabeled('2026-07-01', '桐生'));
        $this->assertFalse(race_is_mislabeled('2026-07-01', '大村'));
        // 締切時刻の確認(schedule_audit.php)の公開範囲の判定とは別。リーク込み期間は従来どおり
        $this->assertSame([['2026-08-19', '2026-09-28']], public_excluded_periods());
    }

    /** 締切前に作ったと確かめられない買い目のレース(2026-12-29〜。docs/rebuild_time_20261229.md の (a))を公開の成績から外す */
    public function test_rebuilt_races_are_excluded_from_public_stats_only(): void
    {
        $this->assertTrue(PUBLIC_EXCLUDE_REBUILT);
        $this->assertCount(1410, REBUILT_RACE_IDS);
        $this->assertSame(REBUILT_RACE_IDS, array_values(array_unique(REBUILT_RACE_IDS)), '重複なし');
        $this->assertSame([112292, 212797], [min(REBUILT_RACE_IDS), max(REBUILT_RACE_IDS)]);
        $this->assertStringContainsString(' AND x.id NOT IN (112292,', public_exclusion_sql('x.date'));
        $this->assertSame('', rebuilt_exclusion_sql('date'), '別名の無い列には付けない');
        $this->assertStringNotContainsString('NOT IN', training_exclusion_sql('r.date'), '学習・実験の書き出しは今までどおり');

        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT)');
        $pdo->exec("INSERT INTO races VALUES (112292, '2026-06-29', '桐生'), (112293, '2026-06-29', '桐生'), (212797, '2026-12-23', '桐生'), (212798, '2026-12-23', '桐生')");
        $ids = $pdo->query('SELECT r.id FROM races r WHERE 1=1' . public_exclusion_sql('r.date') . ' ORDER BY r.id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([112293, 212798], array_map('intval', $ids));
    }

    public function test_public_stats_drop_mislabeled_races_only(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT)');
        $pdo->exec("INSERT INTO races VALUES (1, '2026-06-29', '下関'), (2, '2026-07-06', '唐津'), (3, '2026-07-07', '下関'),
                    (4, '2026-07-01', '桐生'), (5, '2026-06-17', '福岡'), (6, '2026-08-20', '桐生'), (7, '2026-07-01', '大村')");
        $ids = $pdo->query('SELECT r.id FROM races r WHERE 1=1' . public_exclusion_sql('r.date') . ' ORDER BY r.id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([3, 4, 5, 7], array_map('intval', $ids), '取り違えの期間・場とリーク込み期間だけを外す');
        $ids = $pdo->query('SELECT r.id FROM races r WHERE 1=1' . training_exclusion_sql('r.date') . ' ORDER BY r.id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([3, 4, 5, 6, 7], array_map('intval', $ids), '学習データはリーク込み期間とは別の扱い');
    }

    public function test_exporters_use_training_exclusion(): void
    {
        $lr = $this->src('export_lr_data_v3.php');
        $this->assertSame(3, substr_count($lr, "WHERE r.date BETWEEN ? AND ?\" . training_exclusion_sql('r.date') . \""), '検品2本・CSV本体');
        $this->assertSame(3, substr_count($lr, 'WHERE r.date BETWEEN ?'));
        $op = $this->src('export_odds_payouts_v3.php');
        $this->assertSame(9, substr_count($op, "training_exclusion_sql('r.date')"), 'オッズ・払戻・着順・艇の印・本番の買い目・本番の v3w の予測・締切前オッズの写し・影運用の保存・作り直しの時刻');
        $this->assertSame(9, substr_count($op, 'WHERE r.date BETWEEN ?'));
    }

    public function test_python_mirror_matches_php(): void
    {
        $py = $this->src('data_exclusions.py');
        $m = array_values(array_filter(DATA_QUALITY_ISSUES, fn($i) => $i['type'] === 'mislabel'))[0];
        $this->assertStringContainsString("('" . $m['from'] . "', '" . $m['to'] . "', ('" . implode("', '", $m['venues']) . "')),", $py,
            'data_exclusions.py は data_quality.php と同じ期間・場');
    }

    public function test_fix_schedule_time_is_dry_run_by_default_and_logged(): void
    {
        $f = $this->src('fix_schedule_time.php');
        $this->assertStringContainsString("\$apply = !empty(\$in['apply']);", $f);
        $this->assertStringContainsString("require_admin_or_api_key(", $f);
        $this->assertStringContainsString("strategy_counted(\$s['created_at'], \$date, \$old, \$s['updated_at'])", $f);
        $this->assertStringContainsString("strategy_counted(\$s['created_at'], \$date, \$new, \$s['updated_at'])", $f);
        $this->assertStringContainsString('INSERT INTO schedule_fixes', $f);
        $this->assertLessThan(strpos($f, 'UPDATE races SET scheduled_time'), strpos($f, 'if ($apply && $old !== $new)'));
        // 8/14 下関10R: 21:42 → 21:44 で、21:43 に作られた買い目は成績に入るようになる
        $this->assertFalse(strategy_counted('2026-08-14 21:43:10', '2026-08-14', '21:42'));
        $this->assertTrue(strategy_counted('2026-08-14 21:43:10', '2026-08-14', '21:44'));
    }

    public function test_performance_page_explains_exclusion(): void
    {
        $this->assertStringContainsString('06-29〜07-06 の下関・児島・唐津・福岡・芦屋・若松のレースも', $this->src('performance.php'));
        $this->assertStringContainsString("'mislabel' => '場の取り違え'", $this->src('admin.php'));
    }
}
