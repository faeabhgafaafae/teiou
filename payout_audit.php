<?php
/**
 * payout_audit.php — 本番の公開成績の払戻が、公式の払戻金と合っているかを調べる(読み取り専用・DB書き込みなし。2026-12-06〜)。
 * 公開の成績と同じ範囲(public_exclusion_sql・締切前に作られた買い目 pre_deadline_sql)の清算済みの買い目について、
 * 保存されている払戻(strategy_results.payout。清算時の odds_3t のオッズ × 賭け金)と、
 * 公式の払戻金で計算し直した値(lane_status_lib.php の official_settle: 公式払戻金 × 賭け金 ÷ 100、同着・返還も公式どおり)を比べる。
 *
 * 呼び出し: ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD(既定 2026-09-29〜本日)。管理者ログインでも可。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/lane_status_lib.php';

header('Content-Type: application/json; charset=utf-8');
require_admin_or_api_key($_GET['api_key'] ?? '');
set_time_limit(180);

$from = $_GET['from'] ?? '2026-09-29';
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    json_response(['error' => 'from/to不正'], 400);
}

$pdo = get_db();
$st = $pdo->prepare("SELECT sr.race_id, r.date, s.strategy_type, s.combinations, s.stakes, sr.is_hit, sr.cost, sr.payout
    FROM strategy_results sr JOIN strategies s ON s.id = sr.strategy_id JOIN races r ON r.id = sr.race_id
    WHERE r.date BETWEEN ? AND ?" . public_exclusion_sql('r.date') . pre_deadline_sql('sr'));
$st->execute([$from, $to]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$off = official_payout_data($pdo, array_column($rows, 'race_id'));

$z = ['strategies' => 0, 'cost' => 0, 'payout_saved' => 0, 'payout_official' => 0, 'no_official' => 0,
      'hits_saved' => 0, 'hits_official' => 0, 'hit_payout_mismatch' => 0, 'hit_payout_diff' => 0,
      'hit_only_official' => 0, 'hit_only_saved' => 0, 'refund_strategies' => 0, 'refund_amount' => 0, 'dead_heat_races' => 0];
$by = [];
$examples = [];
$largest = [];   // 差の大きい順(上位20件)
$days_missing = [];
foreach ($rows as $r) {
    $t = $r['strategy_type'];
    $by[$t] = $by[$t] ?? $z;
    $a = &$by[$t];
    $rid = (int)$r['race_id'];
    $a['strategies']++;
    $a['cost'] += (int)$r['cost'];
    $a['payout_saved'] += (int)$r['payout'];
    $a['hits_saved'] += (int)$r['is_hit'];
    if (empty($off['official'][$rid])) {
        // 公式の払戻が無い(特払い・不成立・未取込み)。保存値のまま数える
        $a['no_official']++;
        $a['payout_official'] += (int)$r['payout'];
        unset($a);
        continue;
    }
    if (!isset($off['days'][$r['date']])) $days_missing[$r['date']] = true;
    $combos = json_decode((string)$r['combinations'], true) ?: [];
    $stakes = $r['stakes'] !== null ? json_decode($r['stakes'], true) : null;
    if (is_array($stakes) && count($stakes) !== count($combos)) $stakes = null;   // 清算と同じ扱い
    $o = official_settle($combos, $stakes, $off['official'][$rid], $off['refund'][$rid] ?? []);
    if (count($off['official'][$rid]) > 1) $a['dead_heat_races']++;
    $a['payout_official'] += $o['payout'];
    $a['hits_official'] += $o['is_hit'];
    if ($o['refund'] > 0) { $a['refund_strategies']++; $a['refund_amount'] += $o['refund']; }
    if ((int)$r['is_hit'] && $o['is_hit']) {
        $d = ($o['payout'] - $o['refund']) - (int)$r['payout'];
        if ($d !== 0) {
            $a['hit_payout_mismatch']++;
            $a['hit_payout_diff'] += $d;
            $ex = ['race_id' => $rid, 'date' => $r['date'], 'strategy' => $t,
                   'saved' => (int)$r['payout'], 'official' => $o['payout'] - $o['refund'], 'diff' => $d];
            if (count($examples) < 15) $examples[] = $ex;
            $largest[] = $ex;
            if (count($largest) > 40) {
                usort($largest, fn($x, $y) => abs($y['diff']) <=> abs($x['diff']));
                $largest = array_slice($largest, 0, 20);
            }
        }
    } elseif ($o['is_hit']) {
        $a['hit_only_official']++;
    } elseif ((int)$r['is_hit']) {
        $a['hit_only_saved']++;
    }
    unset($a);
}
$total = $z;
foreach ($by as $t => &$a) {
    foreach ($z as $k => $_) $total[$k] += $a[$k];
    $a['roi_saved'] = $a['cost'] > 0 ? round($a['payout_saved'] / $a['cost'] * 100, 2) : null;
    $a['roi_official'] = $a['cost'] > 0 ? round($a['payout_official'] / $a['cost'] * 100, 2) : null;
}
unset($a);
$total['roi_saved'] = $total['cost'] > 0 ? round($total['payout_saved'] / $total['cost'] * 100, 2) : null;
$total['roi_official'] = $total['cost'] > 0 ? round($total['payout_official'] / $total['cost'] * 100, 2) : null;
ksort($days_missing);

// odds_3t の上書き: 清算済みレースのうち、オッズの最終更新(races.odds_updated_at)が締切5分後より後・最初の清算より後のもの。
// 締切後も取得対象に残る条件(get_pending_races.php: 展示タイム・ST が空の艇がいる)に当たるかも数える
$st = $pdo->prepare("SELECT r.date,
        COUNT(*) AS races,
        SUM(CASE WHEN r.odds_updated_at > TIMESTAMP(r.date, r.scheduled_time) + INTERVAL 5 MINUTE THEN 1 ELSE 0 END) AS updated_after_deadline,
        SUM(CASE WHEN r.odds_updated_at > x.settled_at THEN 1 ELSE 0 END) AS updated_after_settlement,
        SUM(CASE WHEN r.odds_updated_at > x.settled_at AND EXISTS (SELECT 1 FROM entries e WHERE e.race_id = r.id
                 AND (e.exhibit_time IS NULL OR e.start_timing IS NULL)) THEN 1 ELSE 0 END) AS after_settlement_with_null_entry,
        SUM(CASE WHEN EXISTS (SELECT 1 FROM entries e WHERE e.race_id = r.id AND (e.exhibit_time IS NULL OR e.start_timing IS NULL))
                 THEN 1 ELSE 0 END) AS with_null_entry
    FROM races r JOIN (SELECT race_id, MIN(created_at) AS settled_at FROM strategy_results GROUP BY race_id) x ON x.race_id = r.id
    WHERE r.date BETWEEN ? AND ? GROUP BY r.date ORDER BY r.date");
$st->execute([max($from, (string)($_GET['odds_from'] ?? $from)), $to]);
$odds_overwrite = $st->fetchAll(PDO::FETCH_ASSOC);

json_response(['from' => $from, 'to' => $to, 'total' => $total, 'by_strategy' => $by,
               'lane_status_missing_days' => array_keys($days_missing), 'examples' => $examples,
               'largest' => (function ($l) { usort($l, fn($x, $y) => abs($y['diff']) <=> abs($x['diff'])); return array_slice($l, 0, 20); })($largest),
               'odds_overwrite_by_date' => $odds_overwrite]);
