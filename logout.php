<?php
require_once __DIR__ . '/auth.php';

remember_forget();   // 「ログインしたままにする」のトークンも無効にする
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

json_response(['ok' => true]);
