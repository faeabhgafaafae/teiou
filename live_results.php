<?php
/**
 * 日中の結果取り込みの API(2026-12-06〜。fetch_results_live.py から呼ぶ。中身は live_results_lib.php)。
 * api_key は POST の本文で受け取る(アクセスログに残さないため)。
 *
 * POST JSON {"api_key", "mode": ...}
 *   due     : 今取りに行くべきレース(今日・締切を過ぎた・着順がまだ無い)
 *   mark    : {"race_id", "status": not_yet|cancelled|error} 取りに行った結果を記録する
 *   import  : {"race_id", "records", "payouts", "statuses", "refund_lanes"} 取り込んで清算する
 *   report  : {"date"} その日の取り込みの記録(確かめ用。読み取りのみ)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/live_results_lib.php';

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true);
if (!$in || ($in['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}

try {
    $pdo = teiou_pdo('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'DB接続失敗']);
    exit;
}

$mode = (string)($in['mode'] ?? '');
try {
    if ($mode === 'due') {
        $races = live_results_due($pdo);
        echo json_encode(['count' => count($races), 'races' => $races], JSON_UNESCAPED_UNICODE);
    } elseif ($mode === 'mark') {
        live_results_mark($pdo, (int)($in['race_id'] ?? 0), (string)($in['status'] ?? ''));
        echo json_encode(['ok' => 1]);
    } elseif ($mode === 'import') {
        echo json_encode(live_results_import($pdo, (int)($in['race_id'] ?? 0), $in), JSON_UNESCAPED_UNICODE);
    } elseif ($mode === 'report') {
        $date = (string)($in['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new InvalidArgumentException('date');
        echo json_encode(live_results_report($pdo, $date), JSON_UNESCAPED_UNICODE);
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'mode が不正']);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => '引数が不正: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => '処理に失敗: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
