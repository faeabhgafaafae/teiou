<?php
/**
 * 再現成績(現行の予想方式 v3w の作り方で 6/29 から計算し直した参考値。2026-12-06〜)。管理画面だけで表示する。
 *
 * 計算は手元で行う(tools/replay_20261206/。手順は docs/replay_v3w_20261206.md):
 *   replay_model.py(月ごとに、その月より前のデータだけで v3w と同じ作り方で学習し直して予測)
 *   → replay_settle.php(本番と同じ build_strategies() で4戦略の買い目、official_settle() で公式の払戻金で清算)
 *   → replay_report.py(日別・戦略別に集計)→ replay_save.php でこの表に保存する。
 * 本番の予想・買い目・清算・公開の成績には使わない・書かない。公開ページ(performance.php など)には載せない。
 *
 * 表:
 *   replay_daily(variant, date, strategy_type, n, hits, cost, payout)
 *     variant 'wf'      = 再現成績の本体(ウォークフォワード・現行の買い目ロジック)
 *     variant 'wf_noex' = 参考: 同じモデルで展示タイム・展示ST を使わずに予測した値
 *   replay_meta(id=1, meta_json, saved_at)… 計算日時・期間・月ごとの学習期間・本番との比べ合わせの表
 */

const REPLAY_VARIANTS = ['wf', 'wf_noex'];
const REPLAY_TYPES = ['的中特化', 'バランス', '一撃重視', '絞り込み'];

