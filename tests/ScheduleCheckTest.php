<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../schedule_check_lib.php';

/**
 * 締切時刻のおかしなレースの検出(schedule_check_lib.php。2026-12-06〜)。
 * 12-05 下関11R 22:20 は「ＭＮＢＲ下関」(ミッドナイト開催)の公式どおりの時刻で、警告にしないこと。
 */
final class ScheduleCheckTest extends TestCase
{
    private function day(array $times): array
    {
        $out = [];
        foreach ($times as $no => $t) $out[$no] = ['id' => 100 + $no, 'time' => $t];
        return $out;
    }

    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_midnight_series_late_races_are_expected(): void
    {
        // 2026-12-05 下関(公式 raceindex の値)
        $shimo = $this->day([1 => '17:41', 2 => '18:08', 3 => '18:34', 4 => '19:03', 5 => '19:30', 6 => '19:56', 7 => '20:25',
                             8 => '20:59', 9 => '21:25', 10 => '21:51', 11 => '22:20', 12 => '22:45']);
        $a = schedule_check_day($shimo, 'ＭＮＢＲ下関８ｔｈ　ニッカン・コム杯準優進出バトル');
        $this->assertSame([10, 11, 12], array_column($a, 'race_no'));
        $this->assertSame(['late', 'late', 'late'], array_column($a, 'type'));
        $this->assertSame([], array_values(array_filter($a, 'schedule_is_warning')), 'ミッドナイト開催は想定内');
        // 開催名が無くても 1R が 16:30 以降で順番が正しければミッドナイト開催とみなす
        $this->assertSame([], array_values(array_filter(schedule_check_day($shimo, null), 'schedule_is_warning')));
        // ナイターなど(開催名がミッドナイトでない)で 21:30 より後は警告
        $w = array_values(array_filter(schedule_check_day($shimo, '日刊スポーツ杯'), 'schedule_is_warning'));
        $this->assertSame([10, 11, 12], array_column($w, 'race_no'));
        // ミッドナイトでも 23:30 より後は警告
        $late = $shimo; $late[12]['time'] = '23:45';
        $this->assertSame([12], array_column(array_values(array_filter(schedule_check_day($late, 'ＭＮＢＲ下関'), 'schedule_is_warning')), 'race_no'));
    }

    /** 2026-12-31〜2027-01-05 大村「MNボートレースin大村」。「MNBR」とも「ミッドナイト」とも書かれていない(2027-01-02) */
    public function test_mn_boatrace_title_is_midnight(): void
    {
        $omura = $this->day([1 => '17:41', 2 => '18:08', 3 => '18:34', 4 => '19:03', 5 => '19:30', 6 => '19:56', 7 => '20:25',
                             8 => '20:59', 9 => '21:25', 10 => '21:51', 11 => '22:16', 12 => '22:41']);
        foreach (['MNボートレースin大村 11 新春特選レース', 'ＭＮボートレースｉｎ大村１１　新春特選レース',
                  'ＭＮＢＲ下関８ｔｈ', 'MNBR下関', 'mnbr下関', 'ミッドナイトボートレース'] as $title) {
            $this->assertTrue(schedule_is_midnight_title($title), $title);
            $this->assertSame([], array_values(array_filter(schedule_check_day($omura, $title), 'schedule_is_warning')), $title);
        }
        foreach ([null, '', '日刊スポーツ杯', 'ボートレース大村　新春特選レース', 'ＢＯＡＴＲＡＣＥ振興会会長杯', 'ＭＮ杯'] as $title) {
            $this->assertFalse(schedule_is_midnight_title($title), (string)$title);
        }
    }

