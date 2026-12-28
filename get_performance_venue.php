<?php
/**
 * 艇王 - 成績・回収率: 戦略×会場 クロス集計API(standard/premium限定)。現行モデルの再現成績(replay_cv_lib.php)
 * GET /get_performance_venue.php
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/replay_cv_lib.php';

$user = current_user();
if (($user['plan'] ?? 'free') === 'free') {
    json_response(['error' => 'premium_required', 'message' => 'この機能はStandard/Premiumプラン限定です'], 403);
}
json_response(['by_venue' => perf_group(replay_cv_rows(get_db()), 'venue', fn($r) => $r['venue'])]);
