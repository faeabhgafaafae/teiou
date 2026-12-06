<?php
use PHPUnit\Framework\TestCase;

/**
 * 締切の直前に直前情報を取り直してから予想・買い目を固める(finalize_upcoming.py。2026-12-06 準備・本番未適用)。
 * Python のジョブなので、締切を過ぎたら触らないこと・影運用も同じ入力(api_predict.php)で作り直すことを静的に確かめる。
 */
final class FinalizeUpcomingTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_finalize_only_before_deadline_through_api_predict(): void
    {
        $py = $this->src('finalize_upcoming.py');
        // 締切まで FINAL_LO〜FINAL_HI 分のレースだけ、レースごとに1回
        $this->assertStringContainsString("FINAL_LO * 60 <= sec <= FINAL_HI * 60", $py);
        $this->assertStringContainsString("r['race_id'] not in done", $py);
        // 直前情報・オッズを取り直した後も、作り直す直前に締切までの余裕を確かめる
        $this->assertSame(2, substr_count($py, 'if not before_deadline(r, SAFETY_SEC):'));
        $this->assertLessThan(strpos($py, 'result = generate(date_str, venue, race_no)'), strrpos($py, 'if not before_deadline(r, SAFETY_SEC):'));
        // 予想は api_predict.php 経由(本番の予想・買い目と影運用の予想が同じ入力で作られる)
        $this->assertStringContainsString('from pregenerate_upcoming import generate, refresh_odds', $py);
        $api = $this->src('api_predict.php');
        $this->assertStringContainsString('shadow_persist($pdo, (int)$race_id, $sh);', $api);
        // DB に展示・ST がそろっていれば直前情報は取らない(既定)。get_pending_races.php の needs_scrape を使う
        $this->assertStringContainsString("always_beforeinfo or r.get('needs_scrape', True)", $py);
        $this->assertStringContainsString('AS needs_scrape', $this->src('get_pending_races.php'));
        // 締切を過ぎたレースは get_pending_races.php が返さない・mark_deadlines が外す
        $this->assertStringContainsString('return mark_deadlines(', $py);
    }

    public function test_job_is_wired_in_live_workflow(): void
    {
        $yml = $this->src('.github/workflows/live.yml');
        $this->assertStringContainsString('run: python finalize_upcoming.py', $yml);
        $this->assertStringContainsString('timeout-minutes: 15', $yml);
    }
}
