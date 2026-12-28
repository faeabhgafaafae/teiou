<?php
require_once __DIR__ . '/auth.php';   // セッションの Cookie の設定もここ
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
header('Content-Type: application/json; charset=utf-8');
require_same_site_post();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'ログインしていません。']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$new_password = isset($input['password']) ? trim($input['password']) : '';

if (strlen($new_password) < 8) {
    http_response_code(400);
    echo json_encode(['error' => 'パスワードは8文字以上で入力してください。']);
    exit;
}

try {
    $pdo = teiou_pdo(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);

    // 「ログインしたままにする」のトークンは、ほかの端末の分もすべて無効にする(どちらかだけが終わることのないようにまとめて行う)
    remember_ensure_table($pdo);   // CREATE TABLE はトランザクションを閉じるので先に
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE users SET password = :password WHERE id = :id");
    $stmt->execute([
        ':password' => $hashed_password,
        ':id'       => $_SESSION['user_id']
    ]);
    remember_revoke_user($pdo, (int)$_SESSION['user_id']);
    $pdo->commit();
    if (remember_cookie_token() !== '') remember_set_cookie('', time() - 3600);

    echo json_encode(['success' => true, 'message' => 'パスワードを更新しました。']);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'データベースエラーが発生しました。']);
}
