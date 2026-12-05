<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../admin_views.php';
require_once __DIR__ . '/../replay_lib.php';

/**
 * 再現成績(2026-12-06〜。replay_lib.php・replay_status.php・replay_save.php・tools/replay_20261206/)。
 *  - 保存・読み出し・集計(期間・月別・累積)
 *  - 管理画面の表示(グラフは SVG、JS なし)
 *  - 公開ページに載せない・本番の表に書かない
 *  - 計算は本番と同じ関数(build_strategies・official_settle)を使う
 */
final class ReplayTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    private function row(string $v, string $d, string $t, int $n, int $hits, int $cost, int $pay): array
    {
        return ['variant' => $v, 'date' => $d, 'strategy_type' => $t, 'n' => $n, 'hits' => $hits, 'cost' => $cost, 'payout' => $pay];
    }

    public function test_save_replaces_and_load_round_trips(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->assertSame(['meta' => null, 'saved_at' => null, 'daily' => []], replay_load($pdo), '表が無いときは空');

        $r = replay_save($pdo, ['range' => ['2026-07-01', '2026-07-02']], [
            $this->row('wf', '2026-07-01', '的中特化', 10, 5, 9000, 8000),
            $this->row('wf_noex', '2026-07-01', '的中特化', 10, 4, 9000, 7000),
            $this->row('prod', '2026-07-01', '的中特化', 1, 1, 1, 1),        // 知らない variant は捨てる
            $this->row('wf', '2026/07/01', '的中特化', 1, 1, 1, 1),          // 日付の形が違う
            $this->row('wf', '2026-07-01', 'v2', 1, 1, 1, 1),                // 戦略名が違う
        ], '2026-12-06 10:00:00');
        $this->assertSame(['ok' => 2, 'skip' => 3, 'saved_at' => '2026-12-06 10:00:00'], $r);

        // 2回目の保存は前回の値を置き換える
        replay_save($pdo, ['range' => ['2026-07-01', '2026-07-02'], 'computed_at' => 'x'], [$this->row('wf', '2026-07-02', 'バランス', 3, 1, 1800, 2000)], '2026-12-06 11:00:00');
        $l = replay_load($pdo);
        $this->assertSame('x', $l['meta']['computed_at']);
        $this->assertSame('2026-12-06 11:00:00', $l['saved_at']);
        $this->assertSame(['wf' => ['2026-07-02' => ['バランス' => ['n' => 3, 'hits' => 1, 'cost' => 1800, 'payout' => 2000]]]], $l['daily']);
    }

    public function test_sum_monthly_and_cumulative(): void
    {
        $daily = [
            '2026-07-31' => ['的中特化' => ['n' => 2, 'hits' => 1, 'cost' => 1000, 'payout' => 500]],
            '2026-08-01' => ['的中特化' => ['n' => 2, 'hits' => 2, 'cost' => 1000, 'payout' => 2500], 'バランス' => ['n' => 1, 'hits' => 0, 'cost' => 600, 'payout' => 0]],
        ];
        $s = replay_sum($daily, '2026-07-01', '2026-08-31');
        $this->assertSame(['n' => 4, 'hits' => 3, 'cost' => 2000, 'payout' => 3000, 'hit_rate' => 75.0, 'roi' => 150.0], $s['的中特化']);
        $this->assertSame(['n' => 5, 'hits' => 3, 'cost' => 2600, 'payout' => 3000, 'hit_rate' => 60.0, 'roi' => 115.38], $s['合計']);
        $this->assertSame(['n' => 0, 'hits' => 0, 'cost' => 0, 'payout' => 0, 'hit_rate' => null, 'roi' => null], $s['一撃重視']);

        $m = replay_monthly($daily);
        $this->assertSame(['2026-07', '2026-08'], array_keys($m));
        $this->assertSame(50.0, $m['2026-07']['的中特化']['roi']);
        $this->assertSame(250.0, $m['2026-08']['的中特化']['roi']);
        $this->assertNull($m['2026-07']['バランス']['roi']);

        $c = replay_cumulative($daily);
        $this->assertSame(['2026-07-31' => 50.0, '2026-08-01' => 150.0], $c['的中特化']);
        $this->assertSame(['2026-08-01' => 0.0], $c['バランス']);
    }

    private function viewData(): array
    {
        $day = fn($c, $p, $h) => array_fill_keys(REPLAY_TYPES, ['n' => 10, 'hits' => $h, 'cost' => $c, 'payout' => $p]);
        $main = ['2026-07-01' => $day(6000, 5000, 3), '2026-08-01' => $day(6000, 6600, 4)];
        $act = ['2026-07-01' => $day(6000, 4000, 2), '2026-08-01' => $day(6000, 5000, 3)];
        $sum = fn($d) => replay_sum($d, '2026-06-29', '2026-12-31');
        $rate = ['n' => 100, 'hit_rate' => 50.12, 'roi' => 80.55];
        return [
            'meta' => ['computed_at' => '2026-12-06 12:00', 'range' => ['2026-07-01', '2026-08-01'],
                       'models' => ['2026-07' => ['train_from' => '2026-06-29', 'train_to' => '2026-06-30', 'train_days' => 2, 'train_races' => 216, 'races' => 10]],
                       'check' => ['races' => 3326, 'from' => '2026-09-29', 'to' => '2026-12-05',
                           'rows' => [['type' => '合計', 'actual' => $rate, 'replay' => ['n' => 100, 'hit_rate' => 51.0, 'roi' => 82.55], 'v3w_asof' => $rate, 'replay_noex' => $rate, 'roi_diff_ci' => [2.0, -1.0, 5.0]]],
                           'ichigeki' => [['period' => '9/29〜10/7(本番も v3w)', 'actual' => $rate, 'replay' => $rate, 'v3w_asof' => $rate]],
                           'cause' => [['group' => '展示なし', 'races' => 925, 'type' => '絞り込み', 'actual' => $rate, 'v3w_asof' => $rate, 'roi_diff_ci' => [28.8, 12.8, 48.9]]]]],
            'saved_at' => '2026-12-06 12:01:00',
            'periods' => ['全期間' => ['from' => '2026-07-01', 'to' => '2026-08-01', 'replay' => $sum($main), 'noex' => $sum($main), 'actual' => $sum($act)]],
            'monthly' => ['replay' => replay_monthly($main), 'actual' => replay_monthly($act)],
            'cumulative' => ['replay' => replay_cumulative($main), 'actual' => replay_cumulative($act)],
        ];
    }

    public function test_view_renders_charts_tables_and_notes(): void
    {
        $html = av_view_replay_status($this->viewData());
        $this->assertSame(3, substr_count($html, '<svg'), '月別の回収率・的中率、累積の回収率');
        $this->assertStringContainsString('stroke-dasharray:6 4', $html, '本番の実績は破線で重ねる');
        $this->assertStringContainsString('参考値です', $html);
        $this->assertStringContainsString('公開ページには載せていません', $html);
        $this->assertStringContainsString('確定オッズ', $html, 'オッズの条件は確定オッズで代用したと注記');
        $this->assertStringContainsString('6/29〜6/30 の2日', $html, '最初の月の学習日数');
        $this->assertStringContainsString('2日', $html);
        $this->assertStringContainsString('+28.8pt [+12.8, +48.9]', $html);
        $this->assertStringNotContainsString('<script', $html, 'WAF: JS なし');
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES, 'UTF-8');
        $this->assertDoesNotMatchRegularExpression('/\d\.\d{2,}%/', $text, '割合は小数1桁');
        foreach (['hit_rate', 'roi', 'payout', 'train_days'] as $k) $this->assertDoesNotMatchRegularExpression('/\b' . $k . '\b/', $text);

        $empty = av_view_replay_status(['monthly' => ['replay' => [], 'actual' => []]]);
        $this->assertStringContainsString('まだ保存されていません', $empty);
    }

    public function test_line_chart_breaks_at_missing_values(): void
    {
        $svg = av_line_chart(['a', 'b', 'c', 'd'], [['label' => 'x', 'color' => 'var(--chart-1)', 'values' => ['a' => 80.0, 'b' => 90.0, 'c' => null, 'd' => 100.0]]], null, 100.0);
        $this->assertSame(1, substr_count($svg, '<polyline'), '欠けた点で線を切る(1点だけの区間は線にしない)');
        $this->assertSame(3, substr_count($svg, '<circle'));
        $this->assertStringContainsString('<p class="av-desc">データなし</p>', av_line_chart([], []));
    }

    public function test_pages_and_guards(): void
    {
        $st = $this->src('replay_status.php');
        $this->assertStringContainsString("require_admin_or_api_key(\$_GET['api_key'] ?? '')", $st);
        $this->assertStringContainsString("replay_actual_daily(\$pdo, '2026-06-29', \$last)", $st);
        $sv = $this->src('replay_save.php');
        $this->assertLessThan(strpos($sv, 'replay_save(get_db()'), strpos($sv, 'require_admin_or_api_key('), '保存の前に管理者チェック');
        $lib = $this->src('replay_lib.php');
        $this->assertStringContainsString("public_exclusion_sql('r.date') . pre_deadline_sql('sr')", $lib, '本番の実績は公開の成績と同じ範囲');
        // 書き込むのは再現の表だけ(本番の予想・買い目・清算の表に書かない)
        preg_match_all('/(INSERT INTO|DELETE FROM|UPDATE)\s+(\w+)/', $lib . $sv, $m);
        $this->assertSame([], array_diff(array_unique($m[2]), ['replay_daily', 'replay_meta']));
        $this->assertStringContainsString('replay_status.php', $this->src('admin.php'), '管理画面からリンク');
    }

    public function test_not_on_public_pages(): void
    {
        $root = dirname(__DIR__);
        $allowed = ['admin.php', 'admin_views.php', 'replay_lib.php', 'replay_save.php', 'replay_status.php'];
        foreach (glob("$root/*.{php,js,html}", GLOB_BRACE) as $p) {
            if (in_array(basename($p), $allowed, true)) continue;
            $this->assertStringNotContainsString('replay', strtolower(file_get_contents($p)), basename($p) . ' に再現成績を載せない');
        }
    }

    public function test_prediction_uses_all_entered_boats(): void
    {
        // 既定の出力は成績のある艇だけ(ゴールした艇だけ)。予測に使うと結果を先取りするので、再現の予測は all_entries=1 の全艇で行う
        $e = $this->src('export_lr_data_v3.php');
        $this->assertStringContainsString("\$all_entries = (\$_GET['all_entries'] ?? '') === '1';", $e);
        $this->assertStringContainsString("(\$all_entries ? 'LEFT ' : '') . \"JOIN results res", $e, '既定は従来どおり(成績のある艇だけ)');
        $this->assertStringContainsString("if (\$all_entries) \$row[] = (int)\$e['has_result'];", $e);
        $m = $this->src('tools/replay_20261206/replay_model.py');
        $this->assertStringContainsString('assert "has_result" in alldf.columns', $m);
        $this->assertStringContainsString('target = alldf[(alldf["date"].str[:7] == m)', $m, '予測は全艇');
        $this->assertStringContainsString('hist = df[df["date"] < first]', $m, '学習は v3w と同じ形のデータ');
    }

    public function test_replay_uses_production_functions(): void
    {
        $s = $this->src('tools/replay_20261206/replay_settle.php');
        $this->assertStringContainsString("require_once __DIR__ . '/../../generate_strategies.php';", $s);
        $this->assertStringContainsString("require_once __DIR__ . '/../../lane_status_lib.php';", $s);
        $this->assertStringContainsString('build_strategies($lanes, $prob, $prob_ok, $om, $rd)', $s, '本番と同じ買い目・賭け金配分');
        $this->assertStringContainsString('official_settle($b[\'combinations\'], $b[\'stakes\'], $official[$rid], $refund[$rid] ?? [])', $s, '本番と同じ清算');
        $m = $this->src('tools/replay_20261206/replay_model.py');
        $this->assertStringContainsString('ALPHA = 0.55', $m);
        $this->assertStringContainsString('hist = df[df["date"] < first]', $m, '各月はその月より前のデータだけで学習');
        $this->assertStringContainsString('GAP = ("2026-11-19", "2026-11-29")', $m);
    }
}
