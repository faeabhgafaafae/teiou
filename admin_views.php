<?php
/**
 * 管理ツール(JSON API)の人が読めるHTML表示(2026-10-08)。
 *
 * 各ツールは従来どおりデータ配列を作り、最後に av_output() を呼ぶ:
 *   - ?format=json のときだけ、従来と同一の JSON(json_encode の引数も各ツールの従来値)を返す
 *   - それ以外は HTML(見出し・目的の説明・「JSONで見る」リンク・日本語の表)
 * 表示関数 av_view_*() はデータ配列だけを受け取る純粋関数(DB非依存。tests/AdminViewsTest.php で検証)。
 * WAF 制約: CSS はページ内 <style> のみ。JS はヘッダーの日付表示だけ(admin.php と同じ。テンプレートリテラル不可)。
 */
require_once __DIR__ . '/model_status_lib.php';
require_once __DIR__ . '/data_quality.php';
require_once __DIR__ . '/model_switch.php';   // model_label(モデルの名前を日本語で出す)

// ── 出力の切り替え ───────────────────────────────────────────────────

function av_wants_json(): bool {
    return ($_GET['format'] ?? '') === 'json';
}

/** 現在のURLに format=json を付けたもの(既存の format は置き換え) */
function av_json_url(): string {
    $params = $_GET;
    $params['format'] = 'json';
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    return $path . '?' . http_build_query($params);
}

/**
 * @param array  $data       JSON にする配列(従来の出力そのもの)
 * @param int    $json_flags 従来の json_encode フラグ(JSON の完全一致のため各ツールの値を渡す)
 * @param string $view       表示関数名の後半(av_view_{$view})
 * @param array  $page       ['title'=>, 'purpose'=>]
 */
function av_output(array $data, int $json_flags, string $view, array $page): void {
    if (av_wants_json()) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, $json_flags);
        return;
    }
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    av_render_page($page['title'], $page['purpose'], av_json_url(), call_user_func('av_view_' . $view, $data));
}

function av_render_page(string $title, string $purpose, string $json_url, string $body): void {
    ?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>艇王 - <?= av_e($title) ?></title>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
.container { max-width: 1000px; margin: 0 auto; padding: 20px 16px; }
.av-top { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; flex-wrap: wrap; }
.av-back { color: var(--navy); text-decoration: none; font-size: 20px; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 4px; }
.av-back:hover { background: var(--navy-weak); }
.av-json { margin-left: auto; font-size: 12px; color: var(--navy); border: 1px solid var(--line); border-radius: 4px; padding: 4px 10px; text-decoration: none; background: var(--surface); }
.av-json:hover { background: var(--navy-weak); }
.av-purpose { font-size: 13px; color: var(--sub); line-height: 1.7; background: var(--bg); border: 1px solid var(--line); border-radius: 8px; padding: 10px 14px; margin-bottom: 18px; }
h2.av-h { font-size: 14px; font-weight: 700; color: var(--ink); margin: 22px 0 6px; }
.av-desc { font-size: 12px; color: var(--sub); line-height: 1.6; margin-bottom: 8px; }
.av-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; border: 1px solid var(--line); border-radius: 8px; }
.av-wrap.tall { max-height: 520px; overflow-y: auto; }
table.av { width: 100%; border-collapse: collapse; background: var(--surface); }
table.av th { background: var(--bg); font-size: 12px; font-weight: 700; color: var(--sub); padding: 7px 10px; border-bottom: 2px solid var(--line); white-space: nowrap; text-align: center; position: sticky; top: 0; }
table.av td { padding: 6px 10px; font-size: 13px; border-bottom: 1px solid var(--line); text-align: right; white-space: nowrap; }
table.av td.l { text-align: left; }
table.av td.c { text-align: center; }
table.av tr:last-child td { border-bottom: none; }
table.av tr.total td { font-weight: 700; background: var(--bg); }
table.av tr.muted td { color: var(--sub); background: var(--bg); }
table.av tr.alert td { background: var(--minus-weak); }
.av-badge { display: inline-block; padding: 1px 8px; border-radius: 4px; font-size: 12px; font-weight: 700; background: var(--bg); color: var(--sub); }
.av-badge.v3w { background: var(--navy-weak); color: var(--navy); }
.av-badge.v2 { background: var(--gold-weak); color: var(--gold); }
.av-note { font-size: 12px; color: var(--sub); line-height: 1.6; margin-top: 6px; }
.av-warn { font-size: 12px; color: var(--gold); background: var(--gold-weak); border: 1px solid var(--gold); border-radius: 4px; padding: 8px 12px; margin: 8px 0; line-height: 1.6; }
details.av-more { margin: 4px 0 14px; }
details.av-more > summary { font-size: 12px; color: var(--navy); cursor: pointer; }
.av-good { color: var(--navy); font-weight: 700; }
.av-bad { color: var(--minus); font-weight: 700; }
.av-tabs a { display: inline-block; font-size: 12px; margin: 0 6px 6px 0; padding: 4px 10px; border: 1px solid var(--line); border-radius: 4px; text-decoration: none; color: var(--navy); background: var(--surface); }
.av-tabs a.on { background: var(--navy); color: var(--surface); border-color: var(--navy); }
</style>
</head>
<body>
  <?php include __DIR__ . '/header.php'; ?>
<div class="dashboard-container">
  <script>var ACTIVE_NAV = 'admin';</script>
  <?php include __DIR__ . '/sidebar.php'; ?>
  <main class="main-content">
  <div class="container">
    <div class="av-top">
      <a class="av-back" href="admin.php" title="管理画面へ">&larr;</a>
      <h2 class="section-title"><?= av_e($title) ?></h2>
      <a class="av-json" href="<?= av_e($json_url) ?>">JSONで見る</a>
    </div>
    <p class="av-purpose"><?= av_e($purpose) ?></p>
    <?= $body ?>
  </div>
  </main>
</div>
<script>
// app.js を読み込まないページなので #headerDate・#headerLogo をここで設定する(admin.php と同じ)
window.addEventListener('DOMContentLoaded', function() {
  var d = new Date();
  var days = ['日','月','火','水','木','金','土'];
  var el = document.getElementById('headerDate');
  if (el) el.textContent = d.getFullYear() + '年' + (d.getMonth() + 1) + '月' + d.getDate() + '日 (' + days[d.getDay()] + ')';
  var logo = document.getElementById('headerLogo');
  if (logo) logo.addEventListener('click', function() { location.href = 'index.php'; });
});
</script>
</body>
</html>
<?php
}

