<?php
/**
 * 締切直前の直前情報の取り直し(設計: docs/prefinal_refetch_20261212.md。本番に入れるのは影運用の判定 12/20 のあと)。
 *
 * 展示(展示タイム・展示ST)が欠けているレースだけ、締切の PREFINAL_START_SEC 前から約1分おきに直前情報を取り直し、
 * そろったら オッズ → 予想・買い目 の順で作り直して「固める」(exhibit_watch.finalized_at)。
 * 締切の PREFINAL_LAST_SEC 前までにそろわなければ、その時点のデータで固める(reason = cutoff)。
 * 締切はいつも races.scheduled_time(当日の変更は schedule_sync_lib.php が反映済み)。
 *
 * 計測(本番の運用の中で行う): 直前情報を取り込むたびに(scrape_live.py の15分ごとの取得も含む)、
 *   last_empty_at  展示が1艇も見えなかった最後の取得の時刻
 *   first_seen_at  展示が初めて見えた取得の時刻
 * を残す。公式に展示が出たのは (last_empty_at, first_seen_at] の間。取り直しの間(締切10分前〜)は1分おきなので、
 * 遅く出たレース(締切を決める側の端)ほど細かく分かる。
 *
 * 「そろった」: 全艇の展示タイムと展示ST が入った。欠けた艇があっても、展示が見えたあとの2回の取得で欠けた艇が
 *   同じなら、その艇は欠場とみなしてそろったとする(公式は全艇の展示を一度に出し、欠場の艇は値が入らないため)。
 */

const PREFINAL_START_SEC = 600;   // 締切の10分前から取り直す
const PREFINAL_LAST_SEC  = 120;   // 締切の2分前までに固める(それより後は作り直さない)
const PREFINAL_INTERVAL_SEC = 60; // 取り直しの間隔(取得側の目安。サーバーは間隔を強制しない)

function prefinal_ensure_table(PDO $pdo): void {
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS exhibit_watch (
        race_id         INT NOT NULL PRIMARY KEY,
        fetches         INT NOT NULL DEFAULT 0,
        last_fetch_at   DATETIME NULL,
        last_empty_at   DATETIME NULL,
        first_seen_at   DATETIME NULL,
        seen_deadline   VARCHAR(8) NULL,
        prev_missing    VARCHAR(16) NULL,
        complete_at     DATETIME NULL,
        absent_lanes    VARCHAR(16) NULL,
        finalized_at    DATETIME NULL,
        finalize_reason VARCHAR(16) NULL,
        finalize_note   VARCHAR(64) NULL,
        final_deadline  VARCHAR(8) NULL
    )');
    $done[$key] = true;
}

function prefinal_now(?string $now): string {
    return $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}

/** そのレースの今の展示の入り方 */
function prefinal_exhibit_counts(PDO $pdo, int $race_id): array {
    $st = $pdo->prepare('SELECT lane, exhibit_time, start_timing FROM entries WHERE race_id = ? ORDER BY lane');
    $st->execute([$race_id]);
    $lanes = 0; $ex = 0; $stc = 0; $missing = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $lanes++;
        $has_ex = $e['exhibit_time'] !== null; $has_st = $e['start_timing'] !== null;
        if ($has_ex) $ex++;
        if ($has_st) $stc++;
        if (!$has_ex || !$has_st) $missing[] = (int)$e['lane'];
    }
    return ['lanes' => $lanes, 'exhibit' => $ex, 'st' => $stc, 'missing' => $missing];
}

