<?php
/**
 * save_lane_status.php — 艇の印(欠場 K0/K1・フライング F・出遅れ L0/L1・失格 S0〜S2 など)を race_lane_status に保存する(2026-12-06〜)。
 * download_results.py が成績ファイル(mbrace の K ファイル)の、着順が数字でない行から送る。
 * 影運用の比較で、3連単の返還(K・F・L の艇を含む組)を公式の扱いに合わせるため(docs の影運用メモ §5 追記3)。
 * 本番の清算の表には触らない。
 *
 * POST JSON: {"api_key":"...", "date":"YYYY-MM-DD", "statuses":[{"date","venue","race_no","lane","player_id","code"}, ...]}
 * 0件の日も lane_status_days に「取り込み済み」と記録する(印が無い = 返還なし、と区別するため)。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/lane_status_lib.php';
require_once __DIR__ . '/official_settlement_lib.php';   // 印の取込み後に、その日の払戻金のあるレースを清算する(2026-12-06〜)
require_once __DIR__ . '/live_results_lib.php';          // 日中の結果取り込みで入れた印の整理(2026-12-06〜)

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true);
if (!$in || ($in['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key']);
    exit;
}
$date = (string)($in['date'] ?? '');
$statuses = $in['statuses'] ?? [];
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_array($statuses)) {
    http_response_code(400);
    echo json_encode(['error' => 'date / statuses が不正'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = teiou_pdo('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'DB接続失敗']);
    exit;
}

$out = lane_status_save($pdo, $date, $statuses);
// 日中の結果取り込みで入れたレースは、成績ファイルの印が正(1日分がそろって届く)。成績ファイルに無い印を消す
try {
    $rs = $pdo->prepare('SELECT id, venue, race_no FROM races WHERE date = ?');
    $rs->execute([$date]);
    $keep = []; $idx = [];
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $keep[(int)$r['id']] = [];
        $idx[$r['venue'] . '|' . (int)$r['race_no']] = (int)$r['id'];
    }
    foreach ($statuses as $s) {
        $rid = $idx[($s['venue'] ?? '') . '|' . (int)($s['race_no'] ?? 0)] ?? null;
        if ($rid) $keep[$rid][] = (string)(int)($s['lane'] ?? 0);
    }
    $out['live_pruned'] = live_results_prune($pdo, 'race_lane_status', $keep);
} catch (PDOException $e) {
    $out['live_prune_error'] = $e->getMessage();
}
// その日のうち、公式の払戻金があり未清算のレースを清算する(返還の印がそろうのを待っていたレース)。清算済みはそのまま
if (empty($in['no_settle'])) {
    $st = $pdo->prepare("SELECT DISTINCT r.id FROM races r JOIN race_payouts p ON p.race_id = r.id AND p.bet_type = '3連単'
                         JOIN strategies s ON s.race_id = r.id LEFT JOIN strategy_results sr ON sr.strategy_id = s.id
                         WHERE r.date = ? AND sr.id IS NULL");
    $st->execute([$date]);
    $out['settle'] = official_settle_races($pdo, $st->fetchAll(PDO::FETCH_COLUMN));
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