// ── 書式 ────────────────────────────────────────────────────────────

function av_e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
/** 百分率(値はすでに%単位)。小数1桁 */
function av_pct($v): string { return ($v === null || $v === '') ? '-' : sprintf('%.1f%%', (float)$v); }
/** 比率(分子/分母)を小数1桁の% */
function av_rate($num, $den): string { return ((float)$den) > 0 ? sprintf('%.1f%%', $num / $den * 100) : '-'; }
function av_yen($v): string { return ($v === null || $v === '') ? '-' : number_format((float)round((float)$v)) . '円'; }
function av_int($v): string { return ($v === null || $v === '') ? '-' : number_format((int)round((float)$v)); }
function av_num($v, int $dec = 1): string { return ($v === null || $v === '') ? '-' : number_format((float)$v, $dec); }
/** 符号付きポイント差 */
function av_diff($v): string {
    if ($v === null) return '-';
    $cls = $v > 0 ? 'av-good' : ($v < 0 ? 'av-bad' : '');
    return '<span class="' . $cls . '">' . sprintf('%+.1f', $v) . 'pt</span>';
}
function av_badge(string $model): string {
    $cls = in_array($model, ['v3w', 'v2'], true) ? $model : '';
    return '<span class="av-badge ' . $cls . '">' . av_e(model_label($model)) . '</span>';
}
/** 'Y-m-d H:i:s' → 'm/d H:i' */
function av_time($ts): string { return $ts ? date('m/d H:i', strtotime($ts)) : '-'; }

/**
 * 表。$cols = [[見出し, 'l'|'c'|'r'], ...]。$rows の各要素はセルHTML配列、
 * または ['class'=>'total'|'muted'|'alert', 'cells'=>[...]]。セルはエスケープ済みHTMLを渡す。
 */
function av_table(array $cols, array $rows, bool $tall = false): string {
    $h = '<div class="av-wrap' . ($tall ? ' tall' : '') . '"><table class="av"><thead><tr>';
    foreach ($cols as $c) $h .= '<th>' . av_e($c[0]) . '</th>';
    $h .= '</tr></thead><tbody>';
    if (!$rows) {
        $h .= '<tr class="muted"><td class="c" colspan="' . count($cols) . '">データなし</td></tr>';
    }
    foreach ($rows as $r) {
        $class = '';
        $cells = $r;
        if (isset($r['cells'])) { $class = $r['class'] ?? ''; $cells = $r['cells']; }
        $h .= '<tr' . ($class ? ' class="' . av_e($class) . '"' : '') . '>';
        if (count($cells) === 1 && count($cols) > 1) {
            $h .= '<td class="l" colspan="' . count($cols) . '">' . $cells[0] . '</td>';
        } else {
            foreach ($cells as $i => $cell) {
                $align = $cols[$i][1] ?? 'r';
                $h .= '<td' . ($align === 'r' ? '' : ' class="' . $align . '"') . '>' . $cell . '</td>';
            }
        }
        $h .= '</tr>';
    }
    return $h . '</tbody></table></div>';
}

function av_section(string $title, string $desc, string $html): string {
    return '<h2 class="av-h">' . av_e($title) . '</h2>'
        . ($desc !== '' ? '<p class="av-desc">' . av_e($desc) . '</p>' : '')
        . $html;
}

/** 日付行が欠損日に当たるときの表示(該当しなければ null)。理由は av_issue_notes() で上部に1回だけ出す */
function av_issue_label(string $date): ?string {
    return data_quality_issue_on($date, ['gap']) ? '欠損' : null;
}

/** 期間に該当するデータ品質の問題(data_quality.php)を注意欄として返す */
function av_issue_notes(string $from, string $to): string {
    $h = '';
    foreach (data_quality_issues($from, $to) as $i) {
        $label = ['gap' => '欠損: ', 'leak' => 'リーク込み: ', 'change' => 'ロジック変更: ', 'mislabel' => '場の取り違え: ', 'rebuilt' => '締切後の作り直し: '][$i['type']] ?? '';
        $h .= '<p class="av-warn">' . av_e($label . $i['text']) . '</p>';
    }
    return $h;
}

// ═══════════ model_switch_status.php ═══════════════════════════════════

