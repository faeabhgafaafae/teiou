<?php
/**
 * admin_status_lib.php — 管理画面(admin.php)のデータ(2026-12-29〜)
 *
 * 重い集計(1着的中の日別・データのそろい具合・買い目の生成時刻・影運用)は admin_cache に置いた結果を使う。
 * 集計し直すのは admin_refresh.php(毎時、healthcheck.py の最後と、管理画面の「集計し直す」)。まだ置いていないものだけ、開いたときに計算する。
 *
 * 影運用の判定前の期間は、的中率・回収率・差・判定の途中経過を計算も表示もしない(集まったレース数だけ)。
 * 判定の条件・計算は shadow_cal_lib.php(shadow_judge)・shadow_blend_lib.php(shadow_blend_judge)のまま。
 */
require_once __DIR__ . '/model_switch.php';
require_once __DIR__ . '/model_status_lib.php';
require_once __DIR__ . '/health_lib.php';
require_once __DIR__ . '/day_completeness_lib.php';
require_once __DIR__ . '/replay_cv_lib.php';
require_once __DIR__ . '/shadow_cal_lib.php';
require_once __DIR__ . '/shadow_blend_lib.php';

const ADMIN_DATA_FROM   = '2026-06-29';   // 成績データの開始日
const ADMIN_CACHE_VER   = 'v1:';          // 置く中身の形を変えたら上げる
const ADMIN_FINAL_DAYS  = 3;              // 判定の期間が終わってからこの日数は毎時計算し直し(成績の遅れ・訂正のため)、その後は置いた結果のまま

// ── 置いた集計 ─────────────────────────────────────────────

