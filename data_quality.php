<?php
/**
 * 成績データの品質に関する既知の問題(リーク込み期間・欠損日)と、集計期間への該当判定。
 * performance.php(利用者向けの注記)と admin.php(データ品質の注意欄)で共用する。
 *
 * type:
 *   'leak' = 予測・買い目・清算が結果取込み後の再計算で書き換わり、成績が水増しされている期間
 *            (design_leak_fix_20260930.md。復元は未実施)
 *   'gap'  = 予測・買い目が無く成績に含まれない日。結果確定後の後追い生成は
 *            結果を知った状態での選定になり得るため行わない(design_v3w_switch_20261001.md §2.2)
 *   'change' = 戦略の買い目ロジックの変更日(from=to=適用されるレースの初日)。'strategy' に対象戦略名。
 *            期間が変更日をまたぐと、その戦略の成績は新旧ロジックの混在になる
 *   'mislabel' = 'venues' の場の出走表・締切時刻が隣の場のもの(会場コードのずれ)。成績・払戻は正しい。
 *            公開の成績(public_exclusion_sql)と学習データ・実験の書き出し(training_exclusion_sql)から、
 *            その期間のその場のレースを外す(2026-12-06〜)
 * 新しい問題が見つかったらここに1行足せば、両画面に同じ判定で表示される。
 *
 * 公開ページでの扱い(2026-11-05〜)は下の2つのフラグで切り替える。admin.php のデータ品質欄は
 * フラグに関係なく常にすべて表示する。
 */

// 公開ページ(performance.php)に欠損日・ロジック変更などの注記を表示するか
const PUBLIC_SHOW_DATA_NOTES = false;
// 'leak'(リーク込み)期間の成績を公開ページの集計(成績・回収率の各API)から除外するか
const PUBLIC_EXCLUDE_LEAK_PERIODS = true;
// 'mislabel'(場の取り違え)のレースを公開ページの集計から除外するか
const PUBLIC_EXCLUDE_MISLABELED = true;
// 'rebuilt'(締切前に作ったと確かめられない買い目のレース。2026-12-29〜)を公開ページの集計から除外するか
const PUBLIC_EXCLUDE_REBUILT = true;
require_once __DIR__ . '/data_quality_rebuilt.php';   // REBUILT_RACE_IDS

