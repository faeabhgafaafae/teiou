<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/official_settlement_lib.php';   // 払戻金の取込み後に清算する(2026-12-06〜)
require_once __DIR__ . '/live_results_lib.php';          // 日中の結果取り込みとの突き合わせ(2026-12-06〜)

/**
 * 艇王 - 払戻金インポートAPI
 * download_results.py からJSONで受け取り、race_payouts に登録する
 */

header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || ($input['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}

$payouts = $input['payouts'] ?? [];
if (empty($payouts)) {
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

$stmt_race_sel = $pdo->prepare('SELECT id FROM races WHERE date = ? AND venue = ? AND race_no = ?');
$stmt_upsert   = $pdo->prepare('
    INSERT INTO race_payouts (race_id, bet_type, combo, amount, popularity)
    VALUES (?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
        amount     = VALUES(amount),
        popularity = VALUES(popularity)
');

$race_id_cache = [];
$ok        = 0;
$skip      = 0;
$first_err = null;

foreach ($payouts as $p) {
    $date    = $p['date']    ?? '';
    $venue   = $p['venue']   ?? '';
    $race_no = (int)($p['race_no'] ?? 0);
    $key     = $date . '|' . $venue . '|' . $race_no;

    if (!array_key_exists($key, $race_id_cache)) {
        $stmt_race_sel->execute([$date, $venue, $race_no]);
        $race = $stmt_race_sel->fetch();
        $race_id_cache[$key] = $race ? (int)$race['id'] : null;
    }
    $race_id = $race_id_cache[$key];

    if (!$race_id) { $skip++; continue; }

    try {
        $stmt_upsert->execute([
            $race_id,
            $p['bet_type'] ?? '',
            $p['combo']    ?? '',
            (int)($p['amount'] ?? 0),
            isset($p['popularity']) && $p['popularity'] !== null ? (int)$p['popularity'] : null,
        ]);
        $ok++;
    } catch (PDOException $e) {
        $skip++;
        if ($first_err === null) {
            $first_err = '[race_id=' . $race_id . ' bet_type=' . ($p['bet_type'] ?? '') . ' combo=' . ($p['combo'] ?? '') . '] ' . $e->getMessage();
        }
    }
}

// 日中の結果取り込み(live_results_lib.php)で入れたレースは、公式の成績ファイルの払戻金が正。
// 成績ファイルに無い組の行(日中に読んだもの)を消してから清算し直す
$keep = [];
foreach ($payouts as $p) {
    $rid = $race_id_cache[($p['date'] ?? '') . '|' . ($p['venue'] ?? '') . '|' . (int)($p['race_no'] ?? 0)] ?? null;
    if ($rid) $keep[$rid][] = ($p['bet_type'] ?? '') . '|' . ($p['combo'] ?? '');
}
$live_pruned = 0;
try { $live_pruned = live_results_prune($pdo, 'race_payouts', $keep); } catch (PDOException $e) {
    if ($first_err === null) $first_err = '[日中の取り込みの整理] ' . $e->getMessage();
}

// 清算(公式の払戻金。official_settlement_lib.php)。成績・艇の印がまだのレースは未清算のまま(取込み後に清算される)
$settle = [];
try {
    $settle = official_settle_races($pdo, array_values(array_filter($race_id_cache)));
} catch (PDOException $e) {
    $settle = ['error' => 1];
    if ($first_err === null) $first_err = '[清算] ' . $e->getMessage();
}

// 日中に取り込んだ値(着順・払戻・返還・清算)と、夜の一括取り込み後の値を比べて食い違いを live_result_log に残す
$live_check = ['checked' => 0, 'diff' => []];
try { $live_check = live_results_reconcile($pdo, array_values(array_filter($race_id_cache))); } catch (PDOException $e) {
    if ($first_err === null) $first_err = '[日中の取り込みとの比較] ' . $e->getMessage();
}
$live_check['pruned_payouts'] = $live_pruned;

echo json_encode(['ok' => $ok, 'skip' => $skip, 'first_error' => $first_err, 'settle' => $settle, 'live_check' => $live_check], JSON_UNESCAPED_UNICODE);
