<?php
use PHPUnit\Framework\TestCase;

/**
 * 設計メモ・討論の記録(docs/)と研究用スクリプト(research/)を公開サイトに出さない(2026-12-05〜)。
 *  - deploy.yml の FTP アップロード対象から外す
 *  - 以前にアップロード済みのものが残っていても .htaccess で 403 にする
 */
final class NonPublicDirsTest extends TestCase
{
    private function src(string $f): string
    {
        return file_get_contents(dirname(__DIR__) . '/' . $f);
    }

    public function test_deploy_excludes_docs_and_research(): void
    {
        $yml = $this->src('.github/workflows/deploy.yml');
        foreach (['docs/**', 'research/**', 'tools/**', 'data/**'] as $p) {
            $this->assertMatchesRegularExpression('/^\s+' . preg_quote($p, '/') . '\s*$/m', $yml, "deploy.yml の exclude に $p");
        }
    }

    public function test_htaccess_denies_docs_and_research(): void
    {
        $ht = $this->src('.htaccess');
        $this->assertStringContainsString('RewriteRule ^(docs|research)(/|$) - [F,L]', $ht);
        $re = '#^(docs|research)(/|$)#';
        foreach (['docs/predict_experiment_20261205.md', 'docs/debate/2026-12-05/r1_codex.md', 'research/x.py', 'docs'] as $path) {
            $this->assertMatchesRegularExpression($re, $path, $path);
        }
        foreach (['index.php', 'docsearch.php', 'style.css'] as $path) {
            $this->assertDoesNotMatchRegularExpression($re, $path, $path);
        }
    }
}
