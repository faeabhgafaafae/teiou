<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/shadow_cal_lib.php';
require_once dirname(__DIR__) . '/data_quality.php';

/**
 * 買い目を最後に作り直した時刻(2026-12-29〜。strategies.updated_at)と、締切を過ぎたら作り直さないこと。
 *  1. 本番: 作るたびに updated_at が今の時刻になり、created_at は最初に作った時刻のまま
 *  2. 本番: 締切の時刻ちょうど・過ぎたあとは作り直さない(買い目も updated_at も変わらない)。結果が入ったあとも同じ
 *  3. 影運用(shadow_persist): 同じく締切の時刻ちょうど以降は上書きしない
 *  4. 成績の「締切前」(pre_deadline_sql・strategy_counted)は、LAST_BUILT_FROM 以降のレースでは最後に作り直した時刻で判定する
 * DB は SQLite インメモリ(tests/support/MysqlCompatPdo.php)。
 */
final class RebuildTimeTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)',
            'CREATE TABLE results (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, lane INTEGER, player_id INTEGER,
                actual_rank INTEGER, UNIQUE (race_id, lane))',
            'CREATE TABLE entries (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, lane INTEGER, player_id INTEGER)',
            'CREATE TABLE predictions (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, player_id INTEGER,
                predicted_rank INTEGER, score_total REAL, score_ability REAL, score_course REAL, score_today REAL,
                score_weather REAL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (race_id, player_id))',
            'CREATE TABLE strategies (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, strategy_type TEXT,
                combinations TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (race_id, strategy_type))',
            'CREATE TABLE strategy_results (id INTEGER PRIMARY KEY AUTOINCREMENT, strategy_id INTEGER, race_id INTEGER)',
            'CREATE TABLE odds_3t (race_id INTEGER, combo TEXT, odds REAL)',
        ] as $ddl) {
            $this->pdo->exec($ddl);
        }
    }

    private function addRace(int $id, string $date, string $hhmm, array $p): void
    {
        $this->pdo->prepare('INSERT INTO races (id, date, venue, race_no, scheduled_time) VALUES (?, ?, ?, 1, ?)')
            ->execute([$id, $date, '戸田', $hhmm]);
        $scores = [];
        $rank = 1;
        arsort($p);
        foreach ($p as $lane => $v) {
            $this->pdo->prepare('INSERT INTO entries (race_id, lane, player_id) VALUES (?, ?, ?)')->execute([$id, $lane, 5000 + $lane]);
            $scores[] = ['player_id' => 5000 + $lane, 'predicted_rank' => $rank++, 'score_total' => $v * 100,
                         'score_ability' => 10.0, 'score_course' => 10.0, 'score_today' => 10.0, 'score_weather' => 2.0];
        }
        persist_predictions($this->pdo, $id, $scores);
    }

    private function setScores(int $id, array $p): void
    {
        arsort($p);
        $rank = 1;
        foreach ($p as $lane => $v) {
            $this->pdo->prepare('UPDATE predictions SET predicted_rank = ?, score_total = ? WHERE race_id = ? AND player_id = ?')
                ->execute([$rank++, $v * 100, $id, 5000 + $lane]);
        }
    }

    private function rows(int $id): array
    {
        $st = $this->pdo->prepare('SELECT strategy_type, combinations, created_at, updated_at FROM strategies WHERE race_id = ? ORDER BY strategy_type');
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private const P1 = [1 => 0.40, 2 => 0.20, 3 => 0.15, 4 => 0.12, 5 => 0.08, 6 => 0.05];
    private const P2 = [4 => 0.40, 5 => 0.20, 6 => 0.15, 1 => 0.12, 2 => 0.08, 3 => 0.05];

    public function test_rebuild_updates_updated_at_and_keeps_created_at(): void
    {
        $this->addRace(1, '2026-12-29', '10:00', self::P1);
        $this->assertNotEmpty(generate_and_save_strategies($this->pdo, 1, [], '2026-12-29 09:00:00'));
        $first = $this->rows(1);
        $this->assertCount(4, $first);
        foreach ($first as $r) $this->assertSame('2026-12-29 09:00:00', $r['updated_at']);

        $this->setScores(1, self::P2);
        $this->assertNotEmpty(generate_and_save_strategies($this->pdo, 1, [], '2026-12-29 09:59:59'));
        $second = $this->rows(1);
        foreach ($second as $i => $r) {
            $this->assertSame('2026-12-29 09:59:59', $r['updated_at'], '作り直すたびに最後の時刻になる');
            $this->assertSame($first[$i]['created_at'], $r['created_at'], 'created_at は最初に作った時刻のまま');
        }
        $this->assertNotSame(array_column($first, 'combinations'), array_column($second, 'combinations'));
    }

    public function test_no_rebuild_at_or_after_deadline(): void
    {
        $this->addRace(1, '2026-12-29', '10:00', self::P1);
        generate_and_save_strategies($this->pdo, 1, [], '2026-12-29 09:50:00');
        $before = $this->rows(1);

        $this->setScores(1, self::P2);
        foreach (['2026-12-29 10:00:00', '2026-12-29 10:00:01', '2026-12-29 23:00:00'] as $now) {
            $this->assertSame([], generate_and_save_strategies($this->pdo, 1, [], $now), "$now は締切ちょうど・締切後");
            $this->assertSame($before, $this->rows(1), "$now: 買い目も作り直した時刻も変わらない");
        }
        // 結果が入ったあとも作り直さない
        $this->pdo->exec('INSERT INTO results (race_id, lane, player_id, actual_rank) VALUES (1, 1, 5001, 1)');
        $this->assertSame([], generate_and_save_strategies($this->pdo, 1, [], '2026-12-29 09:00:00'));
        $this->assertSame($before, $this->rows(1));
    }

    public function test_first_build_after_deadline_is_saved_but_not_counted(): void
    {
        // 締切前に1度も作れなかったレースは、締切後に作る(画面の表示用)が、成績には入らない
        $this->addRace(1, '2026-12-29', '10:00', self::P1);
        $this->assertNotEmpty(generate_and_save_strategies($this->pdo, 1, [], '2026-12-29 10:05:00'));
        $r = $this->rows(1)[0];
        $this->assertSame('2026-12-29 10:05:00', $r['updated_at']);
        $this->assertFalse(strategy_counted($r['created_at'], '2026-12-29', '10:00', $r['updated_at']));
    }

    public function test_shadow_is_not_overwritten_at_or_after_deadline(): void
    {
        $this->addRace(1, '2026-12-29', '10:00', self::P1);
        $v3 = [];
        foreach (self::P1 as $lane => $p) $v3[5000 + $lane] = ['lane' => $lane, 'probability' => $p];
        $sh = shadow_cal_build($v3, [], '2026-12-29');
        $this->assertTrue(shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-29 09:30:00'));
        $this->assertTrue(shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, '2026-12-29 09:59:59'));
        foreach (['2026-12-29 10:00:00', '2026-12-29 10:30:00'] as $now) {
            $this->assertFalse(shadow_persist($this->pdo, 1, $sh, SHADOW_CAL_MODEL, $now), $now);
        }
        $row = $this->pdo->query('SELECT created_at, updated_at FROM shadow_predictions')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['created_at' => '2026-12-29 09:30:00', 'updated_at' => '2026-12-29 09:59:59'], $row);
    }
}
