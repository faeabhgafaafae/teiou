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
 * 保存の規則は本番の予測と同じ: 結果確定済みのレースには書かない / 締切後は締切前の保存を上書きしない。
 */
require_once __DIR__ . '/prediction_guard_lib.php';
require_once __DIR__ . '/generate_strategies.php';
require_once __DIR__ . '/settlement_lib.php';

const SHADOW_CAL_MODEL = 'v3w_cal_a';
// [γ, c_2, c_3, c_4, c_5, c_6](c_1 = 0)。final_output.txt「最終確認用に推定し直した較正: A [...]」
const SHADOW_CAL_PARAMS = [2.015070425398903, -0.5150344329540483, -0.6130634923916533,
                           -0.7405774779897007, -0.9220524009970649, -1.2855916911249037];
// 影運用を始めた日時は shadow_predictions の最初の created_at(shadow_started_at)。docs/shadow_v3w_cal_20261205.md にも記録
// 影運用の集計の初日(この日以降のレースのうち、影と本番の両方が締切前に保存されたもの)
const SHADOW_CAL_FROM = '2026-12-05';

/**
 * 較正。$p は lane => v3w の1着確率。欠場で6艇未満でも、いる艇だけで合計1にする。
 * @return array lane => 較正後の1着確率(枠番順)
 */
