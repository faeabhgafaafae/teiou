<?php
/**
 * 本番の清算を公式の払戻金で行う(2026-12-06〜。それまでは清算時の odds_3t のオッズ × 賭け金)。
 *
 *   払戻 = 的中した組の公式払戻金(race_payouts の 3連単)× 賭け金 ÷ 100(1円未満切り捨て)
 *   同着 = 公式の払戻が複数の組にあれば、それぞれ払う
 *   返還 = 欠場(K)・フライング(F)・出遅れ(L)の艇を含む組は賭け金を返す(払戻に含め、的中には数えない)。失格(S)は返還しない
 * 計算は lane_status_lib.php の official_settle(影運用の比較と同じ関数)。
 *
 * 清算しない(未清算のまま残す)条件:
 *   - 1〜3着がそろっていない(中止など)
 *   - 公式の 3連単の払戻がまだ無い(取込み前・特払い・不成立)
 *   - その日の艇の印(race_lane_status)がまだ取り込まれていない(返還が分からない)。
 *     ただし日中の結果取り込み(live_results_lib.php)で、そのレースの返還が公式ページと合ったものは清算する(2026-12-06〜)
 * 呼び出し: live_results.php(日中の結果取り込み)、import_results.php(成績の取込み後)、save_lane_status.php・save_payouts.php(印・払戻の取込み後)、
 *           resettle_official.php(過去分の清算し直し)。
 */
require_once __DIR__ . '/lane_status_lib.php';

/** strategy_results の upsert 文(stake_scheme / model_ref 列があれば転記する。import_results.php と同じ列) */
function official_settle_stmt(PDO $pdo): array {
    static $cache = [];
    $key = spl_object_id($pdo);
    if (isset($cache[$key])) return $cache[$key];
    $sr_has = ['stake_scheme' => false, 'model_ref' => false];
    foreach (array_keys($sr_has) as $c) {
        try { $pdo->query("SELECT $c FROM strategy_results WHERE 1 = 0"); $sr_has[$c] = true; } catch (PDOException $e) {}
    }
    $st_has = ['stakes' => false, 'model_ref' => false];
    try { $pdo->query('SELECT stakes, stake_scheme FROM strategies WHERE 1 = 0'); $st_has['stakes'] = true; } catch (PDOException $e) {}
    try { $pdo->query('SELECT model_ref FROM strategies WHERE 1 = 0'); $st_has['model_ref'] = true; } catch (PDOException $e) {}
    $cols = ['strategy_id', 'race_id', 'is_hit', 'payout', 'cost'];
    if ($sr_has['stake_scheme']) $cols[] = 'stake_scheme';
    if ($sr_has['model_ref'])    $cols[] = 'model_ref';
    $upd = [];
    foreach ($cols as $c) if ($c !== 'strategy_id' && $c !== 'race_id') $upd[] = "$c = VALUES($c)";
    $sel = ['id', 'strategy_type', 'combinations'];
    if ($st_has['stakes']) { $sel[] = 'stakes'; $sel[] = 'stake_scheme'; }
    if ($st_has['model_ref']) $sel[] = 'model_ref';
    return $cache[$key] = [
        'cols' => $cols,
        'upsert' => $pdo->prepare('INSERT INTO strategy_results (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $upd)),
        'strats' => $pdo->prepare('SELECT ' . implode(', ', $sel) . ' FROM strategies WHERE race_id = ?'),
    ];
}

/**
 * 1レースの清算を計算する(書き込まない)。
 * @return array ['status'=>'ok|no_results|no_official|no_lane_status|no_strategies', 'rows'=>[strategy_id=>[...]]]
 */
function official_settle_race_plan(PDO $pdo, int $race_id): array {
    $st = $pdo->prepare('SELECT date FROM races WHERE id = ?');
    $st->execute([$race_id]);
    $date = $st->fetchColumn();
    if (!$date) return ['status' => 'no_results', 'rows' => []];
    $date = substr((string)$date, 0, 10);

    $st = $pdo->prepare('SELECT COUNT(DISTINCT actual_rank) FROM results WHERE race_id = ? AND actual_rank IN (1, 2, 3)');
    $st->execute([$race_id]);
    if ((int)$st->fetchColumn() < 3) return ['status' => 'no_results', 'rows' => []];

    $data = official_payout_data($pdo, [$race_id]);
    if (empty($data['official'][$race_id])) return ['status' => 'no_official', 'rows' => []];
    // 艇の印: その日の成績ファイルを取り込み済み、または日中の結果取り込みでこのレースの返還が分かっている(live_results_lib.php)
    if (!isset($data['days'][$date]) && empty($data['live'][$race_id])) return ['status' => 'no_lane_status', 'rows' => []];

    $q = official_settle_stmt($pdo);
    $q['strats']->execute([$race_id]);
    $rows = [];
    foreach ($q['strats']->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $combos = json_decode((string)$s['combinations'], true) ?: [];
        $stakes = null;
        if (!empty($s['stakes'])) {
            $d = json_decode($s['stakes'], true);
            if (is_array($d) && count($d) === count($combos)) $stakes = $d;   // 数が合わなければ1点100円(従来の清算と同じ)
        }
        $o = official_settle($combos, $stakes, $data['official'][$race_id], $data['refund'][$race_id] ?? []);
        $rows[(int)$s['id']] = ['is_hit' => $o['is_hit'], 'payout' => $o['payout'], 'cost' => $o['cost'], 'refund' => $o['refund'],
                                'stake_scheme' => $s['stake_scheme'] ?? null, 'model_ref' => $s['model_ref'] ?? null];
    }
    return ['status' => $rows ? 'ok' : 'no_strategies', 'rows' => $rows];
}

/** 1レースを清算して strategy_results に保存する。戻り値は official_settle_race_plan の status */
function official_settle_race(PDO $pdo, int $race_id): string {
    $plan = official_settle_race_plan($pdo, $race_id);
    if ($plan['status'] !== 'ok') return $plan['status'];
    $q = official_settle_stmt($pdo);
    foreach ($plan['rows'] as $sid => $r) {
        $vals = [$sid, $race_id, $r['is_hit'], $r['payout'], $r['cost']];
        if (in_array('stake_scheme', $q['cols'], true)) $vals[] = $r['stake_scheme'];
        if (in_array('model_ref', $q['cols'], true))    $vals[] = $r['model_ref'];
        $q['upsert']->execute($vals);
    }
    return 'ok';
}

/** 複数レースを清算する。status ごとの件数を返す */
function official_settle_races(PDO $pdo, array $race_ids): array {
    $count = [];
    foreach (array_unique(array_map('intval', $race_ids)) as $rid) {
        $s = official_settle_race($pdo, $rid);
        $count[$s] = ($count[$s] ?? 0) + 1;
    }
    return $count;
}