/** 締切(DB)の 'Y-m-d H:i:s' */
function prefinal_deadline(PDO $pdo, int $race_id): ?array {
    $st = $pdo->prepare('SELECT date, scheduled_time FROM races WHERE id = ?');
    $st->execute([$race_id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['scheduled_time'] === null) return null;
    $hm = substr((string)$r['scheduled_time'], 0, 5);
    return ['at' => substr((string)$r['date'], 0, 10) . ' ' . $hm . ':00', 'hm' => $hm];
}

/**
 * 直前情報を取り込んだあとに呼ぶ(import_beforeinfo.php)。展示が見えたか・そろったかを記録して返す。
 * @return array ['complete','newly_seen','newly_complete','exhibit','st','lanes','missing','absent',
 *                'first_seen_at','last_empty_at','seconds_until_deadline','finalized']
 */
function prefinal_note_fetch(PDO $pdo, int $race_id, ?string $now = null): array {
    prefinal_ensure_table($pdo);
    $now = prefinal_now($now);
    $c = prefinal_exhibit_counts($pdo, $race_id);
    $dl = prefinal_deadline($pdo, $race_id);
    $cur = $pdo->prepare('SELECT * FROM exhibit_watch WHERE race_id = ?');
    $cur->execute([$race_id]);
    $w = $cur->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($w === null) {
        $pdo->prepare('INSERT INTO exhibit_watch (race_id) VALUES (?)')->execute([$race_id]);
        $w = ['fetches' => 0, 'last_empty_at' => null, 'first_seen_at' => null, 'prev_missing' => null,
              'complete_at' => null, 'absent_lanes' => null, 'finalized_at' => null, 'seen_deadline' => null];
    }
    $seen = $c['exhibit'] > 0 || $c['st'] > 0;
    $missing = implode(',', $c['missing']);
    $newly_seen = false; $newly_complete = false;
    $set = ['fetches' => (int)$w['fetches'] + 1, 'last_fetch_at' => $now];
    if (!$seen) {
        if ($w['first_seen_at'] === null) $set['last_empty_at'] = $now;
    } elseif ($w['first_seen_at'] === null) {
        $set['first_seen_at'] = $now;
        $set['seen_deadline'] = $dl['hm'] ?? null;
        $newly_seen = true;
    }
    $absent = $w['absent_lanes'];
    if ($w['complete_at'] === null && $seen) {
        if ($c['lanes'] > 0 && !$c['missing']) {
            $set['complete_at'] = $now; $newly_complete = true;
        } elseif ($w['first_seen_at'] !== null && $w['prev_missing'] !== null && $w['prev_missing'] === $missing
                  && count($c['missing']) < $c['lanes']) {
            // 展示が見えたあとの2回の取得で、欠けた艇が同じ → 欠場とみなす
            $set['complete_at'] = $now; $set['absent_lanes'] = $missing; $absent = $missing; $newly_complete = true;
        }
    }
    if ($seen) $set['prev_missing'] = $missing;
    $cols = implode(', ', array_map(fn($k) => "$k = ?", array_keys($set)));
    $pdo->prepare("UPDATE exhibit_watch SET $cols WHERE race_id = ?")->execute([...array_values($set), $race_id]);

    $first_seen = $set['first_seen_at'] ?? $w['first_seen_at'];
    $last_empty = $set['last_empty_at'] ?? $w['last_empty_at'];
    return [
        'complete' => ($w['complete_at'] !== null) || $newly_complete,
        'newly_seen' => $newly_seen, 'newly_complete' => $newly_complete,
        'lanes' => $c['lanes'], 'exhibit' => $c['exhibit'], 'st' => $c['st'], 'missing' => $c['missing'],
        'absent' => $absent !== null && $absent !== '' ? array_map('intval', explode(',', $absent)) : [],
        'first_seen_at' => $first_seen, 'last_empty_at' => $last_empty,
        'seconds_until_deadline' => $dl ? strtotime($dl['at']) - strtotime($now) : null,
        'finalized' => $w['finalized_at'] !== null,
    ];
}

/**
 * 今、取り直す・固めるレース(今日・締切まで PREFINAL_LAST_SEC 秒より先 〜 PREFINAL_START_SEC 秒以内・まだ固めていない)。
 * action: finalize(展示がそろっている → オッズ・予想を作り直して固める)/ refetch(欠けている → 直前情報を取り直す)
 */
function prefinal_targets(PDO $pdo, ?string $now = null): array {
    prefinal_ensure_table($pdo);
    $now = prefinal_now($now);
    $st = $pdo->prepare('SELECT r.id AS race_id, r.date, r.venue, r.race_no, r.scheduled_time,
                                w.complete_at, w.finalized_at, w.fetches
                         FROM races r LEFT JOIN exhibit_watch w ON w.race_id = r.id
                         WHERE r.date = ? AND r.scheduled_time IS NOT NULL
                         ORDER BY r.scheduled_time, r.id');
    $st->execute([substr($now, 0, 10)]);
    $t_now = strtotime($now);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['finalized_at'] !== null) continue;
        $sec = strtotime(substr((string)$r['date'], 0, 10) . ' ' . substr((string)$r['scheduled_time'], 0, 5) . ':00') - $t_now;
        if ($sec <= PREFINAL_LAST_SEC || $sec > PREFINAL_START_SEC) continue;
        $complete = $r['complete_at'] !== null;
        if (!$complete) {
            // 記録がまだ無い(直前情報を一度も取り込んでいない)ときは、今の DB の値で判断する
            $c = prefinal_exhibit_counts($pdo, (int)$r['race_id']);
            $complete = $r['fetches'] === null && $c['lanes'] > 0 && !$c['missing'];
        }
        $out[] = ['race_id' => (int)$r['race_id'], 'date' => substr((string)$r['date'], 0, 10), 'venue' => $r['venue'],
                  'race_no' => (int)$r['race_no'], 'scheduled_time' => $r['scheduled_time'],
                  'seconds_until_deadline' => $sec, 'minutes_until_deadline' => intdiv($sec, 60),
                  'action' => $complete ? 'finalize' : 'refetch'];
    }
    return $out;
}

