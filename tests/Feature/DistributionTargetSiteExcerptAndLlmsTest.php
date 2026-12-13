<?php

namespace Tests\Feature;

use App\Models\DistributionChannel;
use App\Models\DistributionChannelSecret;
use App\Services\GeoFlow\DistributionTargetSitePackageBuilder;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class DistributionTargetSiteExcerptAndLlmsTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_and_article_summaries_strip_markdown_while_preserving_article_body_html(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive is not available.');
        }

        $port = $this->freeTcpPort();
        $baseUrl = 'http://127.0.0.1:'.$port;
        $endpointUrl = $baseUrl.'/blog';
        $extractPath = sys_get_temp_dir().'/geoflow-excerpt-plain-'.uniqid();

        $channel = DistributionChannel::query()->create([
            'name' => 'Fetch China Blog',
            'domain' => '127.0.0.1',
            'endpoint_url' => $endpointUrl,
            'channel_type' => 'geoflow_agent',
            'front_mode' => 'rewrite',
            'template_key' => 'default',
            'site_settings' => [
                'site_name' => 'Fetch China Blog',
                'html_lang' => 'en',
                'per_page' => 12,
            ],
            'status' => 'active',
        ]);
        DistributionChannelSecret::query()->create([
            'distribution_channel_id' => (int) $channel->id,
            'key_id' => 'gfk_excerpt_test',
            'secret_ciphertext' => app(ApiKeyCrypto::class)->encrypt('gfsec_excerpt_test'),
            'status' => 'active',
            'scopes' => ['frontend.capabilities'],
        ]);

        $package = app(DistributionTargetSitePackageBuilder::class)->build($channel, 'gfk_excerpt_test', 'gfsec_excerpt_test');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($package['path']));
        $this->assertTrue($zip->extractTo($extractPath));
        $zip->close();

        file_put_contents($extractPath.'/storage/site-settings.json', json_encode([
            'site_name' => 'Fetch China Blog',
            'html_lang' => 'en',
            'per_page' => 12,
        ], JSON_UNESCAPED_UNICODE));

        $articlesDir = $extractPath.'/storage/articles';
        $this->writeArticleJson(
            $articlesDir,
            'taobao-in-english',
            'How to Browse and Shop Taobao in English: 2026 Guide',
            '2026-12-10 10:00:00',
            '# How to Browse and Shop Taobao in English: 2026 Guide > **Quick Answer:** In 2026, Taobao officially provides an integrated English interface for select…',
            "# How to Browse and Shop Taobao in English: 2026 Guide\n\n> **Quick Answer:** In 2026, Taobao officially provides an integrated English interface for select countries.\n\n## Step 1: Switch Interface\n\nOpen **Account Settings** and choose English."
        );
        $this->writeArticleJson(
            $articlesDir,
            'buy-chinese-running-shoes-taobao',
            'Buy Chinese Running Shoes on Taobao: Li-Ning, Anta, Xtep & 361°',
            '2026-12-09 10:00:00',
            '# Buy Chinese Running Shoes on Taobao: Li-Ning, Anta, Xtep & 361° ## Answer first To buy authentic Chinese running shoes from Taobao or Tmall overseas, choose…',
            "## Answer first\n\nBuy directly from flagship stores."
        );
        $this->writeArticleJson(
            $articlesDir,
            'fetch-china-beginner-guide',
            "How to Buy from Taobao: Beginner's Guide to Ordering from China",
            '2026-12-08 10:00:00',
            "# How to Buy from Taobao: Beginner's Guide to Ordering from China *By Fetch China team* > **Quick Answer:** Fetch China is a China shopping proxy for Taobao…",
            "## Quick Answer\n\nPaste a listing URL to start."
        );
        $this->writeArticleJson(
            $articlesDir,
            'best-taobao-agent-2026',
            'Best Taobao Agent 2026: Compare Fees, Arrival Photos & Consolidation',
            '2026-12-07 10:00:00',
            '> FetchChina is an authentic-only agent that offers manual procurement, arrival photos, package consolidation, and Wise checkout. We do not accept PayPal. […',
            '> FetchChina is an authentic-only agent.'
        );
        $this->writeArticleJson(
            $articlesDir,
            'empty-excerpt-fallback',
            'Fallback From Markdown Content',
            '2026-12-06 10:00:00',
            '',
            "# Fallback From Markdown Content\n\n## Summary Heading\n\n> **Quick Answer:** Use [Taobao Guide](https://example.com/guide) with **verified** sellers."
        );
        $this->writeArticleJson(
            $articlesDir,
            'prose-hash-preservation',
            'Prose Hash Preservation',
            '2026-12-05 10:00:00',
            '## Ranked #1 Tooling: Compare C# SDKs and **fast** workflows > ready now.',
            '## Ranked #1 Tooling'
        );

        file_put_contents($extractPath.'/router.php', <<<'PHP'
<?php
require __DIR__ . '/public/index.php';
PHP
        );

        $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, 'router.php'], $extractPath);
        $server->start();
        config(['geoflow.outbound_private_targets' => ['127.0.0.1:'.$port]]);

        try {
            $this->waitForHttpServer($endpointUrl);

            $listResponse = Http::timeout(3)->get($endpointUrl.'/');
            $this->assertTrue($listResponse->successful());
            $listHtml = $listResponse->body();

            preg_match_all('/<p class="summary">(.*?)<\/p>/s', $listHtml, $summaryMatches);
            $this->assertCount(6, $summaryMatches[1]);

            foreach ($summaryMatches[1] as $rawSummaryHtml) {
                $summaryText = html_entity_decode($rawSummaryHtml, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $this->assertDoesNotMatchRegularExpression('/(^|\s)#{1,6}(\s|$)/u', $summaryText);
                $this->assertStringNotContainsString('##', $summaryText);
                $this->assertStringNotContainsString('**', $summaryText);
                $this->assertDoesNotMatchRegularExpression('/(^|\s)>/u', $summaryText);
                $this->assertStringNotContainsString('[…', $summaryText);
                $this->assertStringNotContainsString('](https://', $summaryText);
            }

            $decodedList = html_entity_decode($listHtml, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->assertStringContainsString('Ranked #1 Tooling: Compare C# SDKs and fast workflows ready now.', $decodedList);
            $this->assertStringContainsString('Quick Answer: Use Taobao Guide with verified sellers.', $decodedList);
            $this->assertStringContainsString('By Fetch China team Quick Answer: Fetch China is a China shopping proxy', $decodedList);

            $articleResponse = Http::timeout(3)->get($endpointUrl.'/article/taobao-in-english');
            $this->assertTrue($articleResponse->successful());
            $articleHtml = $articleResponse->body();

            $this->assertSame(1, preg_match('/<p class="summary">(.*?)<\/p>/s', $articleHtml, $articleSummaryMatch));
            $articleSummaryText = html_entity_decode($articleSummaryMatch[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->assertDoesNotMatchRegularExpression('/(^|\s)#{1,6}(\s|$)/u', $articleSummaryText);
            $this->assertStringNotContainsString('**', $articleSummaryText);
            $this->assertDoesNotMatchRegularExpression('/(^|\s)>/u', $articleSummaryText);
            $this->assertStringContainsString('Quick Answer: In 2026, Taobao officially provides', $articleSummaryText);

            // Article body HTML formatting must stay intact.
            $this->assertStringContainsString('<blockquote><p><strong>Quick Answer:</strong>', $articleHtml);
            $this->assertStringContainsString('<h2>Step 1: Switch Interface</h2>', $articleHtml);
            $this->assertStringContainsString('<strong>Account Settings</strong>', $articleHtml);
        } finally {
            $server->stop(0);
            if (is_file($package['path'])) {
                unlink($package['path']);
            }
            $this->removeDirectory($extractPath);
        }
    }

    public function test_llms_txt_lists_all_published_articles_including_13_missing_slugs_and_excludes_shelved(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive is not available.');
        }

        $endpointUrl = 'https://www.fetchchina.com/blog';
        $parentTempDir = sys_get_temp_dir().'/geoflow-llms-scope-'.uniqid();
        $extractPath = $parentTempDir.'/blog';
        mkdir($extractPath, 0755, true);

        $channel = DistributionChannel::query()->create([
            'name' => 'Fetch China Blog',
            'domain' => 'www.fetchchina.com',
            'endpoint_url' => $endpointUrl,
            'channel_type' => 'geoflow_agent',
            'front_mode' => 'static',
            'template_key' => 'default',
            'site_settings' => [
                'site_name' => 'Fetch China Blog',
                'site_description' => 'You Pick. We Fetch.',
                'html_lang' => 'en',
                'per_page' => 12,
            ],
            'status' => 'active',
        ]);
        DistributionChannelSecret::query()->create([
            'distribution_channel_id' => (int) $channel->id,
            'key_id' => 'gfk_llms_test',
            'secret_ciphertext' => app(ApiKeyCrypto::class)->encrypt('gfsec_llms_test'),
            'status' => 'active',
            'scopes' => ['frontend.capabilities'],
        ]);

        $package = app(DistributionTargetSitePackageBuilder::class)->build($channel, 'gfk_llms_test', 'gfsec_llms_test');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($package['path']));
        $this->assertTrue($zip->extractTo($extractPath));
        $zip->close();

        $missing13 = [
            'buy-chinese-running-shoes-taobao' => 'Buy Chinese Running Shoes on Taobao: Li-Ning, Anta, Xtep & 361°',
            'buy-jingdezhen-porcelain-taobao' => 'Buy Jingdezhen Porcelain on Taobao: Authentic Studio Teaware via an Agent',
            'chinese-size-chart-taobao' => 'Chinese Size Chart for Taobao: How to Convert Clothing & Shoe Sizes (cm Guide)',
            'fetch-china-beginner-guide' => "How to Buy from Taobao: Beginner's Guide to Ordering from China",
            'taobao-account-locked-overseas' => 'Taobao Account Locked Overseas? Buy Through a China Agent Instead',
            'taobao-consolidation-shipping' => 'Taobao Consolidation Shipping: Combine Parcels & Cut Volumetric Weight',
            'taobao-direct-vs-agent' => 'Taobao Direct vs Shopping Agent: When Overseas Buyers Should Use Official Shipping',
            'taobao-in-english' => 'How to Browse and Shop Taobao in English: 2026 Guide',
            'taobao-to-australia' => 'Taobao to Australia: 2026 Shipping, GST & Customs Guide',
            'taobao-to-canada' => 'Taobao to Canada: 2026 Shipping, CBSA & GST Guide',
            'taobao-vs-temu' => 'Taobao vs Temu: When to Use a Shopping Agent for Authentic Niche Hauls',
            'volumetric-weight' => 'Volumetric Weight vs Actual Weight: How Carriers Calculate Chargeable Weight (2026)',
            'warehouse-arrival-photos' => 'Warehouse Arrival Photos vs QC: What China Shopping Agents Actually Show',
        ];

        $articlesDir = $extractPath.'/storage/articles';
        $day = 28;
        foreach ($missing13 as $slug => $title) {
            $this->writeArticleJson(
                $articlesDir,
                $slug,
                $title,
                sprintf('2026-12-%02d 10:00:00', $day--),
                '# '.$title.' > **Quick Answer:** Plain summary for '.$slug,
                '# '.$title."\n\nBody text.",
                'published'
            );
        }

        $this->writeArticleJson(
            $articlesDir,
            'taobao-to-usa',
            'Taobao to USA Shipping 2026: Duties, Consolidation & What to Budget',
            '2026-12-01 10:00:00',
            '**FetchChina** > **In force:** US **de minimis** guide.',
            'Body text.',
            'published'
        );
        $this->writeArticleJson(
            $articlesDir,
            'buy-chinese-skincare-taobao',
            'Shelved Skincare Article',
            '2026-12-29 10:00:00',
            'Should not appear in llms.txt.',
            'Body text.',
            'shelved'
        );

        $runnerFile = $extractPath.'/llms-runner.php';
        file_put_contents($runnerFile, <<<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'CLI-TEST';
$_SERVER['REQUEST_URI'] = '/__no_route__';
$config = require __DIR__ . '/config.php';
ob_start();
require __DIR__ . '/public/index.php';
ob_end_clean();
$staticResult = rebuildStaticSite($config);
$staticLlms = (string) file_get_contents(__DIR__ . '/llms.txt');
$llmsRendered = renderLlmsText($config);

// Also confirm rewrite mode refreshes an existing stale llms.txt file on disk.
$rewriteConfig = $config;
$rewriteConfig['static_publish_enabled'] = false;
file_put_contents(__DIR__ . '/llms.txt', "# Stale\nNo articles have been published yet.\n");
$rewriteResult = rebuildStaticSite($rewriteConfig);
$llmsAfterRewriteSync = (string) file_get_contents(__DIR__ . '/llms.txt');
$llmsRewriteRendered = renderLlmsText($rewriteConfig);

echo json_encode([
    'static_result' => $staticResult,
    'static_llms' => $staticLlms,
    'llms_rendered' => $llmsRendered,
    'rewrite_result' => $rewriteResult,
    'llms_after_rewrite_sync' => $llmsAfterRewriteSync,
    'llms_rewrite_rendered' => $llmsRewriteRendered,
]);
PHP
        );

        try {
            $proc = new Process([PHP_BINARY, $runnerFile], $extractPath);
            $proc->mustRun();
            $output = json_decode($proc->getOutput(), true);

            $this->assertIsArray($output);
            $this->assertTrue($output['static_result']['enabled']);
            $this->assertFalse($output['rewrite_result']['enabled']);

            $staticLlms = (string) $output['static_llms'];
            $this->assertSame($output['llms_rendered'], $staticLlms);
            $this->assertSame($output['llms_rewrite_rendered'], $output['llms_after_rewrite_sync']);

            // Confirm no parent/root llms.txt is generated outside the configured blog site directory.
            $this->assertFileDoesNotExist($parentTempDir.'/llms.txt');

            $this->assertStringContainsString('# Fetch China Blog', $staticLlms);
            $this->assertStringContainsString('- Home: https://www.fetchchina.com/blog/', $staticLlms);
            $this->assertStringContainsString('- Sitemap: https://www.fetchchina.com/blog/sitemap.txt', $staticLlms);

            foreach ($missing13 as $slug => $title) {
                $expectedLink = '- ['.$title.'](https://www.fetchchina.com/blog/article/'.$slug.'/)';
                $this->assertStringContainsString($expectedLink, $staticLlms);
            }
            $this->assertStringContainsString('- [Taobao to USA Shipping 2026: Duties, Consolidation & What to Budget](https://www.fetchchina.com/blog/article/taobao-to-usa/)', $staticLlms);

            $this->assertStringNotContainsString('buy-chinese-skincare-taobao', $staticLlms);
            $this->assertStringNotContainsString('Shelved Skincare Article', $staticLlms);
            $this->assertStringNotContainsString('**Quick Answer:**', $staticLlms);
            $this->assertStringNotContainsString('**In force:**', $staticLlms);
        } finally {
            if (is_file($package['path'])) {
                unlink($package['path']);
            }
            $this->removeDirectory($parentTempDir);
        }
    }

    public function test_llms_txt_does_not_truncate_beyond_200_articles(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive is not available.');
        }

        $extractPath = sys_get_temp_dir().'/geoflow-llms-205-'.uniqid();
        $channel = DistributionChannel::query()->create([
            'name' => 'Large Blog',
            'domain' => 'example.com',
            'endpoint_url' => 'https://example.com/blog',
            'channel_type' => 'geoflow_agent',
            'front_mode' => 'rewrite',
            'template_key' => 'default',
            'site_settings' => [
                'site_name' => 'Large Blog',
                'html_lang' => 'en',
                'per_page' => 12,
            ],
            'status' => 'active',
        ]);
        DistributionChannelSecret::query()->create([
            'distribution_channel_id' => (int) $channel->id,
            'key_id' => 'gfk_llms_205',
            'secret_ciphertext' => app(ApiKeyCrypto::class)->encrypt('gfsec_llms_205'),
            'status' => 'active',
            'scopes' => ['frontend.capabilities'],
        ]);

        $package = app(DistributionTargetSitePackageBuilder::class)->build($channel, 'gfk_llms_205', 'gfsec_llms_205');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($package['path']));
        $this->assertTrue($zip->extractTo($extractPath));
        $zip->close();

        $articlesDir = $extractPath.'/storage/articles';
        for ($i = 1; $i <= 205; $i++) {
            $this->writeArticleJson(
                $articlesDir,
                sprintf('bulk-article-%03d', $i),
                'Bulk Article '.$i,
                date('Y-m-d H:i:s', strtotime('2026-01-01 00:00:00 +'.$i.' minutes')),
                'Summary for bulk article '.$i,
                'Content for bulk article '.$i
            );
        }

        $runnerFile = $extractPath.'/llms-205-runner.php';
        file_put_contents($runnerFile, <<<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'CLI-TEST';
$_SERVER['REQUEST_URI'] = '/__no_route__';
$config = require __DIR__ . '/config.php';
ob_start();
require __DIR__ . '/public/index.php';
ob_end_clean();
echo renderLlmsText($config);
PHP
        );

        try {
            $proc = new Process([PHP_BINARY, $runnerFile], $extractPath);
            $proc->mustRun();
            $llms = $proc->getOutput();

            for ($i = 1; $i <= 205; $i++) {
                $this->assertStringContainsString(sprintf('/article/bulk-article-%03d)', $i), $llms);
            }
        } finally {
            if (is_file($package['path'])) {
                unlink($package['path']);
            }
            $this->removeDirectory($extractPath);
        }
    }

    private function writeArticleJson(
        string $dir,
        string $slug,
        string $title,
        string $publishedAt,
        string $excerpt,
        string $content,
        ?string $status = null
    ): void {
        $article = [
            'slug' => $slug,
            'title' => $title,
            'published_at' => $publishedAt,
            'excerpt' => $excerpt,
            'content' => $content,
        ];
        if ($status !== null) {
            $article['status'] = $status;
        }

        file_put_contents($dir.'/'.$slug.'.json', json_encode(['article' => $article], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function freeTcpPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, $errstr);
        $address = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr(strrchr($address, ':'), 1);
    }

    private function waitForHttpServer(string $baseUrl): void
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            try {
                $response = Http::timeout(1)->get(rtrim($baseUrl, '/').'/');
                if ($response->status() < 500) {
                    return;
                }
            } catch (\Throwable) {
                usleep(100000);
            }
        }

        $this->fail('PHP runtime target server did not start.');
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir((string) $item->getPathname()) : unlink((string) $item->getPathname());
        }

        rmdir($path);
    }
}
