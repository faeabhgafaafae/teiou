<?php
/**
 * 締切時刻の変更に追いつく(2026-12-12〜)。
 *
 * 公式の直前情報・オッズ・結果のページには、その場の全レースの「締切予定時刻」の表がある(当日の遅れも反映される)。
 * 取得のたびにそれを受け取り、races.scheduled_time と違えば更新して schedule_changes に記録する。
 * 以後、「締切を過ぎたか」(get_pending_races.php・prediction_guard_lib.php・odds_snapshot_lib.php)、
 * 締切前の予想生成、日中の結果取り込み(締切の11分後。live_results_lib.php)は、更新後の締切時刻で動く。
 *
 * きっかけ: 12/7 福岡は 9R から締切が遅れた(9R 14:44→14:59、10R 15:18→15:28)が DB は古いままで、
 * 9R は古い締切で「締切を過ぎた」と判定されて直前情報を取りに行かず、展示タイム・展示ST が1艇も入らなかった。
 *
 * 決まり:
 *   - 自動で直すのは当日のレースだけ。過去の日の締切は fix_schedule_time.php(手で確かめて直す)のまま
 *     (公開の成績・影運用の比較に入る買い目の範囲を、後から自動では変えない)。
 *   - 受け取った表は全体を確かめる(HH:MM で、R番号の順に締切が進む)。おかしければ何も変えない。
 */

const SCHEDULE_SYNC_SOURCES = ['beforeinfo', 'odds', 'raceresult', 'recheck'];

function schedule_sync_ensure_table(PDO $pdo): void {
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS schedule_changes (
        id          INTEGER PRIMARY KEY AUTO_INCREMENT,
        race_id     INT NOT NULL,
        date        DATE NOT NULL,
        venue       VARCHAR(20) NOT NULL,
        race_no     INT NOT NULL,
        old_time    VARCHAR(8) NULL,
        new_time    VARCHAR(8) NOT NULL,
        source      VARCHAR(16) NOT NULL,
        detected_at DATETIME NOT NULL
    )');
    $done[$key] = true;
}

/**
 * 公式の表(R番号 => 'HH:MM')を確かめて整える。おかしければ理由の文字列。
 * 空欄・時刻でない欄(中止など)は飛ばす。
 */
function schedule_sync_normalize($deadlines): array|string {
    if (!is_array($deadlines) || !$deadlines) return '締切の表が空';
    $out = [];
    foreach ($deadlines as $no => $t) {
        $no = (int)$no;
        if ($no < 1 || $no > 12) return 'R番号が不正';
        if (!is_string($t) || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($t), $m)) continue;
        $out[$no] = sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    }
    if (!$out) return '締切の表に時刻が無い';
    ksort($out);
    $prev = null;
    foreach ($out as $t) {
        if ($prev !== null && $t <= $prev) return '締切が R番号の順に進んでいない';
        $prev = $t;
    }
    return $out;
}

/**
 * 公式の締切の表を当日のレースに反映する。
 * @return array ['changes' => [['race_id','race_no','old','new','seconds_until_deadline'], ...], 'error' => ?string]
 *   seconds_until_deadline は更新後の締切までの秒数(取得側が、実行中に持っている締切を直すのに使う)
 */
function schedule_sync_apply(PDO $pdo, string $date, string $venue, $deadlines, string $source, ?string $now = null): array {
    $now = $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    if (!in_array($source, SCHEDULE_SYNC_SOURCES, true)) return ['changes' => [], 'error' => 'source が不正'];
    if ($date !== substr($now, 0, 10)) return ['changes' => [], 'error' => null];   // 当日だけ
    $dl = schedule_sync_normalize($deadlines);
    if (is_string($dl)) return ['changes' => [], 'error' => $dl];

    $st = $pdo->prepare('SELECT id, race_no, scheduled_time FROM races WHERE date = ? AND venue = ?');
    $st->execute([$date, $venue]);
    $changes = [];
    $t_now = strtotime($now);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return ['changes' => [], 'error' => null];
    schedule_sync_ensure_table($pdo);
    $upd = $pdo->prepare('UPDATE races SET scheduled_time = ? WHERE id = ?');
    $log = $pdo->prepare('INSERT INTO schedule_changes (race_id, date, venue, race_no, old_time, new_time, source, detected_at)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($rows as $r) {
        $no = (int)$r['race_no'];
        if (!isset($dl[$no])) continue;
        $old = $r['scheduled_time'] !== null ? substr((string)$r['scheduled_time'], 0, 5) : null;
        $new = $dl[$no];
        if ($old === $new) continue;
        $upd->execute([$new . ':00', (int)$r['id']]);
        $log->execute([(int)$r['id'], $date, $venue, $no, $old, $new, $source, $now]);
        $changes[] = ['race_id' => (int)$r['id'], 'race_no' => $no, 'old' => $old, 'new' => $new,
                      'seconds_until_deadline' => strtotime("$date $new:00") - $t_now,
                      'old_seconds_until_deadline' => $old !== null ? strtotime("$date $old:00") - $t_now : null];
    }
    return ['changes' => $changes, 'error' => null];
}

