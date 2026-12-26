<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../prefinal_lib.php';
require_once __DIR__ . '/../schedule_sync_lib.php';

/**
 * 締切直前の直前情報の取り直し(prefinal_lib.php。2026-12-27 に本番に入れた。影運用の判定 12/20 のあと)。
 * 展示が欠けているレースだけ締切の10分前から取り直し、そろったら固める。遅くとも締切の2分前。
 * 展示が初めて見えた時刻を記録する(計測)。締切は変更後の締切。
 */
final class PrefinalTest extends TestCase
{
    private PDO $pdo;
    private const DAY = '2026-12-21';

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)');
        $this->pdo->exec('CREATE TABLE entries (race_id INTEGER, lane INTEGER, exhibit_time REAL, start_timing REAL)');
        $this->race(1, 1, '10:30');
        $this->race(2, 2, '11:00');
        $this->race(3, 3, '11:30');
    }

    private function race(int $id, int $no, string $t): void
    {
        $this->pdo->prepare("INSERT INTO races VALUES (?, ?, '桐生', ?, ?)")->execute([$id, self::DAY, $no, $t . ':00']);
        for ($l = 1; $l <= 6; $l++) $this->pdo->prepare('INSERT INTO entries VALUES (?, ?, NULL, NULL)')->execute([$id, $l]);
    }

    /** 公式に展示が出た(欠場の艇を除く) */
    private function exhibit(int $id, array $absent = []): void
    {
        $this->pdo->prepare('UPDATE entries SET exhibit_time = 6.7, start_timing = 0.12 WHERE race_id = ?')->execute([$id]);
        foreach ($absent as $l) {
            $this->pdo->prepare('UPDATE entries SET exhibit_time = NULL, start_timing = NULL WHERE race_id = ? AND lane = ?')->execute([$id, $l]);
        }
    }

    private function t(string $hms): string { return self::DAY . ' ' . $hms; }

    private function watch(int $id): array
    {
        return $this->pdo->query("SELECT * FROM exhibit_watch WHERE race_id = $id")->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function testRecordsWhenTheExhibitWasFirstSeen(): void
    {
        $a = prefinal_note_fetch($this->pdo, 1, $this->t('10:12:00'));
        $this->assertFalse($a['complete']);
        $this->assertFalse($a['newly_seen']);
        prefinal_note_fetch($this->pdo, 1, $this->t('10:14:00'));
        $this->exhibit(1);
        $b = prefinal_note_fetch($this->pdo, 1, $this->t('10:15:00'));
        $this->assertTrue($b['newly_seen']);
        $this->assertTrue($b['complete']);
        $this->assertTrue($b['newly_complete']);
        $this->assertSame(15 * 60, $b['seconds_until_deadline']);
        $w = $this->watch(1);
        $this->assertSame(['10:14:00', '10:15:00', '10:15:00', '10:30', 3],
            [substr($w['last_empty_at'], 11), substr($w['first_seen_at'], 11), substr($w['complete_at'], 11), $w['seen_deadline'], (int)$w['fetches']]);
        // 見えたあとは変わらない
        $c = prefinal_note_fetch($this->pdo, 1, $this->t('10:20:00'));
        $this->assertFalse($c['newly_seen']);
        $this->assertFalse($c['newly_complete']);
        $this->assertSame('2026-12-21 10:15:00', $this->watch(1)['first_seen_at']);
    }

    public function testAbsentLaneIsAcceptedAfterTwoFetchesWithTheSameGap(): void
    {
        $this->exhibit(1, [4]);   // 4号艇は欠場(値が入らない)
        $a = prefinal_note_fetch($this->pdo, 1, $this->t('10:21:00'));
        $this->assertTrue($a['newly_seen']);
        $this->assertFalse($a['complete'], '1回目は、出ている途中かもしれないので待つ');
        $this->assertSame([4], $a['missing']);
        $b = prefinal_note_fetch($this->pdo, 1, $this->t('10:22:00'));
        $this->assertTrue($b['complete']);
        $this->assertSame([4], $b['absent']);
        // 欠けた艇が変われば、まだそろっていない
        $this->exhibit(2, [5, 6]);
        prefinal_note_fetch($this->pdo, 2, $this->t('10:51:00'));
        $this->exhibit(2, [6]);
        $this->assertFalse(prefinal_note_fetch($this->pdo, 2, $this->t('10:52:00'))['complete']);
        $this->assertTrue(prefinal_note_fetch($this->pdo, 2, $this->t('10:53:00'))['complete']);
    }

    public function testTargetsAreBetweenTenAndTwoMinutesBeforeTheDeadline(): void
    {
        $this->assertSame(600, PREFINAL_START_SEC);
        $this->assertSame(120, PREFINAL_LAST_SEC);
        $ids = fn(string $hms) => array_column(prefinal_targets($this->pdo, $this->t($hms)), 'action', 'race_id');
        $this->assertSame([], $ids('10:19:59'), '締切の10分前より前は対象外');
        $this->assertSame([1 => 'refetch'], $ids('10:20:00'));
        $this->assertSame([1 => 'refetch'], $ids('10:27:59'));
        $this->assertSame([], $ids('10:28:00'), '締切の2分前を過ぎたら作り直さない');
        // そろっていれば固める側
        $this->exhibit(1);
        prefinal_note_fetch($this->pdo, 1, $this->t('10:15:00'));
        $this->assertSame([1 => 'finalize'], $ids('10:21:00'));
        // 一度も取り込んでいないレースは、今の DB の値で判断する
        $this->exhibit(2);
        $this->assertSame([2 => 'finalize'], $ids('10:51:00'));
        // 固めたら対象から外れる
        $this->assertSame('ok', prefinal_mark_finalized($this->pdo, 1, 'complete', 'predict=ok', $this->t('10:21:10')));
        $this->assertSame('already', prefinal_mark_finalized($this->pdo, 1, 'cutoff', '', $this->t('10:22:00')));
        $this->assertSame([], $ids('10:22:00'));
        $this->assertSame([1], prefinal_finalized_ids($this->pdo, self::DAY));
        $w = $this->watch(1);
        $this->assertSame(['complete', 'predict=ok', '10:30'], [$w['finalize_reason'], $w['finalize_note'], $w['final_deadline']]);
        $this->assertSame('too_late', prefinal_mark_finalized($this->pdo, 3, 'cutoff', '', $this->t('11:30:01')));
    }

    public function testUsesTheChangedDeadline(): void
    {
        // 当日の締切の変更(11:00 → 11:15)のあとは、変更後の締切の10分前から
        schedule_sync_apply($this->pdo, self::DAY, '桐生', [1 => '10:30', 2 => '11:15', 3 => '11:30'], 'odds', $this->t('10:40:00'));
        $ids = fn(string $hms) => array_column(prefinal_targets($this->pdo, $this->t($hms)), 'race_id');
        $this->assertSame([], $ids('10:58:00'), '古い締切(11:00)の2分前は、変更後の締切の17分前');
        $this->assertSame([2], $ids('11:05:00'));
        $this->assertSame([2], $ids('11:12:30'));
        $this->assertSame([3], $ids('11:20:00'));
    }

    public function testReportUsesTheChangedDeadlineAndOnlyTightIntervals(): void
    {
        // 1R: 10:13 は見えず 10:14 に見えた(1分に絞れた)→ 締切 10:30 の 16分前
        prefinal_note_fetch($this->pdo, 1, $this->t('10:13:00'));
        $this->exhibit(1);
        prefinal_note_fetch($this->pdo, 1, $this->t('10:14:00'));
        // 2R: 10:35 は見えず 10:50 に見えた(15分の幅。分布には使わない)
        prefinal_note_fetch($this->pdo, 2, $this->t('10:35:00'));
        $this->exhibit(2);
        prefinal_note_fetch($this->pdo, 2, $this->t('10:50:00'));
        // 3R: 締切が 11:30 → 11:40 に遅れた。11:27 は見えず 11:28 に見えた → 変更後の締切の 12分前
        schedule_sync_apply($this->pdo, self::DAY, '桐生', [1 => '10:30', 2 => '11:00', 3 => '11:40'], 'odds', $this->t('11:20:00'));
        prefinal_note_fetch($this->pdo, 3, $this->t('11:27:00'));
        $this->exhibit(3);
        prefinal_note_fetch($this->pdo, 3, $this->t('11:28:00'));
        prefinal_mark_finalized($this->pdo, 3, 'complete', '', $this->t('11:30:00'));

        $rep = prefinal_report($this->pdo, self::DAY, self::DAY);
        $by = array_column($rep['rows'], null, 'race_id');
        $this->assertSame(16.0, $by[1]['first_seen_min_before']);
        $this->assertSame(17.0, $by[1]['last_empty_min_before']);
        $this->assertSame(12.0, $by[3]['first_seen_min_before']);
        $this->assertSame('11:40', $by[3]['deadline']);
        $this->assertSame(2, $rep['summary']['measured']);
        $this->assertSame(14.0, $rep['summary']['first_seen_min_before']['median']);
        $this->assertSame(12.0, $rep['summary']['first_seen_min_before']['min']);
        $this->assertSame(['complete' => 1, 'cutoff' => 0, 'none' => 2], $rep['summary']['finalized']);
    }

    public function testEndpointAndHooksAreWired(): void
    {
        $root = __DIR__ . '/../';
        $imp = file_get_contents($root . 'import_beforeinfo.php');
        $this->assertStringContainsString('prefinal_note_fetch($pdo, (int)$race_id)', $imp);
        $this->assertStringContainsString("'exhibit' => \$exhibit", $imp);
        $ep = file_get_contents($root . 'prefinal.php');
        $this->assertStringContainsString('API_KEY', $ep);
        foreach (["'targets'", "'finalized'", "'finalized_ids'", "'report'"] as $m) $this->assertStringContainsString("case $m", $ep);
        $this->assertStringContainsString('finalized_ids(date_str)', file_get_contents($root . 'pregenerate_upcoming.py'));
        $this->assertStringContainsString('python prefinal_refetch.py', file_get_contents($root . '.github/workflows/live.yml'));
    }

    /**
     * 2026-12-27〜 本番と影運用が同じ入力で予想を作ること。固めるときも api_predict.php を1回呼ぶだけで、
     * その1回の中で本番の買い目と影運用(v3w_cal_a・v3w_cal_a_eq・v3w_blend・v3w_blend_eq)が同じ v3w の計算・同じオッズから作られる。
     */
    public function testFinalizeUsesTheSamePredictCallAsShadow(): void
    {
        $root = __DIR__ . '/../';
        $py = file_get_contents($root . 'prefinal_refetch.py');
        $this->assertStringContainsString('pred = scrape_live._predict(r)', $py, '固めるのは api_predict.php の1回(本番も影も同じ呼び出し)');
        $this->assertStringNotContainsString('generate_strategies.php', $py, '買い目だけを作り直す別の道を使わない');
        $this->assertStringNotContainsString('shadow', $py);
        $api = str_replace("\r\n", "\n", file_get_contents($root . 'api_predict.php'));
        // 本番の買い目と影運用は、1回だけ計算した較正済み v3w と v3w の結果から作る
        $this->assertSame(1, substr_count($api, 'PredictV3::score_race($v3_inputs, V3W_CAL_WEATHER);'));
        $this->assertStringContainsString('shadow_cal_build($cal_v3, $odds_map, $date)', $api);
        $this->assertStringContainsString('shadow_blend_build($v3_results, $odds_map)', $api);
        $this->assertSame(2, substr_count($api, "generate_and_save_strategies(\$pdo, (int)\$race_id, \$strategy_given);"));
        // 影運用を保存するのは api_predict.php だけ(締切前の作り直しの道がほかにあると、本番と影の入力がずれる)
        foreach (glob($root . '*.{php,py}', GLOB_BRACE) as $f) {
            if (in_array(basename($f), ['api_predict.php', 'shadow_cal_lib.php'], true)) continue;   // 呼ぶ所と、定義する所
            $this->assertStringNotContainsString('shadow_persist(', file_get_contents($f), basename($f));
        }
    }
}
