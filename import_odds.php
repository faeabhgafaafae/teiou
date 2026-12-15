<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true);

if (!$input || ($input['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data       = $input['data'] ?? [];
$date       = $data['date']       ?? '';
$venue      = $data['venue']      ?? '';
$race_no    = $data['race_no']    ?? 0;
$odds       = $data['odds']       ?? [];
$odds_multi = $data['odds_multi'] ?? [];

if (!$date || !$venue || !$race_no || (!$odds && !$odds_multi)) {
    http_response_code(400);
    echo json_encode(['error' => 'date, venue, race_no, odds(またはodds_multi) は必須です'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3連単以外の賭式はここに列挙された型のみ受け付ける。任意文字列がテーブルに混入するのを防ぐため
$VALID_BET_TYPES = ['tansho', 'fukusho', 'rentan2', 'renfuku2', 'kakurenku', 'sanrenfuku'];

try {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = teiou_pdo($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'DB接続失敗: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

$stmt = $pdo->prepare('SELECT id FROM races WHERE date = ? AND venue = ? AND race_no = ?');
$stmt->execute([$date, $venue, (int)$race_no]);
$race = $stmt->fetch();

if (!$race) {
    http_response_code(404);
    echo json_encode(['error' => 'レースが見つかりません (races未登録)'], JSON_UNESCAPED_UNICODE);
    exit;
}

$race_id = $race['id'];

// 公式のページにある、その場の全レースの締切予定時刻を反映する(2026-12-12〜。schedule_sync_lib.php)。
// 締切の遅れに追いつくため。締切前かどうかの判定(オッズの記録など)より先に行う。失敗しても取込みは続ける
$schedule = ['changes' => [], 'revived' => [], 'error' => null];
if (!empty($data['deadlines'])) {
    try {
        require_once __DIR__ . '/schedule_sync_lib.php';
        $schedule = schedule_sync_apply($pdo, $date, $venue, $data['deadlines'], 'odds');
        $schedule['revived'] = schedule_sync_revived($pdo, $schedule['changes']);
    } catch (Throwable $e) {
        $schedule['error'] = '締切の反映に失敗';
    }
}

// 3連単は戦略生成・的中判定の主軸なので専用テーブル(odds_3t)に格納。他賭式は odds_multi に分離。
// オッズはレース直前まで変動するためスクレイパーが複数回実行される。UPSERTで冪等にする。
$upsert = $pdo->prepare('
    INSERT INTO odds_3t (race_id, combo, odds)
    VALUES (?, ?, ?)
    ON DUPLICATE KEY UPDATE odds = VALUES(odds)
');

$ok = 0;
$errors = [];

foreach ($odds as $combo => $odds_val) {
    try {
        $upsert->execute([$race_id, $combo, $odds_val]);
        $ok++;
    } catch (PDOException $e) {
        $errors[] = ['combo' => $combo, 'message' => $e->getMessage()];
    }
}

// odds_multi は3連単以外の賭式をすべてまとめて管理。bet_type+combo で一意になる
$upsert_multi = $pdo->prepare('
    INSERT INTO odds_multi (race_id, bet_type, combo, odds)
    VALUES (?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE odds = VALUES(odds)
');

$ok_multi = 0;

foreach ($odds_multi as $bet_type => $combos) {
    if (!in_array($bet_type, $VALID_BET_TYPES, true) || !is_array($combos)) {
        continue;
    }
    foreach ($combos as $combo => $odds_val) {
        try {
            $upsert_multi->execute([$race_id, $bet_type, $combo, $odds_val]);
            $ok_multi++;
        } catch (PDOException $e) {
            $errors[] = ['combo' => $bet_type . ':' . $combo, 'message' => $e->getMessage()];
        }
    }
}

// オッズの更新時刻は直前情報用のbefore_updated_atとは独立して管理する
$pdo->prepare('UPDATE races SET odds_updated_at = NOW() WHERE id = ?')->execute([$race_id]);

// 締切前に最後に取れた3連単オッズを1回分だけ残す(odds_snapshot_lib.php。締切後は書かない)。失敗しても取込みは成功扱い
$snapshot_last = false;
if ($odds) {
    try {
        require_once __DIR__ . '/odds_snapshot_lib.php';
        $snapshot_last = odds_snapshot_save_last($pdo, (int)$race_id, $odds);
    } catch (Throwable $e) { /* 無視 */ }
}

echo json_encode([
    'race_id'  => (int)$race_id,
    'ok'       => $ok,
    'ok_multi' => $ok_multi,
    'snapshot_last' => $snapshot_last,
    'errors'   => $errors,
    'schedule' => $schedule,
], JSON_UNESCAPED_UNICODE);
