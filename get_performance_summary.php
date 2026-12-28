<?php
/**
 * 艇王 - 成績・回収率: 全体サマリーAPI(無料公開)。現行モデルの再現成績(2026-06-29〜。replay_cv_lib.php)
 * GET /get_performance_summary.php
 * 以前の ?from= は使わない(2026-12-29〜。付いていても同じ成績を返す。今までの成績は管理画面の performance_admin.php)。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/replay_cv_lib.php';

$rows = replay_cv_rows(get_db());
json_response(['name' => REPLAY_CV_NAME, 'date_range' => perf_range($rows), 'stats' => perf_totals($rows)]);
