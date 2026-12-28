<?php
/**
 * fix_schedule_time.php — 1レースの締切時刻(races.scheduled_time)を公式の値に直す管理用API(2026-12-06〜)。
 * 取込みのやり直しでは直らない過去の締切時刻を、公式の出走表で確かめた値に直すときに使う。
 *
 * POST JSON(api_key 必須。管理者ログインでも可):
 *   {"api_key":"...", "date":"YYYY-MM-DD", "venue":"下関", "race_no":10, "scheduled_time":"21:44",
 *    "reason":"公式 raceindex の値", "apply": false}
 * apply=false(既定)は確認だけで DB を変えない。応答に、変更前後の時刻と、買い目ごとに「締切前に作られたか」
 * (成績に入るか。data_quality.php の strategy_counted)の変更前・変更後を出す。
 * apply=true で更新し、schedule_fixes に記録する(誰が・いつ・何から何へ・理由)。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true) ?: [];
require_admin_or_api_key((string)($in['api_key'] ?? ($_GET['api_key'] ?? '')));

$date  = (string)($in['date'] ?? '');
$venue = (string)($in['venue'] ?? '');
$no    = (int)($in['race_no'] ?? 0);
$new   = (string)($in['scheduled_time'] ?? '');
$reason = mb_substr((string)($in['reason'] ?? ''), 0, 200);
$apply = !empty($in['apply']);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $venue === '' || $no < 1 || $no > 12
    || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $new) || $reason === '') {
    json_response(['error' => 'date / venue / race_no(1-12) / scheduled_time(HH:MM) / reason は必須'], 400);
}

$pdo = get_db();
$st = $pdo->prepare('SELECT id, scheduled_time FROM races WHERE date = ? AND venue = ? AND race_no = ?');
$st->execute([$date, $venue, $no]);
$race = $st->fetch(PDO::FETCH_ASSOC);
if (!$race) json_response(['error' => 'レースが見つかりません'], 404);
$old = $race['scheduled_time'] !== null ? substr($race['scheduled_time'], 0, 5) : null;

$st = $pdo->prepare('SELECT s.id, s.strategy_type, s.created_at, s.updated_at, sr.id AS sr_id
                     FROM strategies s LEFT JOIN strategy_results sr ON sr.strategy_id = s.id WHERE s.race_id = ? ORDER BY s.id');
$st->execute([(int)$race['id']]);
$strategies = [];
$changed = 0;
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
    $before = strategy_counted($s['created_at'], $date, $old, $s['updated_at']);
    $after  = strategy_counted($s['created_at'], $date, $new, $s['updated_at']);
    if ($before !== $after && $s['sr_id'] !== null) $changed++;
    $strategies[] = ['strategy_type' => $s['strategy_type'], 'created_at' => $s['created_at'], 'settled' => $s['sr_id'] !== null,
                     'counted_before' => $before, 'counted_after' => $after];
}

$out = ['race_id' => (int)$race['id'], 'date' => $date, 'venue' => $venue, 'race_no' => $no,
        'scheduled_time_before' => $old, 'scheduled_time_after' => $new, 'applied' => false,
        'strategies' => $strategies, 'settled_strategies_counted_changed' => $changed];

if ($apply && $old !== $new) {
    $pdo->exec('CREATE TABLE IF NOT EXISTS schedule_fixes (
        id INT AUTO_INCREMENT PRIMARY KEY, race_id INT NOT NULL, old_time VARCHAR(8) NULL, new_time VARCHAR(8) NOT NULL,
        reason VARCHAR(200) NOT NULL, fixed_at DATETIME NOT NULL)');
    $now = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE races SET scheduled_time = ? WHERE id = ?')->execute([$new . ':00', (int)$race['id']]);
    $pdo->prepare('INSERT INTO schedule_fixes (race_id, old_time, new_time, reason, fixed_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([(int)$race['id'], $old, $new, $reason, $now]);
    $pdo->commit();
    $out['applied'] = true;
}
json_response($out);
