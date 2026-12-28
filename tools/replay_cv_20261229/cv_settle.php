<?php
/**
 * cv_settle.php — 現行モデルの再現成績の買い目と清算(2026-12-29)。手元で CLI 実行。DB接続なし・本番のデータは変えない。
 *   php cv_settle.php <cv|wf|v2> <probs.csv> <export_dir> <out.csv>
 * 買い目: 本番と同じ build_strategies()。cv / wf は 的中特化・バランス・絞り込み、v2 は 一撃重視 だけを取り出す。
 *   オッズの条件(バランスの100倍超え・一撃重視の15倍未満を除く)は、保存されている最後のオッズ(ほとんどが確定オッズ)で代用。
 * 清算: 本番と同じ official_settle()(公式の払戻金・同着は両方・K/F/L の艇を含む組は返還)。
 *   公式の3連単の払戻が無いレース(中止・不成立)は数えない。欠損日(data_quality.php の 'gap')は外す。
 *   場の取り違えは書き出し(training_exclusion_sql)で外れている。
 */
require_once __DIR__ . '/../../generate_strategies.php';
require_once __DIR__ . '/../../lane_status_lib.php';
require_once __DIR__ . '/../../data_quality.php';

[$_, $variant, $probs_csv, $ex, $out_csv] = $argv + array_fill(0, 5, null);
if (!$out_csv) { fwrite(STDERR, "usage: php cv_settle.php cv|wf|v2 probs.csv export_dir out.csv\n"); exit(1); }
$types = $variant === 'v2' ? ['一撃重視'] : ['的中特化', 'バランス', '絞り込み'];

function csv_rows(string $f): Generator {
    $h = fopen($f, 'r');
    $head = fgetcsv($h);
    while (($r = fgetcsv($h)) !== false) if (count($r) === count($head)) yield array_combine($head, $r);
    fclose($h);
}
$official = []; $refund = []; $days = []; $odds_files = [];
foreach (glob("$ex/payouts_*.csv") as $f) foreach (csv_rows($f) as $r) $official[(int)$r['race_id']][$r['combo']] = (int)$r['amount'];
foreach (glob("$ex/lane_status_*.csv") as $f) foreach (csv_rows($f) as $r) {
    if ((int)$r['race_id'] === 0) { if ((int)$r['day_imported'] === 1) $days[$r['code']] = true; }
    elseif (preg_match(LANE_STATUS_REFUND_RE, $r['code'])) $refund[(int)$r['race_id']][] = (int)$r['lane'];
}
foreach (glob("$ex/odds_*.csv") as $f) if (preg_match('/odds_([\d-]{10})_([\d-]{10})\.csv$/', $f, $m)) $odds_files[] = [$m[1], $m[2], $f];

$races = [];
foreach (csv_rows($probs_csv) as $r) {
    $races[(int)$r['race_id']]['date'] = $r['date'];
    $races[(int)$r['race_id']]['p'][(int)$r['lane']] = (float)$r['prob'];
}
$count = ['settled' => 0, 'gap' => 0, 'no_official' => 0, 'no_lane_status' => 0, 'no_odds' => 0];
$out = fopen($out_csv, 'w');
fputcsv($out, ['race_id', 'date', 'strategy_type', 'n_combos', 'cost', 'payout', 'is_hit', 'combinations', 'stakes']);
foreach ($odds_files as [$a, $b, $f]) {
    $list = array_filter($races, fn($x) => $x['date'] >= $a && $x['date'] <= $b);
    if (!$list) continue;
    $odds = [];
    foreach (csv_rows($f) as $r) $odds[(int)$r['race_id']][$r['combo']] = (float)$r['odds'];
    foreach ($list as $rid => $x) {
        if (data_quality_issues($x['date'], $x['date'], ['gap'])) { $count['gap']++; continue; }
        if (empty($official[$rid])) { $count['no_official']++; continue; }
        if (!isset($days[$x['date']])) { $count['no_lane_status']++; continue; }
        if (empty($odds[$rid])) $count['no_odds']++;
        $prob = $x['p'];
        $lanes = array_keys($prob);
        usort($lanes, fn($i, $j) => [$prob[$j], $i] <=> [$prob[$i], $j]);
        $sum = array_sum($prob);
        $built = build_strategies($lanes, $prob, $sum > 0.8 && $sum < 1.2, $odds[$rid] ?? [], null);
        foreach ($types as $t) {
            $o = official_settle($built[$t]['combinations'], $built[$t]['stakes'], $official[$rid], $refund[$rid] ?? []);
            fputcsv($out, [$rid, $x['date'], $t, count($built[$t]['combinations']), $o['cost'], $o['payout'], $o['is_hit'],
                           json_encode($built[$t]['combinations']), json_encode($built[$t]['stakes'])]);
        }
        $count['settled']++;
    }
}
echo $variant, ' ', json_encode($count), "\n";
