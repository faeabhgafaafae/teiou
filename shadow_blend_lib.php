<?php
/**
 * 「v3w と市場の確率を混ぜた確率で選んだ買い目」の影運用(2026-12-17 に準備。12/20 の §5 の判定のあとに始める)。
 * 根拠と採用の条件: docs/blend_odds_20261217.md(条件は影運用を始める前に固定。以後変えない)。
 *
 * 混ぜた確率: log b = w_m·log h + w_k·log q を、オッズのある組の中で正規化する。
 *   h = 本番の v3w の1着確率(predictions_v2 に保存するものと同じ)から出した Harville の3連単確率
 *   q = 1/オッズ をレース内で正規化した市場の確率(オッズは本番の買い目生成と同じ時点の odds_3t)
 *   w_m・w_k は 2026-09-09〜10-31 の確定オッズで 3連単の log loss が最小になるよう推定した値(tools/blend_odds_20261217)
 * 各戦略は、候補(オッズのある組。バランスは BALANCE_MAX_ODDS 以下・一撃重視は ICHIGEKI_MIN_ODDS 以上。本番と同じ条件)
 * から混ぜた確率の上位 k 点。賭け金は k × STAKE_UNIT を本番の配分関数(_strat_allocate)で、混ぜた確率に比例
 * (model = v3w_blend)または均等(v3w_blend_eq)に配る。
 * オッズが SHADOW_BLEND_MIN_COMBOS 通り未満のレースは作らない(保存しない。比較から外れる)。
 *
 * 本番(画面・成績・会員・買い目)には一切使わない。保存先は v3w_cal_a と同じ shadow_predictions(モデル名だけ違う)、
 * 比べ方は shadow_collect() / shadow_compare_race() をそのまま使う。§5 の判定(v3w_cal_a)には入らない。
 */
require_once __DIR__ . '/shadow_cal_lib.php';

const SHADOW_BLEND_MODEL    = 'v3w_blend';
const SHADOW_BLEND_EQ_MODEL = 'v3w_blend_eq';
const SHADOW_BLEND_LABELS   = [SHADOW_BLEND_MODEL => '混ぜた確率・比例(v3w_blend)', SHADOW_BLEND_EQ_MODEL => '混ぜた確率・均等(v3w_blend_eq)'];
// [w_model, w_market](tools/blend_odds_20261217/blend_eval.py の A。09-09〜10-31・確定オッズ・7,406R)
const SHADOW_BLEND_WEIGHTS = [0.10618605598164292, 1.0455165553065213];
// 戦略ごとの点数(docs/blend_odds_20261217.md。12-05〜12-16 の締切前オッズで、的中率が今の版以上の中で回収率が高く、
// 今の版の点数を超えないもの)
const SHADOW_BLEND_POINTS = ['的中特化' => 10, 'バランス' => 10, '一撃重視' => 6, '絞り込み' => 2];
const SHADOW_BLEND_MIN_COMBOS = 100;
// 採用の判定(docs/blend_odds_20261217.md §6。影運用を始める前に固定)
const SHADOW_BLEND_PERIOD   = ['2026-12-28', '2027-01-24'];   // 始めるのが 12-27 になったため、翌日から28日にずらした(§6 追記2)
const SHADOW_BLEND_SEED     = 20261221;   // 乱数の種は §6 で決めた値のまま(期間をずらしても変えない)
const SHADOW_BLEND_HIT_MIN    = 0.0;    // 的中率の差の点推定の下限(pt)
const SHADOW_BLEND_HIT_LO_MIN = -2.0;   // 的中率の差の 95% 区間の下端の下限(pt)
const SHADOW_BLEND_ROI_MIN    = 2.0;    // 回収率の差の点推定の下限(pt)
const SHADOW_BLEND_ROI_LO_MIN = -5.0;   // 回収率の差の 95% 区間の下端の下限(pt)

/**
 * 混ぜた3連単確率。$p = lane => v3w の1着確率、$odds_map = 'a-b-c' => オッズ。
 * @return array 'a-b-c' => 確率(オッズがあり Harville > 0 の組だけ。合計1)。組番の昇順
 */
