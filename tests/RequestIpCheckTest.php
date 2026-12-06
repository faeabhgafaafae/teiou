<?php
use PHPUnit\Framework\TestCase;

/** request_ip_check.php(本番の REMOTE_ADDR / X-Forwarded-For の確認用。管理者・キーのみ) */
final class RequestIpCheckTest extends TestCase
{
    public function test_admin_only_and_no_db(): void
    {
        $s = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/request_ip_check.php'));
        $this->assertStringContainsString("require_admin_or_api_key(\$_GET['api_key'] ?? '')", $s);
        $this->assertLessThan(strpos($s, 'foreach ($keys'), strpos($s, 'require_admin_or_api_key'), '管理者かキーが先');
        $this->assertStringNotContainsString('get_db', $s, 'DB を使わない');
        $this->assertStringNotContainsString('Access-Control-Allow-Origin', $s);
    }

    public function test_not_linked_from_public_pages(): void
    {
        foreach (array_merge(glob(dirname(__DIR__) . '/*.php'), glob(dirname(__DIR__) . '/*.html'), glob(dirname(__DIR__) . '/*.js')) as $f) {
            if (basename($f) === 'request_ip_check.php') continue;
            $this->assertDoesNotMatchRegularExpression('/((href|action|src)=\S*|fetch\(\s*.)request_ip_check/', file_get_contents($f), basename($f));
        }
    }
}
