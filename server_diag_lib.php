<?php
/**
 * server_diag_lib.php — server_diag.php の中身(読み取りのみ。2026-12-15〜)
 */

/** 例外を出さずに1つの値を読む */
function diag_try(callable $f) {
    try { return $f(); } catch (Throwable $e) { return 'ERR: ' . mb_substr($e->getMessage(), 0, 160); }
}

/** PHP の上限・MySQL の接続数・DB の使用量・ディスク */
function diag_env(PDO $pdo, string $db, string $root): array {
    $vars = diag_try(function () use ($pdo) {
        $out = [];
        foreach ($pdo->query("SHOW VARIABLES WHERE Variable_name IN ('max_connections','max_user_connections','wait_timeout',
                 'interactive_timeout','max_execution_time','innodb_lock_wait_timeout','lock_wait_timeout','version',
                 'innodb_buffer_pool_size','tmp_table_size','max_allowed_packet')") as $r) {
            $out[$r['Variable_name']] = $r['Value'];
        }
        return $out;
    });
    $status = diag_try(function () use ($pdo) {
        $out = [];
        foreach ($pdo->query("SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_connected','Threads_running','Max_used_connections',
                 'Max_used_connections_time','Aborted_connects','Aborted_clients','Connection_errors_max_connections',
                 'Connection_errors_internal','Uptime','Slow_queries','Questions','Table_locks_waited','Innodb_row_lock_waits',
                 'Innodb_row_lock_time_max','Created_tmp_disk_tables')") as $r) {
            $out[$r['Variable_name']] = $r['Value'];
        }
        return $out;
    });
    // 自分の利用者の接続(PROCESS 権限が無ければ自分の分だけ見える)
    $procs = diag_try(function () use ($pdo) {
        $rows = $pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        $long = [];
        foreach ($rows as $r) {
            $k = ($r['Command'] ?? '') . '/' . ($r['State'] ?? '');
            $by[$k] = ($by[$k] ?? 0) + 1;
            if ((int)($r['Time'] ?? 0) >= 5 && ($r['Command'] ?? '') !== 'Sleep') {
                $long[] = ['sec' => (int)$r['Time'], 'state' => $r['State'], 'sql' => mb_substr((string)($r['Info'] ?? ''), 0, 160)];
            }
        }
        return ['count' => count($rows), 'by_command_state' => $by, 'long_running' => $long];
    });
    $tables = diag_try(function () use ($pdo, $db) {
        $st = $pdo->prepare('SELECT TABLE_NAME AS t, TABLE_ROWS AS rows_est, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 1) AS mb,
                                    ROUND(DATA_FREE / 1048576, 1) AS free_mb, ENGINE AS engine
                             FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC');
        $st->execute([$db]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['total_mb' => round(array_sum(array_map(fn($r) => (float)$r['mb'], $rows)), 1),
                'tables' => count($rows), 'top' => array_slice($rows, 0, 15)];
    });
    return [
        'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'memory_limit' => ini_get('memory_limit'),
                  'max_execution_time' => ini_get('max_execution_time'), 'post_max_size' => ini_get('post_max_size'),
                  'log_errors' => ini_get('log_errors'), 'error_capture' => defined('TEIOU_ERROR_CAPTURE')],
        'mysql_vars' => $vars, 'mysql_status' => $status, 'processlist' => $procs, 'db' => $tables,
        'disk' => ['free_gb' => diag_try(fn() => round(disk_free_space($root) / 1073741824, 2)),
                   'total_gb' => diag_try(fn() => round(disk_total_space($root) / 1073741824, 2)),
                   'site_mb' => diag_dir_mb($root, 8.0)],
        'load' => function_exists('sys_getloadavg') ? diag_try(fn() => sys_getloadavg()) : null,
    ];
}

/** サイトの置き場所の使用量(MB)。時間がかかりすぎたら途中までの値に「以上」を付ける */
function diag_dir_mb(string $root, float $budget_sec): array {
    $t = microtime(true);
    $bytes = 0; $files = 0; $done = true; $by = [];
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (microtime(true) - $t > $budget_sec) { $done = false; break; }
            if (!$f->isFile()) continue;
            $sz = $f->getSize();
            $bytes += $sz; $files++;
            $rel = substr($f->getPathname(), strlen($root) + 1);
            $top = strpos($rel, DIRECTORY_SEPARATOR) !== false ? strstr($rel, DIRECTORY_SEPARATOR, true) . '/' : '(直下)';
            $by[$top] = ($by[$top] ?? 0) + $sz;
        }
    } catch (Throwable $e) {
        $done = false;
    }
    arsort($by);
    return ['mb' => round($bytes / 1048576, 1), 'files' => $files, 'complete' => $done,
            'top' => array_map(fn($b) => round($b / 1048576, 1), array_slice($by, 0, 10, true))];
}

/** ファイルの最後の n 行 */
function diag_tail(string $file, int $n): array {
    if (!is_file($file)) return [];
    $size = filesize($file);
    $fh = fopen($file, 'rb');
    if (!$fh) return [];
    $read = min($size, 262144);
    fseek($fh, $size - $read);
    $buf = fread($fh, $read);
    fclose($fh);
    $lines = preg_split('/\r?\n/', rtrim((string)$buf));
    return array_slice($lines, -$n);
}

/** その日の各レース: 締切と、買い目・予想・影運用の予想を最初に保存した時刻 */
function diag_races(PDO $pdo, string $date): array {
    $q = function (string $sql) use ($pdo, $date): array {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$date]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $out[(int)$r[0]] = $r[1];
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    };
    $races = $pdo->prepare('SELECT id, venue, race_no, scheduled_time FROM races WHERE date = ? ORDER BY venue, race_no');
    $races->execute([$date]);
    $strat = $q('SELECT s.race_id, MIN(s.created_at) FROM strategies s JOIN races r ON r.id = s.race_id WHERE r.date = ? GROUP BY s.race_id');
    $pred  = $q('SELECT p.race_id, MIN(p.created_at) FROM predictions p JOIN races r ON r.id = p.race_id WHERE r.date = ? GROUP BY p.race_id');
    $pv2   = $q('SELECT p.race_id, MIN(p.created_at) FROM predictions_v2 p JOIN races r ON r.id = p.race_id WHERE r.date = ? GROUP BY p.race_id');
    $sh    = $q("SELECT s.race_id, s.created_at FROM shadow_predictions s JOIN races r ON r.id = s.race_id WHERE r.date = ? AND s.model = 'v3w_cal_a'");
    $sheq  = $q("SELECT s.race_id, s.created_at FROM shadow_predictions s JOIN races r ON r.id = s.race_id WHERE r.date = ? AND s.model = 'v3w_cal_a_eq'");
    $res   = $q('SELECT x.race_id, COUNT(*) FROM results x JOIN races r ON r.id = x.race_id WHERE r.date = ? AND x.actual_rank = 1 GROUP BY x.race_id');
    $out = [];
    foreach ($races->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['id'];
        $out[] = ['id' => $id, 'venue' => $r['venue'], 'race_no' => (int)$r['race_no'], 'deadline' => $r['scheduled_time'],
                  'strategy' => $strat[$id] ?? null, 'pred' => $pred[$id] ?? null, 'pred_v2' => $pv2[$id] ?? null,
                  'shadow' => $sh[$id] ?? null, 'shadow_eq' => $sheq[$id] ?? null, 'settled' => isset($res[$id])];
    }
    return $out;
}