function shadow_blend_combo_probs(array $p, array $odds_map, array $w = SHADOW_BLEND_WEIGHTS): array {
    $s = array_sum($p);
    if ($s <= 0) return [];
    $pn = [];
    foreach ($p as $l => $v) $pn[(int)$l] = (float)$v / $s;
    $inv = [];
    foreach ($odds_map as $c => $o) {
        if (!is_string($c) || !preg_match('/^([1-6])-([1-6])-([1-6])$/', $c, $m)) continue;
        if ($o === null || (float)$o <= 0) continue;
        if (!isset($pn[(int)$m[1]], $pn[(int)$m[2]], $pn[(int)$m[3]])) continue;
        $inv[$c] = 1.0 / (float)$o;
    }
    $qs = array_sum($inv);
    if ($qs <= 0) return [];
    $lb = [];
    foreach ($inv as $c => $iv) {
        [$a, $b, $cc] = array_map('intval', explode('-', $c));
        $h = _strat_harville($pn, $a, $b, $cc);
        if ($h <= 0) continue;
        $lb[$c] = $w[0] * log($h) + $w[1] * log($iv / $qs);
    }
    if (!$lb) return [];
    $mx = max($lb);
    $z = 0.0;
    foreach ($lb as $c => $v) { $lb[$c] = exp($v - $mx); $z += $lb[$c]; }
    foreach ($lb as $c => $v) $lb[$c] = $v / $z;
    ksort($lb, SORT_STRING);
    return $lb;
}

/** 混ぜた確率の高い順に、条件を満たす組を $k 点(同率は組番の昇順) */
function shadow_blend_top(array $b, array $odds_map, string $type, int $k): array {
    $cand = [];
    foreach ($b as $c => $v) {
        $o = (float)$odds_map[$c];
        if ($type === 'バランス' && $o > BALANCE_MAX_ODDS) continue;
        if ($type === '一撃重視' && $o < ICHIGEKI_MIN_ODDS) continue;
        $cand[$c] = $v;
    }
    $keys = array_keys($cand);
    usort($keys, function ($x, $y) use ($cand) {
        if ($cand[$x] != $cand[$y]) return $cand[$y] <=> $cand[$x];
        return strcmp($x, $y);
    });
    return array_slice($keys, 0, $k);
}

/**
 * 影運用の予想と4戦略の買い目(確率比例の配分)。均等配分は shadow_cal_equalize() に渡す。
 * $v3_results は PredictV3::score_race の戻り値(本番と同じ風速・波高で計算したもの)。
 * @return array|null shadow_cal_build() と同じ形。オッズが足りなければ null
 */
function shadow_blend_build(array $v3_results, array $odds_map): ?array {
    if (count($v3_results) < 3) return null;
    $base = [];
    foreach ($v3_results as $r) $base[(int)$r['lane']] = (float)$r['probability'];
    ksort($base);
    $b = shadow_blend_combo_probs($base, $odds_map);
    if (count($b) < SHADOW_BLEND_MIN_COMBOS) return null;
    // 1着確率(混ぜた3連単確率の1着ごとの和。参考の log loss・1着率に使う。判定には使わない)
    $probs = array_fill_keys(array_keys($base), 0.0);
    foreach ($b as $c => $v) $probs[(int)$c[0]] += $v;
    $lanes = shadow_rank_lanes($probs);
    $mk = function (string $type) use ($b, $odds_map): array {
        $combos = shadow_blend_top($b, $odds_map, $type, SHADOW_BLEND_POINTS[$type]);
        if (!$combos) return ['combos' => [], 'stakes' => [], 'stake_scheme' => 'prob', 'total_cost' => 0];
        $st = _strat_allocate($combos, array_map(fn($c) => $b[$c], $combos), count($combos) * STAKE_UNIT);
        return ['combos' => $combos, 'stakes' => $st, 'stake_scheme' => 'prob', 'total_cost' => array_sum($st)];
    };
    $tk = $mk('的中特化');
    $others = [];
    foreach (SHADOW_EXTRA_STRATEGIES as $t) $others[$t] = $mk($t);
    return ['base' => $base, 'probs' => $probs, 'lanes' => $lanes,
            'combos' => $tk['combos'], 'stakes' => $tk['stakes'], 'stake_scheme' => $tk['stake_scheme'],
            'total_cost' => $tk['total_cost'], 'strategies' => $others];
}

// ── 採用の判定(docs/blend_odds_20261217.md §6) ─────────────────────────

/** 日の合計(shadow_day_sums)を足して、戦略ごとの 的中率の差・回収率の差(pt。影 − 本番)を返す */
function shadow_blend_diffs(array $day_sums): array {
    $out = [];
    foreach (SHADOW_COMPARE_STRATEGIES as $t) {
        $a = ['n' => 0, 'hit_p' => 0, 'hit_s' => 0, 'cost_p' => 0, 'pay_p' => 0, 'cost_s' => 0, 'pay_s' => 0];
        foreach ($day_sums as $d) foreach ($a as $k => $_) $a[$k] += $d['strat'][$t][$k];
        $out['hit.' . $t] = $a['n'] ? ($a['hit_s'] - $a['hit_p']) / $a['n'] * 100 : null;
        $out['roi.' . $t] = ($a['cost_p'] > 0 && $a['cost_s'] > 0) ? ($a['pay_s'] / $a['cost_s'] - $a['pay_p'] / $a['cost_p']) * 100 : null;
        $out['roi_s.' . $t] = $a['cost_s'] > 0 ? $a['pay_s'] / $a['cost_s'] * 100 : null;
    }
    return $out;
}

