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
 *   cleared    (job=healthcheck のみ)403 で確認できなかったあと、次の回で公式サイトから取れた
 *   unreachable 最初のランナーがこちらのサーバーに繋がらず止まった(2026-12-27〜。attempt 1 だけ。繋がらないランナーからは
 *              送れないので、やり直しのランナーが送る)。403 とは別に数える(stopped には入れない)。やり直しで取れたら recovered
 *   noretry    やり直さないジョブ(朝・夜のオッズ取得・締切直前の取り直し)が 403 で止まった(2026-12-29〜。attempt 1)。
 *              stopped に数え、no_retry として別にも出す。取れなかった分は、次の定時の取得(15分ごとのオッズ・作り直し)が補う。
 *              「続く2回の起動」の警告には入れない(1日に数回だけ動くジョブで、続く起動が無い)
 * 1日のまとめ: stopped(最初のランナーで止まった回数。ヘルスチェックの 403 も含む)/ recovered /
 *             unrecovered(やり直しも止まった + やり直さなかった)
 *
 * 警告(2026-12-15〜): 同じジョブで、続く2回の起動がどちらも取れなかった(unrecovered)ときだけ。
 *   1回取れなくても次の回で取れていれば、回数を記録・表示するだけ(取れなかった分は次の回が取り直す)。
 *   続く2回かどうかは、その回の起動時刻(run_at。15分ごと)で判定する。run_at の無い古い行は記録した時刻で代用する。
 *   ヘルスチェック自身の 403(job=healthcheck)はここでは警告にしない(healthcheck.py が 2回続けて確認できなければ警告)。
 */

const SCRAPE_BLOCK_KINDS = ['blocked', 'recovered', 'skipped', 'cleared', 'unreachable', 'noretry'];
const SCRAPE_BLOCK_HC_JOB = 'healthcheck';
// 続く2回の起動とみなす間隔(分)。起動は15分ごと(cron-job.org の起動の揺れを見込んで 10〜20分)
const SCRAPE_BLOCK_NEXT_RUN_MIN = [10, 20];
// run_at が無い行(記録した時刻で代用)の間隔。1回の起動の中で 0〜13分ずれるので広めにとる
const SCRAPE_BLOCK_NEXT_RUN_MIN_FALLBACK = [5, 25];