const DATA_QUALITY_ISSUES = [
    [
        'type' => 'leak', 'from' => '2026-08-19', 'to' => '2026-09-28',
        'text' => '2026-08-19〜09-28 の予測・買い目・成績は、結果取込み後の再計算で当該レースの結果を含んだ値に書き換わっており、的中率・回収率が実力より高く出ています(リーク込み。修正済みだが過去分は未復元)。',
    ],
    [
        'type' => 'gap', 'from' => '2026-08-08', 'to' => '2026-08-08',
        'text' => '2026-08-08 は出走表・成績がどちらも取り込まれておらず、予測・買い目が生成されなかったため、この日のレース(168R)は成績に含まれていません(2026-12-06 の全日の検査で判明)。出走表・成績は後日取り込みましたが、結果確定後に買い目を後から作ると結果を知った状態での選定になり得るため、予測・買い目の補完は行っていません。',
    ],
    [
        'type' => 'gap', 'from' => '2026-10-05', 'to' => '2026-10-05',
        'text' => '2026-10-05 は集計バッチの障害で予測・買い目が生成されなかったため、この日のレース(144R)は成績に含まれていません。結果確定後に買い目を後から作ると結果を知った状態での選定になり得るため、補完は行っていません。',
    ],
    [
        'type' => 'gap', 'from' => '2026-10-22', 'to' => '2026-10-22',
        'text' => '2026-10-22 は朝の出走表取込みが失敗し、予測・買い目が生成されなかったため、この日のレース(168R)は成績に含まれていません。結果確定後に買い目を後から作ると結果を知った状態での選定になり得るため、補完は行っていません。',
    ],
    [
        'type' => 'gap', 'from' => '2026-11-19', 'to' => '2026-11-29',
        'text' => '2026-11-19〜11-29 は boatrace.jp が取得を拒否(403)するようになったため出走表・オッズが取り込めず、予測・買い目が生成されなかったため、この期間のレースは成績に含まれていません。出走表・成績は後日取り込みましたが、結果確定後に買い目を後から作ると結果を知った状態での選定になり得るため、予測・買い目の補完は行っていません(design_scrape_block_20261130.md)。',
    ],
    [
        // 2026-12-06 登録(schedule_audit.php の洗い出しと公式の出走表の突き合わせ)。6/29〜7/6 の下関・児島・唐津・福岡・芦屋・若松の
        // 買い目264件が成績に入っていた。丸亀・宮島・徳山は成績に入った買い目は無いが、出走表が隣の場のものなので学習・実験からは外す
        'type' => 'mislabel', 'from' => '2026-06-18', 'to' => '2026-07-06',
        'venues' => ['丸亀', '児島', '宮島', '徳山', '下関', '若松', '芦屋', '福岡', '唐津'],
        'text' => '2026-06-18〜07-06 の丸亀・児島・宮島・徳山・下関・若松・芦屋・福岡・唐津は、出走表の取込みで会場コードが1つずれており、出走表・締切時刻が隣の場のものでした(07-06 15時に修正、commit 6d98807)。この期間のこれらの場の買い目(6/29〜7/6 の下関・児島・唐津・福岡・芦屋・若松の264件)は、隣の場の出走表から作ったものを本当の場の結果で清算していたため、成績から除いています。学習データ・実験にも使いません。',
    ],
    [
        // 2026-12-29 に決定(docs/rebuild_time_20261229.md)。レースは data_quality_rebuilt.php の REBUILT_RACE_IDS
        'type' => 'rebuilt', 'from' => '2026-06-29', 'to' => '2026-12-23', 'races' => 1410, 'strategies' => 5640,
        'text' => '締切前に作ったと確かめられない買い目のレース(1,410R・買い目 5,640件)は成績から除いています。締切前に作った買い目を締切後(締切の時刻ちょうどを含む)に作り直して上書きしていたレース(2026-07-15〜11-04 は夜の一括取込みの作り直し 1,202R、11-05〜12-23 は締切の時刻ちょうどの作り直し 16R)と、作り直しの時刻が分からない 06-29〜07-14 で予想の保存が締切後だったレース(192R)です。除いたレースの多くは的中率の低かった7月(初期のモデル v1)のもので、全期間の的中率が上がって見えるのはそのためです(作り直しの影響ではありません)。',
    ],
    [
        'type' => 'change', 'from' => '2026-11-05', 'to' => '2026-11-05', 'strategy' => '的中特化',
        'text' => '的中特化は 2026-11-05 のレースから買い目を「予想上位5艇から確率の高い順に15点」に変更しました(それ以前は上位4艇から9点)。集計期間がこの日をまたぐ場合、的中特化の成績は新旧の買い方が混在しています。',
    ],
    [
        'type' => 'change', 'from' => '2026-12-28', 'to' => '2026-12-28', 'strategy' => '的中特化',
        'text' => '的中特化は 2026-12-28 のレースから、買い目を作る確率を較正済み v3w(v3w の1着確率を実際の着順の傾向に合わせて補正したもの)に変更しました。買い目の選び方・賭け金の配分は同じです。集計期間がこの日をまたぐ場合、的中特化の成績は新旧の方式が混在しています。',
    ],
    [
        'type' => 'change', 'from' => '2026-12-28', 'to' => '2026-12-28', 'strategy' => 'バランス',
        'text' => 'バランスは 2026-12-28 のレースから、買い目を作る確率を較正済み v3w(v3w の1着確率を実際の着順の傾向に合わせて補正したもの)に変更しました。買い目の選び方・賭け金の配分は同じです。集計期間がこの日をまたぐ場合、バランスの成績は新旧の方式が混在しています。',
    ],
    [
        'type' => 'change', 'from' => '2026-12-28', 'to' => '2026-12-28', 'strategy' => '絞り込み',
        'text' => '絞り込みは 2026-12-28 のレースから、買い目を作る確率を較正済み v3w(v3w の1着確率を実際の着順の傾向に合わせて補正したもの)に変更しました。買い目の選び方・賭け金の配分は同じです。集計期間がこの日をまたぐ場合、絞り込みの成績は新旧の方式が混在しています。',
    ],
];

/**
 * 集計期間 [$from, $to] と重なる問題を返す($types を指定するとその type のみ)。
 */
function data_quality_issues(string $from, string $to, array $types = []): array {
    return array_values(array_filter(DATA_QUALITY_ISSUES, function ($i) use ($from, $to, $types) {
        return ($types === [] || in_array($i['type'], $types, true))
            && $i['from'] <= $to && $i['to'] >= $from;
    }));
}

