<?php
/**
 * ログインしたままにする(30日間)。2026-12-29〜。auth.php が読み込む。
 *  - Cookie にはランダムなトークン(256ビット)、DB の remember_tokens にはその SHA-256 だけを置く。
 *  - セッションが切れているときだけ使い、使うたびに新しいトークンに替える。期限はログインから30日で、替えても延びない。
 *  - 1つの画面から API が同時に呼ばれるため、替える前のトークンも REMEMBER_GRACE_SEC 秒だけ受け付ける(新しいトークンは渡さない)。
 *    それより後に使われたら、盗まれた疑いとして無効にする。
 *  - 日時は UTC(読み込む側のタイムゾーンの設定によらない)。
 */
const REMEMBER_COOKIE    = 'teiou_remember';
const REMEMBER_DAYS      = 30;
const REMEMBER_GRACE_SEC = 60;

function remember_hash(string $token): string { return hash('sha256', $token); }
function remember_time(int $t): string { return gmdate('Y-m-d H:i:s', $t); }

function remember_ensure_table(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS remember_tokens (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        prev_hash  CHAR(64) NULL UNIQUE,
        user_id    INT NOT NULL,
        rotated_at DATETIME NULL,
        expires_at DATETIME NOT NULL
    )');
}

/** 新しいトークンを作り、ハッシュを保存する。期限切れの行も消す */
function remember_issue(PDO $pdo, int $user_id, int $now): array {
    remember_ensure_table($pdo);
    $pdo->prepare('DELETE FROM remember_tokens WHERE expires_at <= ?')->execute([remember_time($now)]);
    $token = bin2hex(random_bytes(32));
    $expires = $now + REMEMBER_DAYS * 86400;
    $pdo->prepare('INSERT INTO remember_tokens (token_hash, user_id, expires_at) VALUES (?, ?, ?)')
        ->execute([remember_hash($token), $user_id, remember_time($expires)]);
    return ['token' => $token, 'expires' => $expires];
}

/**
 * トークンを使う。使えなければ null。
 * 返り値の token は替えた後のトークン(同時に来た2つ目以降のリクエストでは null = Cookie を変えない)
 */
function remember_consume(PDO $pdo, string $token, int $now): ?array {
    if (!preg_match('/\A[0-9a-f]{64}\z/', $token)) return null;
    $pdo->prepare('DELETE FROM remember_tokens WHERE expires_at <= ?')->execute([remember_time($now)]);
    $hash = remember_hash($token);
    $st = $pdo->prepare('SELECT t.token_hash, t.user_id, t.rotated_at, t.expires_at FROM remember_tokens t
        JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? OR t.prev_hash = ?');
    $st->execute([$hash, $hash]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $out = ['user_id' => (int)$row['user_id'], 'token' => null, 'expires' => strtotime($row['expires_at'] . ' UTC')];
    if ($row['token_hash'] !== $hash) {   // 替える前のトークン
        if (strtotime($row['rotated_at'] . ' UTC') >= $now - REMEMBER_GRACE_SEC) return $out;
        $pdo->prepare('DELETE FROM remember_tokens WHERE token_hash = ?')->execute([$row['token_hash']]);
        return null;
    }
    $new = bin2hex(random_bytes(32));
    $up = $pdo->prepare('UPDATE remember_tokens SET token_hash = ?, prev_hash = ?, rotated_at = ? WHERE token_hash = ?');
    $up->execute([remember_hash($new), $hash, remember_time($now), $hash]);
    if ($up->rowCount() === 1) {
        $out['token'] = $new;
        return $out;
    }
    // 読んだ直後に、同時に来た別のリクエストが替えた(行が残っていれば有効。ログアウトなどで消えていれば無効)
    $st = $pdo->prepare('SELECT COUNT(*) FROM remember_tokens WHERE prev_hash = ?');
    $st->execute([$hash]);
    return (int)$st->fetchColumn() === 1 ? $out : null;
}

function remember_revoke(PDO $pdo, string $token): void {
    $hash = remember_hash($token);
    $pdo->prepare('DELETE FROM remember_tokens WHERE token_hash = ? OR prev_hash = ?')->execute([$hash, $hash]);
}

function remember_revoke_user(PDO $pdo, int $user_id): void {
    $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$user_id]);
}

// ── Cookie とセッション ─────────────────────────────────

function remember_cookie_token(): string {
    $t = $_COOKIE[REMEMBER_COOKIE] ?? '';
    return is_string($t) ? $t : '';
}

function remember_set_cookie(string $token, int $expires): void {
    setcookie(REMEMBER_COOKIE, $token, ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    if ($token === '') unset($_COOKIE[REMEMBER_COOKIE]);
    else $_COOKIE[REMEMBER_COOKIE] = $token;   // 同じリクエストの中のログアウトなどが、替えた後のトークンを見るように
}

/** セッションが切れていて Cookie があるときに、ログインの状態に戻す(auth.php が呼ぶ) */
function remember_restore_session(): void {
    if (!empty($_SESSION['user_id']) || remember_cookie_token() === '' || headers_sent()) return;
    try {
        $r = remember_consume(get_db(), remember_cookie_token(), time());
    } catch (PDOException $e) {
        if (function_exists('teiou_note_error')) teiou_note_error($e);
        return;   // DB の一時的な失敗。ログインしていない扱いにし、Cookie は残して次で試す
    }
    if (!$r) {
        remember_set_cookie('', time() - 3600);
        return;
    }
    if ($r['token'] !== null) remember_set_cookie($r['token'], $r['expires']);
    session_regenerate_id(true);
    $_SESSION['user_id'] = $r['user_id'];
}

/** このブラウザのトークンを無効にして Cookie を消す(ログアウト・別のログイン・会員登録) */
function remember_forget(): void {
    $token = remember_cookie_token();
    if ($token === '') return;
    remember_set_cookie('', time() - 3600);
    try {
        remember_revoke(get_db(), $token);
    } catch (PDOException $e) {
        if (function_exists('teiou_note_error')) teiou_note_error($e);
    }
}

/** ログインに成功したとき。前のトークンは必ず無効にし、チェックがあるときだけ新しく作る */
function remember_on_login(PDO $pdo, int $user_id, bool $remember): void {
    remember_forget();
    if (!$remember) return;
    try {
        $r = remember_issue($pdo, $user_id, time());
        remember_set_cookie($r['token'], $r['expires']);
    } catch (PDOException $e) {   // 保存できなくても、ログインはできるようにする
        if (function_exists('teiou_note_error')) teiou_note_error($e);
    }
}
