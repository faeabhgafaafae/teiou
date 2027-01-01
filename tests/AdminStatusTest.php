<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/MysqlCompatPdo.php';
require_once __DIR__ . '/../generate_strategies.php';
require_once __DIR__ . '/../admin_views.php';
require_once __DIR__ . '/../admin_status_lib.php';
require_once __DIR__ . '/../health_recheck_lib.php';

/** 管理画面のデータ(admin_status_lib.php)と、前日より前の警告の確認し直し(health_recheck_lib.php)。2026-12-29〜 */
final class AdminStatusTest extends TestCase
{
    private function src(string $f): string { return file_get_contents(dirname(__DIR__) . '/' . $f); }

    private function db(): MysqlCompatPdo
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INT, scheduled_time TEXT, odds_updated_at TEXT, before_updated_at TEXT)',
                  'CREATE TABLE entries (race_id INT, lane INT, player_id INT, exhibit_time REAL, created_at TEXT)',
                  'CREATE TABLE odds_3t (race_id INT, combo TEXT, odds REAL)',
                  'CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INT, strategy_type TEXT, combinations TEXT, created_at TEXT, updated_at TEXT)',
                  'CREATE TABLE results (race_id INT, lane INT, actual_rank INT)',
                  'CREATE TABLE live_result_log (race_id INT, status TEXT)',
                  'CREATE TABLE official_race_status (date TEXT, venue TEXT, race_no INT, status TEXT)'] as $q) $pdo->exec($q);
        return $pdo;
    }

    /** $filled 艇に展示タイムがある6艇のレース */
    private function race(PDO $pdo, int $id, string $date, string $time, int $filled = 6, bool $settled = true, ?string $built = null, int $no = 1): void
    {
        $pdo->exec("INSERT INTO races VALUES ($id, '$date', '三国', $no, '$time:00', " . ($filled ? "'$date $time:00', '$date $time:00'" : 'NULL, NULL') . ')');
        for ($l = 1; $l <= 6; $l++) $pdo->exec("INSERT INTO entries VALUES ($id, $l, $l, " . ($l <= $filled ? '6.80' : 'NULL') . ", '$date 07:00:00')");
        if ($built !== '') $pdo->exec("INSERT INTO strategies (race_id, strategy_type, combinations, created_at) VALUES ($id, '的中特化', '[]', '" . ($built ?? "$date 08:00:00") . "')");
        if ($settled) $pdo->exec("INSERT INTO results VALUES ($id, 1, 1)");
    }

    public function test_exhibit_rate_counts_only_races_past_deadline_and_not_cancelled(): void
    {
        $pdo = $this->db();
        $this->race($pdo, 1, '2026-12-29', '10:00', 6);
        $this->race($pdo, 2, '2026-12-29', '10:30', 5);
        $this->race($pdo, 3, '2026-12-29', '18:00', 0);          // まだ締切前: 数えない
        $this->race($pdo, 4, '2026-12-29', '10:40', 0, false);   // 中止: 数えない
        $pdo->exec("INSERT INTO live_result_log VALUES (4, 'cancelled')");
        $t = admin_today($pdo, '2026-12-29 12:00:00');
        $this->assertSame([4, 1, 2, 1], [$t['races'], $t['venues'], $t['closed'], $t['cancelled']]);
        $this->assertSame([11, 12], [$t['exhibit_filled'], $t['exhibit_total']]);
        $this->assertSame(2, $t['odds_races']);
        $s = $this->src('admin.php');
        $this->assertStringContainsString("rate_pct(\$td['exhibit_filled'], \$td['exhibit_total'])", $s, '色もこの割合で決める');
        $this->assertStringContainsString("締切済み <?= number_format(\$td['exhibit_filled']) ?>/<?= number_format(\$td['exhibit_total']) ?>艇", $s);
    }

    public function test_old_alert_is_cleared_when_all_unsettled_races_are_cancelled(): void
    {
        $pdo = $this->db();
        for ($i = 1; $i <= 12; $i++) $this->race($pdo, $i, '2026-12-26', sprintf('%02d:00', 8 + $i), 6, false, null, $i);
        hc_record($pdo, '2026-12-26', 'results', 'alert', '未清算 4R(ほか中止 8R)', false, '2026-12-27 23:23:00');
        $now = '2026-12-29 16:00:00';
        for ($i = 1; $i <= 8; $i++) $pdo->exec("INSERT INTO live_result_log VALUES ($i, 'cancelled')");
        $this->assertSame([], hc_recheck_old($pdo, '2026-12-29', $now), '4R が中止と確かめられていないあいだは残す');
        $this->assertSame('alert', hc_list($pdo, '2026-12-26')[0]['status']);
        for ($i = 9; $i <= 12; $i++) $pdo->exec("INSERT INTO official_race_status VALUES ('2026-12-26', '三国', $i, 'cancelled')");
        $done = hc_recheck_old($pdo, '2026-12-29', $now);
        $this->assertSame('未清算 0R・中止 12R', $done[0]['text']);
        $row = hc_list($pdo, '2026-12-26')[0];
        $this->assertSame('ok', $row['status']);
        $this->assertStringContainsString('前の警告: 未清算 4R(ほか中止 8R)', $row['detail'], '元の警告も残す');
        // 前日・当日は healthcheck.py が見るので触らない
        hc_record($pdo, '2026-12-28', 'odds', 'alert', 'x', false, $now);
        $this->assertSame([], hc_recheck_old($pdo, '2026-12-29', $now));
    }

    public function test_missing_strategies_of_a_past_day_need_no_action(): void
    {
        $pdo = $this->db();
        for ($i = 1; $i <= 3; $i++) $this->race($pdo, $i, '2026-12-23', '08:43', 6, true, '', $i);
        hc_record($pdo, '2026-12-23', 'results', 'alert', '買い目なし 3R', false, '2026-12-24 23:20:00');
        $this->assertStringContainsString('買い目なし 3R は、締切を過ぎたので後からは作らない', hc_recheck_old($pdo, '2026-12-29', '2026-12-29 16:00:00')[0]['text']);
    }

    public function test_judge_plans_show_only_counts_until_the_period_is_over(): void
    {
        $get = fn(string $today) => array_column(admin_judge_plans($today), null, 'key');
        $p = $get('2026-12-29');
        $this->assertSame([true, false, false], [$p['first']['done'], $p['ichigeki']['done'], $p['blend']['done']]);
        $this->assertSame(['2027-01-03', '2027-01-25'], [$p['ichigeki']['judge_on'], $p['blend']['judge_on']]);
        $this->assertSame(['count_ichigeki', 'count_blend'], [$p['ichigeki']['cache'], $p['blend']['cache']], '判定前は件数だけ');
        $this->assertFalse($get('2027-01-02')['ichigeki']['done'], '最終日のあいだはまだ');
        $this->assertSame('judge_ichigeki', $get('2027-01-03')['ichigeki']['cache']);
        $this->assertFalse($get('2027-01-24')['blend']['done']);
        $this->assertSame('judge_blend', $get('2027-01-25')['blend']['cache']);
        // 期間の途中では、判定の計算そのものを断る
        foreach (['ichigeki', 'blend'] as $k) {
            try { admin_judge_result($this->db(), $k, '2026-12-29'); $this->fail("$k の途中の判定を計算した"); }
            catch (LogicException $e) { $this->assertStringContainsString('終わっていない', $e->getMessage()); }
        }
        // 件数の部品は率・差を返さない
        $this->assertSame(['races' => 0, 'days' => 0], admin_shadow_counts($this->db(), '2026-12-28', '2026-12-29', SHADOW_BLEND_MODEL));
        $html = av_shadow_pending_table([$p['ichigeki'] + ['races' => 1700, 'days' => 10]]);
        $this->assertStringContainsString('1,700R(10日分)', $html);
        $this->assertDoesNotMatchRegularExpression('/%|pt/', $html);
        // 管理画面・影運用の詳細は、期間を絞らない比較・判定を直接呼ばない
        foreach (['admin.php', 'shadow_status.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringNotContainsString('shadow_report(', $s, $f);
            $this->assertStringNotContainsString('shadow_blend_judge(', $s, $f);
            $this->assertStringNotContainsString('途中経過)', $s, $f);
        }
        $this->assertSame(1, substr_count($this->src('shadow_status.php'), 'shadow_judge('), '1回目の確かめ直しだけ');
    }

    public function test_judge_days_are_read_in_chunks_without_gap_or_overlap(): void
    {
        foreach ([[SHADOW_JUDGE_PERIODS[1], 14], [SHADOW_BLEND_PERIOD, 28], [['2026-12-28', '2026-12-29'], 2]] as [[$from, $to], $n]) {
            $seen = [];
            for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime($end . ' +1 day'))) {
                $end = min($to, date('Y-m-d', strtotime($day . ' +' . (SHADOW_READ_DAYS - 1) . ' day')));
                for ($d = $day; $d <= $end; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $seen[] = $d;
            }
            $this->assertCount($n, $seen);
            $this->assertSame($seen, array_values(array_unique($seen)));
        }
        $this->assertStringContainsString('shadow_collect($pdo, $day, $end, $model)', $this->src('shadow_cal_lib.php'));
    }

    public function test_finished_judgements_become_one_line(): void
    {
        $plans = array_column(admin_judge_plans('2027-01-25'), null, 'key');
        $this->assertStringContainsString('一撃重視は見送り', admin_judge_text($plans['first'], []));
        $j = fn(?bool $met) => ['j' => ['ichigeki_met' => $met], 'je' => ['ichigeki_met' => $met], 'choice' => ['three' => null, 'ichigeki' => $met ? SHADOW_CAL_MODEL : null]];
        $this->assertSame('条件を満たさず、一撃重視は v2 のまま', admin_judge_text($plans['ichigeki'], $j(false)));
        $this->assertSame('条件を満たした(補正版 v3w(確率比例)に切り替えられる)', admin_judge_text($plans['ichigeki'], $j(true)));
        $this->assertSame('判定できない(データ不足)', admin_judge_text($plans['ichigeki'], $j(null)));
        $c = ['的中特化' => SHADOW_BLEND_MODEL, 'バランス' => null, '一撃重視' => null, '絞り込み' => null];
        $pass = ['的中特化' => true, 'バランス' => false, '一撃重視' => false, '絞り込み' => false];
        $this->assertSame('条件を満たした: 的中特化 → 混ぜた確率(確率比例)(ほかは今のまま)', admin_judge_text($plans['blend'], ['j' => ['pass' => $pass], 'choice' => $c]));
        $this->assertSame('条件を満たした戦略はなし(4戦略とも今のまま)', admin_judge_text($plans['blend'], ['j' => ['pass' => array_fill_keys(array_keys($pass), false)], 'choice' => array_fill_keys(array_keys($c), null)]));
    }

    /** ヘルスチェックのログに出すのは、期間が終わって置いてある判定だけ(2027-01-02〜) */
    public function test_log_returns_only_finished_judgements(): void
    {
        $pdo = $this->db();
        $m = fn(float $ll, float $roi) => ['ll' => ['point' => $ll, 'lo' => $ll - 0.1, 'hi' => $ll + 0.1], 'roi.一撃重視' => ['point' => $roi, 'lo' => null, 'hi' => null]];
        $j = fn(string $model, bool $met) => ['from' => '2026-12-20', 'to' => '2027-01-02', 'final' => true, 'model' => $model, 'n_days' => 14, 'started' => true,
            'days_used' => ['2026-12-20', '2026-12-21'], 'days_excluded' => [], 'races' => 300, 'metrics' => $m(-0.25, 1.23456),
            'conditions' => ['a' => true, 'b' => true, 'c' => true], 'ichigeki_met' => $met];
        $data = ['j' => $j(SHADOW_CAL_MODEL, true), 'je' => $j(SHADOW_CAL_EQ_MODEL, false), 'choice' => ['three' => null, 'ichigeki' => SHADOW_CAL_MODEL]];
        admin_cache_write($pdo, 'judge_first', $data, '2026-12-29 16:20:00');
        admin_cache_write($pdo, 'count_blend', ['races' => 500, 'days' => 3], '2027-01-03 12:20:00');
        $this->assertSame([], admin_finished_judgements($pdo, '2027-01-03 12:20:00'), '結果が置かれていなければ計算しない');
        admin_cache_write($pdo, 'judge_ichigeki', $data, '2027-01-03 12:20:00');
        $this->assertSame([], admin_finished_judgements($pdo, '2027-01-02 23:59:59'), '最終日のあいだは返さない');
        $r = admin_finished_judgements($pdo, '2027-01-03 12:20:00');
        $this->assertSame(['ichigeki'], array_column($r, 'key'), '1回目(決定済み)と混ぜた確率(判定前)は返さない');
        $this->assertSame('条件を満たした(補正版 v3w(確率比例)に切り替えられる)', $r[0]['text']);
        $a = $r[0]['models'][SHADOW_CAL_MODEL];
        $this->assertSame([300, '2/14', true, 1.2346], [$a['races'], $a['days'], $a['pass'], $a['metrics']['roi.一撃重視'][0]]);
        $this->assertFalse($r[0]['models'][SHADOW_CAL_EQ_MODEL]['pass']);
    }

    public function test_cache_is_used_and_finished_results_are_frozen(): void
    {
        $pdo = $this->db();
        $this->assertNull(admin_cache_read($pdo, 'top1'));
        admin_cache_write($pdo, 'top1', ['2026-12-28' => ['races' => 5]], '2026-12-29 15:20:00');
        $c = admin_cached($pdo, 'top1', '2026-12-29 16:00:00');
        $this->assertSame([['2026-12-28' => ['races' => 5]], '2026-12-29 15:20:00'], [$c['data'], $c['at']], '置いた結果を使う(計算し直さない)');
        admin_cache_write($pdo, 'top1', [], '2026-12-29 16:20:00');
        $this->assertSame([], admin_cache_read($pdo, 'top1')['data'], '上書き');

        $this->assertTrue(admin_cache_keys('2026-12-29')['judge_first'], '1回目はもう変わらない');
        $this->assertFalse(admin_cache_keys('2027-01-05')['judge_ichigeki'], '終わってから3日は計算し直す');
        $this->assertTrue(admin_cache_keys('2027-01-06')['judge_ichigeki']);
        admin_cache_write($pdo, 'judge_first', ['x' => 1], '2026-12-29 16:20:00');
        $this->assertSame('skip', admin_refresh_caches($pdo, '2026-12-29 17:20:00')['judge_first']);
    }

    public function test_alerts_and_problem_free_state(): void
    {
        $today = ['closed' => 10, 'exhibit_filled' => 58, 'exhibit_total' => 60, 'odds_races' => 10];
        $d = ['completeness' => [['date' => '2026-12-27', 'status' => 'ok', 'gaps' => []]], 'health' => [['status' => 'ok']], 'today' => $today];
        $this->assertSame([], admin_alerts($d, []));
        $d['health'] = [['status' => 'alert', 'check_date' => '2026-12-28', 'check_name' => 'results', 'detail' => '未清算 4R'],
                        ['status' => 'alert', 'check_date' => '2026-12-27', 'check_name' => 'completeness', 'detail' => '重なる分']];
        $d['completeness'] = [['date' => '2026-12-27', 'status' => 'gap', 'gaps' => ['成績が無い 1R']]];
        $d['today']['exhibit_filled'] = 40;
        $this->assertSame(['12/27 データの欠け: 成績が無い 1R', '12/28 成績・買い目: 未清算 4R', '今日の展示の取得率が低い: 締切済み 40/60艇'],
                          admin_alerts($d, ['results' => '成績・買い目']));
        $d = ['completeness' => [], 'health' => [], 'today' => ['closed' => 2, 'exhibit_filled' => 0, 'exhibit_total' => 12, 'odds_races' => 0]];
        $this->assertSame([], admin_alerts($d, []), '朝の数レースだけでは警告しない');
    }

    public function test_recent_stats_use_the_same_rows_as_the_public_page(): void
    {
        $this->assertStringContainsString('replay_cv_rows($pdo)', $this->src('admin_status_lib.php'));
        $this->assertStringContainsString("perf_totals(\$rows)", $this->src('get_performance_summary.php'));
        $pdo = $this->db();
        $pdo->exec('CREATE TABLE strategy_results (id INTEGER PRIMARY KEY, strategy_id INT, race_id INT, is_hit INT, cost INT, payout INT)');
        $pdo->exec('CREATE TABLE replay_cv_shadow_daily (date TEXT, venue TEXT, strategy_type TEXT, n INT, hits INT, cost INT, payout INT)');
        $pdo->exec("INSERT INTO replay_cv_shadow_daily VALUES ('2026-12-20', '大村', '的中特化', 12, 6, 12000, 9000), ('2026-12-24', '大村', '的中特化', 10, 5, 10000, 8000)");
        $r = admin_recent_stats($pdo, '2026-12-29');
        $this->assertSame('2026-12-23', $r['from7']);
        $this->assertSame([10, 50.0, -20.0], [$r['d7']['的中特化']['total_races'], $r['d7']['的中特化']['hit_rate'], $r['d7']['的中特化']['roi']]);
        $all = array_column(perf_totals(replay_cv_rows($pdo)), null, 'strategy_type');
        $this->assertSame($all, $r['all'], '全期間は成績・回収率ページと同じ');
    }

    public function test_late_generation_of_cancelled_races_is_counted_separately(): void
    {
        $pdo = $this->db();
        $this->race($pdo, 1, '2026-12-26', '10:09', 6, false, '2026-12-26 11:02:48', 7);   // 中止のあと締切が早い時刻に変わった
        $pdo->exec("INSERT INTO live_result_log VALUES (1, 'cancelled')");
        $this->race($pdo, 2, '2026-12-26', '10:44', 6, true, '2026-12-26 21:31:00', 8);
        $this->race($pdo, 3, '2026-12-26', '12:00', 6, true, null, 9);
        $t = admin_timing_data($pdo, '2026-12-29')['2026-12-26'];
        $this->assertSame([3, 2, 1, ['三国8R']], [$t['races'], $t['after_deadline'], $t['after_cancelled'], $t['after_races']]);
    }

    public function test_refresh_endpoint_is_protected_and_called_hourly(): void
    {
        $s = $this->src('admin_refresh.php');
        $this->assertStringContainsString("(\$in['api_key'] ?? '') !== API_KEY", $s);
        $this->assertStringContainsString('require_same_site_post();', $s);
        $this->assertStringContainsString("require_admin_or_api_key('');", $s);
        $py = $this->src('healthcheck.py');
        $this->assertStringContainsString("json={'api_key': API_KEY}", $py, 'キーは本文で送る');
        $this->assertStringContainsString("    refresh_admin()\n", str_replace("\r\n", "\n", $py));
    }

    public function test_model_names_are_shown_in_japanese(): void
    {
        $this->assertSame('補正版 v3w', model_label('v3w_cal_a'));
        $this->assertSame('v2', model_label('v2'));
        $this->assertStringContainsString('補正版 v3w', av_badge('v3w_cal_a'));
        foreach (MODEL_SWITCH_HISTORY as $h) $this->assertDoesNotMatchRegularExpression('/v3w_cal_a|§/u', $h['text']);
        foreach (SHADOW_MODEL_LABELS + SHADOW_BLEND_LABELS as $l) $this->assertDoesNotMatchRegularExpression('/v3w_/', $l);
    }
}
