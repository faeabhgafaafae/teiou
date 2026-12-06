<?php
use PHPUnit\Framework\TestCase;

/** audit_balance_odds.php(オッズ無しでバランスを作ったレースの原因の調査。読み取り専用) */
final class AuditBalanceOddsTest extends TestCase
{
    private function src(): string
    {
        return str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/audit_balance_odds.php'));
    }

    public function test_admin_only_and_read_only(): void
    {
        $s = $this->src();
        $this->assertLessThan(strpos($s, 'get_db()'), strpos($s, "require_admin_or_api_key(\$_GET['api_key'] ?? '')"), '管理者かキーが先');
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER)\b/', $s, 'DB に書かない');
        foreach (['no_odds', 'partial_odds', 'drift', 'no_snapshot'] as $c) $this->assertStringContainsString("'$c'", $s);
        $this->assertStringContainsString("odds_snapshot_get(\$pdo, (int)\$rid, 'pred')", $s, '買い目を作った時点のオッズと比べる');
        $this->assertStringContainsString('hc_race_rows($pdo, $date, BALANCE_MAX_ODDS)', $s, 'health_check と同じ判定のレースを調べる');
    }

    public function test_not_linked_from_public_pages(): void
    {
        foreach (glob(dirname(__DIR__) . '/*.php') as $f) {
            if (basename($f) === 'audit_balance_odds.php') continue;
            $this->assertDoesNotMatchRegularExpression('/(href|action|src)=\S*audit_balance_odds/', file_get_contents($f), basename($f));
        }
    }
}
