<?php
/**
 * request_ip_check.php — 本番でリクエスト元の IP がどの値に入るかを確かめる(2026-12-06〜。管理者・キーのみ。読み取り専用・DB を使わない)
 *
 * login.php のログイン回数制限で使う IP を、偽装できない値にするための確認用。
 * 自分のリクエストについて、サーバーが受け取った値をそのまま返す。
 *
 * GET ?api_key=xxx
 */
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_admin_or_api_key($_GET['api_key'] ?? '');

$keys = ['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_FORWARDED',
         'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST', 'HTTPS', 'SERVER_PORT', 'REQUEST_SCHEME'];
$out = [];
foreach ($keys as $k) $out[$k] = $_SERVER[$k] ?? null;
echo json_encode($out, JSON_UNESCAPED_UNICODE);