    public function test_early_and_order_inversion(): void
    {
        $d = $this->day([1 => '07:45', 2 => '10:30', 3 => '10:58', 4 => '10:50', 5 => '11:20', 6 => '11:20']);
        $a = schedule_check_day($d, '一般戦');
        $this->assertSame([[1, 'early'], [4, 'order'], [6, 'order']],
                          array_map(fn($x) => [$x['race_no'], $x['type']], $a));
        $this->assertSame(104, $a[1]['id']);
        $this->assertSame('2026-12-06 桐生 4R 締切10:50(R番号の順と締切の順が逆)',
                          schedule_warning_text(['date' => '2026-12-06', 'venue' => '桐生'] + $a[1]));
        // 順番が逆の日はミッドナイトとみなさない(開催名なし)
        $b = schedule_check_day($this->day([1 => '17:00', 2 => '21:45', 3 => '21:40']), null);
        $this->assertSame([[2, 'late'], [3, 'late'], [3, 'order']], array_map(fn($x) => [$x['race_no'], $x['type']], $b));
        $this->assertCount(3, array_filter($b, 'schedule_is_warning'));
        // 時刻なし・秒つきの値
        $this->assertSame([], schedule_check_day($this->day([1 => null, 2 => '10:30:00', 3 => '11:00:00'])));
        $this->assertSame('09:05', schedule_hhmm('9:05'));
        $this->assertNull(schedule_hhmm('不明'));
    }

    public function test_anomalies_from_db(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT, series_title TEXT)');
        $ins = $pdo->prepare('INSERT INTO races (id, date, venue, race_no, scheduled_time, series_title) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([1, '2026-12-05', '下関', 11, '22:20:00', 'ＭＮＢＲ下関８ｔｈ']);
        $ins->execute([2, '2026-12-05', '下関', 12, '22:45:00', 'ＭＮＢＲ下関８ｔｈ']);
        $ins->execute([3, '2026-12-05', '桐生', 1, '15:00:00', null]);
        $ins->execute([4, '2026-12-05', '桐生', 2, '14:30:00', null]);
        $a = schedule_anomalies($pdo, '2026-12-05', '2026-12-05');
        $w = array_values(array_filter($a, 'schedule_is_warning'));
        $this->assertCount(1, $w);
        $this->assertSame(['桐生', 2, 'order', 4], [$w[0]['venue'], $w[0]['race_no'], $w[0]['type'], $w[0]['id']]);
        $this->assertCount(2, array_filter($a, fn($x) => $x['type'] === 'late' && $x['midnight_ok']));
        $this->assertCount(2, schedule_anomalies($pdo, '2026-12-05', '2026-12-05', '下関'));
        // series_title 列が無い環境でも動く
        $pdo2 = new MysqlCompatPdo('sqlite::memory:');
        $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo2->exec('CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)');
        $pdo2->exec("INSERT INTO races VALUES (1, '2026-12-05', '桐生', 1, '07:30:00')");
        $this->assertSame('early', schedule_anomalies($pdo2, '2026-12-05', '2026-12-05')[0]['type']);
    }

    public function test_hooks_in_import_health_and_audit(): void
    {
        $imp = $this->src('import_racelist.php');
        $this->assertStringContainsString("'schedule_warnings' => \$schedule_warnings,", $imp);
        $this->assertStringContainsString("error_log('[import_racelist] 締切時刻の確認: '", $imp);
        $this->assertStringContainsString('} catch (Throwable $e) { /* 確認の失敗は取込みに影響させない */ }', $imp);
        $this->assertLessThan(strpos($imp, 'schedule_anomalies('), strpos($imp, 'INSERT INTO races'), '保存してから確認する');
        $this->assertStringContainsString("[締切時刻の確認]", $this->src('scrape_racelist.py'));

        $hc = $this->src('health_check.php');
        $this->assertStringContainsString("'schedule_warnings' => \$schedule_warnings,", $hc);
        $this->assertMatchesRegularExpression("/const HC_CHECK_NAMES = \[[^\]]*'schedule'/", $hc);
        $py = $this->src('healthcheck.py');
        $this->assertStringContainsString("record(date, 'schedule', 'alert',", $py);
        $this->assertStringContainsString("'schedule' => '締切時刻'", $this->src('admin.php'));

        $au = $this->src('schedule_audit.php');
        $this->assertStringContainsString("require_admin_or_api_key(\$_GET['api_key'] ?? '')", $au);
        $this->assertStringContainsString("pre_deadline_sql('sr')", $au, '成績に入っている買い目を数える');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/', $au, 'DB に書き込まない');
    }
}
