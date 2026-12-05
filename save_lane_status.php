<?php
/**
 * save_lane_status.php — 艇の印(欠場 K0/K1・フライング F・出遅れ L0/L1・失格 S0〜S2 など)を race_lane_status に保存する(2026-12-06〜)。
 * download_results.py が成績ファイル(mbrace の K ファイル)の、着順が数字でない行から送る。
 * 影運用の比較で、3連単の返還(K・F・L の艇を含む組)を公式の扱いに合わせるため(docs/shadow_v3w_cal_20261205.md §5 追記3)。
 * 清算(strategy_results)には触らない。
 *
 * POST JSON: {"api_key":"...", "date":"YYYY-MM-DD", "statuses":[{"date","venue","race_no","lane","player_id","code"}, ...]}
 * 0件の日も lane_status_days に「取り込み済み」と記録する(印が無い = 返還なし、と区別するため)。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lane_status_lib.php';

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true);
if (!$in || ($in['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}
$date = (string)($in['date'] ?? '');
$statuses = $in['statuses'] ?? [];
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($statuses)) {
    http_response_code(400);
    echo json_encode(['error' => 'date / statuses が不正'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'DB接続失敗']);
    exit;
}

echo json_encode(lane_status_save($pdo, $date, $statuses), JSON_UNESCAPED_UNICODE);
