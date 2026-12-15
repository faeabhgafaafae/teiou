<?php
/**
 * scrape_blocks.php — 公式サイトの 403 で止まった回の記録(scrape_blocks_lib.php / scrape_block_report.py)。
 * api_key は POST の本文で受け取る(アクセスログに残さないため)。
 *
 * POST JSON {"api_key", "mode": "add", "kind": "blocked|recovered|skipped", "job", "attempt": 1|2, "run_id", "region"} → {"ok": true}
 * POST JSON {"api_key", "mode": "summary", "date"} → 1日のまとめ(読み取りのみ)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/scrape_blocks_lib.php';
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
if ($mode === 'add') {
    $err = scrape_blocks_add($pdo, $in);
    if ($err !== null) { http_response_code(400); echo json_encode(['error' => $err], JSON_UNESCAPED_UNICODE); exit; }
    echo json_encode(['ok' => true]);
} elseif ($mode === 'summary') {
    $date = (string)($in['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { http_response_code(400); echo json_encode(['error' => 'date が不正']); exit; }
    echo json_encode(scrape_blocks_summary($pdo, $date), JSON_UNESCAPED_UNICODE);
} else {
    http_response_code(400);
    echo json_encode(['error' => 'mode が不正']);
}
