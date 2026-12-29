<?php
/**
 * 本番モデルの切り替えスイッチ(戦略の参照モデル・画面表示の参照モデル)。
 *
 * 2026-10-01: 全戦略・画面表示を v3w へ切り替え(design_v3w_switch_20261001.md)。
 * 予測は v2(predictions)・v3w(predictions_v2)とも api_predict.php が常に両方保存しているため、
 * ここの定数を 'v2' に戻すだけで即座に切り替え前の状態へ戻せる(テストもどちらの値でも通る)。
 *
 *   'v2'  = predictions テーブル(ロジスティック回帰 v2)
 *   'v3w' = predictions_v2 テーブル(重み付き学習 v3w、predict_v3_core.php)
 */

// 戦略 → 買い目生成に使う予測モデル
//   'v3w_cal_a' = 較正済み v3w(v3w_cal_lib.php)。2026-12-28 のレースから的中特化・バランス・絞り込み
//                 (影運用の1回目の判定で §5 の a・b・c を満たした。docs/shadow_v3w_cal_20261205.md §6)
const STRATEGY_MODEL_MAP = [
    '的中特化' => 'v3w_cal_a',
    'バランス' => 'v3w_cal_a',
    '一撃重視' => 'v2',   // 2026-10-08 v2 に戻した(design_v3w_postswitch_20261008.md §6)。12-27 の判定でも v2 のまま
    '絞り込み' => 'v3w_cal_a',
];
// 較正済み v3w を使うレース日の初日。これより前のレースは v3w のまま(デプロイの時刻によらず、
// 1日のレースが新旧の方式で混ざらないよう、レース日で切り替える)
const STRATEGY_CAL_A_FROM = '2026-12-28';
// 指定モデルの予測が無いときに、フォールバック(v2)の前に試すモデル。較正済み v3w が作れないレースは v3w で作る
const STRATEGY_MODEL_SUBSTITUTE = ['v3w_cal_a' => 'v3w'];
// 指定モデルの予測が無いレースはこちらで生成する(strategies.model_ref に実際の参照先が残る)
const STRATEGY_MODEL_FALLBACK = 'v2';

/** レース日に応じた戦略 → 参照モデル(STRATEGY_CAL_A_FROM より前のレースは較正済み v3w を v3w に戻す)。日付不明(null)は現行 */
function strategy_model_map_for(?string $race_date, array $map = STRATEGY_MODEL_MAP): array {
    if ($race_date === null || $race_date >= STRATEGY_CAL_A_FROM) return $map;
    return array_map(fn($m) => $m === 'v3w_cal_a' ? 'v3w' : $m, $map);
}

// 画面表示(予測順位・確率・AI解説)に使う予測モデル(較正済み v3w への切り替えの範囲外。v3w のまま)
const PREDICTION_DISPLAY_MODEL = 'v3w';

// 切り替え履歴(レース日基準)。上の定数を変えたら・再集計で判断したらここにも1行足す
// (admin.php の「モデル運用状況」に表示)。doc はリポジトリ内の設計メモ(管理画面から GitHub 上のファイルへリンク)。
const MODEL_SWITCH_HISTORY = [
    ['date' => '2026-09-30', 'text' => '全4戦略と予測表示を v2 → v3w(本番デプロイ 10-01 01:07、9/30 のレースは21:30事前生成で v3w)',
     'doc' => 'design_v3w_switch_20261001.md'],
    ['date' => '2026-10-08', 'text' => '一撃重視のみ v3w → v2(他3戦略・予測表示は v3w のまま)',
     'doc' => 'design_v3w_postswitch_20261008.md'],
    ['date' => '2026-11-04', 'text' => '本番値で再集計(09-30〜11-03)、一撃重視は v2 継続(v3w の優位は本番値で再現されず)。v3w − 1号艇決め打ちは +0.7pt で有意差なし',
     'doc' => 'design_v3w_postswitch_20261104.md'],
    ['date' => '2026-12-28', 'text' => '的中特化・バランス・絞り込みを v3w → 補正版 v3w(v3w の1着確率を実際の着順の傾向に合わせて補正したもの)。影運用の1回目の判定(12-06〜12-19)で、先に決めておいた3つの条件(1着確率の正確さ・的中率・回収率)をすべて満たした。一撃重視は v2 のまま、予測表示は v3w のまま',
     'doc' => 'docs/shadow_v3w_cal_20261205.md'],
];
// 画面に出すモデルの名前(管理画面。内部の名前は出さない。2026-12-29〜)
const MODEL_LABELS = [
    'v3w_cal_a'    => '補正版 v3w',
    'v3w_cal_a_eq' => '補正版 v3w(均等配分)',
    'v3w_blend'    => '混ぜた確率',
    'v3w_blend_eq' => '混ぜた確率(均等配分)',
    'NULL'         => '記録なし',
];
function model_label(string $model): string { return MODEL_LABELS[$model] ?? $model; }