/**
 * 締切が変わったあと、どのレースが今「締切前」に戻ったか(取得側が、その実行の対象に足すため)。
 * get_pending_races.php と同じ形の行を返す。
 */
function schedule_sync_revived(PDO $pdo, array $changes): array {
    $out = [];
    $st = $pdo->prepare('SELECT id AS race_id, date, venue, race_no, scheduled_time FROM races WHERE id = ?');
    foreach ($changes as $c) {
        if ($c['seconds_until_deadline'] <= 0) continue;                                   // 新しい締切も過ぎている
        if ($c['old_seconds_until_deadline'] === null || $c['old_seconds_until_deadline'] > 0) continue;  // もともと締切前
        $st->execute([$c['race_id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) continue;
        $out[] = ['race_id' => (int)$r['race_id'], 'date' => substr((string)$r['date'], 0, 10), 'venue' => $r['venue'],
                  'race_no' => (int)$r['race_no'], 'scheduled_time' => $r['scheduled_time'],
                  'seconds_until_deadline' => $c['seconds_until_deadline'],
                  'minutes_until_deadline' => intdiv($c['seconds_until_deadline'], 60), 'needs_scrape' => true];
    }
    return $out;
}

/**
 * 締切を過ぎたが、その場にほかに締切前(60分以内)のレースが無いため、締切の表を読む機会が無いレース(場ごとに1つ。
 * 最後に締切を過ぎたもの)。最終レースの遅れなど。結果がまだ無く、締切から $within_min 分以内のものだけ。
 */
function schedule_sync_recheck_targets(PDO $pdo, string $date, ?string $now = null, int $within_min = 30): array {
    $now = $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $st = $pdo->prepare('SELECT r.id AS race_id, r.date, r.venue, r.race_no, r.scheduled_time,
                                EXISTS (SELECT 1 FROM results x WHERE x.race_id = r.id AND x.actual_rank IS NOT NULL) AS has_result
                         FROM races r WHERE r.date = ? AND r.scheduled_time IS NOT NULL ORDER BY r.venue, r.race_no');
    $st->execute([$date]);
    $t_now = strtotime($now);
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sec = strtotime(substr((string)$r['date'], 0, 10) . ' ' . substr((string)$r['scheduled_time'], 0, 5) . ':00') - $t_now;
        $by[$r['venue']][] = $r + ['sec' => $sec];
    }
    $out = [];
    foreach ($by as $venue => $rs) {
        $upcoming = array_filter($rs, fn($r) => $r['sec'] > 0 && $r['sec'] <= 3600);
        if ($upcoming) continue;   // 締切前のレースのページを読むので、そこで分かる
        $closed = array_values(array_filter($rs, fn($r) => $r['sec'] <= 0 && $r['sec'] >= -$within_min * 60 && !(int)$r['has_result']));
        if (!$closed) continue;
        usort($closed, fn($a, $b) => $b['sec'] <=> $a['sec']);
        $r = $closed[0];
        $out[] = ['race_id' => (int)$r['race_id'], 'date' => substr((string)$r['date'], 0, 10), 'venue' => $venue,
                  'race_no' => (int)$r['race_no'], 'scheduled_time' => $r['scheduled_time']];
    }
    return $out;
}

/** 締切の変更の記録(読み取りのみ。集計・確かめ用) */
function schedule_sync_changes(PDO $pdo, string $from, string $to): array {
    schedule_sync_ensure_table($pdo);
    $st = $pdo->prepare('SELECT race_id, date, venue, race_no, old_time, new_time, source, detected_at
                         FROM schedule_changes WHERE date BETWEEN ? AND ? ORDER BY detected_at, id');
    $st->execute([$from, $to]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
