<?php
/**
 * export_odds_payouts_v3.php
 * v3オフライン戦略KPI検証用のオッズ・払戻・着順エクスポート。読み取り専用・DB書き込みなし。
 * design_v3_model_20260903.md §4.1 のオフライン検証で使用。
 *
 * 呼び出し:
 *   ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD&mode=odds     3連単オッズ全組(直前スナップショット)
 *   ?api_key=xxx&from=...&to=...&mode=payouts                3連単確定払戻
 *   ?api_key=xxx&from=...&to=...&mode=finish                 1-3着の枠番
 *   ?api_key=xxx&from=...&to=...&mode=lane_status            艇の印(返還 K・F・L の判定用)と、印を取り込み済みの日(2026-12-06〜)
 *   ?api_key=xxx&from=...&to=...&mode=strategies             本番の買い目と清算(再現成績との比べ合わせ用。2026-12-06〜)
 *       public = 公開の成績の範囲(リーク込み期間・場の取り違えを除く)、pre_deadline = 締切前に作られた買い目
 *   ?api_key=xxx&from=...&to=...&mode=v3w_pred               本番の v3w の予測確率(predictions_v2。締切後は上書きされない)と保存時刻
 *   ?api_key=xxx&from=...&to=...&mode=odds_snapshot          締切前オッズの写し(odds_snapshots。pred=買い目を保存した時点、last=締切前の最後。
 *       2026-12-05 13:01〜)。1行 = 1レース × 種類で、オッズは {"1-2-3":12.3,...} の JSON のまま(回収率を上げる案の下調べ用。2026-12-17〜)
 *   ?api_key=xxx&from=...&to=...&mode=shadow_pred            影運用の保存(shadow_predictions)の時刻と的中特化の買い目。1行 = 1レース × 案
 *       (本番と影が同じ回の予想の作成から作られたかを、本番の買い目の作成時刻・締切前オッズの写しと比べる用。2026-12-27〜)
 *   ?api_key=xxx&from=...&to=...&mode=build_times            1行 = 1レース。買い目を最後に作り直した時刻の手がかり(2026-12-29〜。
 *       締切ちょうど以降に作り直された買い目の洗い出し用。docs/rebuild_time_20261229.md)。
 *       strat_created_min/max = 買い目の最初の作成時刻、strat_updated_max = 最後に作り直した時刻(12-29〜の行だけ。列がまだ無い DB では no_column)、
 *       pred_at = 予想(predictions。上書きのたびに時刻が変わる)の最後の保存、v3w_at = v3w の予想(predictions_v2)の最後の保存、
 *       snap_at = 買い目を保存した時点のオッズの写し(odds_snapshots の pred。12-05 13:01〜。買い目の保存の直後に上書き)、
 *       settled_at = 清算の最初の時刻
 *
 * オッズは行数が多い(約120組/レース)ため、非バッファクエリで1行ずつ
 * ストリーミング出力しPHPメモリを一定に保つ(共有ホスティング対策)。
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/data_quality.php';   // 場の取り違えの期間・場を外す(training_exclusion_sql。2026-12-06〜)

require_admin_or_api_key($_GET['api_key'] ?? '');

$from = $_GET['from'] ?? '';
$to   = $_GET['to']   ?? '';
$mode = $_GET['mode'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
    || !in_array($mode, ['odds', 'payouts', 'finish', 'lane_status', 'strategies', 'v3w_pred', 'odds_snapshot', 'shadow_pred', 'build_times'], true)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'from/to/mode(odds|payouts|finish|lane_status|strategies|v3w_pred|odds_snapshot|shadow_pred|build_times) は必須です'], JSON_UNESCAPED_UNICODE);
    exit;
}

set_time_limit(180);

$pdo = teiou_pdo("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $mode . '_' . $from . '_' . $to . '.csv"');

if ($mode === 'odds') {
    echo "race_id,combo,odds\n";
    $stmt = $pdo->prepare("
        SELECT o.race_id, o.combo, o.odds
        FROM odds_3t o
        JOIN races r ON o.race_id = r.id
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . " AND o.odds IS NOT NULL
    ");
    $stmt->execute([$from, $to]);
    while ($row = $stmt->fetch()) {
        echo $row['race_id'] . ',' . $row['combo'] . ',' . $row['odds'] . "\n";
    }
} elseif ($mode === 'payouts') {
    echo "race_id,combo,amount\n";
    $stmt = $pdo->prepare("
        SELECT p.race_id, p.combo, p.amount
        FROM race_payouts p
        JOIN races r ON p.race_id = r.id
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . " AND p.bet_type = '3連単'
    ");
    $stmt->execute([$from, $to]);
    while ($row = $stmt->fetch()) {
        echo $row['race_id'] . ',' . $row['combo'] . ',' . $row['amount'] . "\n";
    }
} elseif ($mode === 'lane_status') {
    echo "race_id,lane,code,day_imported
";
    $days = [];
    foreach ($pdo->query('SELECT date FROM lane_status_days')->fetchAll(PDO::FETCH_COLUMN) as $d) $days[substr($d, 0, 10)] = true;
    // その日の印を取り込み済みかどうかを、印が無い日も分かるように日付ごとに1行(race_id=0)出す
    $d = new DateTime($from);
    while ($d->format('Y-m-d') <= $to) {
        echo '0,0,' . $d->format('Y-m-d') . ',' . (isset($days[$d->format('Y-m-d')]) ? 1 : 0) . "
";
        $d->modify('+1 day');
    }
    $stmt = $pdo->prepare("
        SELECT s.race_id, s.lane, s.code
        FROM race_lane_status s
        JOIN races r ON s.race_id = r.id
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . "
    ");
    $stmt->execute([$from, $to]);
    while ($row = $stmt->fetch()) {
        echo $row['race_id'] . ',' . $row['lane'] . ',' . $row['code'] . ",1
";
    }
} elseif ($mode === 'strategies') {
    // updated_at = 最後に作り直した時刻(2026-12-29〜。列を足す前の行・列がまだ無い DB では空)。
    // pre_deadline は公開の成績と同じ判定(LAST_BUILT_FROM 以降のレースは最後に作り直した時刻。data_quality.php)
    $out = fopen('php://output', 'w');
    fputcsv($out, ['strategy_id', 'race_id', 'date', 'venue', 'race_no', 'scheduled_time', 'strategy_type', 'model_ref',
                   'combinations', 'stakes', 'created_at', 'pre_deadline', 'public', 'settled', 'is_hit', 'cost', 'payout', 'updated_at']);
    $sql = function (bool $upd) {
        $built = $upd ? strategy_built_at_sql('s', 'r') : 's.created_at';
        return "
        SELECT s.id, s.race_id, r.date, r.venue, r.race_no, r.scheduled_time, s.strategy_type, s.model_ref,
               s.combinations, s.stakes, s.created_at, " . ($upd ? 's.updated_at' : 'NULL') . " AS updated_at,
               ($built < TIMESTAMP(r.date, r.scheduled_time)) AS pre_deadline,
               EXISTS (SELECT 1 FROM races r2 WHERE r2.id = r.id" . public_exclusion_sql('r2.date') . ") AS public,
               sr.id AS sr_id, sr.is_hit, sr.cost, sr.payout
        FROM strategies s
        JOIN races r ON s.race_id = r.id
        LEFT JOIN strategy_results sr ON sr.strategy_id = s.id
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . "
    ";
    };
    try {
        $stmt = $pdo->prepare($sql(true));
        $stmt->execute([$from, $to]);
    } catch (PDOException $e) {
        $stmt = $pdo->prepare($sql(false));   // updated_at の列がまだ無い
        $stmt->execute([$from, $to]);
    }
    while ($row = $stmt->fetch()) {
        fputcsv($out, [$row['id'], $row['race_id'], $row['date'], $row['venue'], $row['race_no'], $row['scheduled_time'],
                       $row['strategy_type'], $row['model_ref'], $row['combinations'], $row['stakes'], $row['created_at'],
                       (int)$row['pre_deadline'], (int)$row['public'], $row['sr_id'] !== null ? 1 : 0,
                       $row['is_hit'], $row['cost'], $row['payout'], $row['updated_at']]);
    }
} elseif ($mode === 'v3w_pred') {
    echo "race_id,lane,prob,saved_at,deadline
";
    $stmt = $pdo->prepare("
        SELECT p.race_id, e.lane, p.win_probability, p.created_at, TIMESTAMP(r.date, r.scheduled_time) AS deadline
        FROM predictions_v2 p
        JOIN entries e ON e.race_id = p.race_id AND e.player_id = p.player_id
        JOIN races r ON p.race_id = r.id
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . "
    ");
    $stmt->execute([$from, $to]);
    while ($row = $stmt->fetch()) {
        echo $row['race_id'] . ',' . $row['lane'] . ',' . $row['win_probability'] . ',' . $row['created_at'] . ',' . $row['deadline'] . "
";
    }
} elseif ($mode === 'odds_snapshot') {
    $out = fopen('php://output', 'w');
    fputcsv($out, ['race_id', 'kind', 'odds_fetched_at', 'saved_at', 'deadline', 'n_combos', 'odds_json']);
    try {
        $stmt = $pdo->prepare("
            SELECT s.race_id, s.kind, s.odds_fetched_at, s.saved_at, TIMESTAMP(r.date, r.scheduled_time) AS deadline,
                   s.n_combos, s.odds_json
            FROM odds_snapshots s
            JOIN races r ON s.race_id = r.id
            WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . " AND s.bet_type = '3t'
        ");
        $stmt->execute([$from, $to]);
    } catch (PDOException $e) {
        $stmt = null;   // odds_snapshots がまだ無い環境では見出しだけ
    }
    while ($stmt && ($row = $stmt->fetch())) {
        fputcsv($out, [$row['race_id'], $row['kind'], $row['odds_fetched_at'], $row['saved_at'], $row['deadline'],
                       $row['n_combos'], $row['odds_json']]);
    }
} elseif ($mode === 'shadow_pred') {
    $out = fopen('php://output', 'w');
    fputcsv($out, ['race_id', 'model', 'created_at', 'updated_at', 'deadline', 'total_cost', 'tokka_combos']);
    try {
        $stmt = $pdo->prepare("
            SELECT p.race_id, p.model, p.created_at, p.updated_at, TIMESTAMP(r.date, r.scheduled_time) AS deadline,
                   p.total_cost, p.tokka_combos
            FROM shadow_predictions p
            JOIN races r ON p.race_id = r.id
            WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . "
        ");
        $stmt->execute([$from, $to]);
    } catch (PDOException $e) {
        $stmt = null;   // shadow_predictions がまだ無い環境では見出しだけ
    }
    while ($stmt && ($row = $stmt->fetch())) {
        fputcsv($out, [$row['race_id'], $row['model'], $row['created_at'], $row['updated_at'], $row['deadline'],
                       $row['total_cost'], $row['tokka_combos']]);
    }
} elseif ($mode === 'build_times') {
    $out = fopen('php://output', 'w');
    fputcsv($out, ['race_id', 'date', 'deadline', 'n_strat', 'strat_created_min', 'strat_created_max', 'strat_updated_max',
                   'pred_at', 'v3w_at', 'snap_at', 'settled_at', 'public']);
    // 列・表がまだ無い DB では、その項目を空にする
    $part = function (string $sql) use ($pdo) { try { $pdo->query($sql . ' LIMIT 0'); return true; } catch (PDOException $e) { return false; } };
    $has_upd  = $part('SELECT updated_at FROM strategies');
    $has_snap = $part('SELECT saved_at FROM odds_snapshots');
    $has_srat = $part('SELECT created_at FROM strategy_results');
    $stmt = $pdo->prepare("
        SELECT r.id, r.date, TIMESTAMP(r.date, r.scheduled_time) AS deadline,
               (SELECT COUNT(*) FROM strategies s WHERE s.race_id = r.id) AS n_strat,
               (SELECT MIN(s.created_at) FROM strategies s WHERE s.race_id = r.id) AS c_min,
               (SELECT MAX(s.created_at) FROM strategies s WHERE s.race_id = r.id) AS c_max,
               " . ($has_upd ? '(SELECT MAX(s.updated_at) FROM strategies s WHERE s.race_id = r.id)' : "'no_column'") . " AS u_max,
               (SELECT MAX(p.created_at) FROM predictions p WHERE p.race_id = r.id) AS pred_at,
               (SELECT MAX(p.created_at) FROM predictions_v2 p WHERE p.race_id = r.id) AS v3w_at,
               " . ($has_snap ? "(SELECT MAX(o.saved_at) FROM odds_snapshots o WHERE o.race_id = r.id AND o.kind = 'pred' AND o.bet_type = '3t')" : 'NULL') . " AS snap_at,
               " . ($has_srat ? '(SELECT MIN(sr.created_at) FROM strategy_results sr WHERE sr.race_id = r.id)' : 'NULL') . " AS settled_at,
               EXISTS (SELECT 1 FROM races r2 WHERE r2.id = r.id" . public_exclusion_sql('r2.date') . ") AS public
        FROM races r
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . "
          AND EXISTS (SELECT 1 FROM strategies s WHERE s.race_id = r.id)
    ");
    $stmt->execute([$from, $to]);
    while ($row = $stmt->fetch()) {
        fputcsv($out, [$row['id'], $row['date'], $row['deadline'], $row['n_strat'], $row['c_min'], $row['c_max'], $row['u_max'],
                       $row['pred_at'], $row['v3w_at'], $row['snap_at'], $row['settled_at'], (int)$row['public']]);
    }
} else { // finish
    echo "race_id,rank,lane\n";
    $stmt = $pdo->prepare("
        SELECT res.race_id, res.actual_rank, res.lane
        FROM results res
        JOIN races r ON res.race_id = r.id
        WHERE r.date BETWEEN ? AND ?" . training_exclusion_sql('r.date') . " AND res.actual_rank IN (1,2,3)
    ");
    $stmt->execute([$from, $to]);
    while ($row = $stmt->fetch()) {
        echo $row['race_id'] . ',' . $row['actual_rank'] . ',' . $row['lane'] . "\n";
    }
}
