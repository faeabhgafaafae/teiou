<?php
/**
 * AI解説の文の確認(2026-12-29〜)。1号艇以外の選手を「インコース」と書いた文を出さない(gemini_explain.php)。
 *
 * 12/29 多摩川11R で、5号艇の選手を「インコースで」と書いた解説が出た。プロンプトでの指示だけでは防げないため、
 * 生成した文と保存済みの文を、出す前に必ずここで確かめる。
 * 迷う文(だれのことか分からない・1号艇とほかの艇が同じ節に出る)は、誤りの側に倒す。
 */

/** 「インコース」「イン」(イン逃げ・インから など)。「ライン」「ポイント」などの一部は含めない */
const EXPLAIN_IN_COURSE_RE = '/(?<![ァ-ヶー])イン(?:コース|サイド)?(?![ァ-ヶー])/u';

function explain_norm(string $s): string {
    return preg_replace('/[\s　]+/u', '', mb_convert_kana($s, 'n', 'UTF-8')) ?? $s;
}

/**
 * 節に出てくる艇の枠番(「5号艇」・選手の氏名・姓)。同じ姓が複数いれば全員。
 * @param array $names 枠番 => 選手名(姓と名の間の空白はあってよい。空白があれば姓だけでも見つける)
 */
function explain_lanes_in(string $text, array $names): array {
    $lanes = [];
    if (preg_match_all('/([1-6])(?:号艇|枠|コース)/u', $text, $m)) foreach ($m[1] as $n) $lanes[(int)$n] = true;
    $fulls = [];
    foreach ($names as $lane => $name) {
        $full = explain_norm($name);
        if ($full !== '' && mb_strpos($text, $full) !== false) { $lanes[(int)$lane] = true; $fulls[] = $full; }
    }
    $rest = str_replace($fulls, '', $text);   // 氏名で見つかった分は、姓だけの照合に使わない
    foreach ($names as $lane => $name) {
        $p = preg_split('/[\s　]+/u', trim($name));
        if (count($p) > 1 && $p[0] !== '' && mb_strpos($rest, $p[0]) !== false) $lanes[(int)$lane] = true;
    }
    return array_keys($lanes);
}

/**
 * 文を1つずつ確かめる。
 * @param int|null $subject その解説の選手の枠番(選手別の解説)。全体の解説は null
 * @return array ['ok' => 誤りが無いか, 'text' => 誤った文を除いた残り]
 */
function explain_guard(string $text, array $names, ?int $subject = null): array {
    $keep = []; $ok = true;
    $prev = $subject !== null ? [$subject] : [];
    foreach (preg_split('/(?<=[。！？!?\n])/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $sentence) {
        $bad = false;
        foreach (preg_split('/[、,，]/u', explain_norm($sentence)) as $clause) {
            $lanes = explain_lanes_in($clause, $names);
            // 「インコースの山田選手」のように、すぐ後ろで1号艇を指しているものは正しい
            $rest = $clause;
            foreach (array_filter(['1号艇', explain_norm($names[1] ?? ''), preg_split('/[\s　]+/u', trim($names[1] ?? ''))[0]]) as $n) {
                $same = 0;   // 1号艇と同じ姓の選手がほかにいれば、姓だけでは決められない
                foreach ($names as $nm) if (mb_strpos(explain_norm($nm), $n) === 0) $same++;
                if ($n === '1号艇' || $same === 1) $rest = preg_replace('/イン(?:コース|サイド)?の' . preg_quote($n, '/') . '/u', '', $rest);
            }
            if (preg_match(EXPLAIN_IN_COURSE_RE, $rest) && ($lanes ?: $prev) !== [1]) $bad = true;
            if ($lanes) $prev = $lanes;
        }
        if ($bad) $ok = false; else $keep[] = $sentence;
    }
    return ['ok' => $ok, 'text' => trim(implode('', $keep))];
}

/** 選手別の解説 [['player_id','explanation'], ...] を確かめる。誤った文は除く */
function explain_guard_personals(array $personals, array $names, array $lane_by_player): array {
    $ok = true;
    foreach ($personals as $i => $p) {
        if (!is_array($p)) continue;
        $g = explain_guard((string)($p['explanation'] ?? ''), $names, $lane_by_player[(int)($p['player_id'] ?? 0)] ?? null);
        if (!$g['ok']) $ok = false;
        $personals[$i]['explanation'] = $g['text'];
    }
    return ['ok' => $ok, 'personals' => $personals];
}

/** 誤った文を除いて何も残らなかったときの文(データから作る。推測は書かない) */
function explain_fallback(int $lane, string $name, int $rank): string {
    return $lane . '号艇の' . explain_norm($name) . '選手は予測' . $rank . '位です。';
}
