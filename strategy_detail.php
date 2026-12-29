<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/strategy_detail_lib.php';   // 買い目・結果・公式の払戻(応答の中身)

header('Content-Type: application/json; charset=utf-8');

$venue   = $_GET['venue']   ?? '';
$date    = $_GET['date']    ?? '';
$race_no = (int)($_GET['race_no'] ?? 0);

if (!$venue || !$date || !$race_no) {
    echo json_encode(['strategies' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

// 予想(統計モデル)由来の買い目候補の閲覧はStandard/Premium限定
$user = current_user();
$plan = $user['plan'] ?? 'free';
if (!$user || $plan === 'free') {
    json_response(['error' => 'premium_required', 'message' => '予想・買い目はStandard/Premium会員限定です'], 403);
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
    echo json_encode(['error' => 'DB接続失敗'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode(strategy_detail_payload($pdo, $venue, $date, $race_no), JSON_UNESCAPED_UNICODE);