/** 公開ページに出す注記(PUBLIC_SHOW_DATA_NOTES=false なら常に空) */
function public_data_notes(string $from, string $to, array $types = []): array {
    return PUBLIC_SHOW_DATA_NOTES ? data_quality_issues($from, $to, $types) : [];
}

/** 公開ページの集計から除外する期間 [[from, to], ...](PUBLIC_EXCLUDE_LEAK_PERIODS=false なら空) */
function public_excluded_periods(): array {
    if (!PUBLIC_EXCLUDE_LEAK_PERIODS) return [];
    $out = [];
    foreach (DATA_QUALITY_ISSUES as $i) {
        if ($i['type'] === 'leak') $out[] = [$i['from'], $i['to']];
    }
    return $out;
}

/**
 * 公開ページの集計SQLに足す除外条件(例 " AND NOT (r.date BETWEEN '2026-08-19' AND '2026-09-28')")。
 * 日付は上の定数(YYYY-MM-DD 形式を検証済み)だけなので、プレースホルダを使わず埋め込む
 * (呼び出し側のパラメータ順に影響しないように)。$col は日付列(例 'r.date')。
 */
function public_exclusion_sql(string $col = 'r.date'): string {
    $sql = '';
    foreach (public_excluded_periods() as [$f, $t]) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) continue;
        $sql .= " AND NOT ($col BETWEEN '$f' AND '$t')";
    }
    if (PUBLIC_EXCLUDE_MISLABELED) $sql .= mislabel_exclusion_sql($col);
    if (PUBLIC_EXCLUDE_REBUILT) $sql .= rebuilt_exclusion_sql($col);
    return $sql;
}

/**
 * 'rebuilt'(締切前に作ったと確かめられない買い目のレース)を外す条件。$col は races の日付列(例 'r.date')で、
 * 同じ別名の id 列(例 'r.id')を使う。レースは定数(整数だけ)なので埋め込む。
 */
function rebuilt_exclusion_sql(string $col = 'r.date'): string {
    if (!preg_match('/^(\w+)\.date$/', $col, $m) || !REBUILT_RACE_IDS) return '';
    return " AND {$m[1]}.id NOT IN (" . implode(',', array_map('intval', REBUILT_RACE_IDS)) . ')';
}

/**
 * 'mislabel'(場の取り違え)の期間・場のレースを外す条件。$col は races の日付列(例 'r.date')で、
 * 同じ別名の venue 列(例 'r.venue')を使う。日付・場名は上の定数だけなので埋め込む。
 */
function mislabel_exclusion_sql(string $col = 'r.date'): string {
    if (!preg_match('/^(\w+)\.date$/', $col, $m)) return '';
    $vcol = $m[1] . '.venue';
    $sql = '';
    foreach (DATA_QUALITY_ISSUES as $i) {
        if ($i['type'] !== 'mislabel') continue;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $i['from']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $i['to'])) continue;
        $vs = array_values(array_filter($i['venues'], fn($v) => preg_match('/^[\p{Han}\p{Hiragana}\p{Katakana}ー]+$/u', $v)));
        if (!$vs) continue;
        $sql .= " AND NOT ($col BETWEEN '{$i['from']}' AND '{$i['to']}' AND $vcol IN ('" . implode("','", $vs) . "'))";
    }
    return $sql;
}

/** 学習データ・実験の書き出しから外す条件(場の取り違え。export_lr_data_v3.php など) */
function training_exclusion_sql(string $col = 'r.date'): string {
    return mislabel_exclusion_sql($col);
}

/** その日・その場が場の取り違えの期間か(PHP 側の判定用) */
function race_is_mislabeled(string $date, string $venue): bool {
    foreach (DATA_QUALITY_ISSUES as $i) {
        if ($i['type'] === 'mislabel' && $date >= $i['from'] && $date <= $i['to'] && in_array($venue, $i['venues'], true)) return true;
    }
    return false;
}

/**
 * 成績の集計を「締切前に作られた買い目」だけにする条件(2026-12-01〜、design_scrape_block_20261130.md 6章)。
 * 買い目の作成時刻(strategies.created_at。upsert では変わらない)がレースの締切(races.date + scheduled_time、JST)
 * より前のものだけを数える(2026-12-27〜 締切の時刻ちょうどは含めない。以前は「以前」= <=)。締切後に作られた買い目(夜バッチの補完・閲覧時の生成)と、締切時刻が不明なレースは
 * 成績に入れない(データは消さない)。$sr は strategy_results の別名。公開ページ・管理画面の成績集計で使う。
 * TIMESTAMP(date, 'HH:MM') は MySQL の関数(テストでは MysqlCompatPdo が SQLite の datetime() に読み替える)。
 */
