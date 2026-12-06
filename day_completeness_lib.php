<?php
/**
 * day_completeness_lib.php — 日ごとのデータのそろい具合(2026-12-06〜)
 *
 * 成績ファイル(mbrace の K ファイル)の払戻表に並ぶ、その日の全レースと状態(公式のレース一覧)を
 * official_race_status に保存し(download_results.py → save_official_status.php)、DB と比べる。
 *   ok        … 結果あり。成績(results)と 3連単の払戻(race_payouts)があるはず
 *   void      … 3連単不成立。成績か艇の印(race_lane_status)があるはず(払戻は無くてよい)
 *   cancelled … 中止。成績・払戻は無い
 * 欠け(gaps)があれば health_check.php → healthcheck.py が警告し、admin.php のデータ品質欄に出す。
 * 予想・買い目・清算の計算には使わない(読むだけ)。
 */

const DC_STATUSES = ['ok', 'void', 'cancelled'];

function dc_ensure_tables(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS official_race_status (
        date    DATE NOT NULL,
        venue   VARCHAR(20) NOT NULL,
        race_no TINYINT NOT NULL,
        status  VARCHAR(10) NOT NULL,
        PRIMARY KEY (date, venue, race_no)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS official_status_days (
        date           DATE NOT NULL PRIMARY KEY,
        n_races        INT NOT NULL,
        pending_venues TEXT NULL,
        stopped_venues TEXT NULL,
        imported_at    DATETIME NOT NULL
    )');
    foreach (['pending_venues', 'stopped_venues'] as $col) {   // 2026-12-06 の最初の版には無かった列
        try {
            $pdo->query("SELECT $col FROM official_status_days LIMIT 0");
        } catch (PDOException $e) {
            $pdo->exec("ALTER TABLE official_status_days ADD COLUMN $col TEXT NULL");
        }
    }
}

/**
 * 1日分の公式のレース一覧を置き換える。不正な行が1件でもあれば何も書かずに例外。
 * $pending_venues: 成績ファイルで結果が登録されていない場(開催中止など。その場のレースは一覧に無い)
 * $stopped_venues: 成績ファイルの確認で取込みを止めた場 => 理由(download_results.py。'' はファイル全体)
 */
function dc_save_official(PDO $pdo, string $date, array $races, string $now, array $pending_venues = [],
                          array $stopped_venues = []): array {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new InvalidArgumentException('date');
    if (!$races && !$pending_venues && !$stopped_venues) throw new InvalidArgumentException('races が0件');
    foreach ($pending_venues as $v) {
        if (!is_string($v) || $v === '' || mb_strlen($v) > 20) throw new InvalidArgumentException('pending_venues が不正');
    }
    foreach ($stopped_venues as $v => $why) {
        if (mb_strlen((string)$v) > 20 || !is_string($why)) throw new InvalidArgumentException('stopped_venues が不正');
    }
    $seen = [];
    $count = ['ok' => 0, 'void' => 0, 'cancelled' => 0];
    foreach ($races as $r) {
        $venue = (string)($r['venue'] ?? '');
        $no = (int)($r['race_no'] ?? 0);
        $st = (string)($r['status'] ?? '');
        if ($venue === '' || mb_strlen($venue) > 20 || $no < 1 || $no > 12 || !in_array($st, DC_STATUSES, true)) {
            throw new InvalidArgumentException("不正な行: $venue {$no}R $st");
        }
        if (isset($seen["$venue#$no"])) throw new InvalidArgumentException("同じレースが2回: $venue {$no}R");
        $seen["$venue#$no"] = true;
        $count[$st]++;
    }
    dc_ensure_tables($pdo);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM official_race_status WHERE date = ?')->execute([$date]);
        $ins = $pdo->prepare('INSERT INTO official_race_status (date, venue, race_no, status) VALUES (?, ?, ?, ?)');
        foreach ($races as $r) $ins->execute([$date, (string)$r['venue'], (int)$r['race_no'], (string)$r['status']]);
        $pdo->prepare('DELETE FROM official_status_days WHERE date = ?')->execute([$date]);
        $pdo->prepare('INSERT INTO official_status_days (date, n_races, pending_venues, stopped_venues, imported_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$date, count($races), $pending_venues ? implode(',', $pending_venues) : null,
                       $stopped_venues ? json_encode($stopped_venues, JSON_UNESCAPED_UNICODE) : null, $now]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $count + ['races' => count($races), 'pending_venues' => $pending_venues, 'stopped_venues' => $stopped_venues];
}

/**
 * from〜to の日ごとのそろい具合(新しい日が先)。today 以降の日は判定しない(pending)。
 * 返す各日: date / races(DB のレース数)/ with_results / with_payouts / official(公式の数。未取込みなら null)/
 *           cancelled_or_void / status(ok|gap|pending)/ gaps(欠けの説明)/ missing(種類ごとのレース。最大10件ずつ)
 */
function dc_days(PDO $pdo, string $from, string $to, string $today): array {
    $db = [];
    $marks = true;
    $sql = "SELECT r.id, r.date, r.venue, r.race_no,
                   (SELECT COUNT(*) FROM results x WHERE x.race_id = r.id) AS n_res,
                   (SELECT COUNT(*) FROM race_payouts p WHERE p.race_id = r.id AND p.bet_type = '3連単') AS n_pay,
                   %s AS n_mark
            FROM races r WHERE r.date BETWEEN ? AND ?";
    try {
        $st = $pdo->prepare(sprintf($sql, '(SELECT COUNT(*) FROM race_lane_status s WHERE s.race_id = r.id)'));
        $st->execute([$from, $to]);
    } catch (PDOException $e) {   // 艇の印の表がまだ無い
        $marks = false;
        $st = $pdo->prepare(sprintf($sql, '0'));
        $st->execute([$from, $to]);
    }
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $db[substr((string)$r['date'], 0, 10)][$r['venue'] . '#' . (int)$r['race_no']] = $r;
    }

    $off = [];
    $offDays = [];
    try {
        $st = $pdo->prepare('SELECT date, venue, race_no, status FROM official_race_status WHERE date BETWEEN ? AND ?');
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $off[substr((string)$r['date'], 0, 10)][$r['venue'] . '#' . (int)$r['race_no']] = $r['status'];
        }
        $st = $pdo->prepare('SELECT * FROM official_status_days WHERE date BETWEEN ? AND ?');
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pv = (string)($r['pending_venues'] ?? '');
            $sv = json_decode((string)($r['stopped_venues'] ?? ''), true);
            $offDays[substr((string)$r['date'], 0, 10)] = ['pending' => $pv === '' ? [] : explode(',', $pv),
                                                          'stopped' => is_array($sv) ? $sv : []];
        }
    } catch (PDOException $e) { /* まだ一度も保存していない */ }

    $out = [];
    for ($d = $to; $d >= $from; $d = date('Y-m-d', strtotime("$d -1 day"))) {
        $rows = $db[$d] ?? [];
        $o = $off[$d] ?? [];
        if (!$rows && !$o && !isset($offDays[$d])) continue;   // 開催の記録が無い日
        $day = [
            'date' => $d,
            'races' => count($rows),
            'with_results' => count(array_filter($rows, fn($r) => (int)$r['n_res'] > 0)),
            'with_payouts' => count(array_filter($rows, fn($r) => (int)$r['n_pay'] > 0)),
            'official' => null,
            'cancelled_or_void' => null,
            'status' => 'ok',
            'gaps' => [],
            'notes' => [],
            'missing' => [],
        ];
        if ($d >= $today) {
            $day['status'] = 'pending';
            $out[] = $day;
            continue;
        }
        $miss = ['no_race' => [], 'no_result' => [], 'no_payout' => [], 'not_official' => []];
        if (isset($offDays[$d])) {
            $cnt = array_count_values($o) + ['ok' => 0, 'void' => 0, 'cancelled' => 0];
            $day['official'] = ['races' => count($o), 'ok' => $cnt['ok'], 'void' => $cnt['void'], 'cancelled' => $cnt['cancelled']];
            $day['cancelled_or_void'] = $cnt['void'] + $cnt['cancelled'];
            foreach ($o as $key => $status) {
                $label = str_replace('#', ' ', $key) . 'R';
                if ($status === 'cancelled') continue;
                $r = $rows[$key] ?? null;
                if ($r === null) { $miss['no_race'][] = $label; continue; }
                $hasRows = (int)$r['n_res'] > 0 || ($status === 'void' && (int)$r['n_mark'] > 0);
                if (!$hasRows) $miss['no_result'][] = $label;
                if ($status === 'ok' && (int)$r['n_pay'] === 0) $miss['no_payout'][] = $label;
            }
            $pendingVenues = $offDays[$d]['pending'];
            $stopped = $offDays[$d]['stopped'];
            foreach ($rows as $key => $r) {
                // 公式の一覧に無いのに成績があるレース(場の取り違えなど)。結果が未登録の場・取込みを止めた場は別に数える
                if (isset($o[$key]) || in_array($r['venue'], $pendingVenues, true) || isset($stopped[$r['venue']])) continue;
                if ((int)$r['n_res'] > 0) $miss['not_official'][] = str_replace('#', ' ', $key) . 'R';
            }
            foreach ($stopped as $v => $why) {
                $day['gaps'][] = ($v === '' ? '成績ファイル全体の問題' : "成績ファイルの確認で取込みを止めた場: {$v}") . "({$why})";
            }
            foreach ($pendingVenues as $v) {
                // 結果が登録されていない場。DB に成績の無いレースがあれば欠け、DB にもレースが無ければ開催中止とみて注記だけ
                $vr = array_filter($rows, fn($r) => $r['venue'] === $v);
                $noRes = count(array_filter($vr, fn($r) => (int)$r['n_res'] === 0));
                if ($noRes > 0) {
                    $day['gaps'][] = "成績ファイルに結果が未登録の場: {$v}(DB のレース " . count($vr) . "R のうち成績なし {$noRes}R)";
                } else {
                    $day['notes'][] = "成績ファイルに結果が未登録の場: {$v}(DB のレース " . count($vr) . 'R・成績なし 0R。開催中止など)';
                }
            }
            $names = ['no_race' => 'DB にレースが無い', 'no_result' => '成績が無い', 'no_payout' => '3連単の払戻が無い',
                      'not_official' => '公式の一覧に無いレースに成績がある'];
            foreach ($miss as $k => $list) {
                if (!$list) continue;
                $day['gaps'][] = "{$names[$k]} " . count($list) . 'R';
                $day['missing'][$k] = array_slice($list, 0, 10);
            }
        } else {
            $day['gaps'][] = '公式のレース一覧が未取込み(成績ファイルの取込み待ち・失敗)';
            $noRes = $day['races'] - $day['with_results'];
            if ($noRes > 0) $day['gaps'][] = "成績が無い {$noRes}R(中止を含む可能性あり)";
        }
        if ($day['gaps']) $day['status'] = 'gap';
        $out[] = $day;
    }
    return $out;
}

/** 管理画面・ヘルスチェック用の一文 */
function dc_gap_text(array $day): string {
    return $day['date'] . ': ' . implode(' / ', $day['gaps']);
}
