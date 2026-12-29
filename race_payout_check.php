<?php
/**
 * レース画面の払戻(strategy_detail.php と同じ処理)と、清算(strategy_results)の突き合わせ(読み取り専用。2026-12-29〜)。
 *   ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD(31日まで)
 * 締切前に作られ清算済みの買い目について、的中・払戻・賭け金が同じかを見る。差があれば diffs に出す。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_retry.php';
require_once __DIR__ . '/strategy_detail_lib.php';

require_admin_or_api_key($_GET['api_key'] ?? '');
$from = $_GET['from'] ?? '';
$to   = $_GET['to'] ?? '';
$re = '/^\d{4}-\d{2}-\d{2}$/';
if (!is_string($from) || !is_string($to) || !preg_match($re, $from) || !preg_match($re, $to)
    || strtotime($to) < strtotime($from) || strtotime($to) - strtotime($from) > 31 * 86400) {
    json_response(['error' => 'from / to は YYYY-MM-DD(31日まで)で指定してください'], 400);
}
set_time_limit(180);
$pdo = teiou_pdo('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
json_response(race_payout_check($pdo, $from, $to));
