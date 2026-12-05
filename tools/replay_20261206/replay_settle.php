<?php
/**
 * replay_settle.php — 再現成績の買い目と清算(2026-12-06)。手元で CLI 実行する。DB接続なし・本番のデータは変えない。
 *
 *   php replay_settle.php <probs.csv> <export_dir> <out.csv>
 *
 * 買い目: 本番と同じ build_strategies()(generate_strategies.php。4戦略・同じ賭け金配分 prob / 1点あたり600円・最低100円)。
 *   logic=cur  … 現行の買い目ロジック(的中特化は上位5艇・15点)をすべての日に使う(再現成績の本体)
 *   logic=asof … そのレース日に本番で使っていたロジック(的中特化は 11-05 より前は上位4艇・9点)。本番の実績との比べ合わせ用
 *   一撃重視も v3w の確率で作る(本番は 10-08 から v2)。
 * オッズの条件(バランスの100倍超え除外・一撃重視の15倍未満除外): 締切前のオッズが残っていないので、
 *   保存されている最後のオッズ(odds_3t。ほとんどがレース後の確定オッズ)で代用する。オッズが無いレースは本番と同じく条件をかけない。
 * 清算: 本番と同じ official_settle()(lane_status_lib.php)。公式の払戻金(3連単)× 賭け金 ÷ 100、同着は両方、
 *   欠場・フライング・出遅れ(K・F・L)の艇を含む組は返還。公式の3連単の払戻が無いレース(中止・不成立)と、
 *   艇の印が取り込まれていない日は清算しない(本番と同じ)。
 * 入力: replay_model.py の probs.csv、export_odds_payouts_v3.php の出力(odds_* / payouts_* / lane_status_*)。
 */
require_once __DIR__ . '/../../generate_strategies.php';
require_once __DIR__ . '/../../lane_status_lib.php';

ini_set('memory_limit', '2048M');
[$_, $probs_csv, $ex, $out_csv] = $argv + [null, null, null, null];
if (!$out_csv) { fwrite(STDERR, "usage: php replay_settle.php probs.csv export_dir out.csv\n"); exit(1); }

function read_csv_rows(string $f, callable $fn): void {
    $h = fopen($f, 'r');
    $head = fgetcsv($h);
    while (($r = fgetcsv($h)) !== false) {
        if (count($r) === count($head)) $fn(array_combine($head, $r));
    }
    fclose($h);
}

// 公式の払戻金(3連単。同着は複数行)・艇の印・印を取り込み済みの日
$official = []; $refund = []; $days = [];
foreach (glob("$ex/payouts_*.csv") as $f) read_csv_rows($f, function ($r) use (&$official) {
    $official[(int)$r['race_id']][$r['combo']] = (int)$r['amount'];
});
foreach (glob("$ex/lane_status_*.csv") as $f) read_csv_rows($f, function ($r) use (&$refund, &$days) {
    if ((int)$r['race_id'] === 0) { if ((int)$r['day_imported'] === 1) $days[$r['code']] = true; return; }
    if (preg_match(LANE_STATUS_REFUND_RE, $r['code'])) $refund[(int)$r['race_id']][] = (int)$r['lane'];
});

// 予測確率: variant => race_id => ['date'=>, 'p'=>[lane=>prob]]
$races = [];
read_csv_rows($probs_csv, function ($r) use (&$races) {
    $races[$r['variant']][(int)$r['race_id']]['date'] = $r['date'];
    $races[$r['variant']][(int)$r['race_id']]['p'][(int)$r['lane']] = (float)$r['prob'];
});

// オッズはファイル(7日分)ごとに読み込む(メモリ対策)
$odds_files = [];
foreach (glob("$ex/odds_*.csv") as $f) {
    if (preg_match('/odds_(\d{4}-\d{2}-\d{2})_(\d{4}-\d{2}-\d{2})\.csv$/', $f, $m)) $odds_files[] = [$m[1], $m[2], $f];
}
$by_file = [];
foreach ($races as $variant => $rs) {
    foreach ($rs as $rid => $x) {
        $k = null;
        foreach ($odds_files as $i => [$a, $b]) if ($x['date'] >= $a && $x['date'] <= $b) { $k = $i; break; }
        $by_file[$k ?? -1][] = [$variant, $rid];
    }
}

$out = fopen($out_csv, 'w');
fputcsv($out, ['variant', 'logic', 'race_id', 'date', 'strategy_type', 'n_combos', 'cost', 'payout', 'refund', 'is_hit', 'odds_n', 'combinations', 'stakes']);
$count = ['settled' => 0, 'no_official' => 0, 'no_lane_status' => 0];
ksort($by_file);
foreach ($by_file as $fi => $list) {
    $odds = [];
    if ($fi >= 0) read_csv_rows($odds_files[$fi][2], function ($r) use (&$odds) { $odds[(int)$r['race_id']][$r['combo']] = (float)$r['odds']; });
    foreach ($list as [$variant, $rid]) {
        $x = $races[$variant][$rid];
        if (empty($official[$rid])) { $count['no_official']++; continue; }
        if (!isset($days[$x['date']])) { $count['no_lane_status']++; continue; }
        $prob = $x['p'];
        // 本番の predicted_rank と同じく確率の高い順(同じ確率は枠番順)
        $lanes = array_keys($prob);
        usort($lanes, fn($a, $b) => [$prob[$b], $a] <=> [$prob[$a], $b]);
        $psum = array_sum($prob);
        $prob_ok = count($prob) === count($lanes) && $psum > 0.8 && $psum < 1.2;
        $om = $odds[$rid] ?? [];
        foreach (['cur' => null, 'asof' => $x['date']] as $logic => $rd) {
            foreach (build_strategies($lanes, $prob, $prob_ok, $om, $rd) as $type => $b) {
                // 買い目0点(オッズ条件に全部かかったとき等)も、本番と同じく賭け金0円の行として数える(的中率の分母に入る)
                $o = official_settle($b['combinations'], $b['stakes'], $official[$rid], $refund[$rid] ?? []);
                fputcsv($out, [$variant, $logic, $rid, $x['date'], $type, count($b['combinations']), $o['cost'], $o['payout'],
                               $o['refund'], $o['is_hit'], count($om), json_encode($b['combinations']), json_encode($b['stakes'])]);
            }
        }
        $count['settled']++;
    }
    unset($odds);
}
fclose($out);
echo json_encode($count, JSON_UNESCAPED_UNICODE), "\n";
