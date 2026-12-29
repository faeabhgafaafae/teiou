<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../odds_snapshot_lib.php';
require_once __DIR__ . '/../shadow_blend_lib.php';
require_once __DIR__ . '/../admin_views.php';

/**
 * 混ぜた確率(v3w × 市場)で選んだ買い目の影運用(shadow_blend_lib.php。docs/blend_odds_20261217.md)
 *  1. 計算が下調べ(tools/blend_odds_20261217/blend_eval.py)と同じ買い目・賭け金になる
 *  2. 採用の判定の条件(§6。影運用を始める前に固定)
 *  3. 本番の買い目・§5 の判定に入らない
 */
final class ShadowBlendTest extends TestCase
{
    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/fixtures/blend_race_194553.json'), true);
    }

    private function v3Results(array $p): array
    {
        $out = [];
        foreach ($p as $lane => $v) $out[1000 + (int)$lane] = ['lane' => (int)$lane, 'probability' => (float)$v];
        return $out;
    }

    public function test_matches_python_reference(): void
    {
        $fx = $this->fixture();
        $b = shadow_blend_combo_probs($fx['p'], $fx['odds']);
        $this->assertCount(120, $b);
        $this->assertEqualsWithDelta(1.0, array_sum($b), 1e-9);
        $this->assertEqualsWithDelta($fx['b123'], $b['1-2-3'], 1e-9);

        $sh = shadow_blend_build($this->v3Results($fx['p']), $fx['odds']);
        $this->assertNotNull($sh);
        $this->assertSame($fx['expect']['的中特化']['combos'], $sh['combos']);
        $this->assertSame($fx['expect']['的中特化']['stakes'], $sh['stakes']);
        $this->assertSame(10 * STAKE_UNIT, $sh['total_cost']);
        foreach (['バランス', '一撃重視', '絞り込み'] as $t) {
            $this->assertSame($fx['expect'][$t]['combos'], $sh['strategies'][$t]['combos'], $t);
            $this->assertSame($fx['expect'][$t]['stakes'], $sh['strategies'][$t]['stakes'], $t);
            $this->assertCount(SHADOW_BLEND_POINTS[$t], $sh['strategies'][$t]['combos'], $t);
        }
        foreach ($sh['strategies']['一撃重視']['combos'] as $c) $this->assertGreaterThanOrEqual(ICHIGEKI_MIN_ODDS, $fx['odds'][$c]);
        foreach ($sh['strategies']['バランス']['combos'] as $c) $this->assertLessThanOrEqual(BALANCE_MAX_ODDS, $fx['odds'][$c]);
        $this->assertEqualsWithDelta(1.0, array_sum($sh['probs']), 1e-9);

        // 均等配分(v3w_blend_eq): 買い目は同じ、1点 600 円
        $eq = shadow_cal_equalize($sh);
        $this->assertSame($sh['combos'], $eq['combos']);
        $this->assertSame(array_fill(0, 10, STAKE_UNIT), $eq['stakes']);
        $this->assertSame([STAKE_UNIT, STAKE_UNIT], $eq['strategies']['絞り込み']['stakes']);
    }

    public function test_needs_odds(): void
    {
        $fx = $this->fixture();
        $this->assertNull(shadow_blend_build($this->v3Results($fx['p']), []), 'オッズが無ければ作らない');
        $few = array_slice($fx['odds'], 0, SHADOW_BLEND_MIN_COMBOS - 1, true);
        $this->assertNull(shadow_blend_build($this->v3Results($fx['p']), $few));
        $this->assertNull(shadow_blend_build([], $fx['odds']));
    }

    private function cmpRow(array $hit, array $pay): array
    {
        $strat = [];
        foreach (SHADOW_COMPARE_STRATEGIES as $t) {
            $strat[$t] = ['prod' => ['hit' => $hit[$t][0], 'cost' => 1000, 'payout' => $pay[$t][0]],
                          'shadow' => ['hit' => $hit[$t][1], 'cost' => 1000, 'payout' => $pay[$t][1]]];
        }
        return ['prod' => ['top1' => 0, 'hit' => 0, 'cost' => 0, 'payout' => 0, 'll' => 1.0],
                'shadow' => ['top1' => 0, 'hit' => 0, 'cost' => 0, 'payout' => 0, 'll' => 1.0], 'strat' => $strat];
    }

    /** 28日 × 10R。的中特化は的中 5→6/10・回収率 75%→80%。他は同じ */
    private function days(int $tk_pay_s = 800): array
    {
        $days = [];
        $d0 = new DateTime(SHADOW_BLEND_PERIOD[0]);
        for ($d = 0; $d < 28; $d++) {
            $cmp = [];
            for ($i = 0; $i < 10; $i++) {
                $hit = $pay = [];
                foreach (SHADOW_COMPARE_STRATEGIES as $t) { $hit[$t] = [$i < 5 ? 1 : 0, $i < 5 ? 1 : 0]; $pay[$t] = [750, 750]; }
                $hit['的中特化'] = [$i < 5 ? 1 : 0, $i < 6 ? 1 : 0];
                $pay['的中特化'] = [750, $tk_pay_s];
                $cmp[] = $this->cmpRow($hit, $pay);
            }
            $days[(clone $d0)->modify("+$d day")->format('Y-m-d')] = ['settled' => 10, 'cmp' => $cmp];
        }
        return $days;
    }

    public function test_judge_conditions(): void
    {
        $j = shadow_blend_judge_core($this->days(), 300);
        $this->assertCount(28, $j['days_used']);
        $this->assertSame(280, $j['races']);
        $this->assertEqualsWithDelta(10.0, $j['metrics']['hit.的中特化']['point'], 1e-9);
        $this->assertEqualsWithDelta(5.0, $j['metrics']['roi.的中特化']['point'], 1e-9);
        $this->assertTrue($j['pass']['的中特化']);
        $this->assertFalse($j['pass']['バランス'], '回収率の差 0pt は +2pt に届かない');
        $this->assertSame($j, shadow_blend_judge_core($this->days(), 300), '種を固定しているので同じ区間');

        // 回収率の差 +2pt ちょうどは満たす、+1.9pt は満たさない
        $this->assertTrue(shadow_blend_judge_core($this->days(770), 100)['pass']['的中特化']);
        $this->assertFalse(shadow_blend_judge_core($this->days(769), 100)['pass']['的中特化']);

        // 的中率が下がれば、回収率が上がっても満たさない
        $lo = $this->days();
        foreach ($lo as &$x) foreach ($x['cmp'] as $i => &$c) $c['strat']['的中特化']['shadow']['hit'] = $i < 4 ? 1 : 0;
        unset($x, $c);
        $this->assertFalse(shadow_blend_judge_core($lo, 100)['pass']['的中特化']);

        // 欠損日の除き方は §5 と同じ
        $m = $this->days();
        $d3 = (new DateTime(SHADOW_BLEND_PERIOD[0]))->modify('+4 day')->format('Y-m-d');
        $m[$d3]['settled'] = 30;
        $this->assertArrayHasKey($d3, shadow_blend_judge_core($m, 50)['days_excluded']);
    }

    public function test_choose(): void
    {
        $jp = shadow_blend_judge_core($this->days(800), 100);
        $je = shadow_blend_judge_core($this->days(820), 100);
        $c = shadow_blend_choose($jp, $je);
        $this->assertSame(SHADOW_BLEND_EQ_MODEL, $c['的中特化'], '両方満たせば回収率の高い方');
        $this->assertNull($c['バランス']);
        $this->assertSame(SHADOW_BLEND_MODEL, shadow_blend_choose($jp, $jp)['的中特化'], '同じなら比例');
        // 的中特化とバランスの両方が満たしても、バランスは今のまま
        $both = $jp;
        $both['pass']['バランス'] = true;
        $c2 = shadow_blend_choose($both, $both);
        $this->assertSame(SHADOW_BLEND_MODEL, $c2['的中特化']);
        $this->assertNull($c2['バランス']);
        $none = $jp;
        $none['pass']['的中特化'] = false;
        $none['pass']['バランス'] = true;
        $this->assertSame(SHADOW_BLEND_MODEL, shadow_blend_choose($none, $none)['バランス']);
    }

    public function test_period_and_constants_are_fixed(): void
    {
        $this->assertSame(['2026-12-28', '2027-01-24'], SHADOW_BLEND_PERIOD, '§6 追記2 でずらした期間(28日)');
        $this->assertSame(20261221, SHADOW_BLEND_SEED);
        $this->assertSame(['的中特化' => 10, 'バランス' => 10, '一撃重視' => 6, '絞り込み' => 2], SHADOW_BLEND_POINTS);
        $this->assertSame([0.10618605598164292, 1.0455165553065213], SHADOW_BLEND_WEIGHTS);
        $this->assertSame([0.0, -2.0, 2.0, -5.0], [SHADOW_BLEND_HIT_MIN, SHADOW_BLEND_HIT_LO_MIN, SHADOW_BLEND_ROI_MIN, SHADOW_BLEND_ROI_LO_MIN]);
        // §5 の判定(v3w_cal_a)の定数は変えていない
        $this->assertSame([['2026-12-06', '2026-12-19'], ['2026-12-20', '2027-01-02']], SHADOW_JUDGE_PERIODS);
        $this->assertSame(-2.0, SHADOW_JUDGE_ROI_MIN);
    }

    public function test_not_used_by_production(): void
    {
        $root = dirname(__DIR__);
        $allowed = ['shadow_blend_lib.php', 'shadow_status.php', 'admin.php', 'admin_views.php', 'admin_status_lib.php', 'api_predict.php'];
        foreach (glob($root . '/*.{php,js,html}', GLOB_BRACE) as $p) {
            if (in_array(basename($p), $allowed, true)) continue;
            $this->assertStringNotContainsString('shadow_blend', file_get_contents($p), basename($p));
        }
        // api_predict.php: 本番の保存の後の $save_shadow の中だけで、失敗は握りつぶす
        $api = file_get_contents($root . '/api_predict.php');
        $pos = strpos($api, 'shadow_blend_build(');
        $this->assertNotFalse($pos);
        $this->assertGreaterThan(strpos($api, '$save_shadow = function'), $pos);
        $this->assertLessThan(strpos($api, "} catch (Throwable \$e) { /* 影運用の失敗は本番に影響させない */ }"), $pos);
        $this->assertStringNotContainsString('shadow_blend', file_get_contents($root . '/generate_strategies.php'));
    }

    public function test_view_renders(): void
    {
        $j = ['from' => SHADOW_BLEND_PERIOD[0], 'to' => SHADOW_BLEND_PERIOD[1], 'final' => false, 'model' => SHADOW_BLEND_MODEL, 'n_days' => 28, 'started' => true]
           + shadow_blend_judge_core($this->days(), 50);
        $this->assertSame('', av_view_shadow_blend(['j' => $j, 'je' => $j, 'choice' => shadow_blend_choose($j, $j)]), '期間の途中の結果は渡されても出さない');
        $j['final'] = true;
        $html = av_view_shadow_blend(['j' => $j, 'je' => $j, 'choice' => shadow_blend_choose($j, $j)]);
        $this->assertStringContainsString('採用の判定', $html);
        $this->assertStringContainsString('的中特化 → ' . SHADOW_BLEND_LABELS[SHADOW_BLEND_MODEL], $html);
    }

    /** 締切ちょうど以降に作り直されていたレースを比較から外す期間(2026-12-29 に判定の前に決めた) */
    public function test_rebuilt_races_are_excluded_from_second_and_blend_periods(): void
    {
        $this->assertSame('2026-12-20', SHADOW_EXCLUDE_REBUILT_FROM);
        $this->assertLessThan(SHADOW_EXCLUDE_REBUILT_FROM, SHADOW_JUDGE_PERIODS[0][0], '1回目は判定を終えていたので外さない');
        $this->assertSame(SHADOW_EXCLUDE_REBUILT_FROM, SHADOW_JUDGE_PERIODS[1][0], '2回目から外す');
        $this->assertGreaterThanOrEqual(SHADOW_EXCLUDE_REBUILT_FROM, SHADOW_BLEND_PERIOD[0], '混ぜた確率の期間も外す');
        $lib = file_get_contents(dirname(__DIR__) . '/shadow_blend_lib.php');
        $this->assertStringContainsString('$days = shadow_judge_days($pdo, $from, $to, $model);', $lib);
        $st = file_get_contents(dirname(__DIR__) . '/shadow_status.php');
        $this->assertStringContainsString("shadow_judge(\$pdo, date('Y-m-d'), \$m, REBUILT_RACE_IDS, [SHADOW_JUDGE_PERIODS[0]])", $st);
        // 外すレースは 12-20 以降では 4R(12-20 1R・12-23 3R)
        $n = 0;
        foreach (REBUILT_RACE_IDS as $id) if ($id >= 209000) $n++;
        $this->assertSame(4, $n);
    }
}
