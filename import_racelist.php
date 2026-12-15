<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
require_once __DIR__ . '/player_master_lib.php';

/**
 * 艇王 - 出走表インポートAPI
 * scrape_racelist.py からJSONで受け取ってDBに登録する
 */

header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true);
if (($input['api_key'] ?? '') !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => '認証エラー']);
    exit;
}

try {
    $pdo = teiou_pdo(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    http_response_code(500);
    if (function_exists('teiou_note_error')) teiou_note_error($e);
    echo json_encode(['error' => 'DB接続失敗']);
    exit;
}

$data           = $input['data'] ?? [];
$date           = $data['date']           ?? null;
$venue          = $data['venue']          ?? null;
$race_no        = $data['race_no']        ?? null;
$players        = $data['players']        ?? [];
$scheduled_time = $data['scheduled_time'] ?? null;

if (!$date || !$venue || !$race_no) {
    echo json_encode(['error' => 'パラメータ不足']);
    exit;
}

// races テーブルにupsert（締切時刻も保存）
$stmt_race = $pdo->prepare("
    INSERT INTO races (date, venue, race_no, scheduled_time)
    VALUES (:date, :venue, :race_no, :scheduled_time)
    ON DUPLICATE KEY UPDATE
        scheduled_time = COALESCE(VALUES(scheduled_time), scheduled_time)
");
$stmt_race->execute([
    ':date'           => $date,
    ':venue'          => $venue,
    ':race_no'        => $race_no,
    ':scheduled_time' => $scheduled_time,
]);

// 締切時刻の確認(schedule_check_lib.php。2026-12-06〜): 8:00 より前 / 21:30 より後(ミッドナイト開催を除く)/
// 同じ場・同じ日で R番号と締切の順が逆。取込みは止めず、応答(scrape_racelist.py が表示)とサーバーのログに出す
$schedule_warnings = [];
try {
    require_once __DIR__ . '/schedule_check_lib.php';
    foreach (schedule_anomalies($pdo, $date, $date, $venue) as $a) {
        if (schedule_is_warning($a)) $schedule_warnings[] = schedule_warning_text($a);
    }
    if ($schedule_warnings) error_log('[import_racelist] 締切時刻の確認: ' . implode(' / ', $schedule_warnings));
} catch (Throwable $e) { /* 確認の失敗は取込みに影響させない */ }

// race_id取得
$s = $pdo->prepare("SELECT id FROM races WHERE date=? AND venue=? AND race_no=?");
$s->execute([$date, $venue, $race_no]);
$race_id = $s->fetchColumn();

if (!$race_id) {
    echo json_encode(['error' => 'race_id取得失敗']);
    exit;
}

// 選手マスタに無い登録番号(新人)は出走表の氏名・級別・支部で登録してから取り込む
// (entries の外部キーで行が捨てられ、5艇のレースになっていた。player_master_lib.php)
$auto_registered = [];
try {
    $auto_registered = ensure_players($pdo, array_map(fn($p) => [
        'player_id' => $p['player_id'] ?? null, 'name' => $p['name'] ?? null,
        'grade' => $p['grade'] ?? null, 'branch' => $p['branch'] ?? null,
    ], $players), 'racelist', $date);
} catch (PDOException $e) {
    // 自動登録に失敗しても、既存選手の行は取り込む
}

// entries テーブルにupsert
$stmt_entry = $pdo->prepare("
    INSERT INTO entries
        (race_id, lane, player_id, motor_2rate)
    VALUES
        (:race_id, :lane, :player_id, :motor_2rate)
    ON DUPLICATE KEY UPDATE
        player_id=VALUES(player_id),
        motor_2rate=COALESCE(VALUES(motor_2rate), motor_2rate)
");

$ok = 0;
$errors = [];
foreach ($players as $p) {
    try {
        $stmt_entry->execute([
            ':race_id'     => $race_id,
            ':lane'        => $p['waku'],
            ':player_id'   => $p['player_id'],
            ':motor_2rate' => $p['motor_2rate'],
        ]);
        $ok++;
    } catch (PDOException $e) {
        $errors[] = [
            'lane'    => $p['waku'] ?? null,
            'message' => $e->getMessage(),
        ];
    }
}

echo json_encode([
    'race_id'        => $race_id,
    'ok'             => $ok,
    'errors'         => $errors,
    'scheduled_time' => $scheduled_time,
    'schedule_warnings' => $schedule_warnings,
    'auto_registered' => $auto_registered,
    'message'        => "{$ok}件登録完了" . (count($errors) > 0 ? "、" . count($errors) . "件失敗" : "")
                        . ($auto_registered ? "、選手マスタに自動登録: " . pm_registered_text($auto_registered) : ""),
], JSON_UNESCAPED_UNICODE);
