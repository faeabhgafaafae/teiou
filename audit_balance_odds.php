<?php
/**
 * audit_balance_odds.php — 「オッズ無しでバランスの買い目を作った」レースの原因の調査(2026-12-06〜。読み取り専用・DB書き込みなし)
 *
 * health_check.php の balance_without_odds は「バランスの買い目に、今の odds_3t で 100倍を超える組が入っている」レース。
 * 今の odds_3t は締切後の取得(夜の確定オッズなど)で上書きされるため、買い目を作った時点のオッズ
 * (odds_snapshots kind='pred'。2026-12-05〜保存)と比べて、原因を次に分ける:
 *   no_odds       … 買い目を作った時点でオッズが1件も無かった(オッズ条件が効いていない)
 *   partial_odds  … 作った時点のオッズに、その組が無かった(一部の組だけ取れていた)
 *   drift         … 作った時点ではその組は 100倍以下で、その後(締切前の取り直し・確定オッズ)に 100倍を超えた
 *   no_snapshot   … 作った時点のオッズが残っていない(2026-12-04 以前など)
 *
 * GET ?api_key=xxx&from=YYYY-MM-DD&to=YYYY-MM-DD
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/health_lib.php';
require_once __DIR__ . '/odds_snapshot_lib.php';
require_once __DIR__ . '/generate_strategies.php';   // BALANCE_MAX_ODDS

header('Content-Type: application/json; charset=utf-8');
require_admin_or_api_key($_GET['api_key'] ?? '');

$from = $_GET['from'] ?? date('Y-m-d');
$to   = $_GET['to']   ?? $from;
foreach ([$from, $to] as $d) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) json_response(['error' => '日付が不正です'], 400);
}

$pdo = get_db();
$out = ['from' => $from, 'to' => $to, 'max_odds' => BALANCE_MAX_ODDS, 'days' => [], 'races' => []];
for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
    $out['days'][$d] = audit_balance_odds_day($pdo, $d, $out['races']);
}
json_response($out);

/** 1日分。$races に flagged のレースを足し、日の集計を返す */
function audit_balance_odds_day(PDO $pdo, string $date, array &$races): array {
    $rows = hc_race_rows($pdo, $date, BALANCE_MAX_ODDS);
    $count = ['flagged' => 0, 'no_odds' => 0, 'partial_odds' => 0, 'drift' => 0, 'no_snapshot' => 0];
    $st = $pdo->prepare("SELECT s.combinations, s.created_at, r.odds_updated_at
                         FROM strategies s JOIN races r ON r.id = s.race_id
                         WHERE s.race_id = ? AND s.strategy_type = 'バランス'");
    $oq = $pdo->prepare('SELECT combo, odds, updated_at FROM odds_3t WHERE race_id = ? AND odds > ?');
    foreach ($rows as $rid => $r) {
        if (!$r['balance_without_odds'] && empty($r['balance_odds_drift'])) continue;   // health_lib の両方(2026-12-06〜分けた)
        $count['flagged']++;
        $st->execute([$rid]);
        $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $combos = json_decode((string)($s['combinations'] ?? '[]'), true) ?: [];
        $oq->execute([$rid, BALANCE_MAX_ODDS]);
        $over = [];
        foreach ($oq->fetchAll(PDO::FETCH_ASSOC) as $o) $over[$o['combo']] = $o;
        $pred = odds_snapshot_get($pdo, (int)$rid, 'pred');
        $last = odds_snapshot_get($pdo, (int)$rid, 'last');
        $items = [];
        $cause = null;
        foreach ($combos as $c) {
            if (!isset($over[$c])) continue;
            if ($pred === null)               $why = 'no_snapshot';
            elseif ($pred['n_combos'] === 0)  $why = 'no_odds';
            elseif (!isset($pred['odds'][$c])) $why = 'partial_odds';
            else                               $why = 'drift';
            // レースの原因は重い順(no_odds > partial_odds > no_snapshot > drift)
            $rank = ['no_odds' => 4, 'partial_odds' => 3, 'no_snapshot' => 2, 'drift' => 1];
            if ($cause === null || $rank[$why] > $rank[$cause]) $cause = $why;
            $items[] = ['combo' => $c, 'now_odds' => (float)$over[$c]['odds'], 'now_updated_at' => $over[$c]['updated_at'],
                        'pred_odds' => $pred['odds'][$c] ?? null, 'last_odds' => $last['odds'][$c] ?? null, 'why' => $why];
        }
        $cause = $cause ?? 'drift';
        $count[$cause]++;
        $races[] = ['race_id' => $rid, 'date' => $date, 'venue' => $r['venue'], 'race_no' => $r['race_no'],
                    'deadline' => $r['deadline'], 'strategy_created_at' => $s['created_at'] ?? null,
                    'pred_saved_at' => $pred['saved_at'] ?? null, 'pred_odds_fetched_at' => $pred['odds_fetched_at'] ?? null,
                    'pred_n_combos' => $pred['n_combos'] ?? null, 'last_saved_at' => $last['saved_at'] ?? null,
                    'last_n_combos' => $last['n_combos'] ?? null, 'odds_updated_at' => $s['odds_updated_at'] ?? null,
                    'cause' => $cause, 'combos' => $items];
    }
    return $count;
}
