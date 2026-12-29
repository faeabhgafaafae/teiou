<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/day_completeness_lib.php';

/**
 * 日ごとのデータのそろい具合(day_completeness_lib.php。2026-12-06〜)。
 * 成績ファイルの公式のレース一覧(結果あり・3連単不成立・中止)と、DB のレース・成績・3連単の払戻を比べる。
 */
final class DayCompletenessTest extends TestCase
{
    private PDO $pdo;
    private int $rid = 0;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER)');
        $this->pdo->exec('CREATE TABLE results (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, lane INTEGER, actual_rank INTEGER)');
        $this->pdo->exec('CREATE TABLE race_payouts (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, bet_type TEXT, combo TEXT, amount INTEGER)');
        $this->pdo->exec('CREATE TABLE race_lane_status (race_id INTEGER, lane INTEGER, player_id INTEGER, code TEXT)');
    }

    /** レースを1件入れる。$res / $pay / $mark で成績・3連単の払戻・艇の印の有無 */
    private function race(string $date, string $venue, int $no, bool $res = true, bool $pay = true, bool $mark = false): void
    {
        $id = ++$this->rid;
        $this->pdo->prepare('INSERT INTO races (id, date, venue, race_no) VALUES (?, ?, ?, ?)')->execute([$id, $date, $venue, $no]);
        if ($res) $this->pdo->prepare('INSERT INTO results (race_id, lane, actual_rank) VALUES (?, 1, 1)')->execute([$id]);
        if ($pay) $this->pdo->prepare("INSERT INTO race_payouts (race_id, bet_type, combo, amount) VALUES (?, '3連単', '1-2-3', 1000)")->execute([$id]);
        if ($mark) $this->pdo->prepare("INSERT INTO race_lane_status (race_id, lane, code) VALUES (?, 1, 'F')")->execute([$id]);
    }

    private function official(string $date, array $rows): void
    {
        $races = array_map(fn($r) => ['venue' => $r[0], 'race_no' => $r[1], 'status' => $r[2]], $rows);
        dc_save_official($this->pdo, $date, $races, "$date 22:00:00");
    }

    public function test_complete_day_with_cancel_and_void(): void
    {
        $this->race('2026-12-01', '戸田', 1);
        $this->race('2026-12-01', '戸田', 2, false, false, true);   // 全艇 F などで不成立: 印だけ
        $this->race('2026-12-01', '戸田', 3, false, false);         // 中止
        $this->official('2026-12-01', [['戸田', 1, 'ok'], ['戸田', 2, 'void'], ['戸田', 3, 'cancelled']]);
        $d = dc_days($this->pdo, '2026-12-01', '2026-12-01', '2026-12-07')[0];
        $this->assertSame('ok', $d['status'], implode(' / ', $d['gaps']));
        $this->assertSame([3, 1, 1, 2], [$d['races'], $d['with_results'], $d['with_payouts'], $d['cancelled_or_void']]);
        $this->assertSame(['races' => 3, 'ok' => 1, 'void' => 1, 'cancelled' => 1], $d['official']);
    }

    public function test_gaps_are_reported(): void
    {
        $this->race('2026-12-02', '戸田', 1, false, false);   // 成績も払戻も無い
        $this->race('2026-12-02', '戸田', 2, true, false);    // 払戻が無い
        $this->race('2026-12-02', '桐生', 1);                 // 公式の一覧に無いのに成績がある(場の取り違えなど)
        $this->official('2026-12-02', [['戸田', 1, 'ok'], ['戸田', 2, 'ok'], ['戸田', 3, 'ok'], ['戸田', 4, 'cancelled']]);
        $d = dc_days($this->pdo, '2026-12-02', '2026-12-02', '2026-12-07')[0];
        $this->assertSame('gap', $d['status']);
        $this->assertSame(['DB にレースが無い 1R', '成績が無い 1R', '3連単の払戻が無い 2R', '公式の一覧に無いレースに成績がある 1R'], $d['gaps']);
        $this->assertSame(['戸田 3R'], $d['missing']['no_race']);
        $this->assertSame(['戸田 1R'], $d['missing']['no_result']);
        $this->assertSame(['戸田 1R', '戸田 2R'], $d['missing']['no_payout']);
        $this->assertSame(['桐生 1R'], $d['missing']['not_official']);
    }

    /** 成績ファイルで結果が未登録の場: DB にもレースが無ければ開催中止とみて注記だけ(7/30〜8/1 の津)、成績の無いレースがあれば欠け */
    public function test_venue_without_results_in_file(): void
    {
        $this->race('2026-12-05', '戸田', 1);
        $this->race('2026-12-05', '桐生', 1, false, false);
        $this->race('2026-12-05', '桐生', 2);
        dc_save_official($this->pdo, '2026-12-05', [['venue' => '戸田', 'race_no' => 1, 'status' => 'ok']], '2026-12-05 22:00:00', ['津', '桐生']);
        $d = dc_days($this->pdo, '2026-12-05', '2026-12-05', '2026-12-07')[0];
        $this->assertSame(['成績ファイルに結果が未登録の場: 桐生(DB のレース 2R のうち成績なし 1R)'], $d['gaps'], '桐生のレースは「公式の一覧に無い」に数えない');
        $this->assertSame(['成績ファイルに結果が未登録の場: 津(DB のレース 0R・成績なし 0R。開催中止など)'], $d['notes']);

        dc_save_official($this->pdo, '2026-12-05', [['venue' => '戸田', 'race_no' => 1, 'status' => 'ok']], '2026-12-05 22:00:00', ['津']);
        $d = dc_days($this->pdo, '2026-12-05', '2026-12-05', '2026-12-07')[0];
        $this->assertSame('gap', $d['status'], '桐生は一覧にも未登録にも無いのに成績がある');
        dc_save_official($this->pdo, '2026-12-05', [['venue' => '戸田', 'race_no' => 1, 'status' => 'ok'], ['venue' => '桐生', 'race_no' => 1, 'status' => 'cancelled'],
                                                     ['venue' => '桐生', 'race_no' => 2, 'status' => 'ok']], '2026-12-05 22:00:00', ['津']);
        $d = dc_days($this->pdo, '2026-12-05', '2026-12-05', '2026-12-07')[0];
        $this->assertSame('ok', $d['status'], '開催中止の場・中止のレースだけでは欠けにしない');
    }

    /** 成績ファイルの確認で取込みを止めた場は、理由つきで欠けとして出す(ヘルスチェックの警告)。その場のレースは「公式の一覧に無い」に数えない */
    public function test_stopped_venue_is_a_gap(): void
    {
        $this->race('2026-12-05', '戸田', 1);
        $this->race('2026-12-05', '桐生', 1);
        dc_save_official($this->pdo, '2026-12-05', [['venue' => '戸田', 'race_no' => 1, 'status' => 'ok']], '2026-12-05 22:00:00', [],
                         ['桐生' => '見出しの日付が対象日と違う', '' => 'ファイルが最後までそろっていない']);
        $d = dc_days($this->pdo, '2026-12-05', '2026-12-05', '2026-12-07')[0];
        $this->assertSame('gap', $d['status']);
        $this->assertSame(['成績ファイルの確認で取込みを止めた場: 桐生(見出しの日付が対象日と違う)',
                           '成績ファイル全体の問題(ファイルが最後までそろっていない)'], $d['gaps']);
    }

    public function test_day_without_official_list_is_a_gap_and_today_is_pending(): void
    {
        $this->race('2026-12-03', '戸田', 1);
        $this->race('2026-12-03', '戸田', 2, false, false);
        $this->race('2026-12-07', '戸田', 1, false, false);
        $days = dc_days($this->pdo, '2026-12-01', '2026-12-07', '2026-12-07');
        $this->assertSame(['2026-12-07', '2026-12-03'], array_column($days, 'date'), '新しい日が先・開催の記録が無い日は出さない');
        $this->assertSame('pending', $days[0]['status']);
        $this->assertSame('gap', $days[1]['status']);
        $this->assertSame(['公式のレース一覧が未取込み(成績ファイルの取込み待ち・失敗)', '成績が無い 1R(中止を含む可能性あり)'], $days[1]['gaps']);
    }

    public function test_save_replaces_the_day_and_rejects_bad_rows(): void
    {
        $this->official('2026-12-04', [['戸田', 1, 'ok'], ['戸田', 2, 'ok']]);
        $this->official('2026-12-04', [['戸田', 1, 'cancelled']]);
        $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM official_race_status WHERE date = '2026-12-04'")->fetchColumn());
        foreach ([[['戸田', 13, 'ok']], [['戸田', 1, 'done']], [['', 1, 'ok']], [['戸田', 1, 'ok'], ['戸田', 1, 'ok']], []] as $bad) {
            try {
                $this->official('2026-12-04', $bad);
                $this->fail('不正な行は断る');
            } catch (InvalidArgumentException $e) {
                $this->assertSame(1, (int)$this->pdo->query("SELECT COUNT(*) FROM official_race_status WHERE date = '2026-12-04'")->fetchColumn(), '何も書かない');
            }
        }
    }

    public function test_endpoints_guard_and_wiring(): void
    {
        $src = fn($f) => str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $f));
        $dc = $src('data_completeness.php');
        $this->assertLessThan(strpos($dc, 'get_db()'), strpos($dc, "require_admin_or_api_key(\$_GET['api_key'] ?? '')"), '管理者かキーが先');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER)\b/', $dc, '読み取り専用');
        $this->assertStringContainsString("training_exclusion_sql('r.date')", $dc, '夜の CSV と同じレースで数える');

        foreach (['predictions', 'predictions_v2', 'strategies', 'strategy_results', 'shadow_predictions'] as $t) {
            $this->assertStringContainsString("'$t'", $dc, "欠損日に $t の行が無いことを確かめられる");
        }
        require_once dirname(__DIR__) . '/data_quality.php';
        $this->assertSame('gap', data_quality_issue_on('2026-08-08')['type'] ?? null, '8/8 は既知の欠損日(全日の検査で判明)');

        $so = $src('save_official_status.php');
        $this->assertLessThan(strpos($so, 'teiou_pdo('), strpos($so, "(\$in['api_key'] ?? '') !== API_KEY"), 'キーが先');

        $this->assertStringContainsString("'completeness' => dc_days(\$pdo, \$date, \$date, substr(\$now, 0, 10))[0] ?? null", $src('health_check.php'));
        $hc = $src('healthcheck.py');
        $this->assertStringContainsString("handle(date, 'completeness', problem, 'results', date, prev.get((date, 'completeness')), now)", $hc);
        $this->assertStringContainsString('if (job, target_date) in DISPATCHED:', $hc, '同じ再実行を1回の実行で2回起動しない');

        $admin = $src('admin.php');
        $this->assertStringContainsString("return dc_days(\$pdo, ADMIN_DATA_FROM, \$today, \$today);", $src('admin_status_lib.php'));
        $this->assertStringContainsString('日ごとのデータのそろい具合', $admin);

        foreach (array_merge(glob(dirname(__DIR__) . '/*.php'), glob(dirname(__DIR__) . '/*.html'), glob(dirname(__DIR__) . '/*.js')) as $f) {
            $this->assertDoesNotMatchRegularExpression('/((href|action|src)=\S*|fetch\(\s*.)(data_completeness|save_official_status)/', file_get_contents($f), basename($f));
        }
    }

    public function test_download_and_nightly_csv_checks_are_wired(): void
    {
        $src = fn($f) => str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/' . $f));
        $dl = $src('download_results.py');
        $this->assertStringContainsString('problems = rfc.check_day(', $dl);
        $this->assertStringContainsString("if res.content[2:5] != b'-lh':", $dl, 'LZH でない応答は止める');
        $drop = strpos($dl, 'records, payouts, statuses, official = drop_stopped_venues(records, payouts, statuses, official, problems)');
        $this->assertNotFalse($drop, '問題のある場の行だけ除いて、ほかの場は送る');
        $this->assertLessThan(strpos($dl, 'if args.download_only:'), $drop, '送る前に除く');
        $this->assertStringContainsString("'stopped_venues': official.get('stopped') or {},", $dl, '止めた場はサーバーに記録(ヘルスチェックの警告)');

        $yml = $src('.github/workflows/boatrace.yml');
        $this->assertStringContainsString('python check_export_csv.py "$TARGET" data "$ST"', $yml);
        $this->assertSame(2, substr_count($yml, "-w '%{http_code}'"), 'HTTP ステータスを記録する');
        $this->assertStringNotContainsString('curl -s --max-time 170 -o "data/', $yml);

        foreach (['tests.yml', 'deploy.yml'] as $w) {
            $this->assertStringContainsString('python -m unittest discover -s tests/py', $src(".github/workflows/$w"), "$w で Python のテストも実行");
        }
    }
}