function admin_cache_read(PDO $pdo, string $key): ?array {
    try {
        $st = $pdo->prepare('SELECT payload, computed_at FROM admin_cache WHERE cache_key = ?');
        $st->execute([ADMIN_CACHE_VER . $key]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { return null; }
    if (!$r) return null;
    $data = json_decode($r['payload'], true);
    return $data === null ? null : ['data' => $data, 'at' => (string)$r['computed_at']];
}

function admin_cache_write(PDO $pdo, string $key, array $data, string $now): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_cache (cache_key VARCHAR(60) NOT NULL PRIMARY KEY, payload MEDIUMTEXT NOT NULL, computed_at DATETIME NOT NULL)');
    $pdo->prepare('REPLACE INTO admin_cache (cache_key, payload, computed_at) VALUES (?, ?, ?)')
        ->execute([ADMIN_CACHE_VER . $key, json_encode($data, JSON_UNESCAPED_UNICODE), $now]);
}

/** 置いた結果を返す。無ければ計算して置く($save = false なら置かない = 読み取り専用の画面用) */
function admin_cached(PDO $pdo, string $key, string $now, bool $save = true): array {
    $c = admin_cache_read($pdo, $key);
    if ($c !== null) return $c;
    $data = admin_compute($pdo, $key, substr($now, 0, 10));
    if ($save) { try { admin_cache_write($pdo, $key, $data, $now); } catch (PDOException $e) { /* 置けなくても表示する */ } }
    return ['data' => $data, 'at' => $now];
}

// ── 影運用の判定の予定と結果 ─────────────────────────────────

/** 判定の一覧。done = 期間が終わった($today が最終日より後)。cache = 集まったレース数、または判定の結果を置くキー */
function admin_judge_plans(string $today): array {
    $plans = [
        ['key' => 'first', 'title' => '補正版 v3w の1回目(3戦略・一撃重視)', 'from' => SHADOW_JUDGE_PERIODS[0][0], 'to' => SHADOW_JUDGE_PERIODS[0][1],
         // 2026-12-27 に判定・決定済み(docs/shadow_v3w_cal_20261205.md §6)
         'result' => '的中特化・バランス・絞り込みを 12/28 から補正版 v3w に切り替え、一撃重視は見送り(v2 のまま)'],
        ['key' => 'ichigeki', 'title' => '一撃重視の2回目(補正版 v3w に替えるか)', 'from' => SHADOW_JUDGE_PERIODS[1][0], 'to' => SHADOW_JUDGE_PERIODS[1][1]],
        ['key' => 'blend', 'title' => '混ぜた確率の買い目(4戦略)', 'from' => SHADOW_BLEND_PERIOD[0], 'to' => SHADOW_BLEND_PERIOD[1]],
    ];
    foreach ($plans as &$p) {
        $p['done'] = $p['to'] < $today;
        $p['judge_on'] = date('Y-m-d', strtotime($p['to'] . ' +1 day'));
        $p['cache'] = ($p['done'] ? 'judge_' : 'count_') . $p['key'];
    }
    unset($p);
    return $plans;
}

/** 判定前の期間に集まったレース数だけ(日 => 比べられるレース数)。成績・差は返さない */
function admin_shadow_counts(PDO $pdo, string $from, string $to, string $model, ?string $type = null): array {
    $out = [];
    foreach (shadow_judge_days($pdo, $from, $to, $model) as $d => $x) {
        $n = count($type === null ? $x['cmp'] : array_filter($x['cmp'], fn($c) => isset($c['strat'][$type])));
        if ($n) $out[$d] = $n;
    }
    return ['races' => array_sum($out), 'days' => count($out)];
}

/** 期間が終わった判定の結果。$today は期間の後であること(途中の判定は計算しない) */
function admin_judge_result(PDO $pdo, string $key, string $today): array {
    foreach (admin_judge_plans($today) as $p) if ($p['key'] === $key && !$p['done']) throw new LogicException('判定の期間が終わっていない');
    if ($key === 'blend') {
        $jp = shadow_blend_judge($pdo, $today, SHADOW_BLEND_MODEL);
        $je = shadow_blend_judge($pdo, $today, SHADOW_BLEND_EQ_MODEL);
        return ['j' => $jp, 'je' => $je, 'choice' => shadow_blend_choose($jp, $je)];
    }
    $period = SHADOW_JUDGE_PERIODS[$key === 'first' ? 0 : 1];
    $j  = shadow_judge($pdo, $today, SHADOW_CAL_MODEL, null, [$period])[0];
    $je = shadow_judge($pdo, $today, SHADOW_CAL_EQ_MODEL, null, [$period])[0];
    $out = ['j' => $j, 'je' => $je, 'choice' => shadow_judge_choose($j, $je)];
    if ($key === 'first') {   // 比べた成績の表(「詳しく」・shadow_status.php)
        $out['report'] = shadow_report($pdo, $period[0], $period[1]);
        $out['report_eq'] = shadow_report($pdo, $period[0], $period[1], SHADOW_CAL_EQ_MODEL);
    }
    return $out;
}

/** 終わった判定の結果の一文 */
function admin_judge_text(array $plan, array $res): string {
    if (isset($plan['result'])) return $plan['result'];
    if ($plan['key'] === 'ichigeki') {
        if (($res['j']['ichigeki_met'] ?? null) === null && ($res['je']['ichigeki_met'] ?? null) === null) return '判定できない(データ不足)';
        $m = $res['choice']['ichigeki'];
        return $m === null ? '条件を満たさず、一撃重視は v2 のまま' : '条件を満たした(' . SHADOW_MODEL_LABELS[$m] . 'に切り替えられる)';
    }
    $ok = array_filter($res['choice']);
    if (!$ok) return in_array(null, $res['j']['pass'] ?? [null], true) ? '判定できない戦略がある。切り替える戦略はなし' : '条件を満たした戦略はなし(4戦略とも今のまま)';
    return '条件を満たした: ' . implode('、', array_map(fn($t, $m) => $t . ' → ' . SHADOW_BLEND_LABELS[$m], array_keys($ok), $ok)) . '(ほかは今のまま)';
}

/**
 * 期間が終わった判定の結果(毎時のヘルスチェックのログに出す。PC や管理者のログインが無くても結果を確かめられるように。2027-01-02〜)。
 * 判定前のもの・決定済みの1回目は返さない。置いてある結果を読むだけで、計算はしない。
 */
function admin_finished_judgements(PDO $pdo, string $now): array {
    $out = [];
    foreach (admin_judge_plans(substr($now, 0, 10)) as $p) {
        if (!$p['done'] || isset($p['result'])) continue;
        $c = admin_cache_read($pdo, $p['cache']);
        if ($c === null) continue;
        $models = [];
        foreach (['j', 'je'] as $k) {
            $j = $c['data'][$k] ?? null;
            if (!$j || empty($j['final'])) continue;
            $metrics = [];
            foreach ($j['metrics'] ?? [] as $m => $v) {
                $metrics[$m] = array_map(fn($x) => $x === null ? null : round((float)$x, 4), [$v['point'] ?? null, $v['lo'] ?? null, $v['hi'] ?? null]);
            }
            $models[$j['model'] ?? $k] = ['races' => $j['races'] ?? 0, 'days' => count($j['days_used'] ?? []) . '/' . ($j['n_days'] ?? 0),
                'excluded' => $j['days_excluded'] ?? [], 'conditions' => $j['conditions'] ?? null,
                'pass' => $j['pass'] ?? ($j['ichigeki_met'] ?? null), 'metrics' => $metrics];
        }
        $out[] = ['key' => $p['key'], 'title' => $p['title'], 'from' => $p['from'], 'to' => $p['to'], 'at' => $c['at'],
                  'text' => admin_judge_text($p, $c['data']), 'choice' => $c['data']['choice'] ?? null, 'models' => $models];
    }
    return $out;
}

// ── 重い集計の一覧 ─────────────────────────────────────────

/** 毎時の集計し直しの対象。キー => もう変わらないか(true なら、置いてあれば計算し直さない) */
function admin_cache_keys(string $today): array {
    $keys = ['top1' => false, 'completeness' => false, 'timing' => false];
    foreach (admin_judge_plans($today) as $p) {
        $keys[$p['cache']] = $p['done'] && $today > date('Y-m-d', strtotime($p['to'] . ' +' . ADMIN_FINAL_DAYS . ' day'));
    }
    return $keys;
}

function admin_compute(PDO $pdo, string $key, string $today): array {
    switch ($key) {
        case 'top1':         return ms_top1_daily($pdo, V3W_PRODUCTION_FROM, $today);
        case 'completeness': return dc_days($pdo, ADMIN_DATA_FROM, $today, $today);
        case 'timing':       return admin_timing_data($pdo, $today);
        case 'count_ichigeki': return admin_shadow_counts($pdo, SHADOW_JUDGE_PERIODS[1][0], min($today, SHADOW_JUDGE_PERIODS[1][1]), SHADOW_CAL_MODEL, SHADOW_ICHIGEKI);
        case 'count_blend':  return admin_shadow_counts($pdo, SHADOW_BLEND_PERIOD[0], min($today, SHADOW_BLEND_PERIOD[1]), SHADOW_BLEND_MODEL);
    }
    if (strpos($key, 'judge_') === 0) return admin_judge_result($pdo, substr($key, 6), $today);
    throw new InvalidArgumentException($key);
}

/** 買い目の初回生成時刻と締切(日別)。直近14日で締切後の分があれば、そのうち中止のレースを数え、中止でないレースの名前を付ける */
function admin_timing_data(PDO $pdo, string $today): array {
    $days = ms_strategy_timing($pdo, ADMIN_DATA_FROM, $today);
    foreach (array_slice($days, -14, null, true) as $d => $t) {
        if (!$t['after_deadline']) continue;
        $cancelled = hc_known_cancelled($pdo, $d);
        $days[$d]['after_cancelled'] = 0; $days[$d]['after_races'] = [];
        foreach (hc_race_rows($pdo, $d) as $id => $r) {
            if ($r['first_strategy'] === null || $r['deadline'] === null || $r['first_strategy'] < $r['deadline']) continue;
            if (isset($cancelled[$id])) $days[$d]['after_cancelled']++; else $days[$d]['after_races'][] = $r['venue'] . $r['race_no'] . 'R';
        }
    }
    return $days;
}

/** 集計し直して置く。@return array キー => 秒数('skip' = もう変わらないので置いたまま) */
function admin_refresh_caches(PDO $pdo, string $now, bool $all = false): array {
    $today = substr($now, 0, 10);
    $sec = [];
    foreach (admin_cache_keys($today) as $key => $frozen) {
        if ($frozen && !$all && admin_cache_read($pdo, $key) !== null) { $sec[$key] = 'skip'; continue; }
        $t = microtime(true);
        try {
            admin_cache_write($pdo, $key, admin_compute($pdo, $key, $today), $now);
            $sec[$key] = round(microtime(true) - $t, 2);
        } catch (Throwable $e) {
            $sec[$key] = 'error: ' . mb_substr($e->getMessage(), 0, 200);   // ほかの集計は続ける。前に置いた結果は残る
        }
    }
    return $sec;
}

// ── 管理画面のデータ ─────────────────────────────────────────

/** 今日の取得状況。展示・オッズの取得率は、締切を過ぎたレース(中止を除く)だけで数える */
function admin_today(PDO $pdo, string $now): array {
    $today = substr($now, 0, 10);
    $st = $pdo->prepare('SELECT id, venue, scheduled_time, odds_updated_at, before_updated_at FROM races WHERE date = ?');
    $st->execute([$today]);
    $races = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare('SELECT e.race_id, COUNT(*) AS total, SUM(CASE WHEN e.exhibit_time IS NOT NULL THEN 1 ELSE 0 END) AS filled
                         FROM entries e JOIN races r ON r.id = e.race_id WHERE r.date = ? GROUP BY e.race_id');
    $st->execute([$today]);
    $boats = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $boats[(int)$r['race_id']] = [(int)$r['total'], (int)$r['filled']];
    $cancelled = hc_known_cancelled($pdo, $today);
    $o = ['races' => count($races), 'venues' => count(array_unique(array_column($races, 'venue'))), 'closed' => 0, 'cancelled' => 0,
          'exhibit_total' => 0, 'exhibit_filled' => 0, 'odds_races' => 0, 'before_last' => null, 'odds_last' => null];
    foreach ($races as $r) {
        $o['before_last'] = max($o['before_last'], $r['before_updated_at']);
        $o['odds_last']   = max($o['odds_last'], $r['odds_updated_at']);
        $dl = race_deadline($today, $r['scheduled_time']);
        if ($dl === null || $dl > $now) continue;
        if (isset($cancelled[(int)$r['id']])) { $o['cancelled']++; continue; }
        $o['closed']++;
        [$n, $f] = $boats[(int)$r['id']] ?? [0, 0];
        $o['exhibit_total'] += $n; $o['exhibit_filled'] += $f;
        if ($r['odds_updated_at'] !== null) $o['odds_races']++;
    }
    return $o;
}

/** 直近7日と全期間の成績。成績・回収率ページ(get_performance_summary.php)と同じ replay_cv_rows から計算する */
function admin_recent_stats(PDO $pdo, string $today): array {
    $rows = replay_cv_rows($pdo);
    $from7 = date('Y-m-d', strtotime($today . ' -6 day'));
    $by = fn(array $rs) => array_column(perf_totals($rs), null, 'strategy_type');
    return ['from7' => $from7, 'd7' => $by(array_values(array_filter($rows, fn($r) => $r['date'] >= $from7))),
            'all' => $by($rows), 'range' => perf_range($rows)];
}

/** 管理画面に出すデータをまとめて読む。sec = 部分ごとの秒数 */
function admin_page_data(PDO $pdo, string $now): array {
    $today = substr($now, 0, 10);
    $d = ['sec' => [], 'cached_at' => null];
    $time = function (string $k, callable $f) use (&$d) { $t = microtime(true); $d[$k] = $f(); $d['sec'][$k] = round(microtime(true) - $t, 3); };
    $cached = function (string $key) use ($pdo, $now, &$d) {
        $c = admin_cached($pdo, $key, $now);
        if (strpos($key, 'judge_') !== 0) $d['cached_at'] = $d['cached_at'] === null ? $c['at'] : min($d['cached_at'], $c['at']);
        return $c['data'];
    };
    $time('today', fn() => admin_today($pdo, $now));
    $time('health', fn() => hc_list($pdo, date('Y-m-d', strtotime($today . ' -30 day'))));
    $time('hc_stale', fn() => hc_stale(hc_last_recorded($pdo), $now));
    $time('strat_points', fn() => ms_strategy_points($pdo, $today, $today)[$today] ?? []);
    $time('recent', fn() => admin_recent_stats($pdo, $today));
    $time('top1_daily', fn() => $cached('top1'));
    $time('completeness', fn() => $cached('completeness'));
    $time('strat_timing', fn() => $cached('timing'));
    $d['judges'] = [];
    foreach (admin_judge_plans($today) as $p) {
        $time('judge_' . $p['key'], fn() => $cached($p['cache']));
        $r = $d['judge_' . $p['key']];
        $d['judges'][] = $p + ($p['done'] ? ['text' => admin_judge_text($p, $r), 'data' => $r] : ['races' => $r['races'], 'days' => $r['days']]);
        unset($d['judge_' . $p['key']]);
    }
    return $d;
}

/** 今日の展示・オッズの取得率の色を決めるレース数の下限(朝の1〜2レースだけで赤にしない) */
const ADMIN_MIN_CLOSED = 5;

/** 「いまの状態」に出す要対応の一覧(文の配列)。無ければ空 = 問題なし */
function admin_alerts(array $d, array $hc_names): array {
    $out = [];
    $md = fn(string $x) => date('n/j', strtotime($x));
    $gap_days = [];
    foreach ($d['completeness'] as $x) {
        if ($x['status'] !== 'gap') continue;
        $gap_days[$x['date']] = true;
        $out[] = $md($x['date']) . ' データの欠け: ' . implode(' / ', $x['gaps']);
    }
    foreach ($d['health'] as $h) {
        if ($h['status'] !== 'alert' || ($h['check_name'] === 'completeness' && isset($gap_days[$h['check_date']]))) continue;
        $out[] = $md($h['check_date']) . ' ' . ($hc_names[$h['check_name']] ?? $h['check_name']) . ': ' . $h['detail'];
    }
    $t = $d['today'];
    if ($t['closed'] >= ADMIN_MIN_CLOSED) {
        foreach (['展示' => [$t['exhibit_filled'], $t['exhibit_total'], '艇'], 'オッズ' => [$t['odds_races'], $t['closed'], 'レース']] as $name => [$n, $all, $unit]) {
            if ($all > 0 && $n / $all < 0.8) $out[] = "今日の{$name}の取得率が低い: 締切済み {$n}/{$all}{$unit}";
        }
    }
    return $out;
}
