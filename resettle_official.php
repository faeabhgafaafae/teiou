<?php
/**
 * resettle_official.php — 過去の買い目を公式の払戻金で清算し直す管理用API(2026-12-06〜。official_settlement_lib.php)。
 *
 * POST JSON(api_key 必須。管理者ログインでも可):
 *   {"api_key":"...", "mode":"stats"}
 *       … 公開の成績(リーク込み期間・場の取り違えを除く、締切前に作られた買い目)の戦略別の値を、保存されている清算から出す(読み取りのみ)
 *   {"api_key":"...", "mode":"diff"}
 *       … 清算し直しで変わった買い目の内訳(払戻0円だった的中が直った・返還を加えた・払戻が増えた・減った)。読み取りのみ
 *   {"api_key":"...", "mode":"plan",  "from":"YYYY-MM-DD", "to":"YYYY-MM-DD"}
 *       … 清算し直したときの変化を出す(読み取りのみ)。公式の払戻が無く清算し直せない(今の値のまま残る)買い目の一覧も出す
 *   {"api_key":"...", "mode":"apply", "from":"YYYY-MM-DD", "to":"YYYY-MM-DD"}
 *       … 清算し直す。変わる行の元の値は sr_resettle_backup に残す(同じ行は最初の値だけ)
 * 共有ホスティングの実行時間のため、from〜to は1週間程度ずつ呼ぶ。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/official_settlement_lib.php';

header('Content-Type: application/json; charset=utf-8');
$in = json_decode(file_get_contents('php://input'), true) ?: [];
require_admin_or_api_key((string)($in['api_key'] ?? ''));
set_time_limit(280);
$pdo = get_db();
$mode = (string)($in['mode'] ?? 'plan');

// 公開の成績と同じ範囲で、戦略別に集計する(期間は [from, to]、to=null は最後まで)
function resettle_stats(PDO $pdo, string $from, ?string $to): array {
    $sql = "SELECT s.strategy_type, COUNT(*) AS n, SUM(sr.is_hit) AS hits, SUM(sr.cost) AS cost, SUM(sr.payout) AS payout
            FROM strategy_results sr JOIN strategies s ON s.id = sr.strategy_id JOIN races r ON r.id = sr.race_id
            WHERE r.date >= ?" . ($to !== null ? ' AND r.date <= ?' : '') . public_exclusion_sql('r.date') . pre_deadline_sql('sr')
         . ' GROUP BY s.strategy_type';
    $st = $pdo->prepare($sql);
    $st->execute($to !== null ? [$from, $to] : [$from]);
    $out = [];
    $tot = ['n' => 0, 'hits' => 0, 'cost' => 0, 'payout' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $x = ['n' => (int)$r['n'], 'hits' => (int)$r['hits'], 'cost' => (int)$r['cost'], 'payout' => (int)$r['payout']];
        foreach ($tot as $k => $_) $tot[$k] += $x[$k];
        $out[$r['strategy_type']] = $x;
    }
    $out['合計'] = $tot;
    foreach ($out as &$x) {
        $x['hit_rate'] = $x['n'] ? round($x['hits'] / $x['n'] * 100, 2) : null;
        $x['roi'] = $x['cost'] ? round($x['payout'] / $x['cost'] * 100, 2) : null;
    }
    return $out;
}

if ($mode === 'stats') {
    json_response(['all' => resettle_stats($pdo, '2026-06-29', null), 'current' => resettle_stats($pdo, '2026-09-29', null),
                   'nov05_dec01' => resettle_stats($pdo, '2026-11-05', '2026-12-01')]);
}

// 清算し直しで変わった買い目の内訳(読み取りのみ)。sr_resettle_backup(元の値)と今の値を比べる。公開の成績と同じ範囲
if ($mode === 'diff') {
    $ranges = ['all' => ['2026-06-29', null], 'current' => ['2026-09-29', null], 'nov05_dec01' => ['2026-11-05', '2026-12-01']];
    $out = [];
    foreach ($ranges as $name => [$f, $t]) {
        $st = $pdo->prepare("SELECT s.strategy_type, b.is_hit AS old_hit, b.payout AS old_payout, sr.is_hit, sr.payout
            FROM sr_resettle_backup b JOIN strategy_results sr ON sr.strategy_id = b.strategy_id
            JOIN strategies s ON s.id = sr.strategy_id JOIN races r ON r.id = sr.race_id
            WHERE r.date >= ?" . ($t !== null ? ' AND r.date <= ?' : '') . public_exclusion_sql('r.date') . pre_deadline_sql('sr'));
        $st->execute($t !== null ? [$f, $t] : [$f]);
        $c = [];
        foreach (['zero_payout_hit_fixed', 'refund_added', 'hit_increase', 'hit_decrease', 'hit_lost', 'hit_gained'] as $k) $c[$k] = ['n' => 0, 'amount' => 0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $d = (int)$x['payout'] - (int)$x['old_payout'];
            if ((int)$x['old_hit'] === 1 && (int)$x['is_hit'] === 0) $k = 'hit_lost';
            elseif ((int)$x['old_hit'] === 0 && (int)$x['is_hit'] === 1) $k = 'hit_gained';
            elseif ((int)$x['old_hit'] === 1 && (int)$x['old_payout'] === 0 && $d > 0) $k = 'zero_payout_hit_fixed';
            elseif ((int)$x['is_hit'] === 0 && $d > 0) $k = 'refund_added';
            elseif ($d > 0) $k = 'hit_increase';
            elseif ($d < 0) $k = 'hit_decrease';
            else continue;
            $c[$k]['n']++;
            $c[$k]['amount'] += $d;
        }
        $out[$name] = $c;
    }
    json_response($out);
}

$from = (string)($in['from'] ?? '');
$to   = (string)($in['to'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to
    || !in_array($mode, ['plan', 'apply'], true)) {
    json_response(['error' => 'mode(stats|plan|apply) / from / to が不正'], 400);
}

$st = $pdo->prepare('SELECT DISTINCT s.race_id FROM strategies s JOIN races r ON r.id = s.race_id WHERE r.date BETWEEN ? AND ? ORDER BY s.race_id');
$st->execute([$from, $to]);
$race_ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

$status = [];
$changed = 0; $created = 0; $unchanged = 0;
$diff_payout = 0; $diff_hits = 0;
$kept = [];   // 清算し直せず今の値のまま残る、清算済みの買い目(公式の払戻なし・印なし)
$sel_old = $pdo->prepare('SELECT sr.strategy_id, sr.is_hit, sr.payout, sr.cost FROM strategy_results sr WHERE sr.race_id = ?');
if ($mode === 'apply') {
    $pdo->exec('CREATE TABLE IF NOT EXISTS sr_resettle_backup (
        strategy_id INT NOT NULL PRIMARY KEY, race_id INT NOT NULL, is_hit TINYINT NOT NULL, payout INT NOT NULL, cost INT NOT NULL,
        backed_up_at DATETIME NOT NULL)');
    $bk = $pdo->prepare('INSERT IGNORE INTO sr_resettle_backup (strategy_id, race_id, is_hit, payout, cost, backed_up_at) VALUES (?, ?, ?, ?, ?, ?)');
    $now = (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
}
foreach ($race_ids as $rid) {
    $plan = official_settle_race_plan($pdo, $rid);
    $status[$plan['status']] = ($status[$plan['status']] ?? 0) + 1;
    $sel_old->execute([$rid]);
    $old = [];
    foreach ($sel_old->fetchAll(PDO::FETCH_ASSOC) as $o) $old[(int)$o['strategy_id']] = $o;
    if ($plan['status'] !== 'ok') {
        if ($old && $plan['status'] !== 'no_results') {
            $r = $pdo->prepare('SELECT date, venue, race_no FROM races WHERE id = ?');
            $r->execute([$rid]);
            $kept[] = ['race_id' => $rid, 'status' => $plan['status'], 'strategies' => count($old)] + $r->fetch(PDO::FETCH_ASSOC);
        }
        continue;
    }
    $any = false;
    foreach ($plan['rows'] as $sid => $n) {
        $o = $old[$sid] ?? null;
        if ($o === null) { $created++; $any = true; continue; }
        if ((int)$o['is_hit'] === $n['is_hit'] && (int)$o['payout'] === $n['payout'] && (int)$o['cost'] === $n['cost']) { $unchanged++; continue; }
        $changed++;
        $any = true;
        $diff_payout += $n['payout'] - (int)$o['payout'];
        $diff_hits += $n['is_hit'] - (int)$o['is_hit'];
        if ($mode === 'apply') $bk->execute([$sid, $rid, (int)$o['is_hit'], (int)$o['payout'], (int)$o['cost'], $now]);
    }
    if ($mode === 'apply' && $any) official_settle_race($pdo, $rid);
}

json_response(['mode' => $mode, 'from' => $from, 'to' => $to, 'races' => count($race_ids), 'race_status' => $status,
               'strategies_changed' => $changed, 'strategies_created' => $created, 'strategies_unchanged' => $unchanged,
               'diff_payout' => $diff_payout, 'diff_hits' => $diff_hits, 'kept_without_official' => $kept]);