function pre_deadline_sql(string $sr = 'sr'): string {
    // 2026-12-29〜 LAST_BUILT_FROM 以降のレースは、最後に作り直した時刻(updated_at)で判定する(strategy_built_at_sql)
    return " AND EXISTS (SELECT 1 FROM strategies s_pd JOIN races r_pd ON r_pd.id = s_pd.race_id"
         . " WHERE s_pd.id = {$sr}.strategy_id AND " . strategy_built_at_sql('s_pd', 'r_pd') . " < TIMESTAMP(r_pd.date, r_pd.scheduled_time))";
}

/**
 * 「締切前」を最後に作り直した時刻(買い目・影運用の保存の updated_at)で判定し始めるレース日(2026-12-29〜)。
 * それより前のレースは、最初に作った時刻(created_at)のまま判定する(過去の成績を変えない。過去の分を外すかは、
 * 締切ちょうど以降に作り直された件数と成績への効き方を見てから決める。docs/rebuild_time_20261229.md)。
 * strategies.updated_at が無い行(列を足す前に作った行)は created_at で判定する。
 */
const LAST_BUILT_FROM = '2026-12-29';

/**
 * SQL 版の strategy_built_at。$s = 買い目(または影運用の保存)の表の別名、$r = races の別名。
 * 列 updated_at があること(strategies は generate_strategies.php の strategies_ensure_updated_at で足す)。
 */
function strategy_built_at_sql(string $s, string $r): string {
    return "(CASE WHEN {$r}.date >= '" . LAST_BUILT_FROM . "' AND {$s}.updated_at IS NOT NULL THEN {$s}.updated_at ELSE {$s}.created_at END)";
}

/** レース日 $race_date の買い目の「作った時刻」(締切前の判定に使う)。LAST_BUILT_FROM 以降は最後に作り直した時刻 */
function strategy_built_at(?string $created_at, ?string $updated_at, string $race_date): ?string {
    return ($race_date >= LAST_BUILT_FROM && $updated_at !== null && $updated_at !== '') ? $updated_at : $created_at;
}

/** レース画面で、締切後に作られた(成績に入らない)買い目に付ける表示 */
const UNCOUNTED_STRATEGY_LABEL = '締切後に作成（成績対象外）';

/**
 * 買い目が成績の対象か(pre_deadline_sql と同じ判定を PHP で)。作成時刻 < 締切(レース日 + 'HH:MM')なら true。
 * 2026-12-27〜 締切の時刻ちょうどは含めない(締切より前。以前は <=。docs/after_20261220.md の 3)。
 * 作成時刻・締切時刻が不明なら false(成績に入れない)。
 */
function strategy_counted(?string $created_at, string $race_date, ?string $hhmm, ?string $updated_at = null): bool {
    $created_at = strategy_built_at($created_at, $updated_at, $race_date);
    if ($created_at === null || $hhmm === null || !preg_match('/^(\d{1,2}):(\d{2})/', $hhmm, $m)) return false;
    return $created_at < sprintf('%s %02d:%02d:00', $race_date, (int)$m[1], (int)$m[2]);
}

/**
 * レース画面(strategy_detail.php)の戦略1件を「成績対象外」にする。結果と一致した買い目も is_hit にせず
 * matched にする(画面で通常の「的中」表示にしないため)。払戻額も出さない。
 * @param array $s ['combinations' => [['combo','is_hit',...], ...], 'is_hit', 'hit_payout', ...]
 */
function mark_uncounted_strategy(array $s): array {
    $matched = false;
    foreach ($s['combinations'] as $i => $item) {
        $s['combinations'][$i]['matched'] = !empty($item['is_hit']);
        $s['combinations'][$i]['is_hit']  = false;
        if (!empty($item['is_hit'])) $matched = true;
    }
    $s['is_hit']         = false;
    $s['hit_payout']     = null;
    $s['counted']        = false;
    $s['uncounted']      = true;
    $s['uncounted_label'] = UNCOUNTED_STRATEGY_LABEL;
    $s['matched_result'] = $matched;
    return $s;
}

/** 指定日が問題の期間に含まれるか(日別表の行に印を付ける用途) */
function data_quality_issue_on(string $date, array $types = []): ?array {
    $hits = data_quality_issues($date, $date, $types);
    return $hits[0] ?? null;
}