function av_view_model_switch_status(array $d): string {
    $cfg   = $d['config'];
    $daily = $d['daily'];
    $out   = av_issue_notes($d['from'], $d['to']);

    // 1. 現在の設定
    $rows = [];
    foreach ($cfg['STRATEGY_MODEL_MAP'] as $type => $m) {
        $rows[] = ['<b>' . av_e($type) . '</b>', av_badge($m), '買い目生成'];
    }
    $rows[] = ['<b>予測表示</b>', av_badge($cfg['PREDICTION_DISPLAY_MODEL']), '予測順位・確率・AI解説'];
    $rows[] = ['<b>フォールバック先</b>', av_badge($cfg['STRATEGY_MODEL_FALLBACK']), '参照モデルの予測が無いレースで使用'];
    $out .= av_section('現在の設定', 'model_switch.php の値。v3w=predictions_v2、v2=predictions。',
        av_table([['対象', 'l'], ['参照モデル', 'c'], ['用途', 'l']], $rows));

    // 2. 1着的中率
    $rows = [];
    foreach ($daily as $date => $v) {
        $t = $v['top1'] ?? null;
        if ($t === null || $t['races'] === 0) {
            $why = av_issue_label($date)
                ?? ((int)($v['races_settled'] ?? 0) === 0 ? '結果未確定' : 'v2・v3w 両方の予測があるレースなし');
            $rows[] = ['class' => 'muted', 'cells' => [av_e($date), av_e($why), '', '', '', '']];
            continue;
        }
        $rows[] = [av_e($date), av_int($t['races']), av_rate($t['v3w_hits'], $t['races']),
                   av_rate($t['v2_hits'], $t['races']), av_rate($t['lane1_wins'], $t['races']),
                   av_rate($t['v3w_lane1_rank1'], $t['races'])];
    }
    $sum = ms_sum_top1(array_filter(array_map(function ($v) { return $v['top1'] ?? null; }, $daily)));
    if ($sum['races'] > 0) {
        $rows[] = ['class' => 'total', 'cells' => ['期間累計', av_int($sum['races']), av_rate($sum['v3w_hits'], $sum['races']),
                   av_rate($sum['v2_hits'], $sum['races']), av_rate($sum['lane1_wins'], $sum['races']),
                   av_rate($sum['v3w_lane1_rank1'], $sum['races'])]];
    }
    $out .= av_section('1着的中率',
        '結果取込み前に保存された予測の1位と実際の1着の一致率。v2・v3w とも予測があり結果確定済みのレースのみ。'
        . '「v3wの1号艇1位率」は v3w が1号艇を1位に予測した割合(本命寄りの度合い)。',
        av_table([['日付', 'l'], ['レース数'], ['v3w的中率'], ['v2的中率'], ['1号艇決め打ち'], ['v3wの1号艇1位率']], $rows, true));

    // 3. 4戦略の成績(戦略×日×参照モデル)
    $rows = [];
    foreach ($daily as $date => $v) {
        $sr = $v['strategy_results'] ?? [];
        if (!$sr) {
            $why = av_issue_label($date) ?? ((int)($v['races_settled'] ?? 0) === 0 ? '結果未確定(清算前)' : '清算データなし');
            $rows[] = ['class' => 'muted', 'cells' => [av_e($date), av_e($why), '', '', '', '', '', '', '']];
            continue;
        }
        foreach ($sr as $type => $refs) {
            foreach ($refs as $ref => $k) {
                $rows[] = [av_e($date), av_e($type), av_badge((string)$ref), av_int($k['n']), av_int($k['hits']),
                           av_rate($k['hits'], $k['n']), av_yen($k['cost']), av_yen($k['payout']), av_rate($k['payout'], $k['cost'])];
            }
        }
    }
    $total = ms_sum_strategy_results(array_map(function ($v) {
        return is_array($v['strategy_results'] ?? null) ? $v['strategy_results'] : [];
    }, $daily));
    foreach ($total as $type => $refs) {
        foreach ($refs as $ref => $k) {
            $rows[] = ['class' => 'total', 'cells' => ['期間累計', av_e($type), av_badge((string)$ref), av_int($k['n']), av_int($k['hits']),
                       av_rate($k['hits'], $k['n']), av_yen($k['cost']), av_yen($k['payout']), av_rate($k['payout'], $k['cost'])]];
        }
    }
    $out .= av_section('4戦略の成績',
        '清算済み(strategy_results)の実績。参照モデルは実際に買い目を作ったモデル(model_ref)。回収率=払戻額÷投資額。',
        av_table([['日付', 'l'], ['戦略', 'l'], ['参照モデル', 'c'], ['レース数'], ['的中数'], ['的中率'], ['投資額'], ['払戻額'], ['回収率']], $rows, true));

    // 4. 予測・買い目の保存状況
    $rows = [];
    foreach ($daily as $date => $v) {
        $refs = [];
        foreach (($v['strategies'] ?? []) as $type => $m) {
            foreach ($m as $ref => $n) $refs[$ref] = ($refs[$ref] ?? 0) + $n;
        }
        $refHtml = $refs ? implode(' ', array_map(function ($ref) use ($refs) {
            return av_badge((string)$ref) . ' ' . av_int($refs[$ref]);
        }, array_keys($refs))) : '-';
        $issue = av_issue_label($date);
        $rows[] = ['class' => $issue ? 'muted' : '', 'cells' => [av_e($date), av_int($v['races']), av_int($v['races_settled']),
                   av_int($v['races_with_v2']), av_int($v['races_with_v3w']), $refHtml . ($issue ? ' 欠損' : '')]];
    }
    $out .= av_section('予測・買い目の保存状況',
        '日別の全レース数に対する、結果確定・予測保存・買い目生成(参照モデル別の件数、4戦略合計)の状況。',
        av_table([['日付', 'l'], ['レース数'], ['結果確定'], ['v2予測あり'], ['v3w予測あり'], ['買い目(参照モデル別)', 'l']], $rows, true));
    return $out;
}

// ═══════════ audit_leak_rewrites.php ═════════════════════════════════

function av_view_audit_leak_rewrites(array $d): string {
    $t = $d['totals'];
    // 既知のリーク期間(data_quality.php)内の書き換えは想定内。期間外に1件でもあれば異常として警告する
    $known = 0; $unexpected = 0;
    foreach ($d['daily'] as $date => $v) {
        $rw = (int)($v['rewritten_races'] ?? 0);
        if (data_quality_issue_on($date, ['leak'])) { $known += $rw; } else { $unexpected += $rw; }
    }
    $warn = '';
    if ($unexpected > 0) {
        $warn .= '<p class="av-warn"><b>要確認:</b> 既知のリーク期間外に、結果取込み後の書き換えが ' . av_int($unexpected)
            . 'R あります(赤い行)。api_predict.php / generate_strategies.php の結果確定済みガードが効いていない可能性があります。</p>';
    }
    if ($known > 0) {
        $warn .= '<p class="av-note">既知のリーク期間(2026-08-19〜09-28)内の書き換え ' . av_int($known) . 'R は修正前のもので、未復元のまま残っています(灰色の行)。</p>';
    }
    if ($known + $unexpected === 0) {
        $warn .= '<p class="av-note">期間内の書き換えは 0 件です。</p>';
    }
    $rows = [];
    foreach ($d['daily'] as $date => $v) {
        $rw = (int)($v['rewritten_races'] ?? 0);
        $cl = (int)($v['clean_races'] ?? 0);
        $class = $rw > 0 ? (data_quality_issue_on($date, ['leak']) ? 'muted' : 'alert') : '';
        $rows[] = ['class' => $class, 'cells' => [
            av_e($date), av_int($v['settled_races']), av_int($v['races_with_predictions'] ?? 0), av_int($rw),
            av_rate($rw, (int)($v['races_with_predictions'] ?? 0)), av_int($v['rewritten_strategies'] ?? 0),
            av_int($v['rewritten_strategy_results'] ?? 0),
            $rw > 0 ? av_rate($v['top1_hits_rewritten'] ?? 0, $rw) : '-', $cl > 0 ? av_rate($v['top1_hits_clean'] ?? 0, $cl) : '-',
            av_time($v['first_rewrite_at'] ?? null), av_time($v['last_rewrite_at'] ?? null)]];
    }
    $rw = (int)($t['rewritten_races'] ?? 0);
    $rows[] = ['class' => 'total', 'cells' => ['期間合計', av_int($t['settled_races'] ?? 0), av_int($t['races_with_predictions'] ?? 0),
        av_int($rw), av_rate($rw, (int)($t['races_with_predictions'] ?? 0)), av_int($t['rewritten_strategies'] ?? 0),
        av_int($t['rewritten_strategy_results'] ?? 0), av_pct($t['top1_rate_rewritten'] ?? null), av_pct($t['top1_rate_clean'] ?? null), '', '']];
    return $warn . av_section('日別の書き換え状況',
        '「書き換え」= 予測(predictions)の最終書き込みが、そのレースの結果の初回取込みより後のレース。'
        . '影響した買い目・清算は同じレースの strategies / strategy_results の行数。1位的中率は predictions(v2)の1位予測。',
        av_table([['日付', 'l'], ['結果確定'], ['予測あり'], ['書き換え'], ['書き換え率'], ['影響した買い目'], ['影響した清算'],
                  ['1位的中率(書き換え)'], ['1位的中率(書き換えなし)'], ['最初の書き換え', 'c'], ['最後の書き換え', 'c']], $rows, true));
}

