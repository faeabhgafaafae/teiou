<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_retry.php';   // DB の接続が断られたら繋ぎ直す(2026-12-15〜)
date_default_timezone_set('Asia/Tokyo');
header('Content-Type: application/json; charset=utf-8');

$api_key = $_GET['api_key'] ?? '';
if ($api_key !== API_KEY) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid API key'], JSON_UNESCAPED_UNICODE);
    exit;
}

$date = $_GET['date'] ?? date('Y-m-d');
$all  = ($_GET['all'] ?? '') === '1';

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

if ($all) {
    $stmt = $pdo->prepare('
        SELECT id AS race_id, date, venue, race_no, scheduled_time,
               TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(date, " ", scheduled_time)) AS minutes_until_deadline,
               TIMESTAMPDIFF(SECOND, NOW(), CONCAT(date, " ", scheduled_time)) AS seconds_until_deadline
        FROM races
        WHERE date = :date
          AND scheduled_time IS NOT NULL
        ORDER BY CONCAT(date, " ", scheduled_time) ASC
    ');
    $stmt->execute([':date' => $date]);
} else {
    // 締切前(締切まで0〜60分)のレースだけを対象にする(2026-12-06〜)。
    // 以前は締切5分後まで、さらに展示タイム・ST が空の艇がいるレースは締切後も無期限に対象にしていたが、
    // 欠場の艇は値が入らないため終日対象に残り、レース後のオッズで odds_3t を上書きし続けていた
    // (清算の払戻が変わる原因。docs/payout_official_20261206.md)。締切後の直前情報の補完は
    // boatrace.yml の backfill_missed_beforeinfo / 当日分の成績取込みで行う。
    // 締切60分より先のレース(まだ展示情報が未公開)は無駄打ちを避けるため対象外のまま。
    // exhibit_time/start_timingがまだNULLのレースを優先して返す（needs_scrape）
    // minutes_since_odds_update: オッズの最終更新からの経過分数(scrape_live.pyのフェーズ2で
    // 直近更新済みレースをスキップする判定に使う。未取得ならNULL)
    $stmt = $pdo->prepare('
        SELECT r.id AS race_id, r.date, r.venue, r.race_no, r.scheduled_time,
               TIMESTAMPDIFF(MINUTE, NOW(), CONCAT(r.date, " ", r.scheduled_time)) AS minutes_until_deadline,
               TIMESTAMPDIFF(SECOND, NOW(), CONCAT(r.date, " ", r.scheduled_time)) AS seconds_until_deadline,
               TIMESTAMPDIFF(MINUTE, r.odds_updated_at, NOW()) AS minutes_since_odds_update,
               EXISTS (
                   SELECT 1 FROM entries e
                   WHERE e.race_id = r.id
                     AND (e.exhibit_time IS NULL OR e.start_timing IS NULL)
               ) AS needs_scrape
        FROM races r
        WHERE r.date = :date
          AND r.scheduled_time IS NOT NULL
          AND CONCAT(r.date, " ", r.scheduled_time) > NOW()
          AND CONCAT(r.date, " ", r.scheduled_time) <= NOW() + INTERVAL 60 MINUTE
        ORDER BY needs_scrape DESC, CONCAT(r.date, " ", r.scheduled_time) ASC
    ');
    $stmt->execute([':date' => $date]);
}
$races = $stmt->fetchAll();
foreach ($races as &$r) {
    if (array_key_exists('needs_scrape', $r)) {
        $r['needs_scrape'] = (bool)$r['needs_scrape'];
    }
}
unset($r);

$out = ['count' => count($races), 'races' => $races];
// 締切を過ぎたが、その場にほかに締切前のレースが無く、締切の表を読む機会が無いレース(場ごとに1つ。最終レースの遅れなど。
// scrape_live.py がそのページの締切の表だけを読む。2026-12-12〜 schedule_sync_lib.php)
if (!$all) {
    try {
        require_once __DIR__ . '/schedule_sync_lib.php';
        $out['recheck'] = schedule_sync_recheck_targets($pdo, $date);
    } catch (Throwable $e) {
        $out['recheck'] = [];
    }
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
