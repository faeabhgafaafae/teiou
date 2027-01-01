<?php
/**
 * admin_refresh.php — 管理画面の重い集計を計算し直して置く(2026-12-29〜。admin_status_lib.php)。
 * 前日より前の日に残った警告も、今のデータで確認し直す(health_recheck_lib.php)。予想・買い目・清算・成績は書き換えない。
 *
 * POST JSON {"api_key", "all": true|false}。healthcheck.py が毎時呼ぶ。管理画面の「集計し直す」は管理者のログインで呼ぶ(X-Teiou-Request が要る)。
 * all = もう変わらない判定の結果も計算し直す。
 * 応答の judged = 期間が終わった影運用の判定の結果(2027-01-02〜。判定前のものは入らない)。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_status_lib.php';
require_once __DIR__ . '/health_recheck_lib.php';

$in = json_decode(file_get_contents('php://input'), true) ?: [];
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_response(['error' => 'POST だけ'], 405);
if (($in['api_key'] ?? '') !== API_KEY) {
    require_same_site_post();
    require_admin_or_api_key('');
}
session_write_close();   // 集計のあいだ、同じ人の別の画面を待たせない
$pdo = get_db();
$now = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
try { $resolved = hc_recheck_old($pdo, substr($now, 0, 10), $now); } catch (Throwable $e) { $resolved = ['error' => mb_substr($e->getMessage(), 0, 200)]; }
$sec = admin_refresh_caches($pdo, $now, !empty($in['all']));
try { $judged = admin_finished_judgements($pdo, $now); } catch (Throwable $e) { $judged = []; }
json_response(['ok' => true, 'at' => $now, 'resolved' => $resolved, 'sec' => $sec, 'judged' => $judged, 'peak_mb' => round(memory_get_peak_usage(true) / 1048576)]);
