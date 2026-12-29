<?php
/**
 * レース画面(ai-predict.php・strategy.php)の買い目と結果。strategy_detail.php の応答の中身(2026-12-29〜)。
 *
 * 結果が出たレースの払戻は、清算(strategy_results)と同じ official_settle で公式の払戻金から出す。
 * 以前は odds_3t のオッズ × 賭け金で、最後に取ったオッズが確定オッズと違うと実際の払戻とずれていた。
 *   - 同着: 公式の払戻がある組はすべて的中
 *   - 返還: 欠場・フライング・出遅れの艇を含む組は賭け金を返す(払戻に含め、的中にはしない)
 *   - 公式の払戻がまだ無い間は payout_status = 'pending' で、金額は返さない(画面は「払戻は確定待ち」)
 * 外れた組・締切前のレースは、画面でオッズからの見込みを出す(odds)。
 */
require_once __DIR__ . '/data_quality.php';   // 締切後に作られた買い目の判定(成績対象外)
require_once __DIR__ . '/lane_status_lib.php';
require_once __DIR__ . '/prediction_guard_lib.php';   // race_deadline_passed

/**
 * レースの結果と公式の払戻。
 * @return array ['finished'=>bool, 'status'=>null|'pending'|'official', 'hits'=>[組, ...], 'official'=>[組=>100円あたり], 'refund'=>[枠番, ...]]
 */
function race_result_view(PDO $pdo, int $race_id): array {
    $st = $pdo->prepare('SELECT actual_rank, lane FROM results WHERE race_id = ? AND actual_rank IN (1, 2, 3)');
    $st->execute([$race_id]);
    $rank = [1 => [], 2 => [], 3 => []];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rank[(int)$r['actual_rank']][] = (int)$r['lane'];
    $has_finish = $rank[1] && $rank[2] && $rank[3];

    $data = official_payout_data($pdo, [$race_id]);
    $official = $data['official'][$race_id] ?? [];
    if ($official) {
        return ['finished' => true, 'status' => 'official', 'hits' => array_map('strval', array_keys($official)),
                'official' => $official, 'refund' => $data['refund'][$race_id] ?? []];
    }
    $hits = [];
    if ($has_finish) {
        foreach ($rank[1] as $a) foreach ($rank[2] as $b) foreach ($rank[3] as $c) $hits[] = "$a-$b-$c";
    }
    return ['finished' => $has_finish, 'status' => $has_finish ? 'pending' : null, 'hits' => $hits, 'official' => [], 'refund' => []];
}

/**
 * 1つの戦略の買い目に、結果と払戻を付ける(純粋関数)。
 * @param array|null $stakes 賭け金。数が買い目と合わなければ1点100円(official_settle_race_plan と同じ)
 */
function strategy_result_row(array $combos, ?array $stakes, array $odds_map, array $view): array {
    $combos = array_values($combos);
    if ($stakes !== null && count($stakes) !== count($combos)) $stakes = null;
    $official = $view['status'] === 'official';
    $items = [];
    foreach ($combos as $i => $c) {
        $stake = $stakes !== null ? (int)$stakes[$i] : 100;
        $item = ['combo' => $c, 'odds' => $odds_map[$c] ?? null, 'is_hit' => false, 'stake' => $stake,
                 'official' => null, 'payout' => null, 'refund' => false];
        if ($official) {
            $o = official_settle([$c], [$stake], $view['official'], $view['refund']);
            $item['is_hit'] = $o['is_hit'] === 1;
            $item['refund'] = $o['refund'] > 0;
            $item['payout'] = $o['payout'];
            if ($item['is_hit']) $item['official'] = (int)$view['official'][$c];
        } elseif ($view['finished']) {
            $item['is_hit'] = in_array($c, $view['hits'], true);
        }
        $items[] = $item;
    }
    $all = $official ? official_settle($combos, $stakes, $view['official'], $view['refund']) : null;
    $hit = (bool)array_filter(array_column($items, 'is_hit'));
    return [
        'combinations' => $items,
        'combo_count'  => count($items),
        'total_cost'   => array_sum(array_column($items, 'stake')),
        'is_hit'       => $hit,
        'hit_payout'   => $hit && $all ? $all['payout'] : null,   // 返還を含む(strategy_results の payout と同じ)
        'payout'       => $all ? $all['payout'] : null,
        'refund'       => $all ? $all['refund'] : 0,
    ];
}

