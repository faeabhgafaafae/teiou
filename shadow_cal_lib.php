<?php
/**
 * 較正済み v3w(比較実験の案A)の影運用(2026-12-05〜)。
 * 設計と根拠: docs/predict_experiment_20261205.md(案A)/ 影運用のメモ: docs/shadow_v3w_cal_20261205.md
 *
 * 1着確率 = softmax_i( γ·log p_i + c_{枠i} )。p は v3w の1着確率(風速・波高を学習時の中央値に固定した版 =
 * 実験の「v3w(風速・波高なし)」。係数はこの確率に対して推定したため)、c_1 = 0。
 * γ・c は最終確認で使った値(09-09〜11-30 の v3w の予測で推定。tools/pred_debate_20261205/final_output.txt)。
 *
 * 本番(画面・成績・会員・買い目)には一切使わない。api_predict.php が本番の予想と同じタイミングで計算し、
 * shadow_predictions に model='v3w_cal_a' で保存するだけ。的中特化の買い目も本番と同じ関数(build_strategies、
 * 上位5艇の3連単から Harville 確率上位15点、確率比例の傾斜配分)で作り、清算は管理画面の集計時に行う。
 * 2026-12-05 夜〜: 切り替えると v3w を使う3戦略(的中特化・バランス・絞り込み)が変わるため、バランス・絞り込みも
 * 同じ関数・同じ賭け金配分で作って strat_json に保存する。一撃重視(本番は v2)も同じく作り、本番の v2 と比べる
 * (判定は docs §5 追記: 条件 a かつ回収率差の点推定 ≥ -2pt)。
 * 切り替えの判定条件(docs/shadow_v3w_cal_20261205.md §5、結果を見る前に固定)は shadow_judge() で計算する。
 * 保存の規則は本番の予測と同じ: 結果確定済みのレースには書かない / 締切後は締切前の保存を上書きしない。
 */
require_once __DIR__ . '/prediction_guard_lib.php';
require_once __DIR__ . '/generate_strategies.php';
require_once __DIR__ . '/settlement_lib.php';
require_once __DIR__ . '/lane_status_lib.php';   // 公式の払戻金での清算(§5 追記3)
require_once __DIR__ . '/v3w_cal_lib.php';       // 較正の係数と式(本番と共通)
require_once __DIR__ . '/data_quality.php';      // 締切前の判定(strategy_built_at_sql。2026-12-29〜 LAST_BUILT_FROM 以降のレースは最後に作り直した時刻)

const SHADOW_CAL_MODEL = V3W_CAL_MODEL;
// 均等配分案(2026-12-05 夜〜。docs §5 追記2): 買い目は v3w_cal_a と同じ、1レースの合計額も同じで、各点に均等に配る
const SHADOW_CAL_EQ_MODEL = 'v3w_cal_a_eq';
const SHADOW_MODEL_LABELS = [SHADOW_CAL_MODEL => '補正版 v3w(確率比例)', SHADOW_CAL_EQ_MODEL => '補正版 v3w(均等配分)'];
// 係数・式は本番と共通(v3w_cal_lib.php。2026-12-28 のレースから本番の3戦略でも使う)
const SHADOW_CAL_PARAMS = V3W_CAL_PARAMS;
// 影運用を始めた日時は shadow_predictions の最初の created_at(shadow_started_at)。docs/shadow_v3w_cal_20261205.md にも記録
// 影運用の集計の初日(この日以降のレースのうち、影と本番の両方が締切前に保存されたもの)
const SHADOW_CAL_FROM = '2026-12-05';
// 切り替えの判定 §5 の条件 c の対象(v3w を使う3戦略)
const SHADOW_STRATEGIES = ['的中特化', 'バランス', '絞り込み'];
// 影運用で作って比べる戦略。的中特化は従来の列、他は strat_json に保存。
// 一撃重視は 2026-12-05 夜〜(本番は v2 のまま。比べる相手は本番の v2。判定は §5 追記で、他の3戦略とは別)
const SHADOW_EXTRA_STRATEGIES = ['バランス', '絞り込み', '一撃重視'];
const SHADOW_COMPARE_STRATEGIES = ['的中特化', 'バランス', '絞り込み', '一撃重視'];
const SHADOW_ICHIGEKI = '一撃重視';
// 切り替えの判定(docs/shadow_v3w_cal_20261205.md §5。2026-12-05 に固定、変えない)
const SHADOW_JUDGE_PERIODS = [['2026-12-06', '2026-12-19'], ['2026-12-20', '2027-01-02']];
const SHADOW_JUDGE_BOOT    = 10000;      // 日単位ブートストラップの回数
const SHADOW_JUDGE_SEED    = 20261205;   // 乱数の種(同じデータなら同じ区間)
const SHADOW_JUDGE_ROI_MIN = -2.0;       // 回収率の差(影 − 本番)の点推定の下限(pt)

/** 較正(v3w_cal_probs と同じ。本番と共通の式) */
function shadow_cal_probs(array $p, array $params = SHADOW_CAL_PARAMS): array {
    return v3w_cal_probs($p, $params);
}

/** 確率の高い順の枠番(同率は枠番の小さい順) */
function shadow_rank_lanes(array $prob): array {
    return v3w_cal_rank_lanes($prob);
}

/**
 * v3w の結果(PredictV3::score_race の戻り値。風速・波高なしで計算したもの)から、影運用の予想と的中特化の買い目を作る。
 * @return array|null ['base'=>lane=>p, 'probs'=>lane=>p, 'lanes'=>[...], 'combos'=>[...], 'stakes'=>[...]|null,
 *                     'stake_scheme'=>, 'total_cost'=>]
 */