// ═══════════ simulate_balance.php ═════════════════════════════════════

function av_view_simulate_balance(array $d): string {
    $out = '<p class="av-note">期間: ' . av_e($d['date_from']) . '〜' . av_e($d['date_to']) . '(' . av_int($d['simulation_days'])
        . '日間)/ v2切り替え日: ' . av_e($d['v2_cutover']) . '。DB書き込みなし。払戻は確定払戻を優先(なければ直前オッズ×100円)。</p>';
    $rows = [];
    foreach ($d['part1_diagnosis'] as $era => $x) {
        if ((int)$x['races'] === 0) {
            $rows[] = ['class' => 'muted', 'cells' => [av_e($era) . ':対象期間にレースなし(days を増やすと表示されます)']];
            continue;
        }
        foreach (['nofilter' => 'フィルタなし12点', 'cap25' => 'オッズ上限25倍'] as $k => $label) {
            $rows[] = [av_e($era), av_e($label), av_int($x['races']), av_int($x[$k]['hits']), av_pct($x[$k]['hit_rate']),
                       av_yen($x[$k]['cost']), av_yen($x[$k]['payout']), av_pct($x[$k]['roi']), av_yen($x['avg_hit_payout_' . $k])];
        }
        $rows[] = ['class' => 'muted', 'cells' => [av_e($era) . ':1位予測が1号艇 ' . av_pct($x['rank1_lane1_pct'])
            . ' / 候補のうちオッズ25倍以下 ' . av_pct($x['combo_odds_le25_pct']) . ' / 候補の平均オッズ ' . av_num($x['combo_odds_avg']) . '倍'
            . ' / 25倍上限で逃した的中 ' . av_int($x['lost_hits_by_cap25']) . '件・' . av_yen($x['lost_payout_by_cap25'])]];
    }
    $out .= av_section('診断:実運用の予測での25倍上限の影響',
        '本番の予測順位でバランス12点候補を作り、オッズ上限25倍の有無で比較(2026-09-03 に上限を100倍へ変更済み。当時の判断材料)。',
        av_table([['期間', 'l'], ['買い方', 'l'], ['レース数'], ['的中数'], ['的中率'], ['投資額'], ['払戻額'], ['回収率'], ['平均的中払戻']], $rows));

    $rows = [];
    foreach ($d['part2_variants']['results'] as $r) {
        $rows[] = [av_e($r['variant']), av_int($r['total_races']), av_int($r['active_races']), av_pct($r['entry_rate_pct']),
                   av_num($r['avg_combos'], 2), av_int($r['hits']), av_pct($r['hit_rate_active']), av_pct($r['hit_rate_all']),
                   av_yen($r['avg_hit_payout']), av_yen($r['total_cost']), av_yen($r['total_payout']), av_yen($r['profit']), av_pct($r['roi'])];
    }
    $out .= av_section('代替フィルタの比較(v2順位、' . av_int($d['part2_variants']['v2_races']) . 'R)',
        '参加率=フィルタ後に買い目が残ったレースの割合。的中率(参加)は参加レースが分母、的中率(全)は全レースが分母。',
        av_table([['フィルタ', 'l'], ['対象レース'], ['参加レース'], ['参加率'], ['平均点数'], ['的中数'], ['的中率(参加)'], ['的中率(全)'],
                  ['平均的中払戻'], ['投資額'], ['払戻額'], ['損益'], ['回収率']], $rows));
    return $out;
}

// ═══════════ simulate_ichigeki.php ════════════════════════════════════

function av_view_simulate_ichigeki(array $d): string {
    $rows = [];
    foreach ($d['results'] as $r) {
        $rows[] = [av_e($r['pool']), av_num($r['min_odds']) . '倍', av_int($r['total_races']), av_int($r['active_races']),
                   av_pct($r['entry_rate_pct']), av_int($r['hits']), av_pct($r['hit_rate_active']), av_pct($r['hit_rate_all']),
                   av_num($r['avg_combos'], 2), av_yen($r['total_cost']), av_yen($r['total_payout']), av_yen($r['profit']), av_pct($r['roi'])];
    }
    return '<p class="av-note">期間: ' . av_e($d['date_from']) . '〜' . av_e($d['date_to']) . '(' . av_int($d['simulation_days'])
        . '日間、' . av_int($d['race_count_total']) . 'R)。DB書き込みなし。</p>'
        . av_section('選定プール × オッズ下限の比較',
            '1着=予測1位固定、2・3着を選定プールから流し、オッズ下限未満の買い目を除外した場合の成績。参加率=買い目が残ったレースの割合。',
            av_table([['選定プール', 'l'], ['オッズ下限'], ['対象レース'], ['参加レース'], ['参加率'], ['的中数'], ['的中率(参加)'],
                      ['的中率(全)'], ['平均点数'], ['投資額'], ['払戻額'], ['損益'], ['回収率']], $rows, true));
}

// ═══════════ analyze_ichigeki.php ═════════════════════════════════════