/**
 * 固めた記録。reason: complete(そろって固めた)/ cutoff(締切の2分前までにそろわず、その時点のデータで固めた)。
 * 締切の PREFINAL_LAST_SEC 前を過ぎていたら固めない(too_late を返す)。2回目以降は変えない。
 */
function prefinal_mark_finalized(PDO $pdo, int $race_id, string $reason, string $note = '', ?string $now = null): string {
    if (!in_array($reason, ['complete', 'cutoff'], true)) throw new InvalidArgumentException('reason');
    prefinal_ensure_table($pdo);
    $now = prefinal_now($now);
    $dl = prefinal_deadline($pdo, $race_id);
    if (!$dl) return 'no_race';
    if (strtotime($dl['at']) - strtotime($now) <= 0) return 'too_late';   // 締切の時刻ちょうども締切後(2026-12-27〜)
    $pdo->prepare('INSERT INTO exhibit_watch (race_id) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM exhibit_watch WHERE race_id = ?)')
        ->execute([$race_id, $race_id]);
    $st = $pdo->prepare('UPDATE exhibit_watch SET finalized_at = ?, finalize_reason = ?, finalize_note = ?, final_deadline = ?
                         WHERE race_id = ? AND finalized_at IS NULL');
    $st->execute([$now, $reason, mb_substr($note, 0, 64), $dl['hm'], $race_id]);
    return $st->rowCount() ? 'ok' : 'already';
}

/** 固めたレースの race_id(pregenerate_upcoming.py が、固めたあとに作り直さないため) */
function prefinal_finalized_ids(PDO $pdo, string $date): array {
    prefinal_ensure_table($pdo);
    $st = $pdo->prepare('SELECT w.race_id FROM exhibit_watch w JOIN races r ON r.id = w.race_id
                         WHERE r.date = ? AND w.finalized_at IS NOT NULL ORDER BY w.race_id');
    $st->execute([$date]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** 百分位(線形補間) */
function prefinal_pct(array $xs, float $p): ?float {
    if (!$xs) return null;
    sort($xs);
    $i = ($p / 100) * (count($xs) - 1);
    $lo = (int)floor($i); $hi = (int)ceil($i);
    return round($xs[$lo] + ($xs[$hi] - $xs[$lo]) * ($i - $lo), 1);
}

/**
 * 計測のまとめ(日の範囲)。締切は変更後の締切(races の今の値)で計算する。
 * 展示が見えた時刻は (last_empty_at, first_seen_at] の間。幅が $max_gap_min 分以内のレースだけを分布に使う。
 */
function prefinal_report(PDO $pdo, string $from, string $to, float $max_gap_min = 2.0): array {
    prefinal_ensure_table($pdo);
    $st = $pdo->prepare('SELECT r.id AS race_id, r.date, r.venue, r.race_no, r.scheduled_time, w.*
                         FROM exhibit_watch w JOIN races r ON r.id = w.race_id
                         WHERE r.date BETWEEN ? AND ? ORDER BY r.date, r.scheduled_time');
    $st->execute([$from, $to]);
    $rows = []; $tight = []; $reasons = ['complete' => 0, 'cutoff' => 0, 'none' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dl = strtotime(substr((string)$r['date'], 0, 10) . ' ' . substr((string)$r['scheduled_time'], 0, 5) . ':00');
        $seen = $r['first_seen_at'] !== null ? ($dl - strtotime($r['first_seen_at'])) / 60 : null;
        $empty = $r['last_empty_at'] !== null ? ($dl - strtotime($r['last_empty_at'])) / 60 : null;
        $gap = ($seen !== null && $empty !== null) ? $empty - $seen : null;
        if ($gap !== null && $gap <= $max_gap_min) $tight[] = $seen;
        $reasons[$r['finalize_reason'] ?? 'none']++;
        $rows[] = ['race_id' => (int)$r['race_id'], 'date' => substr((string)$r['date'], 0, 10), 'venue' => $r['venue'],
                   'race_no' => (int)$r['race_no'], 'deadline' => substr((string)$r['scheduled_time'], 0, 5),
                   'first_seen_min_before' => $seen !== null ? round($seen, 1) : null,
                   'last_empty_min_before' => $empty !== null ? round($empty, 1) : null,
                   'finalize_reason' => $r['finalize_reason'], 'finalized_at' => $r['finalized_at'],
                   'absent_lanes' => $r['absent_lanes']];
    }
    return ['rows' => $rows, 'summary' => [
        'races' => count($rows), 'finalized' => $reasons,
        'measured' => count($tight),   // 見えた時刻が $max_gap_min 分以内に絞れたレース
        'first_seen_min_before' => ['median' => prefinal_pct($tight, 50), 'p5' => prefinal_pct($tight, 5),
                                    'min' => $tight ? round(min($tight), 1) : null],
    ]];
}
