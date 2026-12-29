<?php
/**
 * health_recheck_lib.php — 前日より前の日に残った警告の確認し直し(2026-12-29〜)
 *
 * 毎時のヘルスチェック(healthcheck.py)は当日と前日だけを見るので、日付が変わったあとに解消した警告
 * (例: 12-26 三国の全レース中止。中止の記録は後からそろった)が「要対応」のまま残っていた。
 * ここでは、保存済みの警告(alert / retrying)を今のデータでもう一度見て、解消していれば ok に直す。取り直し・買い目の生成はしない。
 * admin_refresh.php(毎時、healthcheck.py の最後に呼ばれる)が使う。
 */
require_once __DIR__ . '/health_lib.php';
require_once __DIR__ . '/day_completeness_lib.php';
require_once __DIR__ . '/schedule_check_lib.php';
require_once __DIR__ . '/data_quality.php';

const HC_RECHECK_DAYS = 30;
const HC_MIN_BAD      = 3;   // healthcheck.py の MIN_BAD と同じ(これ未満の欠けは問題にしない)

/** 1件の警告を今のデータで見直す。解消していれば説明の文、まだなら null */
function hc_recheck_one(PDO $pdo, string $date, string $check, string $today, string $now): ?string {
    if (in_array($check, ['odds', 'blocked'], true)) return '当日だけの警告。日が過ぎたので対応は要らない';
    if ($check === 'schedule') {
        foreach (schedule_anomalies($pdo, $date, $date) as $a) if (schedule_is_warning($a)) return null;
        return '締切時刻に問題なし';
    }
    if ($check === 'completeness' || $check === 'racelist') {
        $d = dc_days($pdo, $date, $date, $today)[0] ?? null;
        return $d !== null && $d['status'] === 'ok' ? 'レース・成績・払戻がそろっている' : null;
    }
    // results(成績・買い目): 中止と分かっているレースを除いた未清算が HC_MIN_BAD 未満なら解消
    if (data_quality_issue_on($date, ['gap']) !== null) return '欠損日として登録済み';
    $rows = hc_race_rows($pdo, $date);
    if (!$rows) return null;
    $cancelled = hc_known_cancelled($pdo, $date);
    $unsettled = 0; $n_cancel = 0;
    foreach ($rows as $id => $r) {
        if ($r['settled'] || $r['n_entries'] === 0 || $r['deadline'] === null || $r['deadline'] > $now) continue;
        if (isset($cancelled[$id])) $n_cancel++; else $unsettled++;
    }
    if ($unsettled >= HC_MIN_BAD) return null;
    $text = "未清算 {$unsettled}R" . ($n_cancel ? "・中止 {$n_cancel}R" : '');
    $missing = hc_day_summary($rows, $now)['missing_strategy'];
    // 締切後に買い目を作ると結果を知った状態での選定になり得るので、後からは作らない = できる対応が無い
    if ($missing) $text .= "。買い目なし {$missing}R は、締切を過ぎたので後からは作らない";
    return $text;
}

/** 前日より前(HC_RECHECK_DAYS 日以内)の警告を見直す。@return array [['date','check','text'], ...](ok に直したもの) */
function hc_recheck_old(PDO $pdo, string $today, string $now): array {
    $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
    $done = [];
    foreach (hc_list($pdo, date('Y-m-d', strtotime($today . ' -' . HC_RECHECK_DAYS . ' day'))) as $h) {
        if ($h['check_date'] >= $yesterday || !in_array($h['status'], ['alert', 'retrying'], true)) continue;   // 当日・前日は healthcheck.py が見る
        $text = hc_recheck_one($pdo, $h['check_date'], $h['check_name'], $today, $now);
        if ($text === null) continue;
        hc_record($pdo, $h['check_date'], $h['check_name'], 'ok', mb_substr("確認し直して解消: {$text}(前の警告: {$h['detail']})", 0, 1000), false, $now);
        $done[] = ['date' => $h['check_date'], 'check' => $h['check_name'], 'text' => $text];
    }
    return $done;
}
