<?php
/**
 * import_schedule.php — 公式ページの締切予定時刻の表だけを受け取って当日のレースに反映する(2026-12-12〜。schedule_sync_lib.php)。
 * 直前情報・オッズの取込み(import_beforeinfo.php / import_odds.php)は、それぞれの取込みの中で同じことをする。
 * ここは、締切を過ぎたレースのページ(結果ページ・最終レースの見直し)から表だけを読んだときに使う。
 * api_key は POST の本文で受け取る(アクセスログに残さないため)。
 *
 * POST JSON {"api_key", "mode": "apply", "date", "venue", "deadlines": {"1": "10:47", ...}, "source": "raceresult|recheck"}
 *   → {"changes": [...], "revived": [...](締切前に戻ったレース。get_pending_races.php と同じ形), "error"}
 * POST JSON {"api_key", "mode": "report", "from", "to"} → {"changes": [...], "rejected": [...]}(変更と、歯止めで取り込まなかった値の記録。読み取りのみ)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/schedule_sync_lib.php';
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

$mode = (string)($in['mode'] ?? 'apply');
if ($mode === 'report') {
    $from = (string)($in['from'] ?? ''); $to = (string)($in['to'] ?? $from);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        http_response_code(400);
        echo json_encode(['error' => 'from / to が不正']);
        exit;
    }
    echo json_encode(['changes' => schedule_sync_changes($pdo, $from, $to),
                      'rejected' => schedule_sync_rejects($pdo, $from, $to)], JSON_UNESCAPED_UNICODE);
    exit;
}

$date = (string)($in['date'] ?? '');
$venue = (string)($in['venue'] ?? '');
$source = (string)($in['source'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $venue === '' || mb_strlen($venue) > 20
    || !in_array($source, ['raceresult', 'recheck'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'date / venue / source が不正']);
    exit;
}
$res = schedule_sync_apply($pdo, $date, $venue, $in['deadlines'] ?? null, $source);
$res['revived'] = schedule_sync_revived($pdo, $res['changes']);
echo json_encode($res, JSON_UNESCAPED_UNICODE);