// 設計メモ(*.md)は本番にデプロイしない(deploy.yml で除外)ため、管理画面からは GitHub 上のファイルを開く
const REPO_DOC_BASE_URL = 'https://github.com/faeabhgafaafae/teiou/blob/main/';
// v3w 本番運用の起点(admin.php の1着的中率の集計開始日)
const V3W_PRODUCTION_FROM = '2026-09-30';

// predictions_v2 が v3w の予測を持つ最初の日。これより前の行は旧v3(09-04〜09-12)・
// 旧v2シャドウ(07-28〜08-27)で別モデルのため、表示では v2 を使う。
const V3W_PREDICTIONS_FROM = '2026-09-13';

/** モデル名 → 予測テーブル */
function prediction_table(string $model): string {
    return $model === 'v3w' ? 'predictions_v2' : 'predictions';
}

/**
 * 表示用の予測を player_id => ['predicted_rank'=>int, 'score_total'=>float] で返し、実際に使ったモデルを $used に入れる。
 * $model が v3w でも、対象日が V3W_PREDICTIONS_FROM より前、または v3w の保存が無いレースは v2 を返す。
 * score_total は v2 と同じく「1着確率 × 100」。
 */
function load_display_predictions(PDO $pdo, int $race_id, string $race_date, ?string &$used = null,
                                  string $model = PREDICTION_DISPLAY_MODEL): array {
    if ($model === 'v3w' && $race_date >= V3W_PREDICTIONS_FROM) {
        try {
            $stmt = $pdo->prepare('SELECT player_id, predicted_rank, win_probability FROM predictions_v2 WHERE race_id = ?');
            $stmt->execute([$race_id]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int)$r['player_id']] = [
                    'predicted_rank' => (int)$r['predicted_rank'],
                    'score_total'    => round((float)$r['win_probability'] * 100, 2),
                ];
            }
            if ($out) { $used = 'v3w'; return $out; }
        } catch (PDOException $e) { /* predictions_v2 未作成 → v2 */ }
    }
    $stmt = $pdo->prepare('SELECT player_id, predicted_rank, score_total FROM predictions WHERE race_id = ?');
    $stmt->execute([$race_id]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['player_id']] = [
            'predicted_rank' => (int)$r['predicted_rank'],
            'score_total'    => $r['score_total'] !== null ? round((float)$r['score_total'], 2) : null,
        ];
    }
    $used = 'v2';
    return $out;
}

/**
 * 行配列(player_id と lane を持つ)の predicted_rank / score_total を表示用予測で置き換え、
 * 順位順(同順位は枠番順)に並べ直す。1行でも表示用予測が欠けていれば元の配列を返す。
 */
function apply_display_ranks(array $rows, array $display): array {
    foreach ($rows as $r) {
        if (!isset($display[(int)$r['player_id']])) return $rows;
    }
    foreach ($rows as &$r) {
        $d = $display[(int)$r['player_id']];
        $r['predicted_rank'] = $d['predicted_rank'];
        $r['score_total']    = $d['score_total'];
    }
    unset($r);
    usort($rows, function($a, $b) {
        if ((int)$a['predicted_rank'] !== (int)$b['predicted_rank']) {
            return (int)$a['predicted_rank'] <=> (int)$b['predicted_rank'];
        }
        return (int)$a['lane'] <=> (int)$b['lane'];
    });
    return $rows;
}
