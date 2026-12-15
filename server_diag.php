<?php
/**
 * server_diag.php — サーバーの 500 を調べるための読み取り専用の窓口(2026-12-15〜。docs/server_500_20261215.md)。
 * api_key は POST の本文で受け取る(アクセスログに残さないため)。何も書き換えない。
 *
 * POST JSON {"api_key", "mode": "env"}    → PHP の上限・MySQL の接続数と上限・DB の使用量・ディスク
 * POST JSON {"api_key", "mode": "logs", "lines": 200} → logs/http_5xx.log・php_errors.log・db_retry.log の最後の行
 * POST JSON {"api_key", "mode": "races", "date": "YYYY-MM-DD"} → その日の各レースの締切と、買い目・予想・影運用の予想を
 *           最初に保存した時刻(締切前に作れたかを数えるため)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/server_diag_lib.php';
header('Content-Type: application/json; charset=utf-8');

$in = json_decode(file_get_contents('php://input'), true);
if (!$in || ($in['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}
$t0 = microtime(true);
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    // 接続できないこと自体が手がかり(接続数の上限など)。利用者名などは返さない
    echo json_encode(['error' => 'DB接続失敗', 'sqlstate' => $e->getCode(), 'mysql_errno' => $e->errorInfo[1] ?? null,
                      'connect_sec' => round(microtime(true) - $t0, 2)], JSON_UNESCAPED_UNICODE);
    exit;
}
$connect_sec = round(microtime(true) - $t0, 3);
$mode = (string)($in['mode'] ?? '');
if ($mode === 'env') {
    echo json_encode(diag_env($pdo, DB_NAME, __DIR__) + ['connect_sec' => $connect_sec], JSON_UNESCAPED_UNICODE);
} elseif ($mode === 'logs') {
    $n = max(1, min(1000, (int)($in['lines'] ?? 200)));
    echo json_encode(['http_5xx' => diag_tail(__DIR__ . '/logs/http_5xx.log', $n),
                      'http_5xx_prev' => diag_tail(__DIR__ . '/logs/http_5xx.log.1', $n),
                      'php_errors' => diag_tail(__DIR__ . '/logs/php_errors.log', $n),
                      'db_retry' => diag_tail(__DIR__ . '/logs/db_retry.log', $n),
                      'php_error_log_ini' => ini_get('error_log') ? basename((string)ini_get('error_log')) : null],
                     JSON_UNESCAPED_UNICODE);
} elseif ($mode === 'races') {
    $date = (string)($in['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { http_response_code(400); echo json_encode(['error' => 'date が不正']); exit; }
    echo json_encode(['date' => $date, 'races' => diag_races($pdo, $date)], JSON_UNESCAPED_UNICODE);
} else {
    http_response_code(400);
    echo json_encode(['error' => 'mode が不正']);
}
