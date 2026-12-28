<?php
/**
 * 艇王 - 成績・回収率: 日別推移API(standard/premium限定)。現行モデルの再現成績(replay_cv_lib.php)
 * GET /get_performance_daily.php?bucket=daily(既定)|weekly
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/replay_cv_lib.php';

$user = current_user();
if (($user['plan'] ?? 'free') === 'free') {
    json_response(['error' => 'premium_required', 'message' => 'この機能はStandard/Premiumプラン限定です'], 403);
}

// 週次は月曜起点。率は週の合計(的中・投資額・払戻額)から出す
$bucket = (($_GET['bucket'] ?? 'daily') === 'weekly') ? 'weekly' : 'daily';
$key = $bucket === 'weekly'
    ? fn($r) => date('Y-m-d', strtotime($r['date'] . ' -' . ((int)date('N', strtotime($r['date'])) - 1) . ' days'))
    : fn($r) => $r['date'];
json_response(['bucket' => $bucket, 'daily' => perf_group(replay_cv_rows(get_db()), 'date', $key)]);
