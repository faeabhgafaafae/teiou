<?php
/**
 * 艇王 - 会場横断 的中率比較ダッシュボードAPI(Premium限定)。現行モデルの再現成績(replay_cv_lib.php)
 * GET /get_dashboard_comparison.php
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/replay_cv_lib.php';

$user = current_user();
if (($user['plan'] ?? 'free') !== 'premium') {
    json_response(['error' => 'premium_required', 'message' => 'この機能はPremiumプラン限定です'], 403);
}
json_response(['by_venue' => perf_group(replay_cv_rows(get_db()), 'venue', fn($r) => $r['venue'])]);