function shadow_cal_probs(array $p, array $params = SHADOW_CAL_PARAMS): array {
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
function shadow_rank_lanes(array $prob): array {
    $lanes = array_keys($prob);
    usort($lanes, function ($a, $b) use ($prob) {
        if ($prob[$a] != $prob[$b]) return $prob[$b] <=> $prob[$a];
        return $a <=> $b;
    });
    return array_map('intval', $lanes);
}

/**
 * v3w の結果(PredictV3::score_race の戻り値。風速・波高なしで計算したもの)から、影運用の予想と的中特化の買い目を作る。
 * @return array|null ['base'=>lane=>p, 'probs'=>lane=>p, 'lanes'=>[...], 'combos'=>[...], 'stakes'=>[...]|null,
 *                     'stake_scheme'=>, 'total_cost'=>]
 */
function shadow_cal_build(array $v3_results, array $odds_map = [], ?string $race_date = null): ?array {
    if (count($v3_results) < 3) return null;
    $base = [];
    foreach ($v3_results as $r) $base[(int)$r['lane']] = (float)$r['probability'];
    ksort($base);
    $probs = shadow_cal_probs($base);
    $lanes = shadow_rank_lanes($probs);
    // 本番と同じ関数・同じ規則で的中特化を作る(prob_ok は本番と同じく合計≒1 で判定)
    $built = build_strategies($lanes, $probs, true, $odds_map, $race_date)['的中特化'];
    return [
        'base'         => $base,
        'probs'        => $probs,
        'lanes'        => $lanes,
        'combos'       => $built['combinations'],
        'stakes'       => $built['stakes'],
        'stake_scheme' => $built['stake_scheme'],
        'total_cost'   => $built['total_cost'],
    ];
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
        PRIMARY KEY (race_id, model)
    )');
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
    ];
    if ($exists) {
        $st = $pdo->prepare('UPDATE shadow_predictions SET base_probs = ?, probs = ?, lanes = ?, tokka_combos = ?,
                             tokka_stakes = ?, stake_scheme = ?, total_cost = ?, updated_at = ? WHERE race_id = ? AND model = ?');
        $st->execute(array_merge($vals, [$now, $race_id, $model]));
    } else {
        $st = $pdo->prepare('INSERT INTO shadow_predictions (race_id, model, base_probs, probs, lanes, tokka_combos,
                             tokka_stakes, stake_scheme, total_cost, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute(array_merge([$race_id, $model], $vals, [$now, $now]));
    }
    return true;
}

// ── 集計(管理画面・shadow_status.php) ─────────────────────────────────

/**
 * 1レース分の比較(純粋関数)。
 * @param array $r ['finish'=>[1=>lane,2=>,3=>], 'win_odds'=>float|null,
 *                  'prod'=>['top_lane'=>, 'p_winner'=>, 'tokka_hit'=>, 'tokka_cost'=>, 'tokka_payout'=>],
 *                  'shadow'=>['lanes'=>[...], 'probs'=>lane=>p, 'combos'=>[...], 'stakes'=>[...]|null]]
 * @return array ['prod'=>[top1, hit, cost, payout, ll], 'shadow'=>[...]]
 */
function shadow_compare_race(array $r): array {
    $f = $r['finish'];
    $winner = (int)$f[1];
    $combo = $f[1] . '-' . $f[2] . '-' . $f[3];
    $s = $r['shadow'];
    $set = calc_settlement($s['combos'], $s['stakes'], $combo, $r['win_odds']);
    $ps = (float)($s['probs'][$winner] ?? $s['probs'][(string)$winner] ?? 0.0);
    $p = $r['prod'];
    return [
        'prod' => ['top1' => (int)$p['top_lane'] === $winner ? 1 : 0, 'hit' => (int)$p['tokka_hit'],
                   'cost' => (int)$p['tokka_cost'], 'payout' => (int)$p['tokka_payout'],
                   'll' => -log(max((float)$p['p_winner'], 1e-12))],
        'shadow' => ['top1' => (int)$s['lanes'][0] === $winner ? 1 : 0, 'hit' => $set['is_hit'],
                     'cost' => $set['cost'], 'payout' => $set['payout'], 'll' => -log(max($ps, 1e-12))],
    ];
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
 * 影運用と本番を同じレースで比べるための行を DB から集める。
 * 対象: $from〜$to のレースで、着順1〜3着が確定し、本番 v3w の予測(predictions_v2)と本番の的中特化の清算
 * (strategy_results)があり、本番の的中特化・影運用の両方が締切前に作られたもの(本番の成績と同じ基準)。
 * @return array date => [shadow_compare_race() の入力, ...]
 */
function shadow_collect(PDO $pdo, string $from, string $to, string $model = SHADOW_CAL_MODEL): array {
    $st = $pdo->prepare("
        SELECT r.id AS race_id, r.date, sh.probs, sh.lanes, sh.tokka_combos, sh.tokka_stakes,
               sr.is_hit, sr.cost, sr.payout
        FROM shadow_predictions sh
        JOIN races r ON r.id = sh.race_id
        JOIN strategies s ON s.race_id = r.id AND s.strategy_type = '的中特化'
        JOIN strategy_results sr ON sr.strategy_id = s.id
        WHERE sh.model = ? AND r.date BETWEEN ? AND ?
          AND sh.created_at <= TIMESTAMP(r.date, r.scheduled_time)
          AND s.created_at  <= TIMESTAMP(r.date, r.scheduled_time)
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

    $out = [];
    foreach ($rows as $row) {
        $id = (int)$row['race_id'];
        $f  = $finish[$id] ?? [];
        if (!isset($f[1], $f[2], $f[3]) || empty($prod[$id])) continue;
        $top = null;
        foreach ($prod[$id] as $lane => [$rk, $p]) if ($rk === 1) $top = $lane;
        if ($top === null) continue;
        $out[$row['date']][] = [
            'race_id'  => $id,
            'finish'   => $f,
            'win_odds' => $odds[$id][$f[1] . '-' . $f[2] . '-' . $f[3]] ?? null,
            'prod'     => ['top_lane' => $top, 'p_winner' => $prod[$id][$f[1]][1] ?? 0.0,
                           'tokka_hit' => (int)$row['is_hit'], 'tokka_cost' => (int)$row['cost'], 'tokka_payout' => (int)$row['payout']],
            'shadow'   => ['lanes' => json_decode($row['lanes'], true), 'probs' => json_decode($row['probs'], true),
                           'combos' => json_decode($row['tokka_combos'], true),
                           'stakes' => $row['tokka_stakes'] !== null ? json_decode($row['tokka_stakes'], true) : null],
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
    try { $by_date = shadow_collect($pdo, $from, $to, $model); } catch (PDOException $e) { /* テーブル未作成 */ }
    $all = [];
    $daily = [];
    foreach ($by_date as $d => $races) {
        $cmp = array_map('shadow_compare_race', $races);
        $all = array_merge($all, $cmp);
        $daily[$d] = ['prod' => shadow_summarize($cmp, 'prod'), 'shadow' => shadow_summarize($cmp, 'shadow')];
    }
    $saved = [];
    try {
        $st = $pdo->prepare("SELECT r.date, COUNT(*) AS n,
                                    SUM(CASE WHEN sh.created_at <= TIMESTAMP(r.date, r.scheduled_time) THEN 1 ELSE 0 END) AS pre
                             FROM shadow_predictions sh JOIN races r ON r.id = sh.race_id
                             WHERE sh.model = ? AND r.date BETWEEN ? AND ? GROUP BY r.date ORDER BY r.date");
        $st->execute([$model, $from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $saved[$r['date']] = ['saved' => (int)$r['n'], 'pre_deadline' => (int)$r['pre']];
    } catch (PDOException $e) {}
    $started = null;
    try {
        $st = $pdo->prepare('SELECT MIN(created_at) FROM shadow_predictions WHERE model = ?');
        $st->execute([$model]);
        $started = $st->fetchColumn() ?: null;
    } catch (PDOException $e) {}
    return [
        'model' => $model, 'started_at' => $started, 'from' => $from, 'to' => $to,
        'total' => ['prod' => shadow_summarize($all, 'prod'), 'shadow' => shadow_summarize($all, 'shadow')],
        'daily' => $daily, 'saved' => $saved,
    ];
}
