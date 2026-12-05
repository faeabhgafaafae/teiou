<?php
/**
 * replay_save.php — 再現成績の集計を保存する管理用API(2026-12-06〜。replay_lib.php)。
 * 手元の tools/replay_20261206/replay_report.py が作った upload.json を送る。前回の値は置き換える。
 * 本番の予想・買い目・清算・公開の成績には触らない(replay_daily / replay_meta だけに書く)。
 *
 * POST JSON: {"api_key":"...", "meta":{...}, "rows":[{"variant","date","strategy_type","n","hits","cost","payout"}, ...]}
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/replay_lib.php';

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true) ?: [];
require_admin_or_api_key((string)($in['api_key'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_array($in['meta'] ?? null) || !is_array($in['rows'] ?? null)) {
    json_response(['error' => 'POST で meta / rows を送ってください'], 400);
}
json_response(replay_save(get_db(), $in['meta'], $in['rows']));
