<?php
/**
 * 較正済み v3w(比較実験の案A。本番では 2026-12-28 のレースから的中特化・バランス・絞り込みに使う)。
 * 設計と根拠: docs/predict_experiment_20261205.md(案A)/ 判定: docs/shadow_v3w_cal_20261205.md §5・§6
 *
 * 1着確率 = softmax_i( γ·log p_i + c_{枠i} )、c_1 = 0。
 * p は v3w の1着確率で、風速・波高を学習時の中央値に固定して計算したもの(実験の「v3w(風速・波高なし)」)。
 * 係数はこの確率に対して推定したため、本番も影運用も同じ条件で計算する(v3w_cal_base_input)。
 * γ・c は最終確認で使った値(09-09〜11-30 の v3w の予測で推定。tools/pred_debate_20261205/final_output.txt)。
 *
 * 影運用(v3w_cal_a / v3w_cal_a_eq の保存)も、ここの係数と関数を使う(本番と影で計算がずれないよう1か所にまとめた。2026-12-27)。
 */

const V3W_CAL_MODEL = 'v3w_cal_a';
// [γ, c_2, c_3, c_4, c_5, c_6](c_1 = 0)。final_output.txt「最終確認用に推定し直した較正: A [...]」
const V3W_CAL_PARAMS = [2.015070425398903, -0.5150344329540483, -0.6130634923916533,
                        -0.7405774779897007, -0.9220524009970649, -1.2855916911249037];

/** PredictV3::score_race に渡す天候(風速・波高を学習時の中央値に固定 = null) */
const V3W_CAL_WEATHER = ['wind_speed' => null, 'wave_height' => null];

/**
 * 較正。$p は lane => v3w の1着確率。欠場で6艇未満でも、いる艇だけで合計1にする。
 * @return array lane => 較正後の1着確率(枠番順)
 */
function v3w_cal_probs(array $p, array $params = V3W_CAL_PARAMS): array {
    $g = $params[0];
    $logit = [];
    foreach ($p as $lane => $v) {
        $lane = (int)$lane;
        $off  = $lane >= 2 && $lane <= 6 ? $params[$lane - 1] : 0.0;
        $logit[$lane] = $g * log(max((float)$v, 1e-12)) + $off;
    }
    if (!$logit) return [];
    $mx = max($logit);
    $s  = 0.0;
    foreach ($logit as $l => $z) { $logit[$l] = exp($z - $mx); $s += $logit[$l]; }
    $out = [];
    foreach ($logit as $l => $e) $out[$l] = $e / $s;
    ksort($out);
    return $out;
}

/** 確率の高い順の枠番(同率は枠番の小さい順) */
function v3w_cal_rank_lanes(array $prob): array {
    $lanes = array_keys($prob);
    usort($lanes, function ($a, $b) use ($prob) {
        if ($prob[$a] != $prob[$b]) return $prob[$b] <=> $prob[$a];
        return $a <=> $b;
    });
    return array_map('intval', $lanes);
}

/**
 * v3w の結果(PredictV3::score_race の戻り値。V3W_CAL_WEATHER で計算したもの)から、
 * 買い目生成(build_strategies_hybrid)に渡す形 ['lanes'=>, 'prob_map'=>, 'prob_ok'=>, 'base'=>] を作る。3艇未満は null。
 */
function v3w_cal_model_data(array $v3_results): ?array {
    if (count($v3_results) < 3) return null;
    $base = [];
    foreach ($v3_results as $r) $base[(int)$r['lane']] = (float)$r['probability'];
    ksort($base);
    $probs = v3w_cal_probs($base);
    return ['lanes' => v3w_cal_rank_lanes($probs), 'prob_map' => $probs, 'prob_ok' => true, 'base' => $base];
}
