<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../health_lib.php';

/**
 * 毎時ヘルスチェックが止まっていたら、管理画面の一番上に出す(2026-12-14〜。表示だけで通知はしない)。
 * 最後の記録から2時間以上で表示。夜間(8:30 より前)は判定しない。
 */
final class HealthCheckStaleTest extends TestCase
{
    public function testStaleAfterTwoHoursInTheDaytime(): void
    {
        $this->assertNull(hc_stale('2026-12-14 10:20:30', '2026-12-14 11:25:00'), 'いつもどおり');
        $this->assertNull(hc_stale('2026-12-14 10:20:30', '2026-12-14 12:20:00'), '1時間59分は表示しない');
        $this->assertSame(['last' => '2026-12-14 10:20:30', 'minutes' => 120], hc_stale('2026-12-14 10:20:30', '2026-12-14 12:20:30'));
        $this->assertSame(['last' => '2026-12-14 07:20:00', 'minutes' => 190], hc_stale('2026-12-14 07:20:00', '2026-12-14 10:30:00'));
        $this->assertSame(['last' => null, 'minutes' => null], hc_stale(null, '2026-12-14 12:00:00'), '記録が無い');
    }

    public function testNotJudgedAtNight(): void
    {
        // 夜間は間隔が空いても出さない
        $this->assertNull(hc_stale('2026-12-13 22:20:00', '2026-12-14 03:00:00'));
        $this->assertNull(hc_stale('2026-12-13 22:20:00', '2026-12-14 08:29:59'));
        $this->assertNull(hc_stale(null, '2026-12-14 05:00:00'));
        // 朝 8:30 からは判定する(夜のあいだに止まっていれば、朝に出る)
        $this->assertNotNull(hc_stale('2026-12-13 22:20:00', '2026-12-14 08:30:00'));
        // 夜も毎時動いていれば、朝 8:30 には出ない
        $this->assertNull(hc_stale('2026-12-14 08:20:00', '2026-12-14 08:30:00'));
        // 23時台(当日中)は判定する
        $this->assertNotNull(hc_stale('2026-12-13 21:20:00', '2026-12-13 23:30:00'));
    }

    public function testLastRecordedIsTheNewestRecord(): void
    {
        $pdo = new MysqlCompatPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->assertNull(hc_last_recorded($pdo));
        hc_record($pdo, '2026-12-13', 'results', 'ok', '', false, '2026-12-14 09:20:10');
        hc_record($pdo, '2026-12-14', 'blocked', 'ok', '', false, '2026-12-14 10:20:30');
        hc_record($pdo, '2026-12-14', 'racelist', 'ok', '', false, '2026-12-14 08:20:00');
        $this->assertSame('2026-12-14 10:20:30', hc_last_recorded($pdo));
    }

    public function testShownAtTheTopOfTheAdminPageWithoutNotifications(): void
    {
        $admin = file_get_contents(dirname(__DIR__) . '/admin.php');
        $box = strpos($admin, 'id="hc-stale"');
        $this->assertNotFalse($box);
        $this->assertLessThan(strpos($admin, '<nav class="toc"'), $box, '目次より上(ページの一番上)');
        $this->assertGreaterThan(strpos($admin, '<h2 class="section-title">管理画面</h2>'), $box);
        $this->assertStringContainsString('hc_stale(hc_last_recorded($pdo), $now)', file_get_contents(dirname(__DIR__) . '/admin_status_lib.php'));
        $this->assertStringContainsString("(new DateTime('now', new DateTimeZone('Asia/Tokyo')))", $admin);
        // 通知は増やさない(healthcheck.py・ワークフローは変えない)
        $this->assertStringNotContainsString('hc_stale', file_get_contents(dirname(__DIR__) . '/healthcheck.py'));
    }
}