/**
 * 判定(純粋関数)。$days は shadow_judge_core() と同じ形。欠損日の除き方・ブートストラップも §5 と同じ。
 * @return array ['days_used', 'days_excluded', 'races', 'metrics'=>[key=>['point','lo','hi']], 'pass'=>[戦略=>bool|null]]
 */
function shadow_blend_judge_core(array $days, int $boot = SHADOW_JUDGE_BOOT, int $seed = SHADOW_BLEND_SEED): array {
    ksort($days);
    $sums = []; $excluded = [];
    foreach ($days as $d => $x) {
        $n = count($x['cmp']);
        if ($n === 0 || $n * 2 < (int)$x['settled']) { $excluded[$d] = $n === 0 ? '比較できるレースなし' : "比較 {$n}R / 確定 {$x['settled']}R"; continue; }
        $sums[$d] = shadow_day_sums($x['cmp']);
    }
    $keys = [];
    foreach (SHADOW_COMPARE_STRATEGIES as $t) array_push($keys, 'hit.' . $t, 'roi.' . $t, 'roi_s.' . $t);
    $point = $sums ? shadow_blend_diffs(array_values($sums)) : array_fill_keys($keys, null);
    $metrics = [];
    foreach ($keys as $k) $metrics[$k] = ['point' => $point[$k], 'lo' => null, 'hi' => null];
    if ($sums) {
        $vals = array_fill_keys($keys, []);
        $list = array_values($sums);
        $nd = count($list);
        mt_srand($seed);
        for ($i = 0; $i < $boot; $i++) {
            $pick = [];
            for ($j = 0; $j < $nd; $j++) $pick[] = $list[mt_rand(0, $nd - 1)];
            foreach (shadow_blend_diffs($pick) as $k => $v) if ($v !== null) $vals[$k][] = $v;
        }
        mt_srand();
        foreach ($keys as $k) {
            $v = $vals[$k];
            if (!$v) continue;
            sort($v);
            $m = count($v);
            $metrics[$k]['lo'] = $v[(int)floor(0.025 * ($m - 1))];
            $metrics[$k]['hi'] = $v[(int)ceil(0.975 * ($m - 1))];
        }
    }
    $pass = [];
    foreach (SHADOW_COMPARE_STRATEGIES as $t) {
        $h = $metrics['hit.' . $t]; $r = $metrics['roi.' . $t];
        if ($h['point'] === null || $h['lo'] === null || $r['point'] === null || $r['lo'] === null) { $pass[$t] = null; continue; }
        // 浮動小数の誤差で境界がずれないよう小数6桁で比べる(§5 と同じ)
        $pass[$t] = round($h['point'], 6) >= SHADOW_BLEND_HIT_MIN && round($h['lo'], 6) >= SHADOW_BLEND_HIT_LO_MIN
                 && round($r['point'], 6) >= SHADOW_BLEND_ROI_MIN && round($r['lo'], 6) >= SHADOW_BLEND_ROI_LO_MIN;
    }
    $races = 0;
    foreach ($sums as $s) $races += $s['n'];
    return ['days_used' => array_keys($sums), 'days_excluded' => $excluded, 'races' => $races, 'metrics' => $metrics, 'pass' => $pass];
}

/** 判定期間の結果。期間の最終日が $today より前なら確定(final) */
function shadow_blend_judge(PDO $pdo, string $today, string $model = SHADOW_BLEND_MODEL,
                            array $period = SHADOW_BLEND_PERIOD): array {
    [$from, $to] = $period;
    $row = ['from' => $from, 'to' => $to, 'final' => $to < $today, 'model' => $model,
            'n_days' => (int)(new DateTime($from))->diff(new DateTime($to))->days + 1];
    if ($from > $today) return $row + ['started' => false];
    $days = [];
    try {
        $by = shadow_collect($pdo, $from, $to, $model);
        foreach (shadow_settled_counts($pdo, $from, $to) as $d => $n) $days[$d] = ['settled' => $n, 'cmp' => []];
        foreach ($by as $d => $races) {
            $days[$d] = ['settled' => $days[$d]['settled'] ?? count($races), 'cmp' => array_map('shadow_compare_race', $races)];
        }
    } catch (PDOException $e) { /* テーブル未作成 */ }
    return $row + ['started' => true] + shadow_blend_judge_core($days);
}

