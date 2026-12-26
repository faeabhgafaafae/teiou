<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/generate_strategies.php';
require_once __DIR__ . '/prediction_guard_lib.php';
require_once __DIR__ . '/predict_v3_lib.php';
require_once __DIR__ . '/model_switch.php';
require_once __DIR__ . '/v3w_cal_lib.php';   // 較正済み v3w(本番の3戦略。2026-12-28〜)

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$date    = $_GET['date']    ?? date('Y-m-d');
$venue   = $_GET['venue']   ?? '';
$race_no = (int)($_GET['race_no'] ?? 0);

if (!$venue || !$race_no) {
    http_response_code(400);
    echo json_encode(['error' => 'venue と race_no は必須です']);
    exit;
}

try {
    $pdo = teiou_pdo(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'DB接続失敗']);
    exit;
}

$stmt = $pdo->prepare("
    SELECT id, wind_speed, wind_dir, wave_height, weather, temperature, water_temperature
    FROM races
    WHERE date=? AND venue=? AND race_no=?
    LIMIT 1
");
$stmt->execute([$date, $venue, $race_no]);
$race = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$race) {
    echo json_encode(['error' => 'レースが見つかりません']);
    exit;
}

$race_id = $race['id'];

$stmt = $pdo->prepare("
    SELECT e.id, e.lane, e.player_id, e.exhibit_time, e.start_timing, e.motor_2rate, e.odds,
           e.adjust_weight, e.tilt, e.propeller_mark, e.parts_exchange, e.exhibit_course,
           p.name, p.grade
    FROM entries e
    JOIN players p ON e.player_id = p.id
    WHERE e.race_id = ?
    ORDER BY e.lane ASC, e.id DESC
");
$stmt->execute([$race_id]);
$all_entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

// スクレイパー再実行で同一枠に複数行が生まれるため、枠番の最新行(id DESC)だけ残す
$entries = [];
$seen_lanes = [];
foreach ($all_entries as $e) {
    if (!in_array($e['lane'], $seen_lanes)) {
        $entries[] = $e;
        $seen_lanes[] = $e['lane'];
    }
}

if (empty($entries)) {
    echo json_encode(['error' => '出走表データがありません']);
    exit;
}

$exhibit_times = array_filter(array_column($entries, 'exhibit_time'), fn($v) => $v !== null);
$exhibit_min = $exhibit_times ? min($exhibit_times) : null;
$exhibit_max = $exhibit_times ? max($exhibit_times) : null;

$scores = [];

foreach ($entries as $e) {
    $player_id = $e['player_id'];
    $lane      = $e['lane'];

    $stmt2 = $pdo->prepare("
        SELECT win_rate, fukusho_rate, race_count
        FROM player_periods
        WHERE player_id = ?
        ORDER BY year DESC, period DESC
        LIMIT 1
    ");
    $stmt2->execute([$player_id]);
    $period = $stmt2->fetch(PDO::FETCH_ASSOC);

    $win_rate_national     = (float)($period['win_rate']     ?? 0);
    $fukusho_rate_national = (float)($period['fukusho_rate'] ?? 0);
    $race_count            = $period['race_count'] ?? 0;

    // 当地・コース別成績はレース日より前のみ(prediction_guard_lib.php。先読みリーク防止)
    $local = fetch_local_stats($pdo, (int)$player_id, $venue, $date);
    $win_rate_local       = ($local['total'] > 0) ? ($local['rank1'] / $local['total'] * 100) : $win_rate_national;
    $local_win_rate_ratio = $local['total'] > 0 ? $local['rank1'] / $local['total'] : null;
    $local_2rate_ratio    = $local['total'] > 0 ? $local['rank2'] / $local['total'] : null;

    // 地元実績を重くするのは、開催場への適性が全国平均より当日の条件を反映しやすいため
    $win_rate_weighted = $win_rate_national * 0.4 + $win_rate_local * 0.6;
    $score_ability_raw = min(40, $win_rate_weighted / 10 * 40);

    $course = fetch_course_stats($pdo, (int)$player_id, (int)$lane, $date);

    // コース補正の配点は35点満点(旧20点満点から変更。2026-07シミュレーションでコース優位性が
    // 過小評価されていたことが判明したため引き上げ。他要素との合算は正規化して100点満点を維持する)
    if ($course['total'] > 0) {
        $r1_rate = $course['rank1'] / $course['total'];
        $r2_rate = $course['rank2'] / $course['total'];
        $r3_rate = $course['rank3'] / $course['total'];
        $score_course_raw = ($r1_rate * 0.6 + $r2_rate * 0.25 + $r3_rate * 0.15) * 35;
    } else {
        $course_avg = [1=>0.50, 2=>0.15, 3=>0.12, 4=>0.10, 5=>0.08, 6=>0.05];
        $score_course_raw = ($course_avg[$lane] ?? 0.08) * 35;
    }

    $score_exhibit = 0;
    if ($e['exhibit_time'] !== null && $exhibit_min !== null && $exhibit_max !== null) {
        $range = $exhibit_max - $exhibit_min;
        $score_exhibit = ($range > 0) ? (($exhibit_max - $e['exhibit_time']) / $range) * 15 : 7.5;
    }

    $score_st = 0;
    $is_flying = false;
    if ($e['start_timing'] !== null) {
        if ($e['start_timing'] < 0) {
            $is_flying = true;
        } else {
            $score_st = max(0, (0.30 - $e['start_timing']) / 0.30 * 10);
        }
    }

    $score_motor = 0;
    if ($e['motor_2rate'] !== null) {
        $score_motor = min(10, $e['motor_2rate'] / 60 * 10);
    }

    $score_today_raw = $score_exhibit + $score_st + $score_motor;

    $wind_speed  = $race['wind_speed'] ?? 0;
    $wave_height = $race['wave_height'] ?? 0;
    $weather_penalty = min(1.0, ($wind_speed / 10 + $wave_height / 30) / 2);
    if ($lane == 1) {
        $score_weather_raw = 5 - $weather_penalty * 2;
    } elseif ($lane <= 3) {
        $score_weather_raw = 3 - $weather_penalty;
    } else {
        $score_weather_raw = 2 + $weather_penalty;
    }
    $score_weather_raw = max(0, min(5, $score_weather_raw));

    // 各要素の配点(能力40+コース35+当日情報35+気象5=115点満点)を、
    // 従来通りの100点満点スケールに正規化する。
    // 内訳の合算値が100を超えるとai-predict.phpのスコア内訳バー(width:X%)が
    // はみ出すため、個々のraw値ではなく正規化後の値をpredictionsに保存・返却する。
    $raw_max = 40 + 35 + 35 + 5;
    $norm    = 100 / $raw_max;

    $score_ability = $score_ability_raw * $norm;
    $score_course  = $score_course_raw  * $norm;
    $score_today   = $score_today_raw   * $norm;
    $score_weather = $score_weather_raw * $norm;

    $score_total = $score_ability + $score_course + $score_today + $score_weather;
    if ($is_flying) $score_total -= 10;
    if ($race_count < 10) $score_total *= 0.70; // 出走数10未満は母数不足でスコアの信頼性が低い
    $score_total = max(0, $score_total);

    $scores[] = [
        'lane'              => (int)$lane,
        'player_id'         => (int)$player_id,
        'name'              => $e['name'],
        'grade'             => $e['grade'],
        'exhibit_time'      => $e['exhibit_time'],
        'start_timing'      => $e['start_timing'],
        'motor_2rate'       => $e['motor_2rate'],
        'adjust_weight'     => $e['adjust_weight'],
        'tilt'              => $e['tilt'],
        'propeller_mark'    => $e['propeller_mark'],
        'parts_exchange'    => $e['parts_exchange'],
        'exhibit_course'    => $e['exhibit_course'] !== null ? (int)$e['exhibit_course'] : null,
        'win_rate_national' => round($win_rate_national, 2),
        'win_rate_local'    => round($win_rate_local, 2),
        'score_ability'     => round($score_ability, 2),
        'score_course'      => round($score_course, 2),
        'score_today'       => round($score_today, 2),
        'score_weather'     => round($score_weather, 2),
        'score_total'       => round($score_total, 2),
        'is_flying'         => $is_flying,
        // v2シャドウ計算用（外部には返さない）
        '_v2' => [
            'lane'           => (int)$lane,
            'player_id'      => (int)$player_id,
            'exhibit_time'   => $e['exhibit_time'] !== null ? (float)$e['exhibit_time'] : null,
            'start_timing'   => $e['start_timing'] !== null ? (float)$e['start_timing'] : null,
            'motor_2rate'    => $e['motor_2rate']  !== null ? (float)$e['motor_2rate']  : null,
            'global_win_rate'=> $win_rate_national,
            'global_2rate'   => $fukusho_rate_national,
            'local_win_rate' => $local_win_rate_ratio,
            'local_2rate'    => $local_2rate_ratio,
        ],
    ];
}

// ── v2(LR)モデルで最終順位・スコアを決定 (2026-08-27 本番昇格) ──────────────
// predicted_rank / score_total は v2 確率ベースに。
// score_ability/course/today/weather は v1 計算値をそのまま保持し、
// フロントのスコア内訳バー表示を維持する（downstream 変更不要）。
require_once __DIR__ . '/predict_v2_core.php';
$v2_inputs  = array_column($scores, '_v2');
$v2_weather = [
    'wind_speed'  => (float)($race['wind_speed']  ?? 0),
    'wave_height' => (float)($race['wave_height'] ?? 0),
    'temperature' => (float)($race['temperature'] ?? 0),
];
$v2_results = PredictV2::score_race($v2_inputs, $v2_weather);

foreach ($scores as &$s) {
    $pid = (int)$s['player_id'];
    if (isset($v2_results[$pid])) {
        $s['score_total']    = round($v2_results[$pid]['probability'] * 100, 2);
        $s['predicted_rank'] = (int)$v2_results[$pid]['predicted_rank'];
    } else {
        // v2 評価不能時: v1 score_total をそのまま保持、順位は後続ソートで決定
        $s['predicted_rank'] = 99;
    }
}
unset($s);

// v2 順位でソート（同順位の場合は枠番順）
usort($scores, function($a, $b) {
    if ($a['predicted_rank'] !== $b['predicted_rank']) {
        return $a['predicted_rank'] <=> $b['predicted_rank'];
    }
    return $a['lane'] <=> $b['lane'];
});

// ── v3w(重み付き学習)で同じレースを予測 (2026-10-01 本番化) ──────────────
// 戦略・画面表示の参照モデルは model_switch.php で切り替える。v2 / v3w とも常に両方を保存し、
// 定数を戻すだけで切り替え前に戻せるようにしている。
$v3_results = [];
$v3_inputs  = [];
try {
    $v3_inputs  = build_v3_inputs($pdo, $entries, $date, $venue);
    $v3_results = PredictV3::score_race(
        $v3_inputs,
        ['wind_speed' => $race['wind_speed'], 'wave_height' => $race['wave_height']]
    );
} catch (Exception $e) {
    $v3_results = []; // v3w が計算できなくても v2 の予測・戦略(フォールバック)は継続
}

// 較正済み v3w(v3w_cal_lib.php。2026-12-28 のレースから本番の的中特化・バランス・絞り込みの買い目に使う)。
// 係数は「風速・波高を学習時の中央値に固定した v3w」の確率で推定したため、同じ条件で計算する。
// 本番の買い目と影運用は、ここで1回だけ計算したものから作る(同じ入力・同じ確率)。
$cal_v3    = [];
$cal_model = null;
if ($v3_inputs) {
    try {
        $cal_v3    = PredictV3::score_race($v3_inputs, V3W_CAL_WEATHER);
        $cal_model = v3w_cal_model_data($cal_v3);
    } catch (Throwable $e) {
        $cal_v3 = []; $cal_model = null;   // 作れなければ買い目は v3w で作る(STRATEGY_MODEL_SUBSTITUTE)
    }
}
$strategy_given = $cal_model !== null ? [V3W_CAL_MODEL => $cal_model] : [];

// 影運用(2026-12-05〜。shadow_cal_lib.php)。本番の表示・応答には使わず、shadow_predictions に別モデル名で保存するだけ。
// 本番の買い目を保存した後に呼ぶ(同じオッズ・同じタイミング)。
$save_shadow = function () use ($pdo, $race_id, $cal_v3, $v3_results, $date) {
    if (!$cal_v3 && !$v3_results) return;
    try {
        require_once __DIR__ . '/shadow_cal_lib.php';
        $odds_map = [];
        $os = $pdo->prepare('SELECT combo, odds FROM odds_3t WHERE race_id = ?');
        $os->execute([(int)$race_id]);
        foreach ($os->fetchAll(PDO::FETCH_ASSOC) as $o) $odds_map[$o['combo']] = (float)$o['odds'];
        $sh = $cal_v3 ? shadow_cal_build($cal_v3, $odds_map, $date) : null;   // 本番の買い目と同じ較正済み v3w の結果から
        if ($sh) {
            shadow_persist($pdo, (int)$race_id, $sh);
            // 均等配分案(買い目は同じ、賭け金だけ各点に均等。docs §5 追記2)
            shadow_persist($pdo, (int)$race_id, shadow_cal_equalize($sh), SHADOW_CAL_EQ_MODEL);
        }
        // 混ぜた確率(v3w × 市場)で選んだ買い目(docs/blend_odds_20261217.md)。本番の v3w の確率と、本番と同じ時点のオッズで作る
        require_once __DIR__ . '/shadow_blend_lib.php';
        $bl = $v3_results ? shadow_blend_build($v3_results, $odds_map) : null;
        if ($bl) {
            shadow_persist($pdo, (int)$race_id, $bl, SHADOW_BLEND_MODEL);
            shadow_persist($pdo, (int)$race_id, shadow_cal_equalize($bl), SHADOW_BLEND_EQ_MODEL);
        }
    } catch (Throwable $e) { /* 影運用の失敗は本番に影響させない */ }
};

// 予測結果をDBに保存し、戦略買い目を自動生成する。
// 結果確定済みレースは保存も買い目再生成もしない(prediction_guard_lib.php)。
// 翌日バッチや過去レース閲覧での再実行が、レース前に記録した予測・買い目・清算を
// 上書きしないため。表示はレース前に保存された予測に揃える。
if (persist_predictions($pdo, (int)$race_id, $scores)) {
    try {
        persist_v3_predictions($pdo, (int)$race_id, $v3_results);
    } catch (Exception $e) {
        // predictions_v2 保存失敗時は戦略が v2 にフォールバックする(model_ref='v2' で記録される)
    }
    try {
        generate_and_save_strategies($pdo, (int)$race_id, $strategy_given);
    } catch (Exception $e) {
        // strategies テーブル未作成時など非致命的エラーは無視
    }
    $save_shadow();
    $display_model = 'v2';
    $display       = [];
    if (PREDICTION_DISPLAY_MODEL === 'v3w' && $date >= V3W_PREDICTIONS_FROM && count($v3_results) === count($scores)) {
        $display_model = 'v3w';
        foreach ($v3_results as $pid => $r) {
            $display[(int)$pid] = [
                'predicted_rank' => (int)$r['predicted_rank'],
                'score_total'    => round($r['probability'] * 100, 2),
            ];
        }
    }
} else {
    // 締切後で v2 予測が保存済み(凍結)の未確定レース: v3w 予測・買い目が欠けていればここで補完する
    // (どちらも締切前に保存済みなら各関数が何もしない。結果確定済みなら何もしない)
    if (!race_is_settled($pdo, (int)$race_id)) {
        try { persist_v3_predictions($pdo, (int)$race_id, $v3_results); } catch (Exception $e) {}
        try { generate_and_save_strategies($pdo, (int)$race_id, $strategy_given); } catch (Exception $e) {}
        $save_shadow();
    }
    $scores  = overlay_stored_predictions($scores, fetch_stored_predictions($pdo, (int)$race_id));
    $display = load_display_predictions($pdo, (int)$race_id, $date, $display_model);
}
// 予測順位・スコア(=1着確率×100)を表示モデルの値にする(v2 のときは $display が空で何もしない)
$scores = apply_display_ranks($scores, $display);

// このAPIは直前情報(exhibit_time等)を無料機能(直前情報タブ・出走表フォールバック等)が
// 参照するため誰でも呼び出せる状態を維持しつつ、公開範囲(plan_access.php)に従って出力時に除く:
// 予測順位(predicted_rank)は全員に返し、予測確率(score_total)は Standard 以上のみ。
// 旧 v1 のスコア内訳(score_ability 等)は誰にも返さない(2026-11-07〜。予想の根拠は get_prediction.php の factors)。
// DBへの保存・戦略生成は呼び出し元のプランに関わらず常に行う(データを最新に保つため)。
require_once __DIR__ . '/plan_access.php';
$user   = current_user();
$isPaid = plan_can_view_details($user);

$responseScores = $scores;
// v2シャドウ計算用の内部フィールドをレスポンスから除去
foreach ($responseScores as &$s) {
    unset($s['_v2'], $s['score_ability'], $s['score_course'], $s['score_today'], $s['score_weather']);
}
unset($s);

if (!$isPaid) {
    $responseScores = strip_prediction_details($responseScores);   // 予測順位だけを残す
}

echo json_encode([
    'date'        => $date,
    'venue'       => $venue,
    'race_no'     => $race_no,
    'race_id'     => $race_id,
    'entry_count' => count($entries),
    'model'       => $display_model,
    'ai_locked'   => !$isPaid,
    'weather'     => [
        'wind_speed'        => $race['wind_speed'],
        'wind_dir'          => $race['wind_dir'],
        'wave_height'       => $race['wave_height'],
        'weather'           => $race['weather'],
        'temperature'       => $race['temperature'],
        'water_temperature' => $race['water_temperature'],
    ],
    'predictions' => $responseScores,
], JSON_UNESCAPED_UNICODE);
