<?php
/**
 * 公式サイトの 403 で止まった回の記録(2026-12-13〜。docs/scrape_403_20261213.md)。
 *
 * 403 は AWS の場所の GitHub ランナー(IP)が最初のリクエストから拒否されるもの。live.yml の各ジョブは
 * 1回目の 403 でそのランナーをすぐ終え、別のランナーで1回だけやり直す。そのたびに scrape_block_report.py が
 * scrape_blocks.php 経由でここに1行残す。
 *
 * kind:
 *   blocked    403 で止まった(attempt 1 = 最初のランナー / 2 = やり直しのランナー)
 *   recovered  やり直しのランナーで取れた
 *   skipped    403 で止まったが、次の起動までの時間が足りず、やり直さなかった
 * 1日のまとめ: stopped(最初のランナーで止まった回数)/ recovered / unrecovered(やり直しも止まった + やり直さなかった)
 */

const SCRAPE_BLOCK_KINDS = ['blocked', 'recovered', 'skipped'];
const SCRAPE_BLOCK_ALERT_PER_DAY = 3;   // 1日にこの回数以上止まったら、ヘルスチェックで警告

function scrape_blocks_ensure_table(PDO $pdo): void {
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS scrape_blocks (
        id       INTEGER PRIMARY KEY AUTO_INCREMENT,
        date     DATE NOT NULL,
        at       DATETIME NOT NULL,
        job      VARCHAR(32) NOT NULL,
        attempt  INT NOT NULL,
        kind     VARCHAR(16) NOT NULL,
        run_id   VARCHAR(24) NULL,
        region   VARCHAR(32) NULL
    )');
    $done[$key] = true;
}

/** 1行残す。不正なら理由の文字列、残したら null */
function scrape_blocks_add(PDO $pdo, array $in, ?string $now = null): ?string {
    $now = $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $kind = (string)($in['kind'] ?? '');
    $job = (string)($in['job'] ?? '');
    $attempt = (int)($in['attempt'] ?? 0);
    if (!in_array($kind, SCRAPE_BLOCK_KINDS, true)) return 'kind が不正';
    if (!preg_match('/^[a-z_]{1,32}$/', $job)) return 'job が不正';
    if ($attempt !== 1 && $attempt !== 2) return 'attempt が不正';
    $run = isset($in['run_id']) && preg_match('/^\d{1,24}$/', (string)$in['run_id']) ? (string)$in['run_id'] : null;
    $region = isset($in['region']) ? mb_substr(preg_replace('/[^\w.-]/', '', (string)$in['region']), 0, 32) : null;
    scrape_blocks_ensure_table($pdo);
    $pdo->prepare('INSERT INTO scrape_blocks (date, at, job, attempt, kind, run_id, region) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([substr($now, 0, 10), $now, $job, $attempt, $kind, $run, $region ?: null]);
    return null;
}

/** 1日のまとめ */
function scrape_blocks_summary(PDO $pdo, string $date): array {
    scrape_blocks_ensure_table($pdo);
    $st = $pdo->prepare('SELECT job, attempt, kind, at, region FROM scrape_blocks WHERE date = ? ORDER BY at, id');
    $st->execute([$date]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $stopped = 0; $recovered = 0; $retry_blocked = 0; $skipped = 0; $by_job = [];
    foreach ($rows as $r) {
        $j = $r['job'];
        $by_job[$j] = $by_job[$j] ?? ['stopped' => 0, 'recovered' => 0, 'unrecovered' => 0];
        if ($r['kind'] === 'blocked' && (int)$r['attempt'] === 1) { $stopped++; $by_job[$j]['stopped']++; }
        if ($r['kind'] === 'recovered') { $recovered++; $by_job[$j]['recovered']++; }
        if ($r['kind'] === 'blocked' && (int)$r['attempt'] === 2) { $retry_blocked++; $by_job[$j]['unrecovered']++; }
        if ($r['kind'] === 'skipped') { $skipped++; $by_job[$j]['unrecovered']++; }
    }
    return ['date' => $date, 'stopped' => $stopped, 'recovered' => $recovered,
            'unrecovered' => $retry_blocked + $skipped, 'retry_blocked' => $retry_blocked, 'skipped' => $skipped,
            'by_job' => $by_job, 'alert' => $stopped >= SCRAPE_BLOCK_ALERT_PER_DAY,
            'events' => array_map(fn($r) => substr($r['at'], 11, 5) . ' ' . $r['job'] . ' ' . $r['kind']
                                     . ($r['kind'] === 'blocked' ? '(' . ((int)$r['attempt'] === 1 ? '最初' : 'やり直し') . ')' : '')
                                     . ($r['region'] ? ' ' . $r['region'] : ''), $rows)];
}

/** ヘルスチェックの記録の文(healthcheck.py が 'blocked' として残す) */
function scrape_blocks_detail(array $s): string {
    if (!$s['stopped'] && !$s['unrecovered']) return '403 で止まった回なし';
    return sprintf('403 で止まった %d回 / やり直しで取れた %d回 / 取れなかった %d回(やり直しも403 %d・やり直す時間なし %d)',
        $s['stopped'], $s['recovered'], $s['unrecovered'], $s['retry_blocked'], $s['skipped'])
        . ($s['alert'] ? '。1日' . SCRAPE_BLOCK_ALERT_PER_DAY . '回以上' : '');
}
