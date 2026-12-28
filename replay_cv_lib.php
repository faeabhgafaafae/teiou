<?php
/**
 * 現行モデルの再現成績(2026-06-29〜)。成績・回収率ページ・艇王について・レース画面の戦略カードと比較表示(strategy_stats.php)が使う(公開ページに名前は出さない)(2026-12-29〜)。
 * 作り方・決まり・確かめの結果は docs/replay_cv_20261229.md。
 *
 * 期間ごとの中身:
 *   2026-06-29〜12-05 … 月ごとの交差検証で計算し直した成績(replay_cv_data.php。計算は tools/replay_cv_20261229/)
 *   2026-12-06〜12-27 … 的中特化・バランス・絞り込みは、影運用(v3w_cal_a)で締切前に保存した買い目を公式の払戻金で清算した成績
 *                        (集計は replay_cv_shadow_daily に置く)。一撃重視は公開した本番の買い目
 *   2026-12-28〜      … 4戦略とも公開した本番の買い目(清算されるたびに足される)
 * 影の一撃重視・v3w_blend は読まない(公開ページに出さない)。
 */
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/model_switch.php';
require_once __DIR__ . '/lane_status_lib.php';
require_once __DIR__ . '/replay_cv_data.php';

const REPLAY_CV_NAME        = '現行モデルの再現成績';
const REPLAY_CV_FROM        = '2026-06-29';
const REPLAY_CV_SAVED_FROM  = '2026-12-06';   // この日から保存した買い目を使う(3戦略は影運用、一撃重視は公開した買い目)
const REPLAY_CV_SAVED_MODEL = 'v3w_cal_a';
const REPLAY_CV_TYPES       = ['的中特化', 'バランス', '一撃重視', '絞り込み'];
const REPLAY_CV_SAVED_TYPES = ['的中特化', 'バランス', '絞り込み'];
// 3戦略が公開した買い目になる日 = STRATEGY_CAL_A_FROM(model_switch.php。2026-12-28)

