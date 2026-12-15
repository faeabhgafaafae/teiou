<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/official_settlement_lib.php';   // 清算は公式の払戻金で(2026-12-06〜)
require_once __DIR__ . '/player_master_lib.php';
require_once __DIR__ . '/live_results_lib.php';   // 日中の結果取り込みで入れた着順の整理(2026-12-06〜)

/**
 * 艇王 - 競走成績インポートAPI
 * download_results.py からJSONで受け取ってDBに登録し、
 * strategy_results に的中・払戻を記録する。
 * 2026-12-06〜 清算は公式の払戻金(race_payouts)・返還(race_lane_status)で行う(official_settlement_lib.php)。
 * 清算時の odds_3t は使わない(清算後に上書きされ、ヘルスチェックの再実行で清算し直すと払戻が変わっていたため)。
 * 公式の払戻金・艇の印がまだ無いレースはここでは清算せず、save_lane_status.php / save_payouts.php の取込み後に清算する。
 */

header('Content-Type: application/json; charset=utf-8');

// GETパラメータではなくPOSTボディで api_key を受け取るのは、Webサーバーのアクセスログにキーを残さないため
$input = json_decode(file_get_contents('php://input'), true);
if (!$input || ($input['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}

$records = $input['records'] ?? [];
if (empty($records)) {
    echo json_encode(['ok' => 0, 'skip' => 0]);
    exit;
}

try {
    $pdo = teiou_pdo(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'DB接続失敗: ' . $e->getMessage()]);
    exit;
}

// 選手マスタに無い登録番号(新人)は成績ファイルの氏名で登録してから取り込む
// (results の外部キーで行が捨てられ、1着が新人のレースが確定にならなかった。player_master_lib.php)
$auto_registered = [];
try {
    $auto_registered = ensure_players($pdo, array_map(fn($r) => [
        'player_id' => $r['player_id'] ?? null, 'name' => $r['player_name'] ?? null,
    ], $records), 'results', $records[0]['date'] ?? null);
} catch (PDOException $e) {
    // 自動登録に失敗しても、既存選手の行は取り込む
}

// レースごとにグループ化
$race_groups = [];
foreach ($records as $r) {
    $key = $r['date'] . '|' . $r['venue'] . '|' . (int)$r['race_no'];
    $race_groups[$key][] = $r;
}

$ok        = 0;
$skip      = 0;
$first_err = null;
$settle_count = [];

$stmt_race_upsert = $pdo->prepare('
    INSERT INTO races (date, venue, race_no, wind_speed, wind_dir, wave_height)
    VALUES (?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
        wind_speed  = COALESCE(VALUES(wind_speed),  wind_speed),
        wind_dir    = COALESCE(VALUES(wind_dir),    wind_dir),
        wave_height = COALESCE(VALUES(wave_height), wave_height) -- スクレイパーがNULLを送っても既存値を上書きしない
');
$stmt_race_sel = $pdo->prepare('SELECT id FROM races WHERE date = ? AND venue = ? AND race_no = ?');

$stmt_result = $pdo->prepare('
    INSERT INTO results (race_id, player_id, lane, actual_rank, time, start_timing, course)
    VALUES (?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
        lane         = VALUES(lane),
        actual_rank  = VALUES(actual_rank),
        time         = VALUES(time),
        start_timing = VALUES(start_timing),
        course       = VALUES(course)
');

// strategies 側の任意列の有無を確認して照会SQLを動的に組み立てる。
//   stakes/stake_scheme: 傾斜配分(2026-09-09導入。両列は同時に追加される)
//   model_ref          : ハイブリッド構成の参照モデル(2026-09-23導入)
$strat_has = ['stakes' => false, 'model_ref' => false];
try { $pdo->query('SELECT stakes, stake_scheme FROM strategies LIMIT 1'); $strat_has['stakes'] = true; } catch (PDOException $e) {}
try { $pdo->query('SELECT model_ref FROM strategies LIMIT 1');            $strat_has['model_ref'] = true; } catch (PDOException $e) {}
$has_stakes    = $strat_has['stakes'];
$has_model_ref = $strat_has['model_ref'];

$sel_cols = ['id', 'strategy_type', 'combinations'];
if ($has_stakes)    { $sel_cols[] = 'stakes'; $sel_cols[] = 'stake_scheme'; }
if ($has_model_ref) { $sel_cols[] = 'model_ref'; }
$stmt_strats = $pdo->prepare('SELECT ' . implode(', ', $sel_cols) . ' FROM strategies WHERE race_id = ?');

// strategy_results の記録用メタデータ列を存在確認・追加(generate_strategies.php と同方式。
// error 1060 = カラム既存 は正常ケース)。清算時に strategies 側の値をそのまま転記する。
$add_sr_col = function(string $col) use ($pdo): bool {
    try { $pdo->exec("ALTER TABLE strategy_results ADD COLUMN {$col} VARCHAR(10) DEFAULT NULL"); return true; }
    catch (PDOException $e) { return ((int)$e->errorInfo[1] === 1060); }
};
$sr_has = [
    'stake_scheme' => $add_sr_col('stake_scheme'),
    'model_ref'    => $add_sr_col('model_ref'),
];
$ins_cols = ['strategy_id', 'race_id', 'is_hit', 'payout', 'cost'];
if ($sr_has['stake_scheme']) $ins_cols[] = 'stake_scheme';
if ($sr_has['model_ref'])    $ins_cols[] = 'model_ref';
$ins_upd = [];
foreach ($ins_cols as $c) {
    if ($c !== 'strategy_id' && $c !== 'race_id') $ins_upd[] = "$c = VALUES($c)";
}
$stmt_sr = $pdo->prepare(
    'INSERT INTO strategy_results (' . implode(', ', $ins_cols) . ')' .
    ' VALUES (' . implode(', ', array_fill(0, count($ins_cols), '?')) . ')' .
    ' ON DUPLICATE KEY UPDATE ' . implode(', ', $ins_upd)
);

foreach ($race_groups as $race_records) {
    $r0      = $race_records[0];
    $date    = $r0['date'];
    $venue   = $r0['venue'];
    $race_no = (int)$r0['race_no'];

    // レース upsert
    $stmt_race_upsert->execute([
        $date, $venue, $race_no,
        $r0['wind_speed']  ?? null,
        $r0['wind_dir']    ?? null,
        $r0['wave_height'] ?? null,
    ]);

    $stmt_race_sel->execute([$date, $venue, $race_no]);
    $race = $stmt_race_sel->fetch();
    if (!$race) { $skip += count($race_records); continue; }
    $race_id = (int)$race['id'];

    // 成績 upsert・着順収集
    $finish = [];
    foreach ($race_records as $r) {
        try {
            $stmt_result->execute([
                $race_id,
                (int)$r['player_id'],
                (int)$r['lane'],
                (int)$r['actual_rank'],
                $r['race_time'] ?? null,
                isset($r['start_timing']) ? (float)$r['start_timing'] : null,
                isset($r['course']) ? (int)$r['course'] : null,
            ]);
            $ok++;
        } catch (PDOException $e) {
            $skip++;
            if ($first_err === null) {
                $first_err = '[race_id=' . $race_id . ' player_id=' . (int)$r['player_id'] . '] ' . $e->getMessage();
            }
        }
        $finish[(int)$r['actual_rank']] = (int)$r['lane'];
    }

    // 日中の結果取り込みで入れたレースは成績ファイルが正。成績ファイルに無い枠の着順の行(日中に読んだもの)を消す
    try {
        live_results_prune($pdo, 'results', [$race_id => array_map(fn($r) => (string)(int)$r['lane'], $race_records)]);
    } catch (PDOException $e) {
        if ($first_err === null) $first_err = '[日中の取り込みの整理] ' . $e->getMessage();
    }

    // 1〜3着が揃っていなければ戦略照合しない
    if (!isset($finish[1], $finish[2], $finish[3])) continue;
    $winning_combo = $finish[1] . '-' . $finish[2] . '-' . $finish[3];

    // 清算(公式の払戻金。払戻金・艇の印が未取込みなら未清算のまま。official_settlement_lib.php)
    $st = official_settle_race($pdo, $race_id);
    $settle_count[$st] = ($settle_count[$st] ?? 0) + 1;
}

echo json_encode(['ok' => $ok, 'skip' => $skip, 'first_error' => $first_err, 'settle' => $settle_count,
                  'auto_registered' => $auto_registered], JSON_UNESCAPED_UNICODE);
