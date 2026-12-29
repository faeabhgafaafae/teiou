<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../health_lib.php';

/**
 * 毎時ヘルスチェック・バッチ起動・表記統一(design_site_audit_20261105.md #1, #2, #21, #23):
 *  1. health_lib.php: 締切前生成の判定と理由の分類、1日の集計、チェック結果の記録
 *  2. 静的: boatrace.yml の job 指定起動・二重起動対策、healthcheck、送信の再試行
 *  3. 静的: 「回収率」の表記統一、戦略説明のレース日対応
 */
final class HealthCheckTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    private function db(bool $compat = false): PDO
    {
        $pdo = $compat ? new MysqlCompatPdo('sqlite::memory:') : new PDO('sqlite::memory:');   // compat: odds_snapshots の ON DUPLICATE
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)',
            'CREATE TABLE entries (race_id INTEGER, lane INTEGER, created_at TEXT)',
            'CREATE TABLE odds_3t (race_id INTEGER, combo TEXT, odds REAL)',
            'CREATE TABLE strategies (id INTEGER PRIMARY KEY, race_id INTEGER, strategy_type TEXT, combinations TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE results (race_id INTEGER, lane INTEGER, actual_rank INTEGER)',
        ] as $sql) {
            $pdo->exec($sql);
        }
        return $pdo;
    }

    private function race(PDO $pdo, int $id, string $time, ?string $entryAt, ?string $stratAt, bool $settled = false,
                          ?string $venue = '桐生', array $balance = ['1-2-3'], array $odds = []): void
    {
        $pdo->prepare('INSERT INTO races VALUES (?, ?, ?, ?, ?)')->execute([$id, '2026-11-06', $venue, $id, $time]);
        if ($entryAt) $pdo->prepare('INSERT INTO entries VALUES (?, 1, ?)')->execute([$id, $entryAt]);
        if ($stratAt) {
            $pdo->prepare("INSERT INTO strategies (race_id, strategy_type, combinations, created_at) VALUES (?, 'バランス', ?, ?)")
                ->execute([$id, json_encode($balance), $stratAt]);
        }
        foreach ($odds as $c => $o) $pdo->prepare('INSERT INTO odds_3t VALUES (?, ?, ?)')->execute([$id, $c, $o]);
        if ($settled) $pdo->prepare('INSERT INTO results VALUES (?, 1, 1)')->execute([$id]);
    }

    public function test_late_reasons_and_summary(): void
    {
        $pdo = $this->db();
        // 1: 締切前に生成 / 2: 出走表が締切後 / 3: 出走表が締切20分前(35分の窓に間に合わず)
        // 4: 出走表は朝にあったが生成されず(取りこぼし) / 5: 出走表なし / 6: 締切前(未来)のレース
        $this->race($pdo, 1, '10:00', '2026-11-06 07:30:00', '2026-11-06 09:40:00', true, '桐生', ['1-2-3', '6-5-4'], ['6-5-4' => 250.0]);
        $this->race($pdo, 2, '10:00', '2026-11-06 11:00:00', '2026-11-07 03:00:00', true);
        $this->race($pdo, 3, '10:00', '2026-11-06 09:40:00', '2026-11-07 03:00:00');
        $this->race($pdo, 4, '10:00', '2026-11-06 07:30:00', null);
        $this->race($pdo, 5, '10:00', null, null, false, '戸田');
        $this->race($pdo, 6, '12:30', '2026-11-06 07:30:00', null);

        $rows = hc_race_rows($pdo, '2026-11-06');
        $this->assertNull(hc_late_reason($rows[1]));
        $this->assertSame('racelist_after_deadline', hc_late_reason($rows[2]));
        $this->assertSame('racelist_too_close', hc_late_reason($rows[3]));
        $this->assertSame('pregen_missed', hc_late_reason($rows[4]));
        $this->assertSame('no_racelist', hc_late_reason($rows[5]));
        $this->assertTrue($rows[1]['balance_without_odds'], '現在のオッズで100倍超の組がバランスに残っている = 生成時にオッズなし');
        $this->assertFalse($rows[2]['balance_without_odds']);

        $s = hc_day_summary($rows, '2026-11-06 12:00:00');
        $this->assertSame(5, $s['past_deadline'], 'レース6は締切前なので対象外');
        $this->assertSame(1, $s['pregenerated']);
        $this->assertSame(20.0, $s['pregenerated_rate']);
        $this->assertSame(['no_racelist' => 1, 'racelist_after_deadline' => 1, 'racelist_too_close' => 1, 'pregen_missed' => 1,
                           'unknown_deadline' => 0], $s['reasons']);
        $this->assertSame(2, $s['missing_strategy']);
        $this->assertSame(['桐生'], $s['venues_with_entries']);
        $this->assertSame(2, $s['unsettled_past_deadline'], '出走表のある締切済みレース 1〜4 のうち未清算の 3, 4');
        $this->assertSame(1, $s['upcoming'], 'レース6(締切まで30分)');
        $this->assertSame(1, $s['odds_missing_upcoming']);
    }

    public function test_balance_odds_judged_with_odds_at_generation(): void
    {
        $pdo = $this->db(true);
        // 今のオッズ(確定オッズなど)ではどれも 100倍超の組がバランスに入っている
        // 7: 作った時点では 97.8倍(後から超えた) / 8: 作った時点でオッズが無かった / 9: 作った時点のオッズに組が無い
        // 10: 作った時点のオッズが残っていない(従来どおり今のオッズで判定)
        foreach ([7, 8, 9, 10] as $id) {
            $this->race($pdo, $id, '10:00', '2026-11-06 07:30:00', '2026-11-06 09:40:00', true, '桐生', ['5-1-3'], ['5-1-3' => 102.3]);
        }
        odds_snapshot_save_pred($pdo, 7, ['5-1-3' => 97.8, '1-2-3' => 5.0], '2026-11-06 09:55:00');
        odds_snapshot_save_pred($pdo, 8, [], '2026-11-06 09:55:00');
        odds_snapshot_save_pred($pdo, 9, ['1-2-3' => 5.0], '2026-11-06 09:55:00');

        $rows = hc_race_rows($pdo, '2026-11-06');
        $this->assertFalse($rows[7]['balance_without_odds'], '作った時点では上限以下 = オッズ条件は効いていた');
        $this->assertTrue($rows[7]['balance_odds_drift']);
        $this->assertTrue($rows[8]['balance_without_odds'], '作った時点でオッズ無し');
        $this->assertTrue($rows[9]['balance_without_odds'], '作った時点のオッズにその組が無い');
        $this->assertTrue($rows[10]['balance_without_odds'], 'スナップショットが無ければ従来どおり');
        $this->assertFalse($rows[10]['balance_odds_drift']);

        $s = hc_day_summary($rows, '2026-11-06 12:00:00');
        $this->assertSame(3, $s['balance_without_odds']);
        $this->assertSame(1, $s['balance_odds_drift']);
    }

    public function test_record_counts_attempts(): void
    {
        $pdo = $this->db();
        hc_record($pdo, '2026-11-06', 'results', 'retrying', '未清算 156R', true, '2026-11-07 01:20:00');
        hc_record($pdo, '2026-11-06', 'results', 'retrying', '結果待ち', false, '2026-11-07 02:20:00');
        hc_record($pdo, '2026-11-06', 'results', 'retrying', '2回目', true, '2026-11-07 03:20:00');
        $rows = hc_list($pdo, '2026-11-05');
        $this->assertCount(1, $rows);
        $this->assertSame(2, (int)$rows[0]['attempts']);
        $this->assertSame('2026-11-07 03:20:00', $rows[0]['last_action_at']);
        hc_record($pdo, '2026-11-06', 'results', 'ok', '問題なし', false, '2026-11-07 05:20:00');
        $this->assertSame('ok', hc_list($pdo, '2026-11-05')[0]['status']);
    }

    /** 2026-12-15 送り直し(api_retry.py)で同じ記録が2回届いても、再実行の回数を2回数えない */
    public function test_record_ignores_a_resent_record(): void
    {
        $pdo = $this->db();
        $id = str_repeat('a1', 16);
        hc_record($pdo, '2026-12-15', 'odds', 'retrying', '再実行', true, '2026-12-15 14:00:00', $id);
        hc_record($pdo, '2026-12-15', 'odds', 'retrying', '再実行', true, '2026-12-15 14:00:50', $id);   // 送り直しの2回目
        $row = hc_list($pdo, '2026-12-15')[0];
        $this->assertSame(1, (int)$row['attempts']);
        $this->assertSame('2026-12-15 14:00:00', $row['updated_at']);
        hc_record($pdo, '2026-12-15', 'odds', 'retrying', '2回目', true, '2026-12-15 15:00:00', str_repeat('b2', 16));
        $this->assertSame(2, (int)hc_list($pdo, '2026-12-15')[0]['attempts'], '別の記録は数える');
        hc_record($pdo, '2026-12-15', 'odds', 'retrying', '印なし', true, '2026-12-15 16:00:00');
        hc_record($pdo, '2026-12-15', 'odds', 'retrying', '印なし', true, '2026-12-15 16:00:01', 'bad id');
        $this->assertSame(4, (int)hc_list($pdo, '2026-12-15')[0]['attempts'], '印が無い・不正なら今までどおり毎回数える');
    }

    public function test_old_health_table_gets_the_send_id_column(): void
    {
        $pdo = $this->db();
        $pdo->exec("CREATE TABLE health_checks (check_date DATE NOT NULL, check_name VARCHAR(20) NOT NULL, status VARCHAR(10) NOT NULL,
                    attempts INT NOT NULL DEFAULT 0, detail TEXT, last_action_at DATETIME NULL, updated_at DATETIME NOT NULL,
                    PRIMARY KEY (check_date, check_name))");
        hc_record($pdo, '2026-12-15', 'odds', 'ok', '', false, '2026-12-15 14:00:00', str_repeat('c3', 16));
        $this->assertSame(str_repeat('c3', 16), hc_list($pdo, '2026-12-15')[0]['last_send_id']);
    }

    public function test_batch_dispatch_and_double_run_safety(): void
    {
        $yml = $this->src('.github/workflows/boatrace.yml');
        foreach (['morning', 'racelist', 'odds', 'odds_evening', 'results_yesterday', 'results_today', 'results'] as $job) {
            $this->assertStringContainsString("github.event.inputs.job == '$job'", $yml, "job=$job で起動できる");
        }
        $this->assertSame(3, substr_count($yml, '${{ !cancelled() &&'), 'job=odds で朝のオッズだけ動かせる(! で始まる if は ${{ }} で囲む)');
        $this->assertStringContainsString('git pull --rebase --autostash && git push', $yml, '二重起動時の push 衝突対策');
        $this->assertStringContainsString("TZ=Asia/Tokyo date +%Y-%m-%d", $yml, 'results_today は JST の当日');

        $hc = $this->src('.github/workflows/healthcheck.yml');
        $this->assertStringContainsString('actions: write', $hc);
        $this->assertStringContainsString('python healthcheck.py', $hc);
        $py = $this->src('healthcheck.py');
        $this->assertStringContainsString("'gh', 'workflow', 'run', 'boatrace.yml'", $py);
        $this->assertStringContainsString('MAX_ATTEMPTS = 2', $py);
        $this->assertStringContainsString("'レース中止' in html", $py, '中止レースは未清算として扱わない');
        $this->assertStringContainsString("'unsettled_races'", $this->src('health_check.php'));

        foreach (['scrape_racelist.py', 'scrape_boatrace.py'] as $f) {
            $this->assertStringContainsString("api_retry.request('POST', API_URL", $this->src($f), "$f: 送信の再試行(api_retry.py)");
        }
        $this->assertStringContainsString('refresh_odds(', $this->src('pregenerate_upcoming.py'), '生成前にオッズを取得');
        $this->assertStringContainsString('hc_list(', $this->src('admin_status_lib.php'), '管理画面にヘルスチェックの警告');
    }

    /** 2026-11-18〜 boatrace.jp の 403 で取得が止まり、成功表示のまま気づかなかった障害の再発防止(design_scrape_block_20261130.md) */
    public function test_scrape_block_is_not_silent(): void
    {
        // 取得はブラウザ相当ヘッダの共通セッション。requests の既定ヘッダ(Accept: */* 等)は消す
        $http = $this->src('boatrace_http.py');
        $this->assertStringContainsString('s.headers.clear()', $http, 'requests の既定ヘッダを残すと bot 判定される');
        $this->assertStringContainsString("'Accept-Language'", $http);
        $this->assertStringContainsString('class BlockedError', $http);
        foreach (['scrape_racelist.py', 'scrape_boatrace.py', 'download_results.py'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('from boatrace_http import', $s, "$f: 共通の取得処理を使う");
            $this->assertStringNotContainsString('def make_session', $s, "$f: 独自セッション(既定ヘッダ)を作らない");
        }
        foreach (['backfill_beforeinfo.py', 'backfill_resume.py'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('BROWSER_HEADERS', $s, "$f: 共通ヘッダ");
            $this->assertStringContainsString('.headers.clear()', $s, "$f: 既定ヘッダを消す");
        }
        $this->assertStringContainsString("index?hd={hd}", $this->src('scrape_racelist.py'), '過去日の開催場も取れる');

        // 取込み0件・403 は失敗で終える
        $this->assertStringContainsString("if send_ok == 0 and not args.allow_empty:", $this->src('scrape_racelist.py'));
        $this->assertStringContainsString("if total_records == 0 and not args.allow_empty:", $this->src('download_results.py'));
        $this->assertStringContainsString('status_code == 404', $this->src('download_results.py'), '404(未公開)だけをスキップ扱い');
        $this->assertStringContainsString('if attempted > 0 and odds_ok == 0:', $this->src('scrape_odds_all.py'));   // 締切前で試みたのに0件なら失敗
        $this->assertStringContainsString('if n_all == 0:', $this->src('scrape_odds_all.py'), '当日のレースが DB に無いのは失敗');
        foreach (['scrape_boatrace.py', 'scrape_live.py'] as $f) {
            $this->assertStringContainsString('boatrace_http.blocked_total > 0', $this->src($f), "$f: 403 で1件も取れなければ失敗");
        }

        // ヘルスチェックの alert はジョブ失敗(GitHub の通知)にする。既知の欠損日は判定しない
        $hc = $this->src('healthcheck.py');
        $this->assertMatchesRegularExpression('/if ALERTS:.*?return 1/s', $hc);
        $this->assertStringContainsString("st.get('known_gap')", $hc);
        $this->assertStringContainsString('前日のレースが DB に0件', $hc);
        $this->assertStringContainsString("'known_gap' => data_quality_issue_on(\$date, ['gap']) !== null", $this->src('health_check.php'));

        // 過去日の欠け埋め(results_only)は予測・買い目を生成しない。ヘッダだけの CSV はコミットしない
        $yml = $this->src('.github/workflows/boatrace.yml');
        $this->assertSame(2, substr_count($yml, "if: github.event.inputs.job != 'results_only'"), '事前生成と v3w 補完の2ステップ');
        $this->assertStringContainsString("github.event.inputs.job == 'results_only'", $yml);
        // ヘッダだけ・JSON の CSV などは check_export_csv.py で弾く(2026-12-06〜。tests/py で確かめる)
        $this->assertStringContainsString('python check_export_csv.py "$TARGET" data "$ST"', $yml);
        $this->assertStringContainsString("if not body and ids:", $this->src('check_export_csv.py'), 'ヘッダだけの CSV は失敗');
        // schedule が遅れて UTC の日付をまたいでも、予定時刻の日付を基準に対象日を決める(当日の未公開成績を取りに行かない)
        $this->assertStringContainsString('if [ "$(date -u +%H)" -lt 12 ]; then', $yml);
        $this->assertStringContainsString('if [ "$(date -u +%H)" -lt 11 ]; then', $yml);
        $this->assertStringNotContainsString("TARGET=\$(date +%Y-%m-%d)\n", $yml, 'schedule で実行時点の日付を使わない');
        $gen = strpos($yml, 'name: 競走成績取得');
        $rl  = strpos($yml, 'name: 出走表の補完(results_only)');
        $this->assertTrue($gen !== false && $rl !== false && $gen < $rl, '成績(確定済み)を入れてから出走表を入れる');
        $this->assertStringContainsString('races_with_entries', substr($yml, $rl, 1500), '出走表がある日は取り直さない(締切時刻の書き換え防止)');
    }

    /** 2026-12-05 前日の成績が未取込みの日に中止確認だけで制限時間を使い切り、キャンセル(通知なし)で終わった(#746・#747) */
    public function test_healthcheck_finishes_within_time_limit(): void
    {
        $yml = $this->src('.github/workflows/healthcheck.yml');
        $this->assertStringContainsString("PYTHONUNBUFFERED: '1'", $yml, '打ち切られてもログを残す');
        $this->assertMatchesRegularExpression('/timeout-minutes: 5\b/', $yml);
        $step = substr($yml, strpos($yml, 'name: ヘルスチェック・自動再実行'));
        $this->assertMatchesRegularExpression('/^\s+timeout-minutes: 4\s*$/m', $step,
            'ステップをジョブ(5分)より先に打ち切り、キャンセルではなく失敗にして通知する');

        $py = $this->src('healthcheck.py');
        $this->assertStringContainsString('CANCEL_CHECK_BUDGET = 90', $py, '中止確認に時間の上限');
        $this->assertStringContainsString('deadline = time.monotonic() + budget_sec', $py);
        $this->assertMatchesRegularExpression('/if left <= 0:.*?break/s', $py, '上限を超えたら確認を打ち切る');
        $this->assertStringContainsString('return unsettled >= MIN_BAD and unsettled * 2 >= past_deadline', $py,
            '未清算が半数以上なら取込み停止とみなす');
        $stalled = strpos($py, "if results_stalled(unsettled, sm['past_deadline']):");
        $check   = strpos($py, "cancelled_races(date, st.get('unsettled_races', []))");
        $this->assertTrue($stalled !== false && $check !== false && $stalled < $check, '取込み停止なら中止確認をせずに再実行へ進む');
    }

    public function test_roi_means_payout_over_cost(): void
    {
        foreach (['performance.php', 'strategy.php', 'my-picks.php', 'ai-predict.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringNotContainsString('回収率(損益率', $s, "$f: 回収率と損益率を混ぜない");
            $this->assertDoesNotMatchRegularExpression("/roi\s*>=\s*0\s*\?\s*'\+'/", $s, "$f: 符号付きの損益率を回収率として出さない");
        }
        $this->assertStringContainsString('(roi + 100).toFixed(1)', $this->src('performance.php'));
        $this->assertStringContainsString("'損益率(%)の推移", $this->src('performance.php'), 'グラフは損益率と明記');
    }

    public function test_strategy_description_follows_race_date(): void
    {
        $js = $this->src('strategy-colors.js');
        $this->assertStringContainsString("{ from: '" . TOKKA_FROM_DATE . "', desc: '上位" . TOKKA_POOL_SIZE . '艇から確率上位' . TOKKA_POINTS . "点' }", $js,
            'JS の最新ロジック = generate_strategies.php の定数');
        $this->assertStringContainsString("desc: '上位" . TOKKA_LEGACY_POOL . '艇から確率上位' . TOKKA_LEGACY_POINTS . "点'", $js);
        foreach (['ai-predict.php', 'strategy.php'] as $f) {
            $this->assertStringContainsString('var STRAT_DEFS = strategyDefs(date);', $this->src($f), "$f: 4戦略ともレース日の説明(共通定義)");
        }
        $this->assertStringContainsString("strategyDescription(t, raceDate)", $js);
    }

    /** 中止と分かっているレース(2026-12-29〜。12/26 三国の全レース中止で、確認が毎回時間切れになり警告が出続けた) */
    public function test_known_cancelled_from_official_file_and_previous_checks(): void
    {
        $pdo = $this->db();
        $this->assertSame([], hc_known_cancelled($pdo, '2026-11-06'), '表が無くても止まらない');
        foreach ([1, 2, 3, 4] as $id) $this->race($pdo, $id, '10:00', '2026-11-06 08:00:00', '2026-11-06 09:00:00', false, '三国');
        $pdo->exec('CREATE TABLE official_race_status (date TEXT, venue TEXT, race_no INTEGER, status TEXT)');
        $pdo->exec('CREATE TABLE live_result_log (race_id INTEGER PRIMARY KEY, status TEXT)');
        $pdo->exec("INSERT INTO official_race_status VALUES ('2026-11-06', '三国', 1, 'cancelled'), ('2026-11-06', '三国', 2, 'ok'),
                    ('2026-11-06', '三国', 3, 'void'), ('2026-11-05', '三国', 4, 'cancelled')");
        $pdo->exec("INSERT INTO live_result_log VALUES (1, 'cancelled'), (2, 'not_yet'), (4, 'cancelled')");
        $this->assertSame([1 => 'official', 4 => 'live'], hc_known_cancelled($pdo, '2026-11-06'),
            '成績ファイルの中止・前の回の確認(live_result_log)。不成立・別の日は入れない');
        $api = $this->src('health_check.php');
        $this->assertStringContainsString("'known_cancelled' => \$known_cancelled[\$rid] ?? null", $api);
    }
}
