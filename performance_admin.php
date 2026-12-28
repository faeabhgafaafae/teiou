<?php
/**
 * performance_admin.php — 成績(管理画面。2026-12-29〜)。読み取りだけ(?refresh=1 のときだけ、12-06〜12-27 の集計の表を作り直す)。
 *  1. 公開ページの成績(現行モデルの再現成績)の月別の数字・計算の方法・代わりに使っている条件・確かめの結果
 *  2. 今までの公開の成績(公開した買い目。12-28〜 / v3w 以降 / 全期間)。2026-12-29 に公開ページから移した
 * 管理者ログインまたは api_key。?format=json で JSON。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/admin_views.php';
require_once __DIR__ . '/replay_cv_lib.php';
require_admin_or_api_key($_GET['api_key'] ?? '');

const PUBLISHED_PERIODS = [
    '2026-12-28' => '12-28〜(現行の買い方)',
    '2026-09-29' => 'v3w 以降(09-29〜)',
    '2026-06-29' => '全期間(06-29〜。08-19〜09-28 を除く)',
];

/** 画面・JSON のデータ */
function performance_admin_data(PDO $pdo, bool $refresh = false): array {
    if ($refresh) replay_cv_saved_rows($pdo, true);
    $month = fn($r) => substr($r['date'], 0, 7);
    $replay = replay_cv_rows($pdo);
    $pub = published_perf_rows($pdo, '2026-06-29');
    $periods = [];
    foreach (PUBLISHED_PERIODS as $from => $label) {
        $in = array_values(array_filter($pub, fn($r) => $r['date'] >= $from));
        $periods[] = ['from' => $from, 'label' => $label, 'range' => perf_range($in), 'stats' => perf_totals($in)];
    }
    return ['replay' => ['range' => perf_range($replay), 'stats' => perf_totals($replay), 'monthly' => perf_group($replay, 'month', $month)],
            'published' => ['periods' => $periods, 'monthly' => perf_group($pub, 'month', $month)],
            'models' => json_decode(REPLAY_CV_MODELS, true)];
}

function pa_stats_table(array $stats): string {
    return av_table([['戦略', 'l'], ['対象'], ['的中率'], ['投資額'], ['払戻額'], ['回収率']], array_map(fn($s) => [
        av_e($s['strategy_type']), av_int($s['total_races']), av_rate($s['hits'], $s['total_races']),
        av_yen($s['total_cost']), av_yen($s['total_payout']), av_rate($s['total_payout'], $s['total_cost'])], $stats));
}

function pa_monthly_table(array $monthly): string {
    $m = [];
    foreach ($monthly as $s) $m[$s['month']][$s['strategy_type']] = $s;
    $rows = [];
    foreach ($m as $k => $t) {
        $row = [av_e($k), av_int(max(array_column($t, 'total_races')))];
        foreach (REPLAY_CV_TYPES as $x) $row[] = isset($t[$x]) ? av_rate($t[$x]['hits'], $t[$x]['total_races']) . ' / ' . av_rate($t[$x]['total_payout'], $t[$x]['total_cost']) : '-';
        $rows[] = $row;
    }
    return av_table(array_merge([['月', 'l'], ['対象']], array_map(fn($x) => [$x], REPLAY_CV_TYPES)), $rows);
}