function av_view_analyze_ichigeki(array $d): string {
    $modes = ['weekly' => '週別', 'venue' => '会場別', 'daily' => '日別', 'odds_dist' => 'オッズ帯別', 'payout_compare' => '期間比較'];
    $tabs = '<div class="av-tabs">';
    foreach ($modes as $m => $label) {
        $tabs .= '<a class="' . ($d['mode'] === $m ? 'on' : '') . '" href="analyze_ichigeki.php?mode=' . $m . '">' . av_e($label) . '</a>';
    }
    $tabs .= '</div>';
    $period = isset($d['start']) ? '<p class="av-note">期間: ' . av_e($d['start']) . '〜' . av_e($d['end']) . '(start/end で指定)</p>' : '';
    $rows = [];
    switch ($d['mode']) {
        case 'weekly':
            foreach ($d['data'] as $r) {
                $rows[] = [av_e($r['week_start']) . '〜' . av_e($r['week_end']), av_int($r['total_races']), av_int($r['hits']), av_pct($r['hit_rate']),
                           av_yen($r['total_cost']), av_yen($r['total_payout']), av_pct($r['return_rate']), av_pct($r['roi'])];
            }
            $tbl = av_table([['週', 'l'], ['レース数'], ['的中数'], ['的中率'], ['投資額'], ['払戻額'], ['回収率'], ['損益率']], $rows, true);
            break;
        case 'venue':
        case 'daily':
            $key = $d['mode'] === 'venue' ? 'venue' : 'date';
            foreach ($d['data'] as $r) {
                $rows[] = [av_e($r[$key]), av_int($r['total_races']), av_int($r['hits']), av_pct($r['hit_rate']),
                           av_yen($r['total_cost']), av_yen($r['total_payout']), av_pct($r['return_rate'])];
            }
            $tbl = av_table([[$d['mode'] === 'venue' ? '会場' : '日付', 'l'], ['レース数'], ['的中数'], ['的中率'], ['投資額'], ['払戻額'], ['回収率']], $rows, true);
            break;
        case 'odds_dist':
            $labels = ['under10' => '10倍未満', '10-20' => '10〜20倍', '20-50' => '20〜50倍', '50-100' => '50〜100倍', 'over100' => '100倍以上'];
            foreach ($d['data'] as $r) {
                $rows[] = [av_e($labels[$r['odds_range']] ?? $r['odds_range']), av_int($r['combos_checked']), av_int($r['hits'])];
            }
            $tbl = av_table([['オッズ帯', 'l'], ['買い目数'], ['的中を含むレースの買い目数']], $rows);
            break;
        default: // payout_compare
            foreach ($d['data'] as $r) {
                $rows[] = [av_e($r['label']), av_int($r['total_races']), av_int($r['hits']), av_pct($r['hit_rate']), av_pct($r['return_rate']),
                           av_yen($r['avg_cost']), av_yen($r['avg_hit_payout']), av_yen($r['max_hit_payout'])];
            }
            $tbl = av_table([['期間', 'l'], ['レース数'], ['的中数'], ['的中率'], ['回収率'], ['1Rあたり投資額'], ['平均的中払戻'], ['最大的中払戻']], $rows);
    }
    return $tabs . $period . av_section($modes[$d['mode']] ?? $d['mode'],
        '一撃重視の清算実績(strategy_results)。2026-08〜09 の不振調査用の一時分析で、2026-08-19〜09-28 はリーク込みの値を含む。', $tbl);
}

// ═══════════ backfill_list_run.php ════════════════════════════════════

function av_view_backfill_list_run(array $d): string {
    $s = $d['entries_summary'];
    $w = $d['entries_summary_week_0715_0722'];
    $sum = av_table([['範囲', 'l'], ['出走エントリー'], ['展示タイム欠損'], ['欠損率'], ['ST欠損'], ['欠損率']], [
        ['全期間', av_int($s['total_entries']), av_int($s['exhibit_null']), av_rate($s['exhibit_null'], $s['total_entries']),
         av_int($s['st_null']), av_rate($s['st_null'], $s['total_entries'])],
        ['2026-07-15〜07-22', av_int($w['total_entries']), av_int($w['exhibit_null']), av_rate($w['exhibit_null'], $w['total_entries']),
         av_int($w['st_null']), av_rate($w['st_null'], $w['total_entries'])],
    ]);
    $rows = [];
    foreach ($d['races'] as $r) {
        $rows[] = [av_e($r['date']), av_e($r['venue']), av_int($r['race_no']) . 'R', av_e($r['scheduled_time']), av_int($r['race_id'])];
    }
    return av_section('欠損の概況', '展示タイム(exhibit_time)・展示ST(start_timing)が入っていない出走エントリーの件数。', $sum)
        . av_section('バックフィル対象レース(' . av_int($d['race_count']) . 'R)',
            '発走予定時刻を過ぎていて、展示タイムまたはSTが欠損しているエントリーを含むレース。backfill_beforeinfo.py の対象。',
            av_table([['日付', 'l'], ['会場', 'l'], ['レース', 'c'], ['発走予定', 'c'], ['レースID']], $rows, true));
}

// ═══════════ shadow_eval_v3.php ═══════════════════════════════════════

function av_view_shadow_eval_v3(array $d): string {
    $out = '<p class="av-warn">v3w シャドウテスト(2026-09-13〜09-29)の評価用。v2 側(本番)の値は 2026-08-19〜09-28 が'
        . 'リーク込みのため比較には使えません。現在の監視は model_switch_status.php を使ってください。</p>';
    $t = $d['top1'];
    $out .= av_section('1着的中率(期間合計)', '', av_table([['モデル', 'l'], ['レース数'], ['1着的中率']], [
        ['v2(predictions)', av_int($t['v2']['races']), av_pct($t['v2']['hit_rate'])],
        ['v3w(predictions_v2)', av_int($t['v3']['races']), av_pct($t['v3']['hit_rate'])],
    ]));
    $rows = [];
    foreach ($d['daily'] as $date => $v) {
        $rows[] = [av_e($date), av_int($v['v2_races']), av_rate($v['v2_hits'], $v['v2_races']), av_rate($v['v3_hits'], $v['v3_races'])];
    }
    $out .= av_section('日別の1着的中率', '', av_table([['日付', 'l'], ['レース数'], ['v2的中率'], ['v3w的中率']], $rows, true));
    $rows = [];
    foreach ($d['strategy_sim_v3'] as $type => $s) {
        $p = $d['strategy_prod_v2'][$type] ?? null;
        $rows[] = [av_e($type), av_int($s['races']), av_pct($s['hit_rate']), av_pct($s['roi']), av_num($s['avg_combos'], 2),
                   $p ? av_int($p['races']) : '-', $p ? av_pct($p['hit_rate']) : '-', $p ? av_pct($p['roi']) : '-'];
    }
    $out .= av_section('4戦略', '左: v3w 順位での戦略シミュレーション(旧ロジック・均等100円)/ 右: 本番の清算実績(strategy_results)。',
        av_table([['戦略', 'l'], ['シム レース数'], ['シム 的中率'], ['シム 回収率'], ['シム 平均点数'],
                  ['本番 レース数'], ['本番 的中率'], ['本番 回収率']], $rows));
    return $out;
}

// ═══════════ export_lr_data_v3.php(stats=1) ═══════════════════════════

