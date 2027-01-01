<?php
/**
 * 締切時刻(races.scheduled_time)のおかしなレースを見つける(2026-12-06〜)。
 *
 * 条件:
 *   early … 締切が 8:00 より前
 *   late  … 締切が 21:30 より後
 *   order … 同じ場・同じ日で、R番号が大きいのに締切が前のレース以前(順番が逆)
 * ミッドナイト開催(開催名に「ＭＮＢＲ」「MNBR」「ＭＮボートレース」「MNボートレース」「ミッドナイト」)は 23:00 前後まで締切があるので、21:30〜23:30 の late は
 * 「ミッドナイト開催(想定内)」として別に数え、警告にはしない(2026-12-05 下関「ＭＮＢＲ下関」11R 22:20 は公式どおり)。
 * 2027-01-02: 大村「ＭＮボートレースｉｎ大村」(12/31〜1/5)を見分けられず警告が出続けたので「MNボートレース」を足した。
 * 開催名が無い日は、1R の締切が 16:30 以降で順番が正しければミッドナイト開催とみなす(ナイターの 1R は 15時台)。
 *
 * 使う場所: import_racelist.php(取込みのたびにその場・その日を見て応答とログに出す)、health_check.php(毎時のヘルスチェック)、
 * schedule_audit.php(全期間の洗い出し)。
 */

const SCHEDULE_EARLIEST       = '08:00';
const SCHEDULE_LATEST         = '21:30';
const SCHEDULE_LATEST_MIDNIGHT = '23:30';
const SCHEDULE_MIDNIGHT_FIRST  = '16:30';

/** 'H:MM' / 'HH:MM:SS' → 'HH:MM'(不正なら null) */
function schedule_hhmm(?string $t): ?string {
    if ($t === null || !preg_match('/^(\d{1,2}):(\d{2})/', trim($t), $m)) return null;
    return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
}

function schedule_is_midnight_title(?string $title): bool {
    // 全角・半角のどちらで書かれていても同じに扱う(公式の開催名は全角と半角が混ざる)
    return $title !== null && preg_match('/[MＭ][NＮ][\s　]*(?:[BＢ][RＲ]|ボートレース)|ミッドナイト/iu', $title) === 1;
}

/**
 * 1つの場・1日のレースを調べる(純粋関数)。
 * @param array $races race_no => ['id'=>?, 'time'=>'HH:MM'|null]
 * @return array [['race_no'=>, 'id'=>, 'time'=>, 'type'=>'early|late|order', 'midnight_ok'=>bool], ...]
 */
function schedule_check_day(array $races, ?string $series_title = null): array {
    ksort($races);
    $times = [];
    foreach ($races as $no => $r) {
        $t = schedule_hhmm($r['time'] ?? null);
        if ($t !== null) $times[(int)$no] = $t;
    }
    $out = [];
    // 順番: 前の(R番号の小さい)レースのうち最も遅い締切以前なら逆転
    $prev_max = null;
    $order_ok = true;
    foreach ($times as $no => $t) {
        if ($prev_max !== null && $t <= $prev_max) {
            $out[] = ['race_no' => $no, 'id' => $races[$no]['id'] ?? null, 'time' => $t, 'type' => 'order', 'midnight_ok' => false];
            $order_ok = false;
        }
        $prev_max = $prev_max === null || $t > $prev_max ? $t : $prev_max;
    }
    $first = $times ? reset($times) : null;
    $midnight = schedule_is_midnight_title($series_title)
             || ($series_title === null && $order_ok && $first !== null && $first >= SCHEDULE_MIDNIGHT_FIRST);
    foreach ($times as $no => $t) {
        if ($t < SCHEDULE_EARLIEST) {
            $out[] = ['race_no' => $no, 'id' => $races[$no]['id'] ?? null, 'time' => $t, 'type' => 'early', 'midnight_ok' => false];
        } elseif ($t > SCHEDULE_LATEST) {
            $ok = $midnight && $t <= SCHEDULE_LATEST_MIDNIGHT;
            $out[] = ['race_no' => $no, 'id' => $races[$no]['id'] ?? null, 'time' => $t, 'type' => 'late', 'midnight_ok' => $ok];
        }
    }
    usort($out, fn($a, $b) => [$a['race_no'], $a['type']] <=> [$b['race_no'], $b['type']]);
    return $out;
}

/** 警告にするもの(ミッドナイト開催の想定内の late を除く) */
function schedule_is_warning(array $a): bool {
    return !$a['midnight_ok'];
}

/**
 * 期間内の全レースを調べる。
 * @return array [['date'=>, 'venue'=>, 'series_title'=>, 'race_no'=>, 'id'=>, 'time'=>, 'type'=>, 'midnight_ok'=>], ...]
 */
function schedule_anomalies(PDO $pdo, string $from, string $to, ?string $venue = null): array {
    $has_title = true;
    $sql = 'SELECT id, date, venue, race_no, scheduled_time, %s AS series_title FROM races WHERE date BETWEEN ? AND ?'
         . ($venue !== null ? ' AND venue = ?' : '') . ' ORDER BY date, venue, race_no';
    $args = $venue !== null ? [$from, $to, $venue] : [$from, $to];
    try {
        $st = $pdo->prepare(sprintf($sql, 'series_title'));
        $st->execute($args);
    } catch (PDOException $e) {   // series_title 列が無い環境
        $has_title = false;
        $st = $pdo->prepare(sprintf($sql, 'NULL'));
        $st->execute($args);
    }
    $days = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $r['date'] . "\t" . $r['venue'];
        $days[$k]['races'][(int)$r['race_no']] = ['id' => (int)$r['id'], 'time' => $r['scheduled_time']];
        if (!empty($r['series_title'])) $days[$k]['title'] = $r['series_title'];
    }
    $out = [];
    foreach ($days as $k => $d) {
        [$date, $v] = explode("\t", $k);
        foreach (schedule_check_day($d['races'], $d['title'] ?? null) as $a) {
            $out[] = ['date' => $date, 'venue' => $v, 'series_title' => $d['title'] ?? null] + $a;
        }
    }
    return $out;
}

/** 警告(ミッドナイト想定内を除く)の一文。ログ・ヘルスチェック用 */
function schedule_warning_text(array $a): string {
    $label = ['early' => SCHEDULE_EARLIEST . ' より前', 'late' => SCHEDULE_LATEST . ' より後', 'order' => 'R番号の順と締切の順が逆'][$a['type']] ?? $a['type'];
    return ($a['date'] ?? '') . ' ' . ($a['venue'] ?? '') . ' ' . $a['race_no'] . 'R 締切' . $a['time'] . '(' . $label . ')';
}
