<?php
/**
 * db_retry.php — DB への接続が「接続数の上限」などで断られたら、少し待って2回まで繋ぎ直す(2026-12-15〜。
 * docs/server_500_20261215.md)。
 *
 * ロリポップの MySQL は共有のサーバーで、サーバー全体の接続数の上限(max_connections 512)に、ほかの利用者も含めて
 * 何度も達している(12/15: 起動から約15時間で上限による拒否が 22万回以上)。そのとき、こちらの API は接続できずに
 * 500(DB接続失敗)を返していた。拒否は一瞬のことが多いので、0.3秒・1秒待って繋ぎ直す。
 * 繋ぎ直したときは logs/db_retry.log に1行残す(どれだけ起きているか数えるため)。
 *
 * 使い方: new PDO(...) と同じ引数で teiou_pdo(...) を呼ぶ。
 */

const TEIOU_DB_RETRY_ERRNOS   = [1040, 1203, 2002, 2003, 2006, 2013];   // 接続数の上限・接続できない・切れた
const TEIOU_DB_RETRY_WAITS_MS = [300, 1000];

/** PDOException の MySQL のエラー番号(接続の失敗は errorInfo が無いことがあるので、文からも読む) */
function teiou_pdo_errno(PDOException $e): ?int {
    $n = $e->errorInfo[1] ?? null;
    if ($n) return (int)$n;
    if (preg_match('/\[(\d{4})\]/', $e->getMessage(), $m)) return (int)$m[1];
    return is_int($e->getCode()) && $e->getCode() > 0 ? $e->getCode() : null;
}

function teiou_pdo(string $dsn, ?string $user = null, ?string $pass = null, ?array $opts = null, ?callable $factory = null,
                   ?callable $sleep = null): PDO {
    $factory = $factory ?? fn($d, $u, $p, $o) => new PDO($d, $u, $p, $o);
    $sleep = $sleep ?? fn(int $ms) => usleep($ms * 1000);
    $tries = [];
    for ($i = 0; ; $i++) {
        try {
            $pdo = $factory($dsn, $user, $pass, $opts);
            if ($tries) teiou_db_retry_log($tries, true);
            return $pdo;
        } catch (PDOException $e) {
            $errno = teiou_pdo_errno($e);
            $tries[] = $errno;
            if ($i >= count(TEIOU_DB_RETRY_WAITS_MS) || !in_array($errno, TEIOU_DB_RETRY_ERRNOS, true)) {
                if (count($tries) > 1 || in_array($errno, TEIOU_DB_RETRY_ERRNOS, true)) teiou_db_retry_log($tries, false);
                throw $e;
            }
            $sleep(TEIOU_DB_RETRY_WAITS_MS[$i]);
        }
    }
}

function teiou_db_retry_log(array $tries, bool $ok): void {
    if (PHP_SAPI === 'cli' || !function_exists('teiou_log_append') || !defined('TEIOU_LOG_DIR')) return;
    teiou_log_append(TEIOU_LOG_DIR . '/db_retry.log', json_encode([
        'at' => (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s'),
        'path' => (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH),
        'errnos' => $tries, 'ok' => $ok,
    ], JSON_UNESCAPED_SLASHES));
}