function av_view_export_lr_stats(array $d): string {
    $rows = [];
    $tot = 0; $mat = 0;
    foreach ($d['stats'] as $r) {
        $tot += $r['races_total']; $mat += $r['races_matched'];
        $rows[] = ['class' => $r['races_matched'] < $r['races_total'] ? 'alert' : '', 'cells' => [
            av_e($r['date']), av_e($r['venue']), av_int($r['races_total']), av_int($r['races_matched']), av_rate($r['races_matched'], $r['races_total'])]];
    }
    $rows[] = ['class' => 'total', 'cells' => ['合計', '', av_int($tot), av_int($mat), av_rate($mat, $tot)]];
    return '<p class="av-note">期間: ' . av_e($d['from']) . '〜' . av_e($d['to']) . '。stats=1 を外すと学習用CSVをダウンロードします。</p>'
        . av_section('学習用データの揃い具合(日×会場)',
            '「出力対象」= 出走表と着順(1着)がそろい学習用CSVに含められるレース。赤い行は一部のレースが出力されない日×会場。',
            av_table([['日付', 'l'], ['会場', 'l'], ['レース数'], ['出力対象'], ['出力率']], $rows, true));
}

// ═══════════ shadow_status.php(影運用・締切前オッズ。2026-12-05〜) ═══════════════

/** 影運用と本番の比較表の行(本番・影・差)。$t = ['prod'=>summary, 'shadow'=>summary] */
function av_shadow_rows(array $t, ?array $eq = null): array {
    $p = $t['prod']; $s = $t['shadow'];
    $d = function ($a, $b, int $dec = 1, string $unit = 'pt') {
        return ($a === null || $b === null) ? '-' : av_e(sprintf('%+.' . $dec . 'f', $a - $b) . $unit);
    };
    $rows = [
        ['本番 v3w', av_int($p['races']), av_pct($p['top1']), av_pct($p['hit']), av_pct($p['roi']), av_num($p['ll'], 4)],
        ['影 補正版 v3w(確率比例)', av_int($s['races']), av_pct($s['top1']), av_pct($s['hit']), av_pct($s['roi']), av_num($s['ll'], 4)],
        ['class' => 'total', 'cells' => ['差(影 − 本番)', '', $d($s['top1'], $p['top1']), $d($s['hit'], $p['hit']),
                                          $d($s['roi'], $p['roi']), $d($s['ll'], $p['ll'], 4, '')]],
    ];
    // 均等配分案(v3w_cal_a_eq)。差はこの案と同じレースの本番と比べる
    if ($eq !== null) {
        $ep = $eq['prod']; $es = $eq['shadow'];
        $rows[] = ['影 補正版 v3w(均等配分)', av_int($es['races']), av_pct($es['top1']), av_pct($es['hit']), av_pct($es['roi']), av_num($es['ll'], 4)];
        $rows[] = ['class' => 'total', 'cells' => ['差(均等配分 − 本番)', '', $d($es['top1'], $ep['top1']), $d($es['hit'], $ep['hit']),
                                                   $d($es['roi'], $ep['roi']), $d($es['ll'], $ep['ll'], 4, '')]];
    }
    return $rows;
}

const AV_SHADOW_COLS = [['モデル', 'l'], ['レース数'], ['予想1位の1着率'], ['的中特化 的中率'], ['的中特化 回収率'], ['1着確率の log loss']];

/** 戦略別(的中特化・バランス・絞り込み・一撃重視)の比較表の行。$st = shadow_summarize_strategies() の結果。一撃重視の本番は v2 */
function av_shadow_strat_rows(array $st, ?array $eq = null): array {
    $d = fn($a, $b) => ($a === null || $b === null) ? '-' : av_e(sprintf('%+.1f', $a - $b) . 'pt');
    $row = function (string $label, array $x) use ($d): array {
        $p = $x['prod']; $s = $x['shadow'];
        return array_merge([av_e($label), av_int($x['races']), av_pct($p['hit']), av_pct($s['hit']), $d($s['hit'], $p['hit']),
                   av_pct($p['roi']), av_pct($s['roi']), $d($s['roi'], $p['roi'])], av_shadow_ref_cells($p, $s));
    };
    $rows = [];
    foreach ($st as $type => $x) {
        $label = $type === SHADOW_ICHIGEKI ? $type . '(本番は v2)' : $type;
        $rows[] = $row($label, $x);
        // 均等配分案(v3w_cal_a_eq)の行を同じ戦略のすぐ下に並べる
        if ($eq !== null && isset($eq[$type])) $rows[] = $row($label . ' 均等配分', $eq[$type]);
    }
    return $rows;
}
/** 参考の列(判定には使わない): 賭け金で重みをつけた平均オッズ / 一番多く賭けた1点の割合の平均 / 的中時の平均払戻倍率 */
function av_shadow_ref_cells(array $p, array $s): array {
    $x = fn($v) => ($v === null) ? '-' : av_e(number_format((float)$v, 2) . '倍');
    return [av_num($p['avg_odds'] ?? null, 1), av_num($s['avg_odds'] ?? null, 1), av_pct($p['top_share'] ?? null), av_pct($s['top_share'] ?? null),
            $x($p['hit_mult'] ?? null), $x($s['hit_mult'] ?? null)];
}
const AV_SHADOW_REF_COLS = [['参考: 平均オッズ 本番'], ['参考: 平均オッズ 影'], ['参考: 最多の1点の割合 本番'], ['参考: 最多の1点の割合 影'],
                            ['参考: 的中時の払戻倍率 本番'], ['参考: 的中時の払戻倍率 影']];
const AV_SHADOW_REF_NOTE = '参考の列は判定には使わない。平均オッズ = 賭け金で重みをつけた買い目のオッズの平均/ 最多の1点の割合 = 1レースの賭け金のうち一番多く賭けた1点が占める割合の平均 / 的中時の払戻倍率 = 的中したレースの払戻 ÷ そのレースの賭け金の平均。';
const AV_SHADOW_STRAT_COLS = [['戦略', 'l'], ['レース数'], ['的中率 本番'], ['的中率 影'], ['的中率 差'], ['回収率 本番'], ['回収率 影'], ['回収率 差'],
                              ['参考: 平均オッズ 本番'], ['参考: 平均オッズ 影'], ['参考: 最多の1点の割合 本番'], ['参考: 最多の1点の割合 影'],
                              ['参考: 的中時の払戻倍率 本番'], ['参考: 的中時の払戻倍率 影']];

