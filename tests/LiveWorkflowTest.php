<?php
use PHPUnit\Framework\TestCase;

/**
 * live.yml の実行どうしが途中で止め合わない(2026-12-06〜)。
 * 直前情報・オッズ / 締切前の予想生成 / 日中の結果取り込み はジョブごとのグループで順番待ち。
 * GitHub の予備の定期起動は、cron-job.org からの起動が直近にあれば何もしない。
 */
final class LiveWorkflowTest extends TestCase
{
    private function yml(): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/.github/workflows/live.yml'));
    }

    /** ジョブ名 → そのジョブの定義の文字列 */
    private function jobs(): array
    {
        $s = $this->yml();
        $body = substr($s, strpos($s, "\njobs:\n") + 7);
        $parts = preg_split('/^  ([a-z_]+):\n/m', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) $out[$parts[$i]] = $parts[$i + 1];
        return $out;
    }

    public function test_no_workflow_level_cancel_in_progress(): void
    {
        $s = $this->yml();
        $head = substr($s, 0, strpos($s, "\njobs:\n"));
        $this->assertDoesNotMatchRegularExpression('/^concurrency:/m', $head, 'ワークフロー全体の concurrency は使わない');
        $this->assertStringNotContainsString('cancel-in-progress: true', $s, '実行中のジョブを途中で止めない');
    }

    public function test_each_job_queues_in_its_own_group(): void
    {
        $jobs = $this->jobs();
        $groups = ['scrape_live' => 'live-scrape', 'pregenerate_upcoming' => 'live-pregen', 'fetch_results_live' => 'live-results'];
        foreach ($groups as $job => $group) {
            $this->assertArrayHasKey($job, $jobs);
            $this->assertStringContainsString("concurrency:\n      group: $group\n      cancel-in-progress: false", $jobs[$job], "$job は $group で順番待ち");
            $this->assertStringContainsString('needs: gate', $jobs[$job]);
            $this->assertStringContainsString("if: \${{ !cancelled() && (github.event_name != 'schedule' || needs.gate.outputs.run != 'false') }}", $jobs[$job],
                'cron-job.org からの起動では gate を待たずに動き、予備の定期起動では gate が「動かさない」としたときだけ止める');
        }
        $this->assertCount(count($groups), array_unique($groups), '結果取り込みは直前情報・オッズと別のグループ');
    }

    public function test_schedule_gate_skips_when_dispatch_was_recent(): void
    {
        $gate = $this->jobs()['gate'] ?? '';
        $this->assertStringContainsString("if: github.event_name == 'schedule'", $gate, 'gate は予備の定期起動のときだけ');
        $this->assertStringContainsString('-e workflow_dispatch -L 1', $gate, '直近の cron-job.org からの起動を見る');
        $this->assertStringContainsString("RECENT_MIN: '20'", $gate);
        $this->assertStringContainsString('run=true', $gate, '確かめられなかったときは動かす側');
        $this->assertStringContainsString('actions: read', $gate);
        $this->assertStringContainsString("schedule:\n", $this->yml(), '予備の定期起動そのものは残す');
    }
}