function replay_ensure_tables(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS replay_daily (
        variant       VARCHAR(16) NOT NULL,
        date          DATE NOT NULL,
        strategy_type VARCHAR(16) NOT NULL,
        n             INT NOT NULL,
        hits          INT NOT NULL,
        cost          INT NOT NULL,
        payout        INT NOT NULL,
        PRIMARY KEY (variant, date, strategy_type)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS replay_meta (
        id        TINYINT NOT NULL PRIMARY KEY,
        meta_json MEDIUMTEXT NOT NULL,
        saved_at  DATETIME NOT NULL
    )');
}

/** 計算し直した値で置き換える(前回の値は消す)。不正な行は数えて捨てる */
function replay_save(PDO $pdo, array $meta, array $rows, ?string $now = null): array {
    replay_ensure_tables($pdo);
    $now = $now ?? (new DateTime('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $ok = 0; $skip = 0;
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM replay_daily');
        $ins = $pdo->prepare('INSERT INTO replay_daily (variant, date, strategy_type, n, hits, cost, payout) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $r) {
            $v = (string)($r['variant'] ?? ''); $d = (string)($r['date'] ?? ''); $t = (string)($r['strategy_type'] ?? '');
            if (!in_array($v, REPLAY_VARIANTS, true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !in_array($t, REPLAY_TYPES, true)) { $skip++; continue; }
            $ins->execute([$v, $d, $t, (int)($r['n'] ?? 0), (int)($r['hits'] ?? 0), (int)($r['cost'] ?? 0), (int)($r['payout'] ?? 0)]);
            $ok++;
        }
        $pdo->prepare('DELETE FROM replay_meta WHERE id = 1')->execute();
        $pdo->prepare('INSERT INTO replay_meta (id, meta_json, saved_at) VALUES (1, ?, ?)')
            ->execute([json_encode($meta, JSON_UNESCAPED_UNICODE), $now]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => $ok, 'skip' => $skip, 'saved_at' => $now];
}

/** @return array ['meta'=>[...]|null, 'saved_at'=>, 'daily'=>[variant=>[date=>[type=>[n,hits,cost,payout]]]]] */
function replay_load(PDO $pdo): array {
    $out = ['meta' => null, 'saved_at' => null, 'daily' => []];
    try {
        $m = $pdo->query('SELECT meta_json, saved_at FROM replay_meta WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($m) { $out['meta'] = json_decode($m['meta_json'], true); $out['saved_at'] = $m['saved_at']; }
        foreach ($pdo->query('SELECT variant, date, strategy_type, n, hits, cost, payout FROM replay_daily ORDER BY date')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out['daily'][$r['variant']][substr($r['date'], 0, 10)][$r['strategy_type']] =
                ['n' => (int)$r['n'], 'hits' => (int)$r['hits'], 'cost' => (int)$r['cost'], 'payout' => (int)$r['payout']];
        }
    } catch (PDOException $e) { /* 表が無い(まだ保存していない) */ }
    return $out;
}

/** 本番の実績(公開の成績と同じ範囲: リーク込み期間・場の取り違えを除く、締切前に作られた買い目)の日別・戦略別 */
function replay_actual_daily(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare('SELECT r.date, s.strategy_type, COUNT(*) AS n, SUM(sr.is_hit) AS hits, SUM(sr.cost) AS cost, SUM(sr.payout) AS payout
        FROM strategy_results sr JOIN strategies s ON s.id = sr.strategy_id JOIN races r ON r.id = sr.race_id
        WHERE r.date BETWEEN ? AND ?' . public_exclusion_sql('r.date') . pre_deadline_sql('sr') . '
        GROUP BY r.date, s.strategy_type ORDER BY r.date');
    $st->execute([$from, $to]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!in_array($r['strategy_type'], REPLAY_TYPES, true)) continue;
        $out[substr($r['date'], 0, 10)][$r['strategy_type']] =
            ['n' => (int)$r['n'], 'hits' => (int)$r['hits'], 'cost' => (int)$r['cost'], 'payout' => (int)$r['payout']];
    }
    return $out;
}

function replay_rates(array $x): array {
    return $x + ['hit_rate' => $x['n'] > 0 ? round($x['hits'] / $x['n'] * 100, 2) : null,
                 'roi' => $x['cost'] > 0 ? round($x['payout'] / $x['cost'] * 100, 2) : null];
}

/** 日別 → 期間 [from, to] の戦略別合計(的中率・回収率つき)。'合計' は4戦略の合計 */
function replay_sum(array $daily, string $from, string $to): array {
    $z = ['n' => 0, 'hits' => 0, 'cost' => 0, 'payout' => 0];
    $out = array_fill_keys(array_merge(REPLAY_TYPES, ['合計']), $z);
    foreach ($daily as $d => $types) {
        if ($d < $from || $d > $to) continue;
        foreach ($types as $t => $x) {
            if (!isset($out[$t])) continue;
            foreach ($z as $k => $_) { $out[$t][$k] += $x[$k]; $out['合計'][$k] += $x[$k]; }
        }
    }
    return array_map('replay_rates', $out);
}

/** 日別 → 月別の戦略別(的中率・回収率つき)。[YYYY-MM => [type => ...]] */
function replay_monthly(array $daily): array {
    $months = [];
    foreach (array_keys($daily) as $d) $months[substr($d, 0, 7)] = true;
    $out = [];
    foreach (array_keys($months) as $m) {
        $s = replay_sum($daily, $m . '-01', $m . '-31');
        unset($s['合計']);
        $out[$m] = $s;
    }
    ksort($out);
    return $out;
}

/** 日別 → 戦略別の累積回収率の推移 [type => [date => roi]](データのある日だけ) */
function replay_cumulative(array $daily): array {
    ksort($daily);
    $acc = []; $out = [];
    foreach ($daily as $d => $types) {
        foreach (REPLAY_TYPES as $t) {
            if (!isset($types[$t])) continue;
            $acc[$t]['cost'] = ($acc[$t]['cost'] ?? 0) + $types[$t]['cost'];
            $acc[$t]['payout'] = ($acc[$t]['payout'] ?? 0) + $types[$t]['payout'];
            if ($acc[$t]['cost'] > 0) $out[$t][$d] = round($acc[$t]['payout'] / $acc[$t]['cost'] * 100, 2);
        }
    }
    return $out;
}

// ── 画面(replay_status.php)の推移のグラフ用(2026-12-06〜。performance.php と同じ buildTrendChart に渡す行を作る) ──

/** 日付 → 点の区切り(月 = YYYY-MM、週 = その週の月曜の日付) */
function replay_bucket(string $date, string $unit): string {
    if ($unit === 'month') return substr($date, 0, 7);
    $t = strtotime($date);
    return date('Y-m-d', $t - ((int)date('N', $t) - 1) * 86400);
}

/**
 * 日別を期間 [from, to] の月ごと・週ごとの点に分ける。
 * @return array [bucket => ['label'=>, 'sum'=>[type => 合計(的中率・回収率つき)], 'cum'=>[type => 期間の初めからの合計]]]
 */
function replay_points(array $daily, string $from, string $to, string $unit): array {
    ksort($daily);
    $z = ['n' => 0, 'hits' => 0, 'cost' => 0, 'payout' => 0];
    $out = []; $acc = array_fill_keys(REPLAY_TYPES, $z);
    foreach ($daily as $d => $types) {
        if ($d < $from || $d > $to) continue;
        $b = replay_bucket($d, $unit);
        if (!isset($out[$b])) $out[$b] = ['sum' => array_fill_keys(REPLAY_TYPES, $z)];
        foreach (REPLAY_TYPES as $t) {
            if (!isset($types[$t])) continue;
            foreach ($z as $k => $_) { $out[$b]['sum'][$t][$k] += $types[$t][$k]; $acc[$t][$k] += $types[$t][$k]; }
        }
        $out[$b]['cum'] = array_map('replay_rates', $acc);
    }
    foreach ($out as $b => &$p) {
        $p['sum'] = array_map('replay_rates', $p['sum']);
        // 月は「7月」、週は月曜の日付(期間の最初の週だけ期間の初日)
        $p['label'] = $unit === 'month' ? substr($b, 0, 4) . '-' . substr($b, 5, 2) : date('Y-m-d', strtotime(max($b, $from)));
    }
    unset($p);
    return $out;
}

/**
 * buildTrendChart に渡す行: [{date, strategy_type, hit_rate, roi, cum_roi}]。roi・cum_roi は performance.php と同じく
 * 損益率(回収率 − 100。0 の線 = 回収率 100%)。1点のレースが $min_n 未満の点は出さない(累積は累積のレース数で判断)。
 */
function replay_series(array $daily, string $from, string $to, string $unit, int $min_n = 1): array {
    $rows = [];
    foreach (replay_points($daily, $from, $to, $unit) as $p) {
        foreach (REPLAY_TYPES as $t) {
            $s = $p['sum'][$t]; $c = $p['cum'][$t] ?? null;
            $row = ['date' => $p['label'], 'strategy_type' => $t];
            if ($s['n'] >= $min_n && $s['roi'] !== null) { $row['hit_rate'] = $s['hit_rate']; $row['roi'] = round($s['roi'] - 100, 2); }
            if ($c && $c['n'] >= $min_n && $c['roi'] !== null) $row['cum_roi'] = round($c['roi'] - 100, 2);
            if (count($row) > 2) $rows[] = $row;
        }
    }
    return $rows;
}