/** 切り替えの判定(shadow_judge() の1期間)の行。$ichigeki_only = 一撃重視だけの判定(2回目)に使う条件だけ */
function av_shadow_judge_rows(array $j, bool $ichigeki_only = false): array {
    $f = function ($v, int $dec, string $unit) { return $v === null ? '-' : av_e(sprintf('%+.' . $dec . 'f', $v) . $unit); };
    $ci = function ($m, int $dec, string $unit) use ($f) { return $m['lo'] === null ? '-' : $f($m['lo'], $dec, $unit) . ' 〜 ' . $f($m['hi'], $dec, $unit); };
    $ok = function ($v) { return $v === null ? '-' : ($v ? '満たす' : '満たさない'); };
    $m = $j['metrics'];
    $rows = [
        [av_e('1着確率の正確さ(log loss。小さいほど良い)'), $f($m['ll']['point'], 4, ''), $ci($m['ll'], 4, ''), av_e('差 < 0 かつ区間の上端 < 0'), $ok($j['conditions']['a'])],
        ['的中特化の的中率', $f($m['hit']['point'], 1, 'pt'), $ci($m['hit'], 1, 'pt'), av_e('差 > 0 かつ区間の下端 > 0'), $ok($j['conditions']['b'])],
    ];
    if ($ichigeki_only) $rows = [$rows[0]];
    foreach ($ichigeki_only ? [] : SHADOW_STRATEGIES as $t) {
        $x = $m['roi.' . $t];
        $pass = $j['roi_pass'][$t] ?? null;
        $rows[] = [av_e($t) . 'の回収率', $f($x['point'], 1, 'pt'), $ci($x, 1, 'pt') . '(参考)',
                   av_e('点推定 ≥ ' . sprintf('%+.1f', SHADOW_JUDGE_ROI_MIN) . 'pt'), $ok($pass)];
    }
    // 一撃重視(他の3戦略とは別の判定。本番は v2)
    $x = $m['roi.' . SHADOW_ICHIGEKI] ?? ['point' => null, 'lo' => null, 'hi' => null];
    $rows[] = [av_e('一撃重視の回収率(影 − 本番 v2)'), $f($x['point'], 1, 'pt'), $ci($x, 1, 'pt'),
               av_e('1着確率の正確さの条件を満たし、かつ点推定 ≥ ' . sprintf('%+.1f', SHADOW_JUDGE_ROI_MIN) . 'pt'), $ok($j['ichigeki_met'] ?? null)];
    return $rows;
}
const AV_SHADOW_JUDGE_COLS = [['条件', 'l'], ['差(影 − 本番)'], ['95%区間(日単位ブートストラップ)'], ['基準', 'l'], ['判定']];

function av_shadow_judge_title(array $j, bool $ichigeki_only = false): string {
    $t = (isset($j['model']) ? (SHADOW_MODEL_LABELS[$j['model']] ?? $j['model']) . ' ' : '') . $j['from'] . '〜' . $j['to'];
    if (empty($j['started'])) return $t . ': 未開始';
    $state = $j['final'] ? '期間終了' : '途中経過(判定は期間終了後)';
    $res = $j['met'] === null ? '判定できない(データ不足)' : ($j['met'] ? '全条件を満たす' : '満たさない条件あり');
    $ex = $j['days_excluded'] ? ' / 除いた日 ' . count($j['days_excluded']) . '日' : '';
    $im = $j['ichigeki_met'] ?? null;
    $ri = $im === null ? '判定できない' : ($im ? 'この案に切り替えられる' : 'v2 のまま');
    return $t . '(' . $state . '): 使った日 ' . count($j['days_used']) . '/' . $j['n_days'] . '日・' . number_format($j['races']) . 'R' . $ex
        . ' — ' . ($ichigeki_only ? '' : '3戦略: ' . $res . ' / ') . '一撃重視: ' . $ri;
}

/** 公式の払戻金で比べたときに外したレース・返還の印が未取込みの日 */
function av_shadow_payout_note(array $r): string {
    $t = '';
    if (!empty($r['excluded_no_official_payout'])) $t .= ' 公式の3連単の払戻が無く比較から外したレース: ' . (int)$r['excluded_no_official_payout'] . 'R。';
    if (!empty($r['lane_status_missing_days'])) $t .= ' 返還(欠場・F・L)の印が未取込みの日: ' . implode('・', $r['lane_status_missing_days']) . '(この日の返還は0として計算)。';
    return $t;
}

/** 案の選択の一文。$c = shadow_judge_choose() の結果 */
function av_shadow_choice_text(array $c, bool $final): string {
    $name = fn($m) => $m === null ? '本番のまま' : (SHADOW_MODEL_LABELS[$m] ?? $m) . ' に切り替え';
    return ($final ? '' : '(途中経過・参考)') . '案の選択: 3戦略 → ' . $name($c['three']) . ' / 一撃重視 → ' . $name($c['ichigeki'])
        . '(両方が条件を満たしたら回収率の点推定が高い方)';
}

/** 判定前の期間の表: 期間・集まったレース数・判定日だけ(成績・差・判定の途中経過は出さない)。$plans = admin_judge_plans() の done でないものに races・days を足したもの */
function av_shadow_pending_table(array $plans): string {
    return av_table([['判定', 'l'], ['対象の期間'], ['集まったレース'], ['判定日']], array_map(fn($p) => [
        av_e($p['title']), av_e(av_md($p['from']) . '〜' . av_md($p['to'])),
        $p['races'] === null ? '-' : av_int($p['races']) . 'R(' . av_int($p['days']) . '日分)', av_e(av_md($p['judge_on']) . ' 以降')], $plans));
}
/** 'Y-m-d' → 'n/j' */
function av_md(string $date): string { return date('n/j', strtotime($date)); }

/** 1回目の判定(12-06〜12-19)の比べた成績と判定の表。$r = admin_judge_result('first') */
function av_shadow_first_tables(array $r): string {
    $h = av_section('比べた成績(期間合計)', '本番と影の両方が締切前に作られ、結果が確定した同じレースだけで比べた。払戻は公式の払戻金(同着・返還も公式どおり)。' . av_shadow_payout_note($r['report']),
        av_table(AV_SHADOW_COLS, av_shadow_rows($r['report']['total'], $r['report_eq']['total'] ?? null)));
    if (isset($r['report']['total']['strategies'])) {
        $h .= av_section('戦略別(期間合計)', '戦略ごとに、本番と影の両方の買い目がそろったレースで比べた。' . AV_SHADOW_REF_NOTE,
            av_table(AV_SHADOW_STRAT_COLS, av_shadow_strat_rows($r['report']['total']['strategies'], $r['report_eq']['total']['strategies'] ?? null)));
    }
    return $h . av_shadow_judge_tables($r);
}

