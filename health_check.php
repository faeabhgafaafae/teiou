<?php
/**
 * health_check.php — データ取得・生成・清算のヘルスチェックAPI(2026-11-07〜。読み取り + チェック結果の記録のみ)
 *
 * GET  ?api_key=xxx&date=YYYY-MM-DD[&detail=1]
 *      その日の出走表・オッズ・買い目(締切前に生成されたか)・成績の状態と、記録済みのチェック結果を返す。
 *      detail=1 で、締切前に買い目を作れなかったレースの一覧(理由つき)も返す。
 * POST ?api_key=xxx  body: {"date":"YYYY-MM-DD","check":"racelist","status":"ok|retrying|alert|pending",
 *                           "detail":"...","action":true|false,"send_id":"..."}
 *      healthcheck.py(毎時の自動チェック)が判定結果と再実行の有無を記録する。admin.php が alert を警告表示する。
 * 集計は health_lib.php。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/health_lib.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/day_completeness_lib.php';   // 日ごとのデータのそろい具合(2026-12-06〜)

header('Content-Type: application/json; charset=utf-8');
require_admin_or_api_key($_GET['api_key'] ?? '');

// 記録を受け付ける項目(healthcheck.py が record() で送る名前はすべてここに入れる。tests/HealthCheckRecordNamesTest.php)
const HC_CHECK_NAMES = ['racelist', 'odds', 'strategies', 'results', 'schedule', 'completeness', 'blocked'];

$pdo = get_db();
$now = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $date   = (string)($in['date'] ?? '');
    $check  = (string)($in['check'] ?? '');
    $status = (string)($in['status'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        || !in_array($check, HC_CHECK_NAMES, true)
        || !in_array($status, ['ok', 'retrying', 'alert', 'pending'], true)) {
        json_response(['error' => 'date / check(racelist|odds|strategies|results|schedule|completeness|blocked) / status(ok|retrying|alert|pending) が不正'], 400);
    }
    hc_record($pdo, $date, $check, $status, mb_substr((string)($in['detail'] ?? ''), 0, 1000), !empty($in['action']), $now,
              isset($in['send_id']) ? (string)$in['send_id'] : null);   // 送り直しの2回目を無視する印(2026-12-15〜)
    json_response(['ok' => true]);
}

$date = $_GET['date'] ?? substr($now, 0, 10);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    json_response(['error' => 'date不正'], 400);
}

$rows    = hc_race_rows($pdo, $date);
$summary = hc_day_summary($rows, $now);
$checks  = array_values(array_filter(hc_list($pdo, $date), fn($c) => $c['check_date'] === $date));

// 締切済みで未清算のレース(healthcheck.py が boatrace.jp で「レース中止」かどうかを確かめるため)。
// known_cancelled = 中止と分かっているレース(成績ファイル・前の回の確認。hc_known_cancelled)。healthcheck.py は確かめ直さない(2026-12-29〜)
$known_cancelled = hc_known_cancelled($pdo, $date);
$unsettled = [];
foreach ($rows as $rid => $r) {
    if ($r['deadline'] !== null && $r['deadline'] <= $now && !$r['settled'] && $r['n_entries'] > 0) {
        $unsettled[] = ['race_id' => $rid, 'venue' => $r['venue'], 'race_no' => $r['race_no'],
                        'known_cancelled' => $known_cancelled[$rid] ?? null];
    }
}
// data_quality.php に欠損日('gap')として登録済みの日。予測・買い目が無いのは既知なので、
// healthcheck.py は買い目なし・レース0件を警告・再実行の対象にしない(2026-11-30〜)
// 締切時刻のおかしなレース(schedule_check_lib.php。ミッドナイト開催の想定内は除く)。healthcheck.py が 'schedule' として記録する
require_once __DIR__ . '/schedule_check_lib.php';
$schedule_warnings = [];
foreach (schedule_anomalies($pdo, $date, $date) as $a) {
    if (schedule_is_warning($a)) $schedule_warnings[] = schedule_warning_text($a);
}
$out = ['date' => $date, 'now' => $now, 'summary' => $summary, 'reason_labels' => HC_REASON_LABELS, 'checks' => $checks,
        'unsettled_races' => $unsettled, 'known_gap' => data_quality_issue_on($date, ['gap']) !== null,
        'schedule_warnings' => $schedule_warnings,
        // 公式のレース一覧(成績ファイル)と、成績・3連単の払戻のそろい具合。当日は pending
        'completeness' => dc_days($pdo, $date, $date, substr($now, 0, 10))[0] ?? null];
// 公式サイトの 403 で止まった回(scrape_blocks_lib.php。2026-12-13〜)。healthcheck.py が 'blocked' として記録する
try {
    require_once __DIR__ . '/scrape_blocks_lib.php';
    $sb = scrape_blocks_summary($pdo, $date);
    $out['scrape_blocks'] = $sb + ['detail' => scrape_blocks_detail($sb)];
    // ヘルスチェック自身が続けて 403 で確認できていない回数(2026-12-15〜。healthcheck.py が2回続けば警告にする)
    $out['healthcheck_403_streak'] = scrape_blocks_streak($pdo);
} catch (Throwable $e) {
    $out['scrape_blocks'] = null;
    $out['healthcheck_403_streak'] = 0;
}
if (($_GET['detail'] ?? '') === '1') {
    $late = [];
    foreach ($rows as $rid => $r) {
        if ($r['deadline'] === null || $r['deadline'] > $now) continue;
        $reason = hc_late_reason($r);
        if ($reason === null && !$r['balance_without_odds']) continue;
        $late[] = ['race_id' => $rid, 'venue' => $r['venue'], 'race_no' => $r['race_no'], 'deadline' => $r['deadline'],
                   'first_entry' => $r['first_entry'], 'first_strategy' => $r['first_strategy'],
                   'reason' => $reason, 'balance_without_odds' => $r['balance_without_odds']];
    }
    $out['late_races'] = $late;
    // その日の締切時刻の変更の記録(締切の変更・中止で「締切後に生成」に見えるレースを確かめるため。2026-12-29〜)
    require_once __DIR__ . '/schedule_sync_lib.php';
    try { $out['schedule_changes'] = schedule_sync_changes($pdo, $date, $date); } catch (PDOException $e) { $out['schedule_changes'] = null; }
}
json_response($out);