/** 公開した買い目の清算の集計(日 × 場 × 戦略)。公開の成績の決まり(除外期間・締切前)のまま。 */
function published_perf_rows(PDO $pdo, string $from, ?string $to = null): array {
    $st = $pdo->prepare('
        SELECT r.date, r.venue, s.strategy_type, COUNT(sr.id) AS n, COALESCE(SUM(sr.is_hit), 0) AS hits,
               COALESCE(SUM(sr.cost), 0) AS cost, COALESCE(SUM(sr.payout), 0) AS payout
        FROM strategy_results sr
        JOIN strategies s ON s.id = sr.strategy_id
        JOIN races r ON r.id = sr.race_id
        WHERE r.date >= ? AND r.date <= ?' . public_exclusion_sql('r.date') . pre_deadline_sql('sr') . '
        GROUP BY r.date, r.venue, s.strategy_type
        ORDER BY r.date, r.venue');
    $st->execute([$from, $to ?? '9999-12-31']);
    return array_map('_perf_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

function _perf_row(array $r): array {
    return ['date' => substr($r['date'], 0, 10), 'venue' => $r['venue'], 'strategy_type' => $r['strategy_type'],
            'n' => (int)$r['n'], 'hits' => (int)$r['hits'], 'cost' => (int)$r['cost'], 'payout' => (int)$r['payout']];
}

/** 影運用で締切前に保存した3戦略の買い目(12-06〜12-27)を、公式の払戻金で清算して集計する */
function replay_cv_compute_saved(PDO $pdo): array {
    $st = $pdo->prepare('
        SELECT r.id, r.date, r.venue, sh.tokka_combos, sh.tokka_stakes, sh.strat_json
        FROM shadow_predictions sh JOIN races r ON r.id = sh.race_id
        WHERE sh.model = ? AND r.date >= ? AND r.date < ?' . public_exclusion_sql('r.date') . '
          AND ' . strategy_built_at_sql('sh', 'r') . ' < TIMESTAMP(r.date, r.scheduled_time)');
    $st->execute([REPLAY_CV_SAVED_MODEL, REPLAY_CV_SAVED_FROM, STRATEGY_CAL_A_FROM]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $off  = official_payout_data($pdo, array_column($rows, 'id'));
    $sum  = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if (empty($off['official'][$id])) continue;   // 中止・不成立(公式の3連単の払戻が無い)は数えない
        $x = json_decode((string)$r['strat_json'], true) ?: [];
        $bets = ['的中特化' => [json_decode($r['tokka_combos'], true), $r['tokka_stakes'] !== null ? json_decode($r['tokka_stakes'], true) : null]];
        foreach (['バランス', '絞り込み'] as $t) if (isset($x[$t]['combos'])) $bets[$t] = [$x[$t]['combos'], $x[$t]['stakes'] ?? null];
        foreach ($bets as $t => [$combos, $stakes]) {
            $o = official_settle($combos, $stakes, $off['official'][$id], $off['refund'][$id] ?? []);
            $k = substr($r['date'], 0, 10) . '|' . $r['venue'] . '|' . $t;
            $sum[$k] ??= ['date' => substr($r['date'], 0, 10), 'venue' => $r['venue'], 'strategy_type' => $t, 'n' => 0, 'hits' => 0, 'cost' => 0, 'payout' => 0];
            $sum[$k]['n']++;
            $sum[$k]['hits']   += $o['is_hit'];
            $sum[$k]['cost']   += $o['cost'];
            $sum[$k]['payout'] += $o['payout'];
        }
    }
    ksort($sum);
    return array_values($sum);
}

/** 12-06〜12-27 の3戦略。期間は終わっているので、初めに計算した集計を表に置いて使う($refresh = 計算し直す) */
function replay_cv_saved_rows(PDO $pdo, bool $refresh = false): array {
    $sql = 'SELECT date, venue, strategy_type, n, hits, cost, payout FROM replay_cv_shadow_daily ORDER BY date, venue';
    if (!$refresh) {
        try {
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) return array_map('_perf_row', $rows);
        } catch (PDOException $e) { /* 表がまだ無い */ }
    }
    $rows = replay_cv_compute_saved($pdo);
    if (!$rows) return [];
    $pdo->exec('CREATE TABLE IF NOT EXISTS replay_cv_shadow_daily (
        date DATE NOT NULL, venue VARCHAR(20) NOT NULL, strategy_type VARCHAR(20) NOT NULL,
        n INT NOT NULL, hits INT NOT NULL, cost INT NOT NULL, payout INT NOT NULL,
        PRIMARY KEY (date, venue, strategy_type))');
    $pdo->beginTransaction();   // 途中までの集計を他の画面に見せない
    try {
        $ins = $pdo->prepare('REPLACE INTO replay_cv_shadow_daily (date, venue, strategy_type, n, hits, cost, payout) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $r) $ins->execute(array_values($r));
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();   // 置けなくても、計算した値で表示する
    }
    return $rows;
}

/** 現行モデルの再現成績の全期間(日 × 場 × 戦略) */
function replay_cv_rows(PDO $pdo): array {
    $out = [];
    foreach (REPLAY_CV_DATA as $date => $venues) {
        foreach ($venues as $venue => $list) {
            foreach ($list as $i => [$n, $h, $c, $p]) {
                $out[] = ['date' => $date, 'venue' => $venue, 'strategy_type' => REPLAY_CV_TYPES[$i], 'n' => $n, 'hits' => $h, 'cost' => $c, 'payout' => $p];
            }
        }
    }
    foreach (replay_cv_saved_rows($pdo) as $r) $out[] = $r;
    foreach (published_perf_rows($pdo, REPLAY_CV_SAVED_FROM) as $r) {
        if ($r['date'] >= STRATEGY_CAL_A_FROM || $r['strategy_type'] === '一撃重視') $out[] = $r;
    }
    return $out;
}

/** 合計に的中率・収支・損益率を付ける(各APIの従来の項目名。roi は損益率 = 回収率 − 100) */
function perf_stat(array $s): array {
    $profit = $s['payout'] - $s['cost'];
    return ['strategy_type' => $s['strategy_type'], 'total_races' => $s['n'], 'hits' => $s['hits'],
            'hit_rate' => $s['n'] > 0 ? round($s['hits'] / $s['n'] * 100, 1) : 0,
            'total_cost' => $s['cost'], 'total_payout' => $s['payout'], 'profit' => $profit,
            'roi' => $s['cost'] > 0 ? round($profit / $s['cost'] * 100, 1) : 0];
}

/**
 * $key(行) の値 × 戦略ごとに合計する。@return array [[$key_name => 値] + perf_stat, ...](値の昇順・戦略は表示順)
 */
function perf_group(array $rows, string $key_name, callable $key): array {
    $sum = [];
    foreach ($rows as $r) {
        $k = $key($r); $t = $r['strategy_type'];
        if (!in_array($t, REPLAY_CV_TYPES, true)) continue;
        $sum[$k][$t] ??= ['strategy_type' => $t, 'n' => 0, 'hits' => 0, 'cost' => 0, 'payout' => 0];
        foreach (['n', 'hits', 'cost', 'payout'] as $f) $sum[$k][$t][$f] += $r[$f];
    }
    ksort($sum);
    $out = [];
    foreach ($sum as $k => $types) {
        foreach (REPLAY_CV_TYPES as $t) if (isset($types[$t])) $out[] = [$key_name => (string)$k] + perf_stat($types[$t]);
    }
    return $out;
}

/** 戦略別の合計(4行) */
function perf_totals(array $rows): array {
    return array_map(function ($x) { unset($x['all']); return $x; }, perf_group($rows, 'all', fn($r) => 'all'));
}

/** 期間とレース数。レース数は、日・場ごとに一番多い戦略のレース数を足したもの(戦略ごとに数える条件が少し違うため) */
function perf_range(array $rows): array {
    $max = []; $dates = [];
    foreach ($rows as $r) {
        $k = $r['date'] . '|' . $r['venue'];
        $max[$k] = max($max[$k] ?? 0, $r['n']);
        $dates[$r['date']] = true;
    }
    return ['min_date' => $dates ? min(array_keys($dates)) : null, 'max_date' => $dates ? max(array_keys($dates)) : null, 'race_count' => array_sum($max)];
}