/**
 * 戦略ごとの採用(docs §6)。$jp = 比例、$je = 均等 の shadow_blend_judge の結果。
 * 両方が条件を満たせば、その戦略の影の回収率の点推定が高い方(同じなら比例)。
 * 的中特化とバランスの両方が採用になる場合は、バランスは今のままにする(混ぜた版どうしは買い目がほぼ同じになるため)。
 * @return array 戦略 => model|null(null = 今のまま。判定できないときも null)
 */
function shadow_blend_choose(array $jp, array $je): array {
    $out = [];
    foreach (SHADOW_COMPARE_STRATEGIES as $t) {
        $mp = $jp['pass'][$t] ?? null; $me = $je['pass'][$t] ?? null;
        $rp = $jp['metrics']['roi_s.' . $t]['point'] ?? null; $re = $je['metrics']['roi_s.' . $t]['point'] ?? null;
        if ($mp && $me) $out[$t] = (float)$re > (float)$rp ? SHADOW_BLEND_EQ_MODEL : SHADOW_BLEND_MODEL;
        elseif ($mp) $out[$t] = SHADOW_BLEND_MODEL;
        elseif ($me) $out[$t] = SHADOW_BLEND_EQ_MODEL;
        else $out[$t] = null;
    }
    if ($out['的中特化'] !== null && $out['バランス'] !== null) $out['バランス'] = null;
    return $out;
}

/** 管理画面(shadow_status.php の HTML 表示)の節 */
function av_view_shadow_blend(array $bl): string {
    $out = '';
    $pct = fn($v) => $v === null ? '-' : sprintf('%+.1f', $v) . 'pt';
    $ci = fn($x) => ($x['lo'] === null || $x['hi'] === null) ? '-' : '[' . sprintf('%+.1f', $x['lo']) . ', ' . sprintf('%+.1f', $x['hi']) . ']pt';
    foreach ([SHADOW_BLEND_MODEL, SHADOW_BLEND_EQ_MODEL] as $m) {
        $rep = $bl['report'][$m] ?? null;
        if ($rep && isset($rep['total']['strategies'])) {
            $out .= av_section('混ぜた確率の影運用 ' . SHADOW_BLEND_LABELS[$m] . '(期間合計 ' . $rep['from'] . '〜' . $rep['to'] . ')',
                '開始: ' . ($rep['started_at'] ?? '未開始') . '。docs/blend_odds_20261217.md。本番の買い目・成績には使わない。',
                av_table(AV_SHADOW_STRAT_COLS, av_shadow_strat_rows($rep['total']['strategies'], null)));
        }
        $j = $bl['judge'][$m] ?? null;
        if ($j && !empty($j['started'])) {
            $rows = [];
            foreach (SHADOW_COMPARE_STRATEGIES as $t) {
                $h = $j['metrics']['hit.' . $t]; $r = $j['metrics']['roi.' . $t];
                $p = $j['pass'][$t];
                $rows[] = [av_e($t), $pct($h['point']), $ci($h), $pct($r['point']), $ci($r), $p === null ? '-' : ($p ? '満たす' : '満たさない')];
            }
            $out .= av_section('採用の判定 ' . SHADOW_BLEND_LABELS[$m] . ' ' . $j['from'] . '〜' . $j['to'] . ($j['final'] ? '(期間終了)' : '(途中経過)')
                . ' 使った日 ' . count($j['days_used']) . '/' . $j['n_days'] . '日・' . number_format($j['races']) . 'R',
                '条件(戦略ごと): 的中率の差の点推定 ≥ ' . sprintf('%+.1f', SHADOW_BLEND_HIT_MIN) . 'pt かつ 95%区間の下端 ≥ ' . sprintf('%+.1f', SHADOW_BLEND_HIT_LO_MIN)
                . 'pt、回収率の差の点推定 ≥ ' . sprintf('%+.1f', SHADOW_BLEND_ROI_MIN) . 'pt かつ 95%区間の下端 ≥ ' . sprintf('%+.1f', SHADOW_BLEND_ROI_LO_MIN) . 'pt。',
                av_table([['戦略', 'l'], ['的中率の差'], ['95%区間'], ['回収率の差'], ['95%区間'], ['判定']], $rows));
        }
    }
    if (!empty($bl['choice'])) {
        $parts = [];
        foreach ($bl['choice'] as $t => $m) $parts[] = $t . ' → ' . ($m === null ? '今のまま' : SHADOW_BLEND_LABELS[$m]);
        $out .= '<p class="av-desc"><b>' . av_e(($bl['final'] ? '' : '(途中経過・参考)') . '採用: ' . implode(' / ', $parts)) . '</b></p>';
    }
    return $out;
}
