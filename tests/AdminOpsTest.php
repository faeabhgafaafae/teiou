<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../model_status_lib.php';
require_once __DIR__ . '/../data_quality.php';
require_once __DIR__ . '/../model_switch.php';

/**
 * 管理画面のモデル運用状況・データ品質欄(2026-10-08)のテスト。
 *  1. data_quality.php の期間該当判定(performance.php と admin.php で共用)
 *  2. model_status_lib.php の集計(model_switch_status.php と admin.php で共用)を SQLite で検証
 *  3. 静的: 画面側が共用関数を使い、集計SQLを重複実装していないこと・WAF制約(テンプレートリテラル不可)
 */
final class AdminOpsTest extends TestCase
{
    private function root(): string { return dirname(__DIR__); }

    // ── 1. データ品質 ─────────────────────────────────────────

    public function test_issue_definitions_are_well_formed(): void
    {
        foreach (DATA_QUALITY_ISSUES as $i) {
            $this->assertContains($i['type'], ['leak', 'gap', 'change', 'mislabel', 'rebuilt']);
            if ($i['type'] === 'rebuilt') {
                $this->assertSame(count(REBUILT_RACE_IDS), $i['races'], 'rebuilt の件数はレースの一覧と同じ');
                $this->assertSame(1410, $i['races']);
            }
            if ($i['type'] === 'mislabel') $this->assertNotEmpty($i['venues'] ?? [], 'mislabel は対象の場が必須');
            if ($i['type'] === 'change') {
                $this->assertContains($i['strategy'] ?? null, array_keys(STRATEGY_MODEL_MAP), 'change は対象戦略名が必須');
                $this->assertSame($i['from'], $i['to'], 'change は適用初日の1日');
            }
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $i['from']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $i['to']);
            $this->assertLessThanOrEqual($i['to'], $i['from']);
            $this->assertNotSame('', $i['text']);
        }
    }

    public function test_issues_overlapping_period(): void
    {
        // 'rebuilt'(締切前に作ったと確かめられない買い目のレース。06-29〜12-23 の 1,410R)は日ではなくレース単位の除外で、
        // 期間が長くほぼすべての期間に重なるので、ここでは除いて見る(別に test_issue_definitions_are_well_formed で確かめる)
        $types = fn(array $xs) => array_values(array_diff(array_column($xs, 'type'), ['rebuilt']));
        $this->assertSame(['rebuilt'], array_column(data_quality_issues('2026-10-06', '2026-10-08', ['rebuilt']), 'type'));
        $this->assertSame(['leak', 'gap', 'gap', 'mislabel'], $types(data_quality_issues('2026-06-29', '2026-10-08')));   // gap は 08-08 と 10-05。mislabel は 06-18〜07-06
        $this->assertSame(['gap'], $types(data_quality_issues('2026-08-08', '2026-08-08', ['gap'])), '08-08(2026-12-06 の全日の検査で判明)');
        $this->assertSame(['gap'], $types(data_quality_issues('2026-09-09', '2026-10-08', ['gap'])));
        $this->assertSame(['leak'], $types(data_quality_issues('2026-09-28', '2026-09-28')), '期間の終端日を含む');
        $this->assertSame([], $types(data_quality_issues('2026-09-29', '2026-10-04'')), 'リーク後・欠損前は該当なし');
        $this->assertSame([], $types(data_quality_issues('2026-10-06', '2026-10-08'')), '欠損日の翌日以降は該当なし');
        $this->assertSame(['gap'], $types(data_quality_issues('2026-10-05', '2026-10-05')));
        $this->assertSame(['gap', 'gap'], $types(data_quality_issues('2026-09-09', '2026-11-03', ['gap'])), '10-05 と 10-22');
        $this->assertSame([], $types(data_quality_issues('2026-10-23', '2026-11-03'')), '10-22 の翌日以降は該当なし');
        // 的中特化のロジック変更(2026-11-05〜 上位5艇15点)は、変更日をまたぐ期間でのみ該当
        $chg = data_quality_issues('2026-09-09', '2026-11-30', ['change']);
        $this->assertCount(1, $chg);
        $this->assertSame('的中特化', $chg[0]['strategy']);
        $this->assertSame('2026-11-05', $chg[0]['from']);
        $this->assertSame([], data_quality_issues('2026-09-09', '2026-11-04', ['change']), '変更前だけの期間は該当なし');
        $this->assertSame(['gap', 'gap', 'gap'], $types(data_quality_issues('2026-09-09', '2026-11-30', ['gap'])),
            'gap 指定に change は混ざらない(10-05・10-22・11-19〜29)');
        // 2026-11-18〜 boatrace.jp の 403 による欠損(11-18 は締切前生成済みで成績を後から入れたので欠損ではない)
        $this->assertSame([], data_quality_issues('2026-11-18', '2026-11-18', ['gap']), '11-18 は締切前に買い目あり');
        $this->assertSame('gap', data_quality_issue_on('2026-11-19', ['gap'])['type']);
        $this->assertSame('gap', data_quality_issue_on('2026-11-29', ['gap'])['type']);
        $this->assertNull(data_quality_issue_on('2026-11-30', ['gap']), '復旧日は欠損ではない');
    }

    public function test_issue_on_date(): void
    {
        $this->assertSame('gap', data_quality_issue_on('2026-10-05')['type']);
        $this->assertSame('leak', data_quality_issue_on('2026-08-19')['type']);
        $this->assertNull(data_quality_issue_on('2026-10-06', ['leak', 'gap', 'change', 'mislabel']));
        $this->assertSame('rebuilt', data_quality_issue_on('2026-10-06')['type'], 'rebuilt は期間が長く、日の判定では種類を指定して使う');
        $this->assertSame('gap', data_quality_issue_on('2026-10-22')['type']);
        $this->assertNull(data_quality_issue_on('2026-10-21', ['leak', 'gap', 'change', 'mislabel']));
    }

    // ── 2. 集計ライブラリ ─────────────────────────────────────

    private function db(): PDO
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');   // TIMESTAMP(date, time)(pre_deadline_sql)を SQLite に読み替える
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            "CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT DEFAULT '桐生')",
            'CREATE TABLE entries (race_id INTEGER, lane INTEGER, player_id INTEGER)',
            'CREATE TABLE results (race_id INTEGER, lane INTEGER, player_id INTEGER, actual_rank INTEGER)',
            'CREATE TABLE predictions (race_id INTEGER, player_id INTEGER, predicted_rank INTEGER)',
            'CREATE TABLE predictions_v2 (race_id INTEGER, player_id INTEGER, predicted_rank INTEGER)',
            'CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INTEGER, strategy_type TEXT, model_ref TEXT, combinations TEXT, updated_at TEXT)',
            'CREATE TABLE strategy_results (id INTEGER PRIMARY KEY, strategy_id INTEGER, race_id INTEGER,
                is_hit INTEGER, cost INTEGER, payout INTEGER, model_ref TEXT)',
        ] as $ddl) {
            $pdo->exec($ddl);
        }
        return $pdo;
    }

    /** レース: 勝者枠・v2本命枠・v3w本命枠を指定(v3w が null なら predictions_v2 なし) */
    private function race(PDO $pdo, int $id, string $date, ?int $winner, int $v2top, ?int $v3top): void
    {
        $pdo->prepare('INSERT INTO races (id, date) VALUES (?, ?)')->execute([$id, $date]);
        for ($lane = 1; $lane <= 6; $lane++) {
            $pid = $id * 10 + $lane;
            $pdo->prepare('INSERT INTO entries VALUES (?, ?, ?)')->execute([$id, $lane, $pid]);
            if ($winner !== null) {
                $rank = $lane === $winner ? 1 : ($lane < $winner ? $lane + 1 : $lane);
                $pdo->prepare('INSERT INTO results VALUES (?, ?, ?, ?)')->execute([$id, $lane, $pid, $rank]);
            }
            $pdo->prepare('INSERT INTO predictions VALUES (?, ?, ?)')
                ->execute([$id, $pid, $lane === $v2top ? 1 : ($lane < $v2top ? $lane + 1 : $lane)]);
            if ($v3top !== null) {
                $pdo->prepare('INSERT INTO predictions_v2 VALUES (?, ?, ?)')
                    ->execute([$id, $pid, $lane === $v3top ? 1 : ($lane < $v3top ? $lane + 1 : $lane)]);
            }
        }
    }

    public function test_top1_daily_counts_only_settled_races_with_both_predictions(): void
    {
        $pdo = $this->db();
        // 10-01: 勝者1・v2本命1・v3w本命1 / 勝者3・v2本命1・v3w本命3
        $this->race($pdo, 1, '2026-10-01', 1, 1, 1);
        $this->race($pdo, 2, '2026-10-01', 3, 1, 3);
        // 10-02: 勝者2・v2本命2・v3w本命1
        $this->race($pdo, 3, '2026-10-02', 2, 2, 1);
        // 対象外: 結果なし / v3w 予測なし / 期間外
        $this->race($pdo, 4, '2026-10-02', null, 1, 1);
        $this->race($pdo, 5, '2026-10-02', 1, 1, null);
        $this->race($pdo, 6, '2026-09-29', 1, 1, 1);

        $daily = ms_top1_daily($pdo, '2026-09-30', '2026-10-02');
        $this->assertSame(['2026-10-01', '2026-10-02'], array_keys($daily));
        $this->assertSame(['races' => 2, 'v2_hits' => 1, 'v3w_hits' => 2, 'lane1_wins' => 1,
                           'v2_lane1_rank1' => 2, 'v3w_lane1_rank1' => 1], $daily['2026-10-01']);
        $sum = ms_sum_top1($daily);
        $this->assertSame(3, $sum['races']);
        $this->assertSame(2, $sum['v2_hits']);
        $this->assertSame(2, $sum['v3w_hits']);
        $this->assertSame(1, $sum['lane1_wins']);
    }

    public function test_strategy_results_by_model_ref_and_sum(): void
    {
        $pdo = $this->db();
        $pdo->exec('ALTER TABLE races ADD COLUMN scheduled_time TEXT');
        $pdo->exec('ALTER TABLE strategies ADD COLUMN created_at TEXT');
        $pdo->exec("INSERT INTO races (id, date, scheduled_time) VALUES (1, '2026-10-07', '15:00'), (2, '2026-10-08', '15:00'), (3, '2026-10-08', '16:00')");
        $pdo->exec("INSERT INTO strategies (id, race_id, strategy_type, model_ref, created_at) VALUES
            (1, 1, '一撃重視', 'v3w', '2026-10-07 14:30:00'), (2, 2, '一撃重視', 'v2', '2026-10-08 14:30:00'),
            (3, 2, '的中特化', 'v3w', '2026-10-08 14:59:59'),   -- 締切の1秒前(締切ちょうどは 2026-12-27〜 成績に入れない)
            (4, 3, '的中特化', 'v3w', '2026-10-08 20:00:00')");   // 締切後に作られた買い目は成績に入れない
        $pdo->exec("INSERT INTO strategy_results VALUES
            (1, 1, 1, 1, 600, 1800, 'v3w'),
            (2, 2, 2, 0, 600, 0,    'v2'),
            (3, 3, 2, 1, 900, 450,  'v3w'),
            (4, 4, 3, 1, 900, 9000, 'v3w')");

        $daily = ms_strategy_results($pdo, '2026-10-07', '2026-10-08');
        $this->assertSame(300.0, $daily['2026-10-07']['一撃重視']['v3w']['roi']);
        $sum = ms_sum_strategy_results($daily);
        $this->assertSame(['v3w', 'v2'], array_keys($sum['一撃重視']), '7日の model_ref 混在を区別できる');
        $this->assertSame(1, $sum['一撃重視']['v2']['n']);
        $this->assertSame(0.0, $sum['一撃重視']['v2']['hit_rate']);
        $this->assertSame(50.0, $sum['的中特化']['v3w']['roi']);

        $counts = ms_strategy_counts($pdo, '2026-10-07', '2026-10-08');
        $this->assertSame(['v2' => 1], $counts['2026-10-08']['一撃重視']);
    }

    public function test_strategy_points(): void
    {
        $pdo = $this->db();
        $pdo->exec("INSERT INTO races (id, date) VALUES (1, '2026-11-04'), (2, '2026-11-05'), (3, '2026-11-05')");
        $c = fn(int $n) => json_encode(array_map(fn($i) => "1-2-$i", range(1, $n)));
        $pdo->exec("INSERT INTO strategies (id, race_id, strategy_type, model_ref, combinations) VALUES
            (1, 1, '的中特化', 'v3w', '{$c(9)}'),
            (2, 2, '的中特化', 'v3w', '{$c(15)}'),
            (3, 3, '的中特化', 'v3w', '{$c(15)}'),
            (4, 3, 'バランス', 'v3w', '{$c(10)}')");
        $pts = ms_strategy_points($pdo, '2026-11-04', '2026-11-05');
        $this->assertSame(['races' => 1, 'avg' => 9.0, 'min' => 9, 'max' => 9], $pts['2026-11-04']['的中特化']);
        $this->assertSame(['races' => 2, 'avg' => 15.0, 'min' => 15, 'max' => 15], $pts['2026-11-05']['的中特化']);
        $this->assertSame(10, $pts['2026-11-05']['バランス']['max']);
    }

    public function test_strategy_timing_counts_before_and_after_deadline(): void
    {
        $pdo = $this->db();
        $pdo->exec('ALTER TABLE races ADD COLUMN scheduled_time TEXT');
        $pdo->exec('ALTER TABLE strategies ADD COLUMN created_at TEXT');
        $pdo->exec("INSERT INTO races (id, date, scheduled_time) VALUES (1, '2026-11-05', '10:30'), (2, '2026-11-05', '10:30'), (3, '2026-11-05', NULL)");
        $pdo->exec("INSERT INTO strategies (id, race_id, strategy_type, model_ref, created_at) VALUES
            (1, 1, '的中特化', 'v3w', '2026-11-05 10:05:00'),
            (2, 1, 'バランス', 'v3w', '2026-11-06 03:00:00'),
            (3, 2, '的中特化', 'v3w', '2026-11-06 03:00:00'),
            (4, 3, '的中特化', 'v3w', '2026-11-05 09:00:00')");
        $t = ms_strategy_timing($pdo, '2026-11-05', '2026-11-05')['2026-11-05'];
        // レース1は最も早い生成(10:05)が締切前、レース2は締切後、レース3は締切不明
        $this->assertSame(['races' => 3, 'before_deadline' => 1, 'after_deadline' => 1, 'unknown' => 1], $t);
        $this->assertSame('2026-11-05 09:05:00', race_deadline('2026-11-05', '9:05'));
        $this->assertNull(race_deadline('2026-11-05', null));
    }

    public function test_prediction_coverage(): void
    {
        $pdo = $this->db();
        $this->race($pdo, 1, '2026-10-05', 1, 1, null);
        $this->race($pdo, 2, '2026-10-05', null, 1, 1);
        $cov = ms_prediction_coverage($pdo, '2026-10-05', '2026-10-05');
        $this->assertSame(['races' => 2, 'races_with_v2' => 2, 'races_with_v3w' => 1, 'races_settled' => 1],
                          $cov['2026-10-05']);
    }

    // ── 運用定数 ──────────────────────────────────────────────

    public function test_model_switch_history_constants(): void
    {
        $dates = array_column(MODEL_SWITCH_HISTORY, 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates, '履歴は日付順');
        $this->assertSame(V3W_PRODUCTION_FROM, $dates[0], 'v3w 本番化の起点 = 最初の切り替え日');
        $this->assertFalse(defined('NEXT_MODEL_REVIEW'), '次回再集計のカウントダウンは撤去済み(11-04 実施)');
        $last = MODEL_SWITCH_HISTORY[count(MODEL_SWITCH_HISTORY) - 1];
        $this->assertSame(STRATEGY_CAL_A_FROM, $last['date'], '較正済み v3w への切り替え(2026-12-28 のレースから)');
        $this->assertSame('docs/shadow_v3w_cal_20261205.md', $last['doc']);
        foreach (MODEL_SWITCH_HISTORY as $h) {
            if (isset($h['doc'])) {
                $this->assertFileExists($this->root() . '/' . $h['doc'], 'リンク先の設計メモがリポジトリにある');
            }
        }
        $this->assertStringStartsWith('https://github.com/', REPO_DOC_BASE_URL);
    }

    // ── 公開ページでの扱い(注記の非表示・リーク期間の除外) ──────────────

    public function test_public_flags_hide_notes_and_exclude_leak(): void
    {
        $this->assertFalse(PUBLIC_SHOW_DATA_NOTES);
        $this->assertTrue(PUBLIC_EXCLUDE_LEAK_PERIODS);
        $this->assertSame([], public_data_notes('2026-06-29', '2026-11-30'), '公開ページには注記を出さない');
        $this->assertNotEmpty(data_quality_issues('2026-06-29', '2026-11-30'), '定義自体は残す(管理画面用)');
        $this->assertSame([['2026-08-19', '2026-09-28']], public_excluded_periods());
        $this->assertSame(" AND NOT (r.date BETWEEN '2026-08-19' AND '2026-09-28')"
            . " AND NOT (r.date BETWEEN '2026-06-18' AND '2026-07-06' AND r.venue IN ('丸亀','児島','宮島','徳山','下関','若松','芦屋','福岡','唐津'))"
            . rebuilt_exclusion_sql('r.date'),
            public_exclusion_sql('r.date'));
    }

    public function test_public_exclusion_sql_filters_leak_rows(): void
    {
        $pdo = $this->db();
        $pdo->exec("INSERT INTO races (id, date) VALUES (1, '2026-08-18'), (2, '2026-08-19'), (3, '2026-09-28'), (4, '2026-09-29')");
        $ids = $pdo->query('SELECT r.id FROM races r WHERE 1=1' . public_exclusion_sql('r.date') . ' ORDER BY r.id')
                   ->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([1, 4], array_map('intval', $ids), '08-19〜09-28 の両端を含めて除外');
    }

    public function test_public_stats_endpoints_exclude_leak_period(): void
    {
        foreach (['get_performance_summary.php', 'get_performance_daily.php', 'get_performance_venue.php',
                  'get_performance_races.php', 'get_dashboard_comparison.php', 'strategy_stats.php',
                  'get_user_picks_strategy_compare.php', 'get_hits.php'] as $f) {
            $src = file_get_contents($this->root() . '/' . $f);
            $this->assertStringContainsString("require_once __DIR__ . '/data_quality.php'", $src, $f);
            $this->assertStringContainsString('public_exclusion_sql(', $src, "$f はリーク込み期間を集計から除外する");
        }
    }

    public function test_performance_period_options_match_exclusion(): void
    {
        $perf = file_get_contents($this->root() . '/performance.php');
        preg_match('/\$PERIOD_OPTIONS = \[(.*?)\];/s', $perf, $m);
        preg_match_all("/'(\d{4}-\d{2}-\d{2})' =>/", $m[1], $mm);
        $this->assertSame(['2026-12-28', '2026-09-29', '2026-06-29'], $mm[1]);
        $this->assertSame(STRATEGY_CAL_A_FROM, $mm[1][0], '現行 = 較正済み v3w に切り替えた日から');
        foreach ($mm[1] as $from) {
            // 選択肢の開始日が除外期間の中に入っていない(ラベルの期間と実際の集計範囲が食い違わない)
            foreach (public_excluded_periods() as [$f, $t]) {
                $this->assertFalse($from >= $f && $from <= $t, "$from が除外期間内");
            }
            $this->assertMatchesRegularExpression("/'" . $from . "': \{ text:/", $perf, "$from の説明文");
        }
        // 現行の期間にまだ結果が無い日(切り替えの前日・当日)は、初めに1つ前の期間を表示し、いつから集計するかを書く(2026-12-27〜)
        $this->assertStringContainsString('initPeriod();', $perf);
        $this->assertStringContainsString('sel.value = FALLBACK_PERIOD_FROM;', $perf);
        $this->assertStringContainsString('のレースから集計します', $perf);
        $this->assertStringNotContainsString('600円)。(確率', $perf, '説明文の重複');
        $this->assertStringNotContainsString("'2026-09-09'", $perf, '旧選択肢の値が残っていない');
        $this->assertStringContainsString('public_data_notes(', $perf, '注記はフラグ経由');
        $this->assertStringContainsString('08-19〜09-28', $perf, '全期間の説明に除外期間を明記');
    }

    // ── 3. 静的チェック ───────────────────────────────────────

    /** ページ内 <script> の中身(PHPタグを除く) */
    private function scripts(string $src): string
    {
        preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $src, $m);
        return preg_replace('/<\?(php|=).*?\?>/s', '', implode("\n", $m[1]));
    }

    public function test_admin_uses_shared_aggregation_and_waf_constraints(): void
    {
        $src = file_get_contents($this->root() . '/admin.php');
        foreach (['ms_top1_daily(', 'ms_strategy_results(', 'data_quality_issues(', 'STRATEGY_MODEL_MAP',
                  'PREDICTION_DISPLAY_MODEL', 'MODEL_SWITCH_HISTORY', 'REPO_DOC_BASE_URL', 'ms_strategy_points(', 'TOKKA_POINTS',
                  'model_switch_status.php', 'audit_leak_rewrites.php'] as $needle) {
            $this->assertStringContainsString($needle, $src);
        }
        $this->assertStringNotContainsString('FROM predictions', $src, '1着的中の集計SQLを重複実装しない');
        $this->assertStringNotContainsString('SHADOW_START', $src, 'シャドウ進捗は撤去済み');
        $this->assertStringNotContainsString('`', $this->scripts($src), 'WAF: テンプレートリテラル不可');
        $this->assertDoesNotMatchRegularExpression('/<link[^>]+href="(?!style\.css)/', $src, 'WAF: 追加の外部CSSなし');
    }

    public function test_status_api_and_performance_use_shared_definitions(): void
    {
        $api = file_get_contents($this->root() . '/model_switch_status.php');
        $this->assertStringContainsString('ms_top1_daily(', $api);
        $this->assertStringNotContainsString('FROM predictions', $api, '集計SQLは model_status_lib.php のみ');

        $perf = file_get_contents($this->root() . '/performance.php');
        $this->assertStringContainsString('public_data_notes(', $perf);
        $this->assertStringNotContainsString('DATA_GAPS', $perf, '欠損日をページ内に直書きしない');
        $this->assertStringNotContainsString('2026-10-05', $perf);
        $this->assertStringNotContainsString('`', $this->scripts($perf), 'WAF: テンプレートリテラル不可');
    }
}
