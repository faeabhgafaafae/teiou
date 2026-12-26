<?php
/**
 * prefinal.php — 締切直前の直前情報の取り直し(prefinal_lib.php / prefinal_refetch.py)。
 * api_key は POST の本文で受け取る(アクセスログに残さないため)。
 *
 * POST JSON {"api_key", "mode": "targets"}                                → {"races": [...], "last_sec", "start_sec"}
 * POST JSON {"api_key", "mode": "finalized", "race_id", "reason", "note"} → {"status": "ok|already|too_late|no_race"}
 * POST JSON {"api_key", "mode": "finalized_ids", "date"}                  → {"race_ids": [...]}
 * POST JSON {"api_key", "mode": "report", "from", "to"}                   → {"rows": [...], "summary": {...}}(読み取りのみ)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜。ほかの窓口と同じ)
require_once __DIR__ . '/prefinal_lib.php';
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
$is_date = fn($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);

switch ((string)($in['mode'] ?? '')) {
    case 'targets':
        echo json_encode(['races' => prefinal_targets($pdo), 'last_sec' => PREFINAL_LAST_SEC,
                          'start_sec' => PREFINAL_START_SEC], JSON_UNESCAPED_UNICODE);
        break;
    case 'finalized':
        $reason = (string)($in['reason'] ?? '');
        if ((int)($in['race_id'] ?? 0) <= 0 || !in_array($reason, ['complete', 'cutoff'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'race_id / reason が不正']);
            break;
        }
        echo json_encode(['status' => prefinal_mark_finalized($pdo, (int)$in['race_id'], $reason, (string)($in['note'] ?? ''))]);
        break;
    case 'finalized_ids':
        if (!$is_date($in['date'] ?? null)) { http_response_code(400); echo json_encode(['error' => 'date が不正']); break; }
        echo json_encode(['race_ids' => prefinal_finalized_ids($pdo, $in['date'])]);
        break;
    case 'report':
        $from = $in['from'] ?? null; $to = $in['to'] ?? $from;
        if (!$is_date($from) || !$is_date($to)) { http_response_code(400); echo json_encode(['error' => 'from / to が不正']); break; }
        echo json_encode(prefinal_report($pdo, $from, $to), JSON_UNESCAPED_UNICODE);
        break;
    default:
        http_response_code(400);
        echo json_encode(['error' => 'mode が不正']);
}