function scrape_blocks_ensure_table(PDO $pdo): void {
    // 毎回確かめる(1回の要求で数回だけ。接続の番号で覚えると、テストで閉じた接続の番号が使い回されて取り違えた)
    $pdo->exec('CREATE TABLE IF NOT EXISTS scrape_blocks (
        id       INTEGER PRIMARY KEY AUTO_INCREMENT,
        date     DATE NOT NULL,
        at       DATETIME NOT NULL,
        job      VARCHAR(32) NOT NULL,
        attempt  INT NOT NULL,
        kind     VARCHAR(16) NOT NULL,
        run_id   VARCHAR(24) NULL,
        region   VARCHAR(32) NULL,
        run_at   DATETIME NULL,
        send_id  VARCHAR(32) NULL
    )');
    // 2026-12-15 run_at(その回の起動時刻)・send_id(送り直しの2回目を無視する印)を追加。既にあるテーブルには列を足す
    foreach (['run_at' => 'DATETIME NULL', 'send_id' => 'VARCHAR(32) NULL'] as $col => $type) {
        try {
            $has = $pdo->query("SELECT $col FROM scrape_blocks LIMIT 0") !== false;
        } catch (PDOException $e) {
            $has = false;
        }
        if (!$has) $pdo->exec("ALTER TABLE scrape_blocks ADD COLUMN $col $type");
    }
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
    $run_at = isset($in['run_at']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$in['run_at']) ? (string)$in['run_at'] : null;
    if ($kind === 'cleared' && $job !== SCRAPE_BLOCK_HC_JOB) return 'cleared はヘルスチェックだけ';
    $send_id = isset($in['send_id']) && preg_match('/^[0-9a-f]{32}$/', (string)$in['send_id']) ? (string)$in['send_id'] : null;
    scrape_blocks_ensure_table($pdo);
    // 2026-12-15 送り直し(api_retry.py)で同じ記録が2回届いたら、2回目は残さない(1回目は保存できたが応答が返らなかったとき)
    if ($send_id !== null) {
        $st = $pdo->prepare('SELECT 1 FROM scrape_blocks WHERE send_id = ?');
        $st->execute([$send_id]);
        if ($st->fetchColumn()) return null;
    }
    $pdo->prepare('INSERT INTO scrape_blocks (date, at, job, attempt, kind, run_id, region, run_at, send_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([substr($now, 0, 10), $now, $job, $attempt, $kind, $run, $region ?: null, $run_at, $send_id]);
    return null;
}

/** 1日のまとめ */
function scrape_blocks_summary(PDO $pdo, string $date): array {
    scrape_blocks_ensure_table($pdo);
    $st = $pdo->prepare('SELECT job, attempt, kind, at, region, run_at FROM scrape_blocks WHERE date = ? ORDER BY at, id');
    $st->execute([$date]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $stopped = 0; $recovered = 0; $retry_blocked = 0; $skipped = 0; $hc = 0; $unreachable = 0; $no_retry = 0; $by_job = []; $unrec = [];
    foreach ($rows as $r) {
        $j = $r['job'];
        if ($r['kind'] === 'cleared') continue;
        $by_job[$j] = $by_job[$j] ?? ['stopped' => 0, 'recovered' => 0, 'unrecovered' => 0, 'unreachable' => 0, 'no_retry' => 0];
        if ($r['kind'] === 'unreachable') { $unreachable++; $by_job[$j]['unreachable']++; }
        if ($r['kind'] === 'noretry') { $stopped++; $no_retry++; $by_job[$j]['stopped']++; $by_job[$j]['no_retry']++; }
        if ($r['kind'] === 'blocked' && (int)$r['attempt'] === 1) {
            $stopped++; $by_job[$j]['stopped']++;
            if ($j === SCRAPE_BLOCK_HC_JOB) $hc++;
        }
        if ($r['kind'] === 'recovered') { $recovered++; $by_job[$j]['recovered']++; }
        if ($r['kind'] === 'blocked' && (int)$r['attempt'] === 2) { $retry_blocked++; $by_job[$j]['unrecovered']++; $unrec[$j][] = $r; }
        if ($r['kind'] === 'skipped') { $skipped++; $by_job[$j]['unrecovered']++; $unrec[$j][] = $r; }
    }
    $repeated = scrape_blocks_repeated($unrec);
    return ['date' => $date, 'stopped' => $stopped, 'recovered' => $recovered,
            'unrecovered' => $retry_blocked + $skipped, 'retry_blocked' => $retry_blocked, 'skipped' => $skipped,
            'healthcheck' => $hc, 'unreachable' => $unreachable, 'no_retry' => $no_retry, 'repeated' => $repeated,
            'by_job' => $by_job, 'alert' => (bool)$repeated,
            'events' => array_map(fn($r) => substr($r['at'], 11, 5) . ' ' . $r['job'] . ' ' . $r['kind']
                                     . ($r['kind'] === 'blocked' ? '(' . ((int)$r['attempt'] === 1 ? '最初' : 'やり直し') . ')' : '')
                                     . ($r['kind'] === 'noretry' ? '(やり直しなし)' : '')
                                     . ($r['region'] ? ' ' . $r['region'] : ''), $rows)];
}

/**
 * 同じジョブで、続く2回の起動がどちらも取れなかったところ。[['job', 'first' => 'HH:MM', 'second' => 'HH:MM'], ...]
 * $unrec: job => 取れなかった行(at の順)
 */
function scrape_blocks_repeated(array $unrec): array {
    $out = [];
    foreach ($unrec as $job => $rows) {
        for ($i = 1; $i < count($rows); $i++) {
            $a = $rows[$i - 1]; $b = $rows[$i];
            $exact = !empty($a['run_at']) && !empty($b['run_at']);
            $ta = strtotime($exact ? $a['run_at'] : $a['at']);
            $tb = strtotime($exact ? $b['run_at'] : $b['at']);
            [$lo, $hi] = $exact ? SCRAPE_BLOCK_NEXT_RUN_MIN : SCRAPE_BLOCK_NEXT_RUN_MIN_FALLBACK;
            $gap = ($tb - $ta) / 60;
            if ($gap >= $lo && $gap <= $hi) {
                $out[] = ['job' => $job, 'first' => substr($exact ? $a['run_at'] : $a['at'], 11, 5),
                          'second' => substr($exact ? $b['run_at'] : $b['at'], 11, 5)];
            }
        }
    }
    return $out;
}

/** ヘルスチェックが今、続けて 403 で確認できていない回数(最後に確認できた cleared より後の blocked の数。日をまたいで数える) */
function scrape_blocks_streak(PDO $pdo, string $job = SCRAPE_BLOCK_HC_JOB): int {
    scrape_blocks_ensure_table($pdo);
    $st = $pdo->prepare('SELECT kind FROM scrape_blocks WHERE job = ? ORDER BY at DESC, id DESC LIMIT 50');
    $st->execute([$job]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k) {
        if ($k === 'cleared') break;
        if ($k === 'blocked') $n++;
    }
    return $n;
}

/** ヘルスチェックの記録の文(healthcheck.py が 'blocked' として残す) */
function scrape_blocks_detail(array $s): string {
    $un = (int)($s['unreachable'] ?? 0);
    $un_text = $un ? "。こちらのサーバーに繋がらず止まった {$un}回(別のランナーでやり直した)" : '';
    if (!$s['stopped'] && !$s['unrecovered']) return '403 で止まった回なし' . $un_text;
    $hc = (int)($s['healthcheck'] ?? 0);
    $nr = (int)($s['no_retry'] ?? 0);
    $nr_jobs = [];
    foreach ($s['by_job'] ?? [] as $j => $c) if (!empty($c['no_retry'])) $nr_jobs[] = $j . ($c['no_retry'] > 1 ? " {$c['no_retry']}回" : '');
    $sub = array_filter([$hc ? "ヘルスチェック {$hc}回" : '', $nr ? "やり直しなしのジョブ {$nr}回: " . implode('・', $nr_jobs) : '']);
    return sprintf('403 で止まった %d回%s / やり直しで取れた %d回 / 取れなかった %d回(やり直しも403 %d・やり直す時間なし %d)',
        $s['stopped'], $sub ? '(うち' . implode('、', $sub) . ')' : '', $s['recovered'], $s['unrecovered'], $s['retry_blocked'], $s['skipped'])
        . ($s['alert'] ? '。同じジョブで2回続けて取れなかった: '
            . implode('、', array_map(fn($r) => $r['first'] . '・' . $r['second'] . ' の回 ' . $r['job'], $s['repeated'] ?? [])) : '')
        . $un_text;
}
