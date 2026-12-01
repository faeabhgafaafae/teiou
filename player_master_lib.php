<?php
/**
 * 選手マスタ(players)の自動登録(2026-12-01〜、design_scrape_block_20261130.md 5章)。
 *
 * 新人選手は期別成績ファイル(fan、import_fan.php)が出るまで players に無く、entries / results の
 * 外部キー制約で出走表・成績の行が捨てられていた(1着が新人のレースは確定にならない)。
 * 出走表・成績の取込み時に、players に無い登録番号は取込みデータの氏名・級別・支部で登録してから取り込む。
 * 既存の選手は更新しない(正式な値は次の import_fan.php で上書きされる)。
 * 自動登録した選手は player_auto_registrations に記録し、API 応答にも含める(Actions のログに残る)。
 * SQL は MySQL / SQLite 共通の構文のみ(PHPUnit で SQLite を使うため)。
 */

const PLAYER_GRADES = ['A1', 'A2', 'B1', 'B2'];

/**
 * 氏名の空白を整える。全角・半角の空白の連続は全角空白1つにし、前後の空白は除く(空なら null)。
 * 成績ファイル(K)の「松　尾　　青　波」形式は download_results.py 側で「松尾　青波」に直してから送る。
 */
function pm_normalize_name(?string $name): ?string {
    if ($name === null) return null;
    $s = preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $name);
    if ($s === null || $s === '') return null;
    $s = preg_replace('/[\s\x{3000}]+/u', "\u{3000}", $s);
    return mb_substr($s, 0, 20);
}

function pm_ensure_log_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS player_auto_registrations (
        player_id  INT         NOT NULL PRIMARY KEY,
        name       VARCHAR(20) NOT NULL,
        grade      VARCHAR(3)  NULL,
        branch     VARCHAR(10) NULL,
        source     VARCHAR(20) NOT NULL,
        race_date  DATE        NULL,
        created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
}

/**
 * players に無い登録番号を登録する。
 * @param array  $players [['player_id'=>int, 'name'=>?string, 'grade'=>?string, 'branch'=>?string], ...]
 *                        同じ登録番号が複数あれば、値が入っている方を採用する
 * @param string $source  'racelist' / 'results'(記録用)
 * @return array 登録した選手 [['player_id','name','grade','branch'], ...](既存・不正な番号は含まない)
 */
function ensure_players(PDO $pdo, array $players, string $source, ?string $race_date = null): array {
    $cand = [];
    foreach ($players as $p) {
        $id = (int)($p['player_id'] ?? 0);
        if ($id <= 0) continue;
        $grade  = in_array($p['grade'] ?? null, PLAYER_GRADES, true) ? $p['grade'] : null;
        $branch = isset($p['branch']) && trim((string)$p['branch']) !== '' ? mb_substr(trim((string)$p['branch']), 0, 10) : null;
        $name   = isset($p['name']) ? pm_normalize_name((string)$p['name']) : null;
        $prev   = $cand[$id] ?? ['name' => null, 'grade' => null, 'branch' => null];
        $cand[$id] = [
            'name'   => $prev['name']   ?? $name,
            'grade'  => $prev['grade']  ?? $grade,
            'branch' => $prev['branch'] ?? $branch,
        ];
    }
    if (!$cand) return [];

    $ids = array_keys($cand);
    $st  = $pdo->prepare('SELECT id FROM players WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $exists = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));

    // 自動登録済みの選手は、空いている級別・支部を埋める(成績ファイル → 出走表の順に入った場合、
    // 成績ファイルには級別・支部が無いため)。期別成績(import_fan.php)で登録された選手は変えない
    $fill = array_filter(array_intersect_key($cand, $exists), fn($p) => $p['grade'] !== null || $p['branch'] !== null);
    if ($fill) {
        try {
            $fids = array_keys($fill);
            $st = $pdo->prepare('SELECT player_id FROM player_auto_registrations WHERE player_id IN ('
                                . implode(',', array_fill(0, count($fids), '?')) . ')');
            $st->execute($fids);
            $up = $pdo->prepare('UPDATE players SET grade = COALESCE(grade, ?), branch = COALESCE(branch, ?) WHERE id = ?');
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $up->execute([$fill[(int)$id]['grade'], $fill[(int)$id]['branch'], (int)$id]);
            }
        } catch (PDOException $e) {
            // 記録テーブルがまだ無い(自動登録が一度も無い)など
        }
    }

    $missing = array_diff_key($cand, $exists);
    if (!$missing) return [];

    pm_ensure_log_table($pdo);
    $ins = $pdo->prepare('INSERT INTO players (id, name, branch, grade) VALUES (?, ?, ?, ?)');
    $log = $pdo->prepare('INSERT INTO player_auto_registrations (player_id, name, grade, branch, source, race_date)
                          VALUES (?, ?, ?, ?, ?, ?)');
    $registered = [];
    foreach ($missing as $id => $p) {
        // players.name は NOT NULL。取れなければ登録番号で仮登録(import_fan.php で正式な氏名になる)
        $name = $p['name'] ?? ('登番' . $id);
        try {
            $ins->execute([$id, $name, $p['branch'], $p['grade']]);
        } catch (PDOException $e) {
            continue;   // 同時に別の取込みが登録した(重複)など。後続の行の取込みに任せる
        }
        try {
            $log->execute([$id, $name, $p['grade'], $p['branch'], $source, $race_date]);
        } catch (PDOException $e) {
            // 記録の失敗で取込みは止めない
        }
        error_log("[player_autoreg] {$source} {$race_date} 選手マスタに自動登録: {$id} {$name} {$p['grade']} {$p['branch']}");
        $registered[] = ['player_id' => $id, 'name' => $name, 'grade' => $p['grade'], 'branch' => $p['branch']];
    }
    return $registered;
}

/** API 応答のメッセージ用「5493(松尾　青波 B2 福岡)、…」 */
function pm_registered_text(array $registered): string {
    return implode('、', array_map(fn($p) => $p['player_id'] . '(' . trim($p['name'] . ' ' . ($p['grade'] ?? '') . ' ' . ($p['branch'] ?? '')) . ')', $registered));
}
