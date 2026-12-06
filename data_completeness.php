<?php
/**
 * data_completeness.php — 日ごとのデータのそろい具合(2026-12-06〜。管理者・キーのみ。読み取り専用)
 *
 * GET ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD
 *     日ごとに、DB のレース数・成績のあるレース・3連単の払戻のあるレースと、成績ファイルの公式のレース一覧
 *     (結果あり・中止・不成立)を比べた結果(day_completeness_lib.php)。
 * GET ?api_key=xxx&date=YYYY-MM-DD&generated=1
 *     その日の予測・買い目・影運用の行数(predictions / predictions_v2 / strategies / strategy_results / shadow_predictions)。
 *     欠損日として後から出走表・成績だけ取り込んだ日に、予測・買い目が作られていないことを確かめる(表が無ければ null)。
 * GET ?api_key=xxx&date=YYYY-MM-DD&ids=1
 *     その日のレース(学習・検証から外すものを除く)の race_id の一覧と、成績・3連単の払戻のあるレース数
 *     (夜の CSV の確認 check_export_csv.py が使う)。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/day_completeness_lib.php';
require_once __DIR__ . '/data_quality.php';

header('Content-Type: application/json; charset=utf-8');
require_admin_or_api_key($_GET['api_key'] ?? '');

$today = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
$pdo = get_db();

if (($_GET['generated'] ?? '') === '1') {
    $date = $_GET['date'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_response(['error' => 'date が不正です'], 400);
    $counts = [];
    foreach (['predictions', 'predictions_v2', 'strategies', 'strategy_results', 'shadow_predictions'] as $t) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM $t x JOIN races r ON r.id = x.race_id WHERE r.date = ?");
            $st->execute([$date]);
            $counts[$t] = (int)$st->fetchColumn();
        } catch (PDOException $e) {
            $counts[$t] = null;
        }
    }
    json_response(['date' => $date, 'counts' => $counts]);
}

if (($_GET['ids'] ?? '') === '1') {
    $date = $_GET['date'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_response(['error' => 'date が不正です'], 400);
    // 夜の CSV(export_*.php)と同じく、学習・検証から外すレース(場の取り違えなど)は除く
    $st = $pdo->prepare("SELECT r.id,
                                EXISTS (SELECT 1 FROM results x WHERE x.race_id = r.id AND x.actual_rank IN (1,2,3)) AS has_res,
                                EXISTS (SELECT 1 FROM race_payouts p WHERE p.race_id = r.id AND p.bet_type = '3連単') AS has_pay
                         FROM races r WHERE r.date = ?" . training_exclusion_sql('r.date'));
    $st->execute([$date]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    json_response(['date' => $date,
                   'race_ids' => array_map(fn($r) => (int)$r['id'], $rows),
                   'with_results' => count(array_filter($rows, fn($r) => (int)$r['has_res'] > 0)),
                   'with_payouts' => count(array_filter($rows, fn($r) => (int)$r['has_pay'] > 0))]);
}

$from = $_GET['from'] ?? date('Y-m-d', strtotime("$today -7 days"));
$to   = $_GET['to']   ?? $today;
foreach ([$from, $to] as $d) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) json_response(['error' => '日付が不正です'], 400);
}
$days = dc_days($pdo, $from, $to, $today);
json_response([
    'from' => $from, 'to' => $to, 'today' => $today,
    'n_days' => count($days),
    'n_gap_days' => count(array_filter($days, fn($d) => $d['status'] === 'gap')),
    'days' => $days,
]);
