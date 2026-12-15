<?php
/**
 * error_capture.php — サーバーの 5xx と PHP の致命的なエラーを logs/ に残す(2026-12-15〜。docs/server_500_20261215.md)。
 *
 * config.php の最後から読み込む(config.php は Secret から作るので、deploy.yml が読み込みの1行を足す)。
 * 応答の状態が 500 以上か、PHP が致命的なエラー(メモリ・実行時間の上限など)で止まったときだけ、
 * logs/http_5xx.log に1行(JSON)足す。各ページの catch で teiou_note_error($e) を呼んでおくと、その中身も残す。
 * logs/ は .htaccess で公開しない。ファイルが大きくなったら1世代だけ残して作り直す。
 * 読むのは server_diag.php(API キー)。
 */
if (!defined('TEIOU_ERROR_CAPTURE')) {
    define('TEIOU_ERROR_CAPTURE', microtime(true));
    define('TEIOU_LOG_DIR', __DIR__ . '/logs');
    define('TEIOU_LOG_MAX_BYTES', 512 * 1024);
    $GLOBALS['TEIOU_ERROR_NOTE'] = null;
    // ウェブの要求だけ(コマンドラインのテスト・ツールのエラー出力は変えない)
    if (PHP_SAPI !== 'cli') {
        if (!is_dir(TEIOU_LOG_DIR)) @mkdir(TEIOU_LOG_DIR, 0755);
        @ini_set('log_errors', '1');
        @ini_set('error_log', TEIOU_LOG_DIR . '/php_errors.log');
        register_shutdown_function('teiou_capture_shutdown');
    }
}

/** catch で受けた例外を、この要求の 5xx の記録に添える */
function teiou_note_error($e): void {
    if ($e instanceof Throwable) {
        $GLOBALS['TEIOU_ERROR_NOTE'] = get_class($e) . '(' . $e->getCode() . '): ' . mb_substr($e->getMessage(), 0, 300)
            . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    } else {
        $GLOBALS['TEIOU_ERROR_NOTE'] = mb_substr((string)$e, 0, 300);
    }
}

/** 記録の1行(テスト用に切り出し) */
function teiou_capture_line(?int $code, ?array $err, string $uri, string $method, float $start, ?string $note, string $now): ?string {
    $fatal = $err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
    if (!$fatal && !($code !== null && $code >= 500)) return null;
    return json_encode([
        'at'      => $now,
        'path'    => (string)parse_url($uri, PHP_URL_PATH),   // クエリ(api_key など)は残さない
        'method'  => $method,
        'code'    => $code,
        'fatal'   => $fatal ? mb_substr($err['message'], 0, 300) . ' @' . basename($err['file']) . ':' . $err['line'] : null,
        'note'    => $note,
        'sec'     => round(microtime(true) - $start, 2),
        'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        'mem_limit' => ini_get('memory_limit'),
        'time_limit' => ini_get('max_execution_time'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function teiou_capture_shutdown(): void {
    $code = http_response_code();
    $line = teiou_capture_line(is_int($code) ? $code : null, error_get_last(), (string)($_SERVER['REQUEST_URI'] ?? ''),
        (string)($_SERVER['REQUEST_METHOD'] ?? ''), (float)TEIOU_ERROR_CAPTURE, $GLOBALS['TEIOU_ERROR_NOTE'] ?? null,
        (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s'));
    if ($line === null) return;
    teiou_log_append(TEIOU_LOG_DIR . '/http_5xx.log', $line);
}

function teiou_log_append(string $file, string $line): void {
    if (@filesize($file) > TEIOU_LOG_MAX_BYTES) @rename($file, $file . '.1');
    @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
}