function shadow_cal_build(array $v3_results, array $odds_map = [], ?string $race_date = null): ?array {
    $m = v3w_cal_model_data($v3_results);   // 本番の買い目生成に渡すものと同じ
    if ($m === null) return null;
    [$base, $probs, $lanes] = [$m['base'], $m['prob_map'], $m['lanes']];
    // 本番と同じ関数・同じ規則で的中特化を作る(prob_ok は本番と同じく合計≒1 で判定)
    $all   = build_strategies($lanes, $probs, true, $odds_map, $race_date);
    $built = $all['的中特化'];
    $others = [];
    foreach (SHADOW_EXTRA_STRATEGIES as $t) {
        $b = $all[$t];
        $others[$t] = ['combos' => $b['combinations'], 'stakes' => $b['stakes'],
                       'stake_scheme' => $b['stake_scheme'], 'total_cost' => $b['total_cost']];
    }
    return [
        'base'         => $base,
        'probs'        => $probs,
        'lanes'        => $lanes,
        'combos'       => $built['combinations'],
        'stakes'       => $built['stakes'],
        'stake_scheme' => $built['stake_scheme'],
        'total_cost'   => $built['total_cost'],
        'strategies'   => $others,   // バランス・絞り込み・一撃重視(本番と同じ関数・同じ賭け金配分)
    ];
}

/**
 * 均等配分案(v3w_cal_a_eq)。買い目はそのまま、各戦略の1レースの合計額(v3w_cal_a と同じ = 本番と同じ規則の点数 × 600円)を
 * 本番の配分関数(_strat_allocate)に均等の重みを渡して100円単位で配る。stakes が null(均等100円)の戦略はそのまま。
 */
function shadow_cal_equalize(array $sh): array {
    $eq = function (array $combos, ?array $stakes, int $total): array {
        if ($stakes === null || !$combos) return [$stakes, $stakes === null ? 'flat' : 'equal', $total];
        $st = _strat_allocate($combos, array_fill(0, count($combos), 1.0), $total);
        return [$st, 'equal', array_sum($st)];
    };
    [$sh['stakes'], $sh['stake_scheme'], $sh['total_cost']] = $eq($sh['combos'], $sh['stakes'], (int)$sh['total_cost']);
    foreach ($sh['strategies'] ?? [] as $t => $b) {
        [$sh['strategies'][$t]['stakes'], $sh['strategies'][$t]['stake_scheme'], $sh['strategies'][$t]['total_cost']]
            = $eq($b['combos'], $b['stakes'], (int)$b['total_cost']);
    }
    return $sh;
}

function shadow_ensure_table(PDO $pdo): void {
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS shadow_predictions (
        race_id      INT NOT NULL,
        model        VARCHAR(20) NOT NULL,
        base_probs   TEXT NOT NULL,
        probs        TEXT NOT NULL,
        lanes        VARCHAR(40) NOT NULL,
        tokka_combos TEXT NOT NULL,
        tokka_stakes TEXT NULL,
        stake_scheme VARCHAR(10) NULL,
        total_cost   INT NOT NULL,
        created_at   DATETIME NOT NULL,
        updated_at   DATETIME NOT NULL,
        strat_json   TEXT NULL,
        PRIMARY KEY (race_id, model)
    )');
    // 12-05 13:01 に作ったテーブルには strat_json が無いので足す(MySQL / SQLite 共通の構文)
    try {
        $pdo->query('SELECT strat_json FROM shadow_predictions WHERE 1 = 0');
    } catch (PDOException $e) {
        $pdo->exec('ALTER TABLE shadow_predictions ADD COLUMN strat_json TEXT NULL');
    }
    $done[$key] = true;
}

/**
 * 影運用の予想を保存する。本番の予測と同じ規則: 結果確定済みなら保存しない / 締切後は締切前の保存を上書きしない。
 * created_at は最初の保存時刻(本番 strategies.created_at と同じく、締切前に作られたかの判定に使う)。
 * @return bool 保存したら true
 */