/** 期間が終わった判定(shadow_judge)の表。2つの案と、案の選択 */
function av_shadow_judge_tables(array $r, bool $ichigeki_only = false): string {
    $h = '';
    foreach ([$r['j'], $r['je']] as $j) {
        $h .= av_section('判定 ' . av_shadow_judge_title($j, $ichigeki_only), '条件は 12/5 に、結果を見る前に決めたもの。',
            empty($j['started']) ? '' : av_table(AV_SHADOW_JUDGE_COLS, av_shadow_judge_rows($j, $ichigeki_only)));
    }
    return $h . ($ichigeki_only ? '' : '<p class="av-desc"><b>' . av_e(av_shadow_choice_text($r['choice'], true)) . '</b></p>');
}

/** 日別・日別×戦略別の表(期間が終わった1回目だけ) */
function av_shadow_daily_tables(array $r, ?array $eq): string {
    $out = '';
    $rows = [];
    foreach ($r['daily'] as $date => $t) {
        $p = $t['prod']; $s = $t['shadow'];
        $rows[] = [av_e($date), av_int($p['races']), av_pct($p['top1']), av_pct($s['top1']), av_pct($p['hit']), av_pct($s['hit']),
                   av_pct($p['roi']), av_pct($s['roi']), av_num($p['ll'], 4), av_num($s['ll'], 4)];
    }
    $out .= av_section('日別', '', av_table([['日付', 'l'], ['レース数'], ['1着率 本番'], ['1着率 影'], ['的中率 本番'], ['的中率 影'],
        ['回収率 本番'], ['回収率 影'], ['log loss 本番'], ['log loss 影']], $rows, true));
    // 日別・戦略別(参考の列つき)
    $rows = [];
    foreach ($r['daily'] as $date => $t) {
        foreach ($t['strategies'] ?? [] as $type => $x) {
            if (!$x['races']) continue;
            $p = $x['prod']; $s = $x['shadow'];
            $rows[] = array_merge([av_e($date), av_e($type === SHADOW_ICHIGEKI ? $type . '(本番は v2)' : $type), av_int($x['races']),
                av_pct($p['hit']), av_pct($s['hit']), av_pct($p['roi']), av_pct($s['roi'])], av_shadow_ref_cells($p, $s));
            $y = $eq['daily'][$date]['strategies'][$type] ?? null;
            if ($y !== null && $y['races']) {
                $rows[] = array_merge([av_e($date), av_e(($type === SHADOW_ICHIGEKI ? $type . '(本番は v2)' : $type) . ' 均等配分'), av_int($y['races']),
                    av_pct($y['prod']['hit']), av_pct($y['shadow']['hit']), av_pct($y['prod']['roi']), av_pct($y['shadow']['roi'])],
                    av_shadow_ref_cells($y['prod'], $y['shadow']));
            }
        }
    }
    $out .= av_section('日別・戦略別', AV_SHADOW_REF_NOTE, av_table(array_merge([['日付', 'l'], ['戦略', 'l'], ['レース数'],
        ['的中率 本番'], ['的中率 影'], ['回収率 本番'], ['回収率 影']], AV_SHADOW_REF_COLS), $rows, true));
    return $out;
}

function av_view_shadow_status(array $d): string {
    $out = '';
    $pending = array_values(array_filter($d['plans'], fn($p) => !$p['done']));
    if ($pending) {
        $out .= av_section('これからの判定', '判定日までは、的中率・回収率・差・判定の途中経過を計算も表示もしない。', av_shadow_pending_table($pending));
    }
    foreach ($d['plans'] as $p) {
        if (!$p['done']) continue;
        $out .= av_section('結果: ' . $p['title'] . '(' . av_md($p['from']) . '〜' . av_md($p['to']) . ')', '', '<p class="av-desc"><b>' . av_e($p['text']) . '</b></p>');
        $r = $p['data'];
        $body = $p['key'] === 'first' ? av_shadow_first_tables($r) . av_shadow_daily_tables($r['report'], $r['report_eq'])
              : ($p['key'] === 'ichigeki' ? av_shadow_judge_tables($r, true) : av_view_shadow_blend($r));
        $out .= '<details class="av-more"><summary>詳しく(比べた成績と判定の表)</summary>' . $body . '</details>';
    }
    $rows = [];
    foreach ($d['odds_snapshots_daily'] as $date => $c) {
        $sv = $d['saved'][$date] ?? null;
        $rows[] = [av_e($date), av_int($c['races']), av_int($c['pred']), av_int($c['pred_with_odds']), av_int($c['last']), av_int($c['last_120']),
                   $sv ? av_int($sv['saved']) : '-', $sv ? av_int($sv['pre_deadline']) : '-', $sv ? av_int($sv['with_strategies'] ?? 0) : '-'];
    }
    $out .= av_section('保存件数(日別)', '買い目時 = 買い目を保存した時点のオッズ(うちオッズあり)/ 締切前最終 = 締切前に最後に取れたオッズ(うち120通りそろい)/ 影運用 = 影運用の予想(うち締切前に作成 / うちバランス・絞り込みも保存)。',
        av_table([['日付', 'l'], ['出走表のレース'], ['買い目時'], ['うちオッズあり'], ['締切前最終'], ['うち120通り'], ['影運用'], ['うち締切前'], ['うち3戦略']], $rows, true));

    $db = $d['db'];
    $rows = [];
    foreach ($db['tables'] as $t => $s) {
        $rows[] = [av_e($t), av_int($s['rows']), av_num($s['data_mb'], 2), av_num($s['index_mb'], 2), av_num($s['total_mb'], 2)];
    }
    $proj = '';
    foreach ($db['projection'] as $t => $p) {
        if (!is_array($p)) continue;
        $proj .= '<p class="av-desc">' . av_e($t) . ': 1行 約' . av_int($p['bytes_per_row']) . 'バイト × 1日 ' . av_num($p['rows_per_day'], 1)
            . '行 → 1日 ' . av_num($p['per_day_mb'], 2) . 'MB / 30日 ' . av_num($p['per_month_mb'], 1) . 'MB / 1年 ' . av_num($p['per_year_mb'], 1) . 'MB</p>';
    }
    $out .= av_section('DB 容量', 'DB 全体 ' . av_num($db['total_mb'], 1) . 'MB(information_schema の概算)。', $proj . av_table(
        [['テーブル', 'l'], ['行数(概算)'], ['データ MB'], ['索引 MB'], ['合計 MB']], $rows, true));
    return $out;
}
