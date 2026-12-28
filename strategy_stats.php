<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/replay_cv_lib.php';   // 通算の成績は「現行モデルの再現成績」(成績ページと同じ数字。2026-12-29〜)

// 認証ガードなし: このエンドポイントは集計値のみを返し個人情報を含まないため意図的に公開
header('Content-Type: application/json; charset=utf-8');

$start_date = $_GET['start_date'] ?? null;
$end_date   = $_GET['end_date']   ?? null;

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
    echo json_encode(['error' => 'DB接続失敗']);
    exit;
}

$rows = array_filter(replay_cv_rows($pdo), fn($r) => (!$start_date || $r['date'] >= $start_date) && (!$end_date || $r['date'] <= $end_date));

echo json_encode([
    'start_date' => $start_date,
    'end_date'   => $end_date,
    'name'       => REPLAY_CV_NAME,
    'stats'      => perf_totals($rows),
], JSON_UNESCAPED_UNICODE);