function shadow_persist(PDO $pdo, int $race_id, array $sh, string $model = SHADOW_CAL_MODEL, ?string $now = null): bool {
    if (race_is_settled($pdo, $race_id)) return false;
    shadow_ensure_table($pdo);
    $ex = $pdo->prepare('SELECT 1 FROM shadow_predictions WHERE race_id = ? AND model = ?');
    $ex->execute([$race_id, $model]);
    $exists = $ex->fetchColumn() !== false;
    if ($exists && race_deadline_passed($pdo, $race_id, $now)) return false;

    $now = $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $vals = [
        json_encode((object)$sh['base']), json_encode((object)$sh['probs']), json_encode($sh['lanes']),
        json_encode($sh['combos']), $sh['stakes'] !== null ? json_encode($sh['stakes']) : null,
        $sh['stake_scheme'], (int)$sh['total_cost'],
        isset($sh['strategies']) ? json_encode($sh['strategies'], JSON_UNESCAPED_UNICODE) : null,
    ];
    if ($exists) {
        $st = $pdo->prepare('UPDATE shadow_predictions SET base_probs = ?, probs = ?, lanes = ?, tokka_combos = ?,
                             tokka_stakes = ?, stake_scheme = ?, total_cost = ?, strat_json = ?, updated_at = ? WHERE race_id = ? AND model = ?');
        $st->execute(array_merge($vals, [$now, $race_id, $model]));
    } else {
        $st = $pdo->prepare('INSERT INTO shadow_predictions (race_id, model, base_probs, probs, lanes, tokka_combos,
                             tokka_stakes, stake_scheme, total_cost, strat_json, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute(array_merge([$race_id, $model], $vals, [$now, $now]));
    }
    return true;
}

// ── 集計(管理画面・shadow_status.php) ─────────────────────────────────

/**
 * 1レース分の比較(純粋関数)。
 * @param array $r ['finish'=>[1=>lane,2=>,3=>], 'win_odds'=>float|null,
 *                  'prod'=>['top_lane'=>, 'p_winner'=>, 'tokka_hit'=>, 'tokka_cost'=>, 'tokka_payout'=>],
 *                  'shadow'=>['lanes'=>[...], 'probs'=>lane=>p, 'combos'=>[...], 'stakes'=>[...]|null],
 *                  'strats'=>[type=>['prod'=>['hit'=>,'cost'=>,'payout'=>], 'shadow'=>['combos'=>,'stakes'=>]]](任意。バランス・絞り込み)]
 * @return array ['prod'=>[top1, hit, cost, payout, ll], 'shadow'=>[...],
 *                'strat'=>[type=>['prod'=>[hit, cost, payout], 'shadow'=>[...]]](的中特化 + 本番・影の両方があるバランス・絞り込み)]
 */
function shadow_compare_race(array $r): array {
    $f = $r['finish'];
    $winner = (int)$f[1];
    $combo = $f[1] . '-' . $f[2] . '-' . $f[3];
    $s = $r['shadow'];
    $p = $r['prod'];
    // 払戻(2026-12-06〜 §5 追記3): 'official'(3連単の公式払戻金)があれば、本番・影の両方を公式の払戻金・返還で計算し直す。
    // 無ければ従来どおり(本番 = 保存された清算、影 = 1着の組のオッズ。テストや古い入力用)
    $official = $r['official'] ?? null;
    $refund   = $r['refund_lanes'] ?? [];
    $settle = function (array $combos, ?array $stakes) use ($official, $refund, $combo, $r): array {
        if ($official !== null) return official_settle($combos, $stakes, $official, $refund);
        return calc_settlement($combos, $stakes, $combo, $r['win_odds']);
    };
    $prod_res = function (array $saved, ?array $combos, ?array $stakes) use ($official, $settle): array {
        if ($official === null || $combos === null) return $saved;
        $x = $settle($combos, $stakes);
        return ['hit' => $x['is_hit'], 'cost' => $x['cost'], 'payout' => $x['payout']];
    };
    $set = $settle($s['combos'], $s['stakes']);
    $ps = (float)($s['probs'][$winner] ?? $s['probs'][(string)$winner] ?? 0.0);
    $om = $r['odds'] ?? [];
    // 参考の項目(判定には使わない): 賭け金で重みをつけたオッズ・一番多く賭けた1点の割合・的中時の払戻倍率
    $side = function (array $res, ?array $combos, ?array $stakes) use ($om): array {
        return $res + ($combos !== null ? shadow_bet_profile($combos, $stakes, $om) : ['odds_num' => 0.0, 'odds_den' => 0, 'top_share' => null])
                    + ['hit_mult' => ($res['hit'] && $res['cost'] > 0) ? $res['payout'] / $res['cost'] : null];
    };
    $tk = $prod_res(['hit' => (int)$p['tokka_hit'], 'cost' => (int)$p['tokka_cost'], 'payout' => (int)$p['tokka_payout']],
                    $p['tokka_combos'] ?? null, $p['tokka_stakes'] ?? null);
    $strat = ['的中特化' => [
        'prod'   => $side($tk, $p['tokka_combos'] ?? null, $p['tokka_stakes'] ?? null),
        'shadow' => $side(['hit' => $set['is_hit'], 'cost' => $set['cost'], 'payout' => $set['payout']], $s['combos'], $s['stakes']),
    ]];
    foreach ($r['strats'] ?? [] as $t => $x) {
        $ss = $settle($x['shadow']['combos'], $x['shadow']['stakes']);
        $pr = $prod_res(['hit' => (int)$x['prod']['hit'], 'cost' => (int)$x['prod']['cost'], 'payout' => (int)$x['prod']['payout']],
                        $x['prod']['combos'] ?? null, $x['prod']['stakes'] ?? null);
        $strat[$t] = ['prod'   => $side($pr, $x['prod']['combos'] ?? null, $x['prod']['stakes'] ?? null),
                      'shadow' => $side(['hit' => $ss['is_hit'], 'cost' => $ss['cost'], 'payout' => $ss['payout']],
                                        $x['shadow']['combos'], $x['shadow']['stakes'])];
    }
    return [
        'prod' => ['top1' => (int)$p['top_lane'] === $winner ? 1 : 0, 'hit' => $tk['hit'],
                   'cost' => $tk['cost'], 'payout' => $tk['payout'],
                   'll' => -log(max((float)$p['p_winner'], 1e-12))],
        'shadow' => ['top1' => (int)$s['lanes'][0] === $winner ? 1 : 0, 'hit' => $set['is_hit'],
                     'cost' => $set['cost'], 'payout' => $set['payout'], 'll' => -log(max($ps, 1e-12))],
        'strat' => $strat,
    ];
}

/**
 * 1レース・1戦略の賭け方の参考値(判定には使わない。2026-12-06〜)。
 * odds_num / odds_den = Σ(賭け金 × オッズ) / Σ賭け金(オッズのある組だけ)、top_share = 一番多く賭けた1点 ÷ 賭け金合計。
 * stakes が null は1点100円の均等。オッズは清算と同じ odds_3t。
 */
function shadow_bet_profile(array $combos, ?array $stakes, array $odds_map): array {
    $num = 0.0; $den = 0; $sum = 0; $max = 0;
    foreach (array_values($combos) as $i => $c) {
        $st = $stakes !== null ? (int)($stakes[$i] ?? 0) : 100;
        $sum += $st;
        $max = max($max, $st);
        $o = $odds_map[$c] ?? null;
        if ($o !== null && $o > 0 && $st > 0) { $num += $st * (float)$o; $den += $st; }
    }
    return ['odds_num' => $num, 'odds_den' => $den, 'top_share' => $sum > 0 ? $max / $sum : null];
}

/** shadow_compare_race() の結果の合計 → ['races', 'top1', 'hit', 'roi', 'll'](率は %) */
function shadow_summarize(array $cmp, string $side): array {
    $n = count($cmp);
    $t = ['top1' => 0, 'hit' => 0, 'cost' => 0, 'payout' => 0, 'll' => 0.0];
    foreach ($cmp as $c) foreach ($t as $k => $_) $t[$k] += $c[$side][$k];
    return [
        'races'  => $n,
        'top1'   => $n ? round($t['top1'] / $n * 100, 1) : null,
        'hit'    => $n ? round($t['hit'] / $n * 100, 1) : null,
        'cost'   => $t['cost'],
        'payout' => $t['payout'],
        'roi'    => $t['cost'] > 0 ? round($t['payout'] / $t['cost'] * 100, 1) : null,
        'll'     => $n ? round($t['ll'] / $n, 4) : null,
    ];
}

/**
 * 戦略別(的中特化・バランス・絞り込み)の的中率・回収率。戦略ごとに、本番と影の両方があるレースだけで数える。
 * @return array type => ['races'=>, 'prod'=>['hit'=>%, 'cost'=>, 'payout'=>, 'roi'=>%], 'shadow'=>[...]]
 */
function shadow_summarize_strategies(array $cmp): array {
    $out = [];
    foreach (SHADOW_COMPARE_STRATEGIES as $type) {
        $n = 0;
        $z = ['hit' => 0, 'cost' => 0, 'payout' => 0, 'odds_num' => 0.0, 'odds_den' => 0, 'share_sum' => 0.0, 'share_n' => 0,
              'mult_sum' => 0.0, 'mult_n' => 0];
        $t = ['prod' => $z, 'shadow' => $z];
        foreach ($cmp as $c) {
            if (!isset($c['strat'][$type])) continue;
            $n++;
            foreach (['prod', 'shadow'] as $side) {
                $x = $c['strat'][$type][$side];
                foreach (['hit', 'cost', 'payout'] as $k) $t[$side][$k] += $x[$k];
                $t[$side]['odds_num'] += $x['odds_num'] ?? 0.0;
                $t[$side]['odds_den'] += $x['odds_den'] ?? 0;
                if (($x['top_share'] ?? null) !== null) { $t[$side]['share_sum'] += $x['top_share']; $t[$side]['share_n']++; }
                if (($x['hit_mult'] ?? null) !== null) { $t[$side]['mult_sum'] += $x['hit_mult']; $t[$side]['mult_n']++; }
            }
        }
        $row = ['races' => $n];
        foreach (['prod', 'shadow'] as $side) {
            $a = $t[$side];
            $row[$side] = ['hit' => $n ? round($a['hit'] / $n * 100, 1) : null, 'cost' => $a['cost'],
                           'payout' => $a['payout'],
                           'roi' => $a['cost'] > 0 ? round($a['payout'] / $a['cost'] * 100, 1) : null,
                           // 参考(判定には使わない)
                           'avg_odds'  => $a['odds_den'] > 0 ? round($a['odds_num'] / $a['odds_den'], 1) : null,
                           'top_share' => $a['share_n'] > 0 ? round($a['share_sum'] / $a['share_n'] * 100, 1) : null,
                           'hit_mult'  => $a['mult_n'] > 0 ? round($a['mult_sum'] / $a['mult_n'], 2) : null];
        }
        $out[$type] = $row;
    }
    return $out;
}

/**
 * 影運用と本番を同じレースで比べるための行を DB から集める。
 * 対象: $from〜$to のレースで、着順1〜3着が確定し、本番 v3w の予測(predictions_v2)と本番の的中特化の清算
 * (strategy_results)があり、本番の的中特化・影運用の両方が締切前に作られたもの(本番の成績と同じ基準)。
 * @return array date => [shadow_compare_race() の入力, ...]
 */
function shadow_collect(PDO $pdo, string $from, string $to, string $model = SHADOW_CAL_MODEL, ?array &$meta = null): array {
    $meta = ['no_official_payout' => [], 'lane_status_missing' => []];
    $st = $pdo->prepare("
        SELECT r.id AS race_id, r.date, sh.probs, sh.lanes, sh.tokka_combos, sh.tokka_stakes, sh.strat_json,
               sr.is_hit, sr.cost, sr.payout, s.combinations AS p_combos, s.stakes AS p_stakes
        FROM shadow_predictions sh
        JOIN races r ON r.id = sh.race_id
        JOIN strategies s ON s.race_id = r.id AND s.strategy_type = '的中特化'
        JOIN strategy_results sr ON sr.strategy_id = s.id
        WHERE sh.model = ? AND r.date BETWEEN ? AND ?
          AND " . strategy_built_at_sql('sh', 'r') . " < TIMESTAMP(r.date, r.scheduled_time)
          AND " . strategy_built_at_sql('s', 'r') . "  < TIMESTAMP(r.date, r.scheduled_time)
        ORDER BY r.date, r.id");
    $st->execute([$model, $from, $to]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $ids = array_map('intval', array_column($rows, 'race_id'));
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    $finish = [];
    $st = $pdo->prepare("SELECT race_id, lane, actual_rank FROM results WHERE race_id IN ($ph) AND actual_rank IN (1, 2, 3)");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) $finish[(int)$f['race_id']][(int)$f['actual_rank']] = (int)$f['lane'];

    $prod = [];   // race_id => lane => [rank, p]
    $st = $pdo->prepare("SELECT p.race_id, e.lane, p.predicted_rank, p.win_probability
                         FROM predictions_v2 p JOIN entries e ON e.race_id = p.race_id AND e.player_id = p.player_id
                         WHERE p.race_id IN ($ph)");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $prod[(int)$p['race_id']][(int)$p['lane']] = [(int)$p['predicted_rank'], (float)$p['win_probability']];
    }

    $odds = [];
    $st = $pdo->prepare("SELECT race_id, combo, odds FROM odds_3t WHERE race_id IN ($ph)");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) $odds[(int)$o['race_id']][$o['combo']] = $o['odds'] !== null ? (float)$o['odds'] : null;

    // 本番のバランス・絞り込み(締切前に作られ、清算済みのもの)
    $prod_st = [];
    $types = SHADOW_EXTRA_STRATEGIES;
    $tph = implode(',', array_fill(0, count($types), '?'));
    $st = $pdo->prepare("SELECT s.race_id, s.strategy_type, sr.is_hit, sr.cost, sr.payout, s.combinations, s.stakes
                         FROM strategies s JOIN strategy_results sr ON sr.strategy_id = s.id JOIN races r ON r.id = s.race_id
                         WHERE s.race_id IN ($ph) AND s.strategy_type IN ($tph)
                           AND " . strategy_built_at_sql('s', 'r') . " < TIMESTAMP(r.date, r.scheduled_time)");
    $st->execute(array_merge($ids, $types));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $prod_st[(int)$x['race_id']][$x['strategy_type']] = ['hit' => (int)$x['is_hit'], 'cost' => (int)$x['cost'], 'payout' => (int)$x['payout'],
            'combos' => json_decode((string)$x['combinations'], true) ?: [],
            'stakes' => $x['stakes'] !== null ? json_decode($x['stakes'], true) : null];
    }

    // 公式の払戻金(3連単)と返還の艇(§5 追記3)。公式の払戻が無いレースは本番・影の両方で比較から外す
    $off = official_payout_data($pdo, $ids);

    $out = [];
    foreach ($rows as $row) {
        $id = (int)$row['race_id'];
        if (empty($off['official'][$id])) {
            $f0 = $finish[$id] ?? [];
            if (isset($f0[1], $f0[2], $f0[3])) $meta['no_official_payout'][] = $id;
            continue;
        }
        if (!isset($off['days'][$row['date']])) $meta['lane_status_missing'][$row['date']] = true;
        $strats = [];
        $sj = $row['strat_json'] !== null ? json_decode($row['strat_json'], true) : null;
        foreach ($types as $t) {
            if (!isset($prod_st[$id][$t], $sj[$t]['combos'])) continue;
            $strats[$t] = ['prod' => $prod_st[$id][$t], 'shadow' => ['combos' => $sj[$t]['combos'], 'stakes' => $sj[$t]['stakes'] ?? null]];
        }
        $f  = $finish[$id] ?? [];
        if (!isset($f[1], $f[2], $f[3]) || empty($prod[$id])) continue;
        $top = null;
        foreach ($prod[$id] as $lane => [$rk, $p]) if ($rk === 1) $top = $lane;
        if ($top === null) continue;
        $out[$row['date']][] = [
            'race_id'  => $id,
            'finish'   => $f,
            'win_odds' => $odds[$id][$f[1] . '-' . $f[2] . '-' . $f[3]] ?? null,
            'odds'     => $odds[$id] ?? [],
            'official' => $off['official'][$id],
            'refund_lanes' => $off['refund'][$id] ?? [],
            'prod'     => ['top_lane' => $top, 'p_winner' => $prod[$id][$f[1]][1] ?? 0.0,
                           'tokka_hit' => (int)$row['is_hit'], 'tokka_cost' => (int)$row['cost'], 'tokka_payout' => (int)$row['payout'],
                           'tokka_combos' => json_decode((string)$row['p_combos'], true) ?: [],
                           'tokka_stakes' => $row['p_stakes'] !== null ? json_decode($row['p_stakes'], true) : null],
            'shadow'   => ['lanes' => json_decode($row['lanes'], true), 'probs' => json_decode($row['probs'], true),
                           'combos' => json_decode($row['tokka_combos'], true),
                           'stakes' => $row['tokka_stakes'] !== null ? json_decode($row['tokka_stakes'], true) : null],
            'strats'   => $strats,
        ];
    }
    return $out;
}

/**
 * 期間合計と日別の比較表のデータ。
 * @return array ['total'=>['prod'=>summary, 'shadow'=>summary], 'daily'=>[date=>['prod'=>, 'shadow'=>]], 'saved'=>[date=>保存件数]]
 */
function shadow_report(PDO $pdo, string $from, string $to, string $model = SHADOW_CAL_MODEL): array {
    $by_date = [];
    $meta = ['no_official_payout' => [], 'lane_status_missing' => []];
    try { $by_date = shadow_collect($pdo, $from, $to, $model, $meta); } catch (PDOException $e) { /* テーブル未作成 */ }
    $all = [];
    $daily = [];
    foreach ($by_date as $d => $races) {
        $cmp = array_map('shadow_compare_race', $races);
        $all = array_merge($all, $cmp);
        $daily[$d] = ['prod' => shadow_summarize($cmp, 'prod'), 'shadow' => shadow_summarize($cmp, 'shadow'),
                      'strategies' => shadow_summarize_strategies($cmp)];
    }
    $saved = shadow_saved_counts($pdo, $from, $to, $model);
    $started = null;
    try {
        $st = $pdo->prepare('SELECT MIN(created_at) FROM shadow_predictions WHERE model = ?');
        $st->execute([$model]);
        $started = $st->fetchColumn() ?: null;
    } catch (PDOException $e) {}
    return [
        'model' => $model, 'started_at' => $started, 'from' => $from, 'to' => $to,
        'total' => ['prod' => shadow_summarize($all, 'prod'), 'shadow' => shadow_summarize($all, 'shadow'),
                    'strategies' => shadow_summarize_strategies($all)],
        'daily' => $daily, 'saved' => $saved,
        // §5 追記3: 公式の3連単の払戻が無く比較から外したレース数 / 艇の印(返還)が未取込みの日
        'excluded_no_official_payout' => count($meta['no_official_payout']),
        'lane_status_missing_days' => array_keys($meta['lane_status_missing']),
    ];
}

/** 影運用の保存件数(日別。成績は含まない) */
function shadow_saved_counts(PDO $pdo, string $from, string $to, string $model = SHADOW_CAL_MODEL): array {
    $saved = [];
    // with_strategies = バランス・絞り込みも保存された行(strat_json。12-05 夜〜)。列が無い間は数えない
    foreach (["SUM(CASE WHEN sh.strat_json IS NOT NULL THEN 1 ELSE 0 END)", "0"] as $ws) {
        try {
            $st = $pdo->prepare("SELECT r.date, COUNT(*) AS n,
                                        SUM(CASE WHEN " . strategy_built_at_sql('sh', 'r') . " < TIMESTAMP(r.date, r.scheduled_time) THEN 1 ELSE 0 END) AS pre,
                                        $ws AS ws
                                 FROM shadow_predictions sh JOIN races r ON r.id = sh.race_id
                                 WHERE sh.model = ? AND r.date BETWEEN ? AND ? GROUP BY r.date ORDER BY r.date");
            $st->execute([$model, $from, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $saved[$r['date']] = ['saved' => (int)$r['n'], 'pre_deadline' => (int)$r['pre'], 'with_strategies' => (int)$r['ws']];
            }
            break;
        } catch (PDOException $e) {}
    }
    return $saved;
}

// ── 切り替えの判定(docs/shadow_v3w_cal_20261205.md §5。2026-12-05、結果を見る前に固定) ─────────

/** 1日分の合計(ブートストラップで日をまとめて計算し直すための足し算できる量) */
function shadow_day_sums(array $cmp): array {
    $s = ['n' => 0, 'll_p' => 0.0, 'll_s' => 0.0, 'top1_p' => 0, 'top1_s' => 0, 'strat' => []];
    foreach (SHADOW_COMPARE_STRATEGIES as $t) $s['strat'][$t] = ['n' => 0, 'hit_p' => 0, 'hit_s' => 0, 'cost_p' => 0, 'pay_p' => 0, 'cost_s' => 0, 'pay_s' => 0];
    foreach ($cmp as $c) {
        $s['n']++;
        $s['ll_p'] += $c['prod']['ll'];     $s['ll_s'] += $c['shadow']['ll'];
        $s['top1_p'] += $c['prod']['top1']; $s['top1_s'] += $c['shadow']['top1'];
        foreach ($c['strat'] ?? [] as $t => $x) {
            if (!isset($s['strat'][$t])) continue;
            $a = &$s['strat'][$t];
            $a['n']++;
            $a['hit_p'] += $x['prod']['hit'];    $a['hit_s'] += $x['shadow']['hit'];
            $a['cost_p'] += $x['prod']['cost'];  $a['pay_p'] += $x['prod']['payout'];
            $a['cost_s'] += $x['shadow']['cost']; $a['pay_s'] += $x['shadow']['payout'];
            unset($a);
        }
    }
    return $s;
}

/**
 * 日の合計を足し合わせ、判定に使う差(影 − 本番)を返す。
 * ll = log loss の差 / hit = 的中特化の的中率の差(pt)/ roi.<戦略> = 回収率の差(pt)。計算できないものは null
 */
function shadow_judge_diffs(array $day_sums): array {
    $n = 0; $llp = 0.0; $lls = 0.0;
    $st = [];
    foreach (SHADOW_COMPARE_STRATEGIES as $t) $st[$t] = ['n' => 0, 'hit_p' => 0, 'hit_s' => 0, 'cost_p' => 0, 'pay_p' => 0, 'cost_s' => 0, 'pay_s' => 0];
    foreach ($day_sums as $d) {
        $n += $d['n']; $llp += $d['ll_p']; $lls += $d['ll_s'];
        foreach ($st as $t => $_) foreach ($st[$t] as $k => $__) $st[$t][$k] += $d['strat'][$t][$k];
    }
    $tk = $st['的中特化'];
    $out = [
        'll'  => $n ? ($lls - $llp) / $n : null,
        'hit' => $tk['n'] ? ($tk['hit_s'] - $tk['hit_p']) / $tk['n'] * 100 : null,
    ];
    // 案の選択(§5 追記2)に使う影の回収率: 3戦略をまとめたもの・一撃重視
    $c3 = 0; $p3 = 0;
    foreach (SHADOW_STRATEGIES as $t) { $c3 += $st[$t]['cost_s']; $p3 += $st[$t]['pay_s']; }
    $out['roi3_s'] = $c3 > 0 ? $p3 / $c3 * 100 : null;
    $ci = $st[SHADOW_ICHIGEKI];
    $out['roi_s.' . SHADOW_ICHIGEKI] = $ci['cost_s'] > 0 ? $ci['pay_s'] / $ci['cost_s'] * 100 : null;
    foreach (SHADOW_COMPARE_STRATEGIES as $t) {
        $a = $st[$t];
        $out['roi.' . $t] = ($a['cost_p'] > 0 && $a['cost_s'] > 0) ? ($a['pay_s'] / $a['cost_s'] - $a['pay_p'] / $a['cost_p']) * 100 : null;
    }
    return $out;
}

/**
 * 判定(純粋関数)。$days = date => ['settled'=>その日に結果が確定したレース数, 'cmp'=>[shadow_compare_race() の結果...]]
 * 欠損日(比較できるレースが確定レースの半数未満)を除き、点推定と日単位ブートストラップの95%区間を出して §5 の条件で判定する。
 * @return array ['days_used'=>[...], 'days_excluded'=>[date=>理由], 'races'=>, 'metrics'=>[key=>['point'=>, 'lo'=>, 'hi'=>]],
 *                'conditions'=>['a'=>bool|null, 'b'=>, 'c'=>], 'met'=>bool|null(3戦略),
 *                'ichigeki_met'=>bool|null(一撃重視、§5 追記)]
 */
function shadow_judge_core(array $days, int $boot = SHADOW_JUDGE_BOOT, int $seed = SHADOW_JUDGE_SEED): array {
    ksort($days);
    $sums = []; $excluded = [];
    foreach ($days as $d => $x) {
        $n = count($x['cmp']);
        if ($n === 0 || $n * 2 < (int)$x['settled']) { $excluded[$d] = $n === 0 ? '比較できるレースなし' : "比較 {$n}R / 確定 {$x['settled']}R"; continue; }
        $sums[$d] = shadow_day_sums($x['cmp']);
    }
    $keys = array_merge(['ll', 'hit'], array_map(fn($t) => 'roi.' . $t, SHADOW_COMPARE_STRATEGIES), ['roi3_s', 'roi_s.' . SHADOW_ICHIGEKI]);
    $metrics = [];
    $point = $sums ? shadow_judge_diffs(array_values($sums)) : array_fill_keys($keys, null);
    foreach ($keys as $k) $metrics[$k] = ['point' => $point[$k], 'lo' => null, 'hi' => null];
    if ($sums) {
        $vals = array_fill_keys($keys, []);
        $list = array_values($sums);
        $nd = count($list);
        mt_srand($seed);
        for ($b = 0; $b < $boot; $b++) {
            $pick = [];
            for ($i = 0; $i < $nd; $i++) $pick[] = $list[mt_rand(0, $nd - 1)];
            foreach (shadow_judge_diffs($pick) as $k => $v) if ($v !== null) $vals[$k][] = $v;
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
    $ll = $metrics['ll']; $hit = $metrics['hit'];
    $a = $ll['point'] === null || $ll['hi'] === null ? null : ($ll['point'] < 0 && $ll['hi'] < 0);
    $b = $hit['point'] === null || $hit['lo'] === null ? null : ($hit['point'] > 0 && $hit['lo'] > 0);
    // c: 3戦略それぞれの回収率の差の点推定 ≥ -2pt(浮動小数の誤差で境界がずれないよう小数6桁で比べる)
    $c = true;
    $roi_pass = [];
    foreach (SHADOW_STRATEGIES as $t) {
        $p = $metrics['roi.' . $t]['point'];
        $roi_pass[$t] = $p === null ? null : round($p, 6) >= SHADOW_JUDGE_ROI_MIN;
        if ($roi_pass[$t] === null) $c = null;
        elseif ($c !== null && !$roi_pass[$t]) $c = false;
    }
    $met = ($a === null || $b === null || $c === null) ? null : ($a && $b && $c);
    // 一撃重視(§5 追記): 条件 a かつ 一撃重視の回収率の差(影 − 本番 v2)の点推定 ≥ -2pt。他の3戦略とは別に判定
    $pi = $metrics['roi.' . SHADOW_ICHIGEKI]['point'];
    $roi_pass[SHADOW_ICHIGEKI] = $pi === null ? null : round($pi, 6) >= SHADOW_JUDGE_ROI_MIN;
    $ichigeki_met = ($a === null || $roi_pass[SHADOW_ICHIGEKI] === null) ? null : ($a && $roi_pass[SHADOW_ICHIGEKI]);
    $races = 0;
    foreach ($sums as $s) $races += $s['n'];
    return ['days_used' => array_keys($sums), 'days_excluded' => $excluded, 'races' => $races,
            'metrics' => $metrics, 'conditions' => ['a' => $a, 'b' => $b, 'c' => $c], 'roi_pass' => $roi_pass, 'met' => $met,
            'ichigeki_met' => $ichigeki_met];
}

/** 日別の「結果が確定したレース数」(1〜3着がそろったレース。中止・不成立は入らない) */
function shadow_settled_counts(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare('SELECT r.date, COUNT(*) AS n FROM races r
                         WHERE r.date BETWEEN ? AND ?
                           AND (SELECT COUNT(DISTINCT x.actual_rank) FROM results x WHERE x.race_id = r.id AND x.actual_rank IN (1, 2, 3)) = 3
                         GROUP BY r.date');
    $st->execute([$from, $to]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['date']] = (int)$r['n'];
    return $out;
}

/**
 * §5 の判定期間ごとの結果。期間の最終日が $today より前なら確定(final)、それ以外は途中経過。
 * @return array [['from'=>, 'to'=>, 'final'=>bool, 'n_days'=>期間の日数] + shadow_judge_core(), ...]
 */
/**
 * 締切の時刻ちょうど以降に本番・影が作り直されていたレースを比較から外し始める期間(2026-12-29 に、判定の前に決めた。
 * docs/shadow_v3w_cal_20261205.md §7・docs/blend_odds_20261217.md §6 追記4)。この日以降に始まる期間(§5 の2回目 12-20〜01-02、
 * 混ぜた確率の 12-28〜01-24)は REBUILT_RACE_IDS(data_quality_rebuilt.php)のレースを外す。12-29 以降のレースは
 * 最後に作り直した時刻で締切前を判定する(strategy_built_at_sql)ので、新しく作り直されたレースは外さなくても入らない。
 * 1回目(12-06〜12-19)は決める前に判定を終えていたので外さない(外したときの値は shadow_status.php の recheck で参考に出す)。
 */
const SHADOW_EXCLUDE_REBUILT_FROM = '2026-12-20';
const SHADOW_READ_DAYS = 7;   // 判定のデータを一度に読む日数(メモリと速さのため。結果は変わらない)

/** 期間 $from〜$to の判定のもとになる日ごとの比較。$exclude のレースは比較からも確定レースの数からも外す */
function shadow_judge_days(PDO $pdo, string $from, string $to, string $model, ?array $exclude = null): array {
    $exclude = $exclude ?? ($from >= SHADOW_EXCLUDE_REBUILT_FROM ? REBUILT_RACE_IDS : []);
    $ex = array_fill_keys(array_map('intval', $exclude), true);
    $days = [];
    try {
        foreach (shadow_settled_counts($pdo, $from, $to) as $d => $n) $days[$d] = ['settled' => $n, 'cmp' => []];
        // SHADOW_READ_DAYS 日ずつ読む(2026-12-29〜。28日分のオッズをまとめて読むと、サーバーのメモリの上限 300MB を超えるおそれがある。結果は同じ)
        for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime($end . ' +1 day'))) {
            $end = min($to, date('Y-m-d', strtotime($day . ' +' . (SHADOW_READ_DAYS - 1) . ' day')));
            foreach (shadow_collect($pdo, $day, $end, $model) as $d => $races) {
                $kept = array_values(array_filter($races, fn($r) => !isset($ex[(int)$r['race_id']])));
                $settled = ($days[$d]['settled'] ?? count($races)) - (count($races) - count($kept));
                $days[$d] = ['settled' => $settled, 'cmp' => array_map('shadow_compare_race', $kept)];
            }
        }
    } catch (PDOException $e) { /* テーブル未作成 */ }
    return $days;
}

/** $exclude: 外すレース(null = SHADOW_EXCLUDE_REBUILT_FROM の決まりどおり)。$periods は確かめ用 */
function shadow_judge(PDO $pdo, string $today, string $model = SHADOW_CAL_MODEL, ?array $exclude = null,
                      array $periods = SHADOW_JUDGE_PERIODS): array {
    $out = [];
    foreach ($periods as [$from, $to]) {
        $row = ['from' => $from, 'to' => $to, 'final' => $to < $today, 'model' => $model,
                'n_days' => (int)(new DateTime($from))->diff(new DateTime($to))->days + 1];
        if ($from > $today) { $out[] = $row + ['started' => false]; continue; }
        $days = shadow_judge_days($pdo, $from, $to, $model, $exclude);
        $out[] = $row + ['started' => true, 'model' => $model] + shadow_judge_core($days);
    }
    return $out;
}

/**
 * 案の選択(docs §5 追記2)。$ja = v3w_cal_a、$je = v3w_cal_a_eq の同じ期間の shadow_judge の結果。
 * 3戦略: 条件(a・b・c)を満たした案のうち、3戦略をまとめた影の回収率の点推定が高い方(同じなら v3w_cal_a)。
 * 一撃重視: 条件(a と回収率)を満たした案のうち、一撃重視の影の回収率の点推定が高い方。
 * @return array ['three'=>model|null, 'ichigeki'=>model|null](null = 本番のまま。判定できないときも null)
 */
function shadow_judge_choose(array $ja, array $je): array {
    $pick = function (?bool $ma, ?bool $me, ?float $ra, ?float $re): ?string {
        if ($ma && $me) return (float)$re > (float)$ra ? SHADOW_CAL_EQ_MODEL : SHADOW_CAL_MODEL;
        if ($ma) return SHADOW_CAL_MODEL;
        if ($me) return SHADOW_CAL_EQ_MODEL;
        return null;
    };
    $pt = fn(array $j, string $k) => $j['metrics'][$k]['point'] ?? null;
    return [
        'three'    => $pick($ja['met'] ?? null, $je['met'] ?? null, $pt($ja, 'roi3_s'), $pt($je, 'roi3_s')),
        'ichigeki' => $pick($ja['ichigeki_met'] ?? null, $je['ichigeki_met'] ?? null,
                            $pt($ja, 'roi_s.' . SHADOW_ICHIGEKI), $pt($je, 'roi_s.' . SHADOW_ICHIGEKI)),
    ];
}