function av_view_performance_admin(array $d): string {
    $p = fn(string $t) => '<p class="av-note">' . av_e($t) . '</p>';
    $r = $d['replay'];
    $h = av_section('公開ページの成績(' . REPLAY_CV_NAME . ')',
        $r['range']['min_date'] . '〜' . $r['range']['max_date'] . '、' . av_int($r['range']['race_count']) . 'レース。成績・回収率ページと艇王についてに出ている数字(公開ページに「再現成績」の名前は出していない)。レース画面の戦略カードと比較表示は、下の「公開した買い目の成績: 全期間」。', pa_stats_table($r['stats']));
    $h .= av_section('再現成績 月別', '的中率 / 回収率。07 は 06-29〜07-31 ではなく暦の月(06 は 06-29・30)。', pa_monthly_table($r['monthly']));
    $h .= av_section('計算の方法', '詳しくは docs/replay_cv_20261229.md。',
        $p('06-29〜12-05: 月ごとの交差検証。計算する月(06-29〜07-31 は1つにまとめる)のレースを学習から外し、残りの期間(〜12-27)で学習したモデルで計算する。後の月のデータも学習に使う。')
        . $p('的中特化・バランス・絞り込みは v3w と同じ作り方 + 較正。較正(γ と枠別の係数)は、計算する月と予想を作る月の両方を外したモデルの予想だけで推定する。本番の較正の定数は使わない。')
        . $p('一撃重視は v2。8月以降は本番の定数、06-29〜07-31 はその月を外してリークの無い特徴量で学習し直した定数。学習し直した v2 は本番の定数より当たるため、7月の的中率は高めに出る。')
        . $p('12-06〜12-27: 的中特化・バランス・絞り込みは影運用(v3w_cal_a)で締切前に保存した買い目。一撃重視は公開した買い目。12-28〜: 4戦略とも公開した買い目(清算されるたびに足される)。')
        . $p('払戻は公式の払戻金。返還・同着・中止・欠損日(08-08・10-05・10-22・11-19〜11-29)・場の取り違えの除外は公開の成績と同じ。08-19〜09-28 は保存した予想にリークがあった期間で、予想を作り直しているため入れている。'));
    $h .= av_section('代わりに使っている条件(06-29〜12-05)', '締切前の値が残っていないもの。',
        $p('オッズの条件(バランスの100倍超え・一撃重視の15倍未満を除く)は確定オッズで代用している。オッズの無い 507R は条件をかけていない(本番と同じ扱い)。')
        . $p('風速・波高・気温はレース時点の値しか残っていないため使わず、学習データの代表値で埋めている。展示は締切前に公開された値だが、本番では買い目を作る時点で未取得のレースがあった。'));
    $h .= av_section('確かめの結果(2026-12-29)', '回収率の差。', av_table([['戦略', 'l'], ['交差検証 − ウォークフォワード(08-01〜12-05)'], ['交差検証 − 保存した買い目(12-06〜12-27)']], [
        ['的中特化', '+0.48pt', '+0.94pt'], ['バランス', '+0.05pt', '+1.15pt'], ['一撃重視', '同じ(どちらも本番の定数)', '+1.25pt'], ['絞り込み', '+0.73pt', '−0.40pt']]));
    $rows = [];
    foreach ($d['models'] as $m => $x) $rows[] = [av_e($m === '2026-07' ? '06-29〜07-31' : $m), av_e($x['train_from'] . '〜' . $x['train_to']), av_int($x['train_races']), av_num($x['cal'][0], 3), av_e(implode(' / ', array_map(fn($v) => sprintf('%.3f', $v), array_slice($x['cal'], 1))))];
    $h .= av_section('月ごとの学習と較正', '学習の期間からは計算する月を外している。', av_table([['計算する月', 'l'], ['学習の期間'], ['学習R'], ['γ'], ['枠別の係数(2〜6号艇)']], $rows));
    foreach ($d['published']['periods'] as $x) {
        $g = $x['range'];
        $h .= av_section('公開した買い目の成績: ' . $x['label'], $g['race_count'] ? $g['min_date'] . '〜' . $g['max_date'] . '、' . av_int($g['race_count']) . 'レース。締切前に作った買い目だけ。' : '対象のレースはまだありません。', pa_stats_table($x['stats']));
    }
    return $h . av_section('公開した買い目の成績 月別', '的中率 / 回収率。08-19〜09-28 のリーク込み期間・締切後の作り直しのレースなどを除く(下のデータ品質)。', pa_monthly_table($d['published']['monthly']))
        . av_issue_notes('2026-06-29', date('Y-m-d'));
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'])) {
    av_output(performance_admin_data(get_db(), ($_GET['refresh'] ?? '') === '1'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT, 'performance_admin',
        ['title' => '成績(再現成績・公開した買い目)', 'purpose' => '公開ページの再現成績の数字と作り方、今までの公開の成績(公開した買い目)を確認する画面。影の一撃重視・v3w_blend はここにも出しません(影運用の画面)。']);
}