/** strategy_detail.php の応答 */
function strategy_detail_payload(PDO $pdo, string $venue, string $date, int $race_no, ?string $now = null): array {
    $stmt = $pdo->prepare('SELECT id, scheduled_time FROM races WHERE date = ? AND venue = ? AND race_no = ? LIMIT 1');
    $stmt->execute([$date, $venue, $race_no]);
    $race = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$race) return ['strategies' => []];
    $race_id = (int)$race['id'];

    $view  = race_result_view($pdo, $race_id);
    $first = $view['hits'][0] ?? null;
    $out = [
        'race_id'         => $race_id,
        'venue'           => $venue,
        'date'            => $date,
        'race_no'         => $race_no,
        'deadline_passed' => race_deadline_passed($pdo, $race_id, $now),
        'is_finished'     => $view['finished'],
        'payout_status'   => $view['status'],
        // 結果の組。amount は公式の払戻(100円あたり。確定待ちは null)。同着なら複数
        'hits'            => array_map(function ($c) use ($view) { return ['combo' => $c, 'amount' => $view['official'][$c] ?? null]; }, $view['hits']),
        'hit_combination' => $first,
        'strategies'      => [],
    ];

    // stakes カラム(傾斜配分、2026-09-09導入)の有無を確認
    $has_stakes = true;
    try {
        $pdo->query('SELECT stakes FROM strategies LIMIT 1');
    } catch (PDOException $e) {
        $has_stakes = false;
    }
    if ($has_stakes) {
        $stmt = $pdo->prepare('SELECT strategy_type, combinations, stakes, stake_scheme, created_at, updated_at
                               FROM strategies WHERE race_id = ?');
    } else {
        $stmt = $pdo->prepare('SELECT strategy_type, combinations, NULL AS stakes, NULL AS stake_scheme, created_at, NULL AS updated_at
                               FROM strategies WHERE race_id = ?');
    }
    $stmt->execute([$race_id]);
    $strats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$strats) return $out;
    $order = array_flip(['的中特化', 'バランス', '一撃重視', '絞り込み']);
    usort($strats, function ($a, $b) use ($order) { return ($order[$a['strategy_type']] ?? 9) <=> ($order[$b['strategy_type']] ?? 9); });

    // 全戦略の組のオッズをまとめて取る
    $all_combos = [];
    foreach ($strats as $i => $s) {
        $strats[$i]['combos'] = json_decode((string)$s['combinations'], true) ?: [];
        foreach ($strats[$i]['combos'] as $c) $all_combos[$c] = true;
    }
    $odds_map = [];
    if ($all_combos) {
        $keys = array_keys($all_combos);
        $stmt = $pdo->prepare('SELECT combo, odds FROM odds_3t WHERE race_id = ? AND combo IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
        $stmt->execute(array_merge([$race_id], $keys));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $odds_map[$r['combo']] = $r['odds'] !== null ? (float)$r['odds'] : null;
    }

    foreach ($strats as $s) {
        $stakes = !empty($s['stakes']) ? json_decode($s['stakes'], true) : null;
        $row = ['strategy_type' => $s['strategy_type'], 'stake_scheme' => $s['stake_scheme'] ?? null, 'counted' => true, 'uncounted' => false]
             + strategy_result_row($s['combos'], is_array($stakes) ? $stakes : null, $odds_map, $view);
        // 締切前に作られた買い目だけが成績の対象(data_quality.php。公開の成績集計と同じ判定)。
        // 締切後に作られた買い目は、結果と一致しても「的中」にしない(成績対象外として返す)
        $counted = strategy_counted($s['created_at'] ?? null, $date, $race['scheduled_time'] ?? null, $s['updated_at'] ?? null);
        $out['strategies'][] = $counted ? $row : mark_uncounted_strategy($row);
    }
    return $out;
}

/** 画面の払戻と strategy_results の突き合わせ(race_payout_check.php) */
function race_payout_check(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare('SELECT s.race_id, s.strategy_type, sr.is_hit, sr.payout, sr.cost, r.date, r.venue, r.race_no
                         FROM strategy_results sr JOIN strategies s ON s.id = sr.strategy_id JOIN races r ON r.id = s.race_id
                         WHERE r.date BETWEEN ? AND ? ORDER BY r.date, r.id');
    $st->execute([$from, $to]);
    $races = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $races[(int)$x['race_id']][$x['strategy_type']] = $x;
    $days = []; $diffs = []; $hits = [];
    foreach ($races as $rows) {
        $r = reset($rows);
        $d = substr((string)$r['date'], 0, 10);
        $days[$d] = $days[$d] ?? ['races' => 0, 'strategies' => 0, 'hits' => 0, 'refunds' => 0, 'uncounted' => 0, 'payout_page' => 0, 'payout_settled' => 0];
        $days[$d]['races']++;
        $by = [];
        foreach (strategy_detail_payload($pdo, $r['venue'], $d, (int)$r['race_no'])['strategies'] as $s) $by[$s['strategy_type']] = $s;
        foreach ($rows as $type => $x) {
            $p = $by[$type] ?? null;
            if ($p !== null && $p['uncounted']) { $days[$d]['uncounted']++; continue; }
            $days[$d]['strategies']++;
            $days[$d]['payout_settled'] += (int)$x['payout'];
            $days[$d]['payout_page']    += (int)($p['payout'] ?? 0);
            if ((int)($p['refund'] ?? 0) > 0) $days[$d]['refunds']++;
            $page = $p === null ? null : ['is_hit' => (int)$p['is_hit'], 'payout' => $p['payout'], 'cost' => $p['total_cost']];
            $db   = ['is_hit' => (int)$x['is_hit'], 'payout' => (int)$x['payout'], 'cost' => (int)$x['cost']];
            $id   = ['date' => $d, 'venue' => $r['venue'], 'race_no' => (int)$r['race_no'], 'strategy' => $type];
            if ($db['is_hit'] || ($page['is_hit'] ?? 0)) { $days[$d]['hits']++; $hits[] = $id + ['page' => $page, 'settled' => $db]; }
            if ($page !== $db) $diffs[] = $id + ['page' => $page, 'settled' => $db];
        }
    }
    return ['from' => $from, 'to' => $to, 'days' => $days, 'diff_count' => count($diffs), 'diffs' => $diffs, 'hits' => $hits];
}
