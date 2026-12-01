<?php
/**
 * 艇王 - 成績・回収率: 戦略×会場 クロス集計API(standard/premium限定)
 * GET /get_performance_venue.php
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';

header('Content-Type: application/json; charset=utf-8');

$user = current_user();
$plan = $user['plan'] ?? 'free';
if ($plan === 'free') {
    json_response(['error' => 'premium_required', 'message' => 'この機能はStandard/Premiumプラン限定です'], 403);
}

$pdo = get_db();

// 期間フィルタ: ?from=YYYY-MM-DD (未指定/不正時は全期間)
$from = $_GET['from'] ?? null;
// リーク込み期間(data_quality.php)は公開ページの集計から除外する
// 締切前に作られた買い目だけを数える(締切後の補完分・締切不明は除く。data_quality.php)
$dateWhere = ' WHERE 1=1' . public_exclusion_sql('r.date') . pre_deadline_sql('sr');
$params = [];
if ($from !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $dateWhere .= ' AND r.date >= ?';
    $params[] = $from;
}

$stmt = $pdo->prepare('
    SELECT
        r.venue,
        s.strategy_type,
        COUNT(sr.id)                AS total_races,
        COALESCE(SUM(sr.is_hit), 0) AS hits,
        COALESCE(SUM(sr.cost), 0)   AS total_cost,
        COALESCE(SUM(sr.payout), 0) AS total_payout
    FROM strategy_results sr
    JOIN strategies s ON s.id = sr.strategy_id
    JOIN races r ON r.id = sr.race_id' . $dateWhere . '
    GROUP BY r.venue, s.strategy_type
    ORDER BY r.venue
');
$stmt->execute($params);
$rows = $stmt->fetchAll();

$byVenue = [];
foreach ($rows as $row) {
    $total  = (int)$row['total_races'];
    $hits   = (int)$row['hits'];
    $cost   = (int)$row['total_cost'];
    $payout = (int)$row['total_payout'];
    $profit = $payout - $cost;

    $byVenue[] = [
        'venue'         => $row['venue'],
        'strategy_type' => $row['strategy_type'],
        'total_races'   => $total,
        'hit_rate'      => $total > 0 ? round($hits / $total * 100, 1) : 0,
        'total_cost'    => $cost,
        'total_payout'  => $payout,
        'roi'           => $cost > 0 ? round($profit / $cost * 100, 1) : 0,
    ];
}

json_response(['by_venue' => $byVenue]);
