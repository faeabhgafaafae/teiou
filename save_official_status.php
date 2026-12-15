<?php
/**
 * save_official_status.php — 成績ファイルの払戻表に並ぶ、その日の全レースと状態(ok / void / cancelled)を保存する(2026-12-06〜)
 * download_results.py が、ファイルの中身の確認(results_file_check.py)を通った日だけ送る。
 * 日ごとのそろい具合の確認(day_completeness_lib.php)にだけ使う。予想・買い目・清算には触らない。
 *
 * POST JSON: {"api_key":"...", "date":"YYYY-MM-DD", "races":[{"venue","race_no","status"}, ...], "pending_venues":["津", ...]}
 *            , "stopped_venues":{"場": "理由", ...}}
 *            pending_venues = 成績ファイルで結果が登録されていない場(開催中止など)
 *            stopped_venues = 成績ファイルの確認で取込みを止めた場と理由('' はファイル全体。ヘルスチェックの警告に出す)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/day_completeness_lib.php';

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true);
if (!$in || ($in['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}
$date = (string)($in['date'] ?? '');
$races = $in['races'] ?? null;
$pending = $in['pending_venues'] ?? [];
$stopped = $in['stopped_venues'] ?? [];
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($races) || !is_array($pending) || !is_array($stopped)) {
    http_response_code(400);
    echo json_encode(['error' => 'date / races が不正'], JSON_UNESCAPED_UNICODE);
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

$now = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
try {
    echo json_encode(dc_save_official($pdo, $date, $races, $now, array_values($pending), $stopped), JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
