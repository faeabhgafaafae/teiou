<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../strategy_detail_lib.php';
require_once __DIR__ . '/../official_settlement_lib.php';

/** レース画面の払戻を公式の払戻金で出す(2026-12-29〜。strategy_detail_lib.php) */
final class StrategyDetailPayoutTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new MysqlCompatPdo('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE races (id INTEGER PRIMARY KEY, date TEXT, venue TEXT, race_no INTEGER, scheduled_time TEXT)',
            'CREATE TABLE results (race_id INTEGER, lane INTEGER, player_id INTEGER, actual_rank INTEGER)',
            'CREATE TABLE strategies (id INTEGER PRIMARY KEY AUTOINCREMENT, race_id INTEGER, strategy_type TEXT, combinations TEXT,
                stakes TEXT, stake_scheme TEXT, model_ref TEXT, created_at TEXT, updated_at TEXT, UNIQUE (race_id, strategy_type))',
            'CREATE TABLE strategy_results (id INTEGER PRIMARY KEY AUTOINCREMENT, strategy_id INTEGER UNIQUE, race_id INTEGER,
                is_hit INTEGER, payout INTEGER, cost INTEGER, stake_scheme TEXT, model_ref TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)',
            'CREATE TABLE race_payouts (race_id INTEGER, bet_type TEXT, combo TEXT, amount INTEGER, popularity INTEGER)',
            'CREATE TABLE odds_3t (race_id INTEGER, combo TEXT, odds REAL)',
            "INSERT INTO races VALUES (1, '2026-12-29', '芦屋', 12, '14:30')",
            "INSERT INTO odds_3t VALUES (1, '1-3-4', 141.5), (1, '1-4-3', 50.0), (1, '2-1-3', 30.0)",
        ] as $q) $this->pdo->exec($q);
        $this->strategy('一撃重視', ['1-3-4', '1-4-3'], [500, 700]);
        $this->strategy('的中特化', ['2-1-3', '1-4-3'], [600, 600]);
    }

    private function strategy(string $type, array $combos, array $stakes, string $at = '2026-12-29 14:00:00'): void
    {
        $this->pdo->prepare('INSERT INTO strategies (race_id, strategy_type, combinations, stakes, stake_scheme, created_at, updated_at) VALUES (1, ?, ?, ?, ?, ?, ?)')
            ->execute([$type, json_encode($combos), json_encode($stakes), 'prob', $at, $at]);
    }

    private function finish(): void { $this->pdo->exec('INSERT INTO results VALUES (1, 1, 11, 1), (1, 3, 13, 2), (1, 4, 14, 3)'); }

    private function detail(): array
    {
        $p = strategy_detail_payload($this->pdo, '芦屋', '2026-12-29', 12, '2026-12-29 15:00:00');
        $p['s'] = array_column($p['strategies'], null, 'strategy_type');
        return $p;
    }

    public function test_hit_uses_official_payout_not_odds(): void
    {
        $this->finish();
        // 公式の払戻がまだ無い: 的中は分かるが金額は返さない
        $p = $this->detail();
        $this->assertSame('pending', $p['payout_status']);
        $this->assertTrue($p['s']['一撃重視']['is_hit']);
        $this->assertNull($p['s']['一撃重視']['hit_payout']);
        $this->assertNull($p['s']['一撃重視']['combinations'][0]['payout']);
        $this->assertSame([['combo' => '1-3-4', 'amount' => null]], $p['hits']);

        // 12/29 芦屋12R: 公式 17,360円 × 500円 = 86,800円(オッズ 141.5 × 500 = 70,750円ではない)
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-3-4', 17360, 40)");
        $p = $this->detail();
        $this->assertSame('official', $p['payout_status']);
        $hit = $p['s']['一撃重視'];
        $this->assertSame(86800, $hit['hit_payout']);
        $this->assertSame(86800, $hit['combinations'][0]['payout']);
        $this->assertSame(17360, $hit['combinations'][0]['official']);
        $this->assertFalse($hit['combinations'][1]['is_hit']);
        $this->assertSame(50.0, $hit['combinations'][1]['odds'], '外れた組のオッズは今までどおり');
        $this->assertFalse($p['s']['的中特化']['is_hit']);
        $this->assertNull($p['s']['的中特化']['hit_payout']);
        $this->assertSame([['combo' => '1-3-4', 'amount' => 17360]], $p['hits']);
        $this->assertSame(['的中特化', '一撃重視'], array_column($p['strategies'], 'strategy_type'), '並びは今までどおり');
    }

    public function test_dead_heat_and_refund_match_settlement(): void
    {
        $this->finish();
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-3-4', 17360, 40), (1, '3連単', '1-4-3', 2050, 9)");
        lane_status_save($this->pdo, '2026-12-29', [['date' => '2026-12-29', 'venue' => '芦屋', 'race_no' => 12, 'lane' => 2, 'code' => 'F0']]);
        $this->assertSame('ok', official_settle_race($this->pdo, 1));

        $p = $this->detail();
        $this->assertCount(2, $p['hits'], '同着は両方の組');
        $this->assertSame(86800 + 14350, $p['s']['一撃重視']['hit_payout']);
        $t = $p['s']['的中特化'];
        $this->assertSame(12300 + 600, $t['payout'], '返還を払戻に含める');
        $this->assertSame(600, $t['refund']);
        $this->assertTrue($t['combinations'][0]['refund']);
        $this->assertFalse($t['combinations'][0]['is_hit'], '返還は的中にしない');

        $c = race_payout_check($this->pdo, '2026-12-29', '2026-12-29');
        $this->assertSame(0, $c['diff_count']);
        $this->assertSame(['races' => 1, 'strategies' => 2, 'hits' => 2, 'refunds' => 1, 'uncounted' => 0,
                           'payout_page' => 114050, 'payout_settled' => 114050], $c['days']['2026-12-29']);
        // 差があれば見つかる
        $this->pdo->exec('UPDATE strategy_results SET payout = payout - 1 WHERE is_hit = 1');
        $this->assertSame(2, race_payout_check($this->pdo, '2026-12-29', '2026-12-29')['diff_count']);
    }

    public function test_uncounted_and_stake_mismatch(): void
    {
        $this->finish();
        $this->pdo->exec("INSERT INTO race_payouts VALUES (1, '3連単', '1-3-4', 17360, 40)");
        $this->strategy('バランス', ['1-3-4'], [500], '2026-12-29 14:31:00');   // 締切後
        $u = $this->detail()['s']['バランス'];
        $this->assertTrue($u['uncounted']);
        $this->assertFalse($u['is_hit']);
        $this->assertNull($u['hit_payout']);
        $this->assertTrue($u['combinations'][0]['matched']);
        $this->assertSame(86800, $u['combinations'][0]['payout'], '結果と一致した行も公式の払戻');

        // 賭け金の数が合わなければ1点100円(清算と同じ)
        $r = strategy_result_row(['1-3-4', '1-4-3'], [500], [], race_result_view($this->pdo, 1));
        $this->assertSame([200, 17360], [$r['total_cost'], $r['hit_payout']]);
    }

    public function test_before_result_and_deadline(): void
    {
        $p = strategy_detail_payload($this->pdo, '芦屋', '2026-12-29', 12, '2026-12-29 14:29:59');
        $this->assertFalse($p['is_finished']);
        $this->assertFalse($p['deadline_passed']);
        $this->assertNull($p['payout_status']);
        $this->assertSame(30.0, array_column($p['strategies'], null, 'strategy_type')['的中特化']['combinations'][0]['odds']);
        $this->assertTrue(strategy_detail_payload($this->pdo, '芦屋', '2026-12-29', 12, '2026-12-29 14:30:00')['deadline_passed']);
        $this->assertSame(['strategies' => []], strategy_detail_payload($this->pdo, '桐生', '2026-12-29', 1));
    }

    public function test_pages_use_shared_parts(): void
    {
        $src = function (string $f): string { return str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../' . $f)); };
        $this->assertStringContainsString('strategy_detail_payload(', $src('strategy_detail.php'));
        $this->assertStringContainsString("json_response(['error' => 'premium_required'", $src('strategy_detail.php'), '会員限定のまま');
        $this->assertStringContainsString('require_admin_or_api_key(', $src('race_payout_check.php'));
        foreach (['ai-predict.php', 'strategy.php'] as $f) {
            $s = $src($f);
            $this->assertStringContainsString('race-result.js?v=', $s, $f);
            $this->assertStringNotContainsString('予想画面を開くと生成されます', $s, $f);
            $this->assertStringNotContainsString('予想を生成すると表示されます', $s, $f);
            $this->assertStringNotContainsString('hit_odds', $s, "$f: 的中の倍率を最後に取ったオッズで出さない");
        }
        $this->assertSame(2, substr_count($src('performance.php'), "s.total_races.toLocaleString() + '件'"));
        $ht = $src('.htaccess');
        $this->assertMatchesRegularExpression('/<IfModule mod_headers\.c>\s*<FilesMatch "\\\\\.html\$">\s*Header set Cache-Control "no-cache"/', $ht);
    }
}
