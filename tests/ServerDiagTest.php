<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../error_capture.php';
require_once __DIR__ . '/../server_diag_lib.php';

/**
 * サーバーの 500 の調べ(2026-12-15〜。docs/server_500_20261215.md)
 *  - error_capture.php: 5xx と PHP の致命的なエラーを logs/ に1行ずつ残す(クエリの api_key は残さない)
 *  - server_diag.php: 読み取りだけの窓口(API キー)
 */
final class ServerDiagTest extends TestCase
{
    private static function src(string $f): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $f));
    }

    public function testCaptureOnlyServerErrorsAndFatals(): void
    {
        $now = '2026-12-15 14:45:20';
        $this->assertNull(teiou_capture_line(200, null, '/live_results.php', 'POST', microtime(true), null, $now));
        $this->assertNull(teiou_capture_line(404, null, '/x.php', 'GET', microtime(true), null, $now));
        $line = teiou_capture_line(500, null, '/get_pending_races.php?api_key=SECRET&date=2026-12-15&all=1', 'GET',
            microtime(true) - 2.5, 'PDOException(1203): too many connections @get_pending_races.php:20', $now);
        $j = json_decode($line, true);
        $this->assertSame(['2026-12-15 14:45:20', '/get_pending_races.php', 500], [$j['at'], $j['path'], $j['code']]);
        $this->assertStringNotContainsString('SECRET', $line, 'クエリ(api_key)は残さない');
        $this->assertSame('PDOException(1203): too many connections @get_pending_races.php:20', $j['note']);
        $this->assertGreaterThanOrEqual(2.4, $j['sec']);
        // 致命的なエラー(メモリ・実行時間の上限)は状態が 200 のままでも残す
        $fatal = ['type' => E_ERROR, 'message' => 'Allowed memory size of 134217728 bytes exhausted', 'file' => '/home/x/api_predict.php', 'line' => 210];
        $j = json_decode(teiou_capture_line(200, $fatal, '/api_predict.php', 'GET', microtime(true), null, $now), true);
        $this->assertSame('Allowed memory size of 134217728 bytes exhausted @api_predict.php:210', $j['fatal']);
        $this->assertNull(teiou_capture_line(200, ['type' => E_WARNING, 'message' => 'w', 'file' => 'f', 'line' => 1], '/a', 'GET', microtime(true), null, $now));
    }

    public function testNoteKeepsTheCaughtException(): void
    {
        teiou_note_error(new PDOException('SQLSTATE[HY000] [2002] Connection refused', 2002));
        $this->assertStringStartsWith('PDOException(2002): SQLSTATE[HY000] [2002] Connection refused @ServerDiagTest.php:', $GLOBALS['TEIOU_ERROR_NOTE']);
        $GLOBALS['TEIOU_ERROR_NOTE'] = null;
    }

    public function testEvery500InACatchLeavesANote(): void
    {
        $root = dirname(__DIR__);
        $n = 0;
        foreach (glob($root . '/*.php') as $f) {
            $lines = explode("\n", str_replace("\r\n", "\n", file_get_contents($f)));
            foreach ($lines as $i => $l) {
                if (trim($l) !== 'http_response_code(500);') continue;
                $catch = false;
                for ($b = 1; $b <= 3 && $i - $b >= 0; $b++) {
                    if (preg_match('/catch \(([\w\\\\| ]+?)\s+\$(\w+)\)/', $lines[$i - $b], $m)) { $catch = $m[2]; break; }
                }
                if (!$catch) continue;
                $n++;
                $this->assertSame("if (function_exists('teiou_note_error')) teiou_note_error(\${$catch});", trim($lines[$i + 1]),
                    basename($f) . ':' . ($i + 1) . ' の 500 で例外の中身を残す');
            }
        }
        $this->assertGreaterThanOrEqual(24, $n);
    }

    public function testDeployLoadsTheCaptureAndLogsAreNotPublic(): void
    {
        $dep = self::src('.github/workflows/deploy.yml');
        $this->assertStringContainsString("\"<?php require_once __DIR__ . '/error_capture.php';\" >> config.php", $dep);
        $this->assertStringContainsString("\"require_once __DIR__ . '/error_capture.php';\" >> config.php", $dep);
        $this->assertStringContainsString('php -l config.php', $dep, '壊れた config.php は上げない');
        $this->assertStringContainsString('!defined("TEIOU_ERROR_CAPTURE")', $dep);
        $this->assertLessThan(strpos($dep, 'uses: SamKirkland/FTP-Deploy-Action'), strpos($dep, 'php -l config.php'));
        $this->assertStringContainsString('RewriteRule ^logs(/|$) - [F,L]', self::src('.htaccess'));
        $diag = self::src('server_diag.php');
        $this->assertStringContainsString("(\$in['api_key'] ?? '') !== API_KEY", $diag);
        $this->assertStringContainsString("file_get_contents('php://input')", $diag, 'API キーは本文で受け取る');
        $this->assertStringContainsString("'db_retry' => diag_tail(__DIR__ . '/logs/db_retry.log', \$n)", $diag, '繋ぎ直しの記録も読める');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|ALTER|DROP|TRUNCATE|REPLACE)\b/', self::src('server_diag_lib.php'), '読み取りだけ');
    }

    public function testRacesShowWhenEachPredictionWasFirstSaved(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INT, scheduled_time TEXT)');
        $pdo->exec('CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INT, strategy_type TEXT, created_at TEXT, updated_at TEXT)');
        $pdo->exec('CREATE TABLE predictions (race_id INT, player_id INT, created_at TEXT)');
        $pdo->exec('CREATE TABLE predictions_v2 (race_id INT, player_id INT, created_at TEXT)');
        $pdo->exec('CREATE TABLE shadow_predictions (race_id INT, model TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE results (race_id INT, lane INT, actual_rank INT)');
        $pdo->exec("INSERT INTO races VALUES (1, '2026-12-15', '徳山', 4, '11:02'), (2, '2026-12-15', '徳山', 5, '11:30'), (3, '2026-12-14', '津', 1, '10:00')");
        $pdo->exec("INSERT INTO strategies (race_id, strategy_type, created_at) VALUES (1, '的中特化', '2026-12-15 10:50:00'), (1, 'バランス', '2026-12-15 10:40:00')");
        $pdo->exec("INSERT INTO predictions VALUES (1, 10, '2026-12-15 10:40:00')");
        $pdo->exec("INSERT INTO shadow_predictions VALUES (1, 'v3w_cal_a', '2026-12-15 10:40:01'), (2, 'v3w_cal_a_eq', '2026-12-15 11:20:00')");
        $pdo->exec("INSERT INTO results VALUES (1, 3, 1)");
        $r = diag_races($pdo, '2026-12-15');
        $this->assertCount(2, $r);
        $this->assertSame(['徳山', 4, '11:02', '2026-12-15 10:40:00', '2026-12-15 10:40:00', null, '2026-12-15 10:40:01', null, true],
            [$r[0]['venue'], $r[0]['race_no'], $r[0]['deadline'], $r[0]['strategy'], $r[0]['pred'], $r[0]['pred_v2'], $r[0]['shadow'], $r[0]['shadow_eq'], $r[0]['settled']]);
        $this->assertSame([null, '2026-12-15 11:20:00', false], [$r[1]['strategy'], $r[1]['shadow_eq'], $r[1]['settled']]);
    }

    public function testTail(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'diag');
        file_put_contents($f, "a\nb\nc\n");
        $this->assertSame(['b', 'c'], diag_tail($f, 2));
        $this->assertSame([], diag_tail($f . '.none', 2));
        unlink($f);
    }
}
