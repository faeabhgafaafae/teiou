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

    /** 2026-12-06 作り直し: performance.php と同じ部品・クラス・グラフの関数(performance-parts.css / performance-charts.js) */
    public function test_page_uses_performance_parts_in_order(): void
    {
        $h = $this->src('replay_status.php');
        foreach (['performance-parts.css', 'performance-charts.js', 'strategy-colors.js'] as $f) $this->assertStringContainsString($f, $h);
        $pos = [];
        foreach (['class="period-filter"', '<h2>全体サマリー</h2>', '<h2>本番の実績との比較(同じレース)</h2>', '<h2>戦略別 成績の推移(的中率・回収率)</h2>',
                  '<h2>月別</h2>', '<summary>詳しい説明・注記</summary>', '<summary>一撃重視</summary>', '<summary>差の原因</summary>'] as $k) {
            $pos[] = strpos($h, $k);
            $this->assertNotFalse(end($pos), $k);
        }
        $sorted = $pos; sort($sorted);
        $this->assertSame($sorted, $pos, '期間 → 全体サマリー → 本番との比較 → 推移 → 月別 → 折りたたみ');
        $this->assertStringContainsString('<div class="note">参考値です。公開ページには載せていません。オッズの条件は確定オッズで代用しています。</div>', $h, '一番上の注意書きは2行以内');
        // 全体サマリーは performance.php と同じ並び(再現の値だけ。本番との差は入れない)
        $this->assertStringContainsString("['対象レース数', s.n.toLocaleString() + '件'],", $h);
        $this->assertMatchesRegularExpression("/\\['的中率'.*\\n.*\\['投資額'.*\\n.*\\['払戻額'.*\\n.*\\['回収率'/", $h);
        $this->assertStringNotContainsString('(差', explode('<h2>本番の実績との比較', $h)[0]);
        // 推移: 集計単位(月次 / 週次)と戦略。本番の実績は戦略を1つ選んだときだけ破線
        $this->assertStringContainsString('<option value="month">月次</option>', $h);
        $this->assertStringContainsString('<option value="week">週次(月曜起点)</option>', $h);
        $this->assertStringContainsString("dashed: function(n) { return n === '本番の実績'; }", $h);
        $this->assertSame(3, substr_count($h, 'el.appendChild(buildTrendChart('), '的中率・回収率・累積の回収率');
        $this->assertStringContainsString("tag.textContent = '参考にならない'", $h, '学習2日の7月');
        $this->assertStringNotContainsString('`', $h, 'WAF: テンプレートリテラル不可');
        $this->assertStringContainsString('確定オッズ', $h);
        $this->assertStringContainsString('6/29〜6/30 の2日', $h);
    }

    public function test_series_for_trend_charts(): void
    {
        $day = array_fill_keys(REPLAY_TYPES, ['n' => 10, 'hits' => 2, 'cost' => 6000, 'payout' => 5000]);
        $daily = [];
        foreach (['2026-11-05', '2026-11-10', '2026-11-17', '2026-11-30', '2026-12-01'] as $dt) $daily[$dt] = $day;
        $pts = replay_points($daily, '2026-11-05', '2026-12-01', 'week');
        $this->assertSame(['2026-11-02', '2026-11-09', '2026-11-16', '2026-11-30'], array_keys($pts), '月曜から週ごと');
        $this->assertSame(['2026-11-05', '2026-11-09', '2026-11-16', '2026-11-30'], array_column($pts, 'label'), '最初の週は期間の初日');
        $this->assertSame(50, $pts['2026-11-30']['cum']['的中特化']['n'], '期間の初めからの累積');
        $rows = replay_series($daily, '2026-11-05', '2026-12-01', 'week');
        $first = $rows[0];
        $this->assertSame(['date' => '2026-11-05', 'strategy_type' => '的中特化', 'hit_rate' => 20.0, 'roi' => -16.67, 'cum_roi' => -16.67], $first,
            '回収率は performance.php と同じく 回収率 − 100(0 の線 = 回収率 100%)');
        $this->assertSame([], replay_series($daily, '2026-11-05', '2026-12-01', 'week', 100), 'レースが少ない点は出さない(本番の実績)');
        $this->assertSame(['2026-07', '2026-08'], array_keys(replay_points(['2026-07-03' => $day, '2026-08-20' => $day], '2026-07-01', '2026-08-31', 'month')));
    }

    /** performance.php の部品の CSS は performance-parts.css に移した(値はそのまま。performance.php の見た目は変えない) */
    public function test_shared_parts_moved_from_performance_page(): void
    {
        $perf = $this->src('performance.php');
        $css = $this->src('performance-parts.css');
        $this->assertStringContainsString("performance-parts.css?v=<?= filemtime(__DIR__ . '/performance-parts.css') ?>", $perf);
        $this->assertLessThan(strpos($perf, '<style>'), strpos($perf, 'performance-parts.css'), 'ページ内の <style> より前に読む(移す前と同じ順)');
        foreach (['.strategy-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1px; background: var(--line); }',
                  'table.data-table { width: 100%; border-collapse: collapse; font-size: 13px; min-width: 480px; }',
                  '.period-filter select { flex: 1 1 240px; min-width: 0; padding: 9px 12px; border: 1px solid var(--line); border-radius: 4px; font-size: 14px; color: var(--ink); background: var(--surface); }',
                  'svg.trend-chart { width: 100%; height: auto; }'] as $rule) {
            $this->assertStringContainsString($rule, $css);
            $this->assertStringNotContainsString($rule, $perf, '同じ規則を二重に持たない');
        }
        $this->assertStringNotContainsString('function buildTrendChart(', $perf, 'グラフの関数は performance-charts.js');
        $this->assertStringContainsString('function buildTrendChart(daily, metricKey, metricSuffix, opts)', $this->src('performance-charts.js'));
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
            // 公開ページに載せるのは「現行モデルの再現成績」(replay_cv_lib.php。2026-12-29〜)だけ。ここの再現(12-06 の参考値)は載せない
            $this->assertDoesNotMatchRegularExpression('/replay_(lib|save|status|daily|meta)\b/', file_get_contents($p), basename($p) . ' に 12-06 の再現成績を載せない');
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
