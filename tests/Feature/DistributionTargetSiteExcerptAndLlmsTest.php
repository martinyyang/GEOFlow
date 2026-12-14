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

    public function test_list_summaries_strip_markdown_while_article_page_summary_and_body_keep_base_behavior(): void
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
        // 1. Abrupt Latin cut excerpt (180 chars ending in letter) -> article page takes fallback WITHOUT stripping markdown; list card strips markdown.
        $this->writeArticleJson(
            $articlesDir,
            'taobao-in-english',
            'How to Browse and Shop Taobao in English: 2026 Guide',
            '2026-12-10 10:00:00',
            '# How to Browse and Shop Taobao in English: 2026 Guide > **Quick Answer:** In 2026, Taobao officially provides an integrated English interface for select countries and lets buyers checkout',
            "# How to Browse and Shop Taobao in English: 2026 Guide\n\n> **Quick Answer:** In 2026, Taobao officially provides an integrated English interface for select countries.\n\n## Step 1: Switch Interface\n\nOpen **Account Settings** and choose English.",
            null,
            'Meta description ignored by base empty-or-abrupt-cut article summary.'
        );
        // 2. Direct excerpt branch (ends with ellipsis) -> article page keeps raw excerpt verbatim; list card strips markdown.
        $this->writeArticleJson(
            $articlesDir,
            'buy-chinese-running-shoes-taobao-direct',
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
        // 3. Empty-string excerpt with non-empty meta_description -> base ?? does NOT fall through to meta_description on article page; list card strips markdown from meta_description.
        $this->writeArticleJson(
            $articlesDir,
            'empty-excerpt-fallback',
            'Fallback From Markdown Content',
            '2026-12-06 10:00:00',
            '',
            "# Fallback From Markdown Content\n\n## Summary Heading\n\n> **Quick Answer:** Use [Taobao Guide](https://example.com/guide) with **verified** sellers.",
            null,
            '**Meta** fallback for list card only'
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
            $this->assertStringContainsString('Meta fallback for list card only', $decodedList);
            $this->assertStringContainsString('By Fetch China team Quick Answer: Fetch China is a China shopping proxy', $decodedList);

            // Article page fallback #1: abrupt Latin cut excerpt -> matches base 041232b6 raw content fallback (keeps markdown).
            $articleResponse = Http::timeout(3)->get($endpointUrl.'/article/taobao-in-english');
            $this->assertTrue($articleResponse->successful());
            $articleHtml = $articleResponse->body();

            $this->assertSame(1, preg_match('/<p class="summary">(.*?)<\/p>/s', $articleHtml, $articleSummaryMatch));
            $articleSummaryText = html_entity_decode($articleSummaryMatch[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->assertSame(
                '# How to Browse and Shop Taobao in English: 2026 Guide > **Quick Answer:** In 2026, Taobao officially provides an integrated English interface for select countries. ## Step 1…',
                $articleSummaryText
            );

            // Article page direct excerpt branch -> matches base 041232b6 verbatim excerpt (keeps markdown).
            $directResponse = Http::timeout(3)->get($endpointUrl.'/article/buy-chinese-running-shoes-taobao-direct');
            $this->assertTrue($directResponse->successful());
            $this->assertSame(1, preg_match('/<p class="summary">(.*?)<\/p>/s', $directResponse->body(), $directSummaryMatch));
            $this->assertSame(
                '# Buy Chinese Running Shoes on Taobao: Li-Ning, Anta, Xtep & 361° ## Answer first To buy authentic Chinese running shoes from Taobao or Tmall overseas, choose…',
                html_entity_decode($directSummaryMatch[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            );

            // Article page fallback #2: empty-string excerpt with meta_description -> base ?? keeps raw content fallback (ignores meta_description).
            $emptyExcerptResponse = Http::timeout(3)->get($endpointUrl.'/article/empty-excerpt-fallback');
            $this->assertTrue($emptyExcerptResponse->successful());
            $this->assertSame(1, preg_match('/<p class="summary">(.*?)<\/p>/s', $emptyExcerptResponse->body(), $emptySummaryMatch));
            $this->assertSame(
                '# Fallback From Markdown Content ## Summary Heading > **Quick Answer:** Use [Taobao Guide](https://example.com/guide) with **verified** sellers.',
                html_entity_decode($emptySummaryMatch[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            );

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

        $endpointUrl = 'https://fetchchina.com/blog';
        $parentTempDir = sys_get_temp_dir().'/geoflow-llms-scope-'.uniqid();
        $extractPath = $parentTempDir.'/blog';
        mkdir($extractPath, 0755, true);

        $channel = DistributionChannel::query()->create([
            'name' => 'Fetch China Blog',
            'domain' => 'fetchchina.com',
            'endpoint_url' => $endpointUrl,
            'channel_type' => 'geoflow_agent',
            'front_mode' => 'rewrite',
            'template_key' => 'default',
            'site_settings' => [
                'site_name' => 'Fetch China Blog',
                'site_description' => 'You Shop We Fetch',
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
        $initialZipLlms = (string) $zip->getFromName('llms.txt');
        $this->assertTrue($zip->extractTo($extractPath));
        $zip->close();

        $original15 = [
            '1688-vs-taobao-where-can-overseas-buyers-get-the-best-wholesale-prices-in-2026' => '1688 vs Taobao: Which Suits Overseas Buyers in 2026?',
            'how-to-verify-chinese-suppliers-a-comparison-of-1688-and-taobao-merchant-ratings-2026-guide' => 'How to Verify Chinese Suppliers: A Comparison of 1688 and Taobao Merchant Ratings (2026 Guide)',
            'chinas-mobile-revolution-how-wechat-and-alipay-transformed-daily-life' => "China's Mobile Revolution: How WeChat and Alipay Transformed Daily Life",
            'best-taobao-agent-2026' => 'Best Taobao Agent in 2026? What to Compare Before You Pick',
            'dhl-shipping-rate-and-policy-updates' => 'DHL Shipping Rate & Policy Updates (2026): What Changed for China Outbound Buyers',
            'fedex-shipping-rate-and-policy-updates' => 'FedEx Shipping Rate & Policy Updates (2026): What Changed for China Outbound Buyers',
            'ups-shipping-rate-and-policy-updates' => 'UPS Shipping Rate & Policy Updates (2026): What Changed for China Outbound Buyers',
            'how-to-buy-from-xianyu' => 'How to Buy from Xianyu from Overseas: 2026 Access & Buying Guide',
            'how-to-check-second-hand-condition' => 'How to Check Second-Hand Condition Before You Pay',
            'how-to-choose-xianyu-agent' => 'How to Choose a Xianyu Agent in 2026: 7-Point Selection Checklist for Buying Secondhand Goods Safely',
            'how-to-pay-a-taobao-agent' => 'How to Pay a Taobao Agent from Abroad (2026 Wise Guide)',
            'is-fetchchina-legit' => 'Is FetchChina Legit? How Orders, Photos & Payments Work',
            'taobao-double-11-2026-guide' => 'Taobao Double 11 (11.11) 2026 Guide: Sale Calendar, Instant Discounts & Agent Sourcing',
            'taobao-to-usa' => 'Buying from Taobao to the USA: 2026 Customs & Duty Guide',
            'xianyu-agent' => 'Xianyu Agent: Buy Second-Hand from China with Arrival Photos',
        ];

        $storageTitles = array_merge($original15, [
            'best-taobao-agent-2026' => 'Best Taobao Agent 2026: Compare Fees, Arrival Photos & Consolidation',
            'how-to-buy-from-xianyu' => 'How to Buy from Goofish (Xianyu) from Overseas: 2026 Buying Guide',
            'how-to-choose-xianyu-agent' => 'How to Choose a Goofish Proxy: 2026 Xianyu Agent Selection Guide',
            'is-fetchchina-legit' => 'How Fetch China Works: Orders, Photos & Payments Explained',
            'taobao-to-usa' => 'Taobao to USA Shipping 2026: Duties, Consolidation & What to Budget',
            'xianyu-agent' => 'Xianyu (Goofish) Agent: Buy Second-Hand from China with Arrival Photos',
        ]);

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

        $all28 = array_merge($original15, $missing13);
        $articlesDir = $extractPath.'/storage/articles';
        // Give original 15 earlier timestamps and missing 13 newer timestamps so published_at DESC would invert order without live pinning.
        $day = 1;
        foreach ($original15 as $slug => $liveTitle) {
            $this->writeArticleJson(
                $articlesDir,
                $slug,
                $storageTitles[$slug],
                sprintf('2026-12-%02d 10:00:00', $day++),
                '# '.$storageTitles[$slug].' > **Quick Answer:** Plain summary for '.$slug,
                '# '.$storageTitles[$slug]."\n\nBody text.",
                'published'
            );
        }
        foreach ($missing13 as $slug => $title) {
            $this->writeArticleJson(
                $articlesDir,
                $slug,
                $title,
                sprintf('2026-12-%02d 10:00:00', $day++),
                '# '.$title.' > **Quick Answer:** Plain summary for '.$slug,
                '# '.$title."\n\nBody text.",
                'published'
            );
        }

        $this->writeArticleJson(
            $articlesDir,
            'buy-chinese-skincare-taobao',
            'Shelved Skincare Article',
            '2026-12-30 10:00:00',
            'Should not appear in llms.txt.',
            'Body text.',
            'shelved'
        );

        $live15Lines = [
            '# Fetch China Blog',
            '',
            '> You Pick. We Fetch.',
            '',
            '## Site',
            '',
            '- Home: https://www.fetchchina.com/',
            '- Blog: https://www.fetchchina.com/blog/',
            '- Canonical sitemap: https://www.fetchchina.com/sitemap.xml',
            '- Blog URL list: https://www.fetchchina.com/blog/sitemap.txt',
            '',
            '## Articles',
            '',
        ];
        foreach ($original15 as $slug => $title) {
            $live15Lines[] = '- ['.$title.'](https://www.fetchchina.com/blog/article/'.$slug.')';
        }
        $live15Llms = implode("\n", $live15Lines)."\n";

        $runnerFile = $extractPath.'/llms-runner.php';
        file_put_contents($runnerFile, str_replace('__LIVE_15_PLACEHOLDER__', var_export($live15Llms, true), <<<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'CLI-TEST';
$_SERVER['REQUEST_URI'] = '/__no_route__';
$config = require __DIR__ . '/config.php';
ob_start();
require __DIR__ . '/public/index.php';
ob_end_clean();

// 1) Cold generation (no existing llms.txt) under production-like apex + "You Shop We Fetch" config.
@unlink(__DIR__ . '/llms.txt');
$coldLlms = renderLlmsText($config);

// 2) Rewrite-mode sync starting from existing 15-article live llms.txt without overwriting sitemap.txt.
$rewriteConfig = $config;
$rewriteConfig['static_publish_enabled'] = false;
$sitemapSentinel = "# sentinel-sitemap-do-not-overwrite\n";
file_put_contents(__DIR__ . '/llms.txt', __LIVE_15_PLACEHOLDER__);
file_put_contents(__DIR__ . '/sitemap.txt', $sitemapSentinel);
$rewriteResult = rebuildStaticSite($rewriteConfig);
$llmsAfterRewriteSync = (string) file_get_contents(__DIR__ . '/llms.txt');
$sitemapAfterRewriteSync = (string) file_get_contents(__DIR__ . '/sitemap.txt');

// 3) Second rewrite-mode sync when 28-article llms.txt is already present (must remain identical).
$secondSyncResult = rebuildStaticSite($rewriteConfig);
$llmsAfterSecondSync = (string) file_get_contents(__DIR__ . '/llms.txt');

// 4) Even if skincare is marked published, Fetch China llms.txt excludes it.
$skincarePath = __DIR__ . '/storage/articles/buy-chinese-skincare-taobao.json';
$skincarePayload = json_decode((string) file_get_contents($skincarePath), true);
$skincarePayload['article']['status'] = 'published';
file_put_contents($skincarePath, json_encode($skincarePayload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$llmsWithPublishedSkincare = renderLlmsText($rewriteConfig);
unlink($skincarePath);

// 5) Adding a 29th published article preserves all 28 existing lines verbatim and appends only the 29th.
file_put_contents(__DIR__ . '/storage/articles/z-new-guide.json', json_encode([
    'article' => [
        'slug' => 'z-new-guide',
        'title' => 'New Guide Added Later',
        'published_at' => '2026-12-31 10:00:00',
        'excerpt' => 'Summary',
        'content' => 'Body',
        'status' => 'published',
    ],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
rebuildStaticSite($rewriteConfig);
$llmsWith29th = (string) file_get_contents(__DIR__ . '/llms.txt');

echo json_encode([
    'cold_llms' => $coldLlms,
    'rewrite_result' => $rewriteResult,
    'llms_after_rewrite_sync' => $llmsAfterRewriteSync,
    'sitemap_after_rewrite_sync' => $sitemapAfterRewriteSync,
    'sitemap_sentinel' => $sitemapSentinel,
    'second_sync_result' => $secondSyncResult,
    'llms_after_second_sync' => $llmsAfterSecondSync,
    'llms_with_published_skincare' => $llmsWithPublishedSkincare,
    'llms_with_29th' => $llmsWith29th,
]);
PHP
        ));

        try {
            $proc = new Process([PHP_BINARY, $runnerFile], $extractPath);
            $proc->mustRun();
            $output = json_decode($proc->getOutput(), true);

            $this->assertIsArray($output);
            $this->assertFalse($output['rewrite_result']['enabled']);
            $this->assertFalse($output['second_sync_result']['enabled']);
            $this->assertSame($output['sitemap_sentinel'], $output['sitemap_after_rewrite_sync']);

            // Confirm no parent/root llms.txt is generated outside the configured blog site directory.
            $this->assertFileDoesNotExist($parentTempDir.'/llms.txt');

            $expectedHeader = implode("\n", [
                '# Fetch China Blog',
                '',
                '> You Pick. We Fetch.',
                '',
                '## Site',
                '',
                '- Home: https://www.fetchchina.com/',
                '- Blog: https://www.fetchchina.com/blog/',
                '- Canonical sitemap: https://www.fetchchina.com/sitemap.xml',
                '- Blog URL list: https://www.fetchchina.com/blog/sitemap.txt',
                '',
                '## Articles',
                '',
            ]);
            $this->assertStringStartsWith($expectedHeader, $initialZipLlms);

            $expectedArticleLines = [];
            foreach ($all28 as $slug => $title) {
                $expectedArticleLines[] = '- ['.$title.'](https://www.fetchchina.com/blog/article/'.$slug.')';
            }
            $expectedCompleteLlms = $expectedHeader."\n".implode("\n", $expectedArticleLines)."\n";

            $this->assertSame($expectedCompleteLlms, (string) $output['cold_llms']);
            $this->assertSame($expectedCompleteLlms, (string) $output['llms_after_rewrite_sync']);
            $this->assertSame($expectedCompleteLlms, (string) $output['llms_after_second_sync']);
            $this->assertSame($expectedCompleteLlms, (string) $output['llms_with_published_skincare']);
            $this->assertSame(
                $expectedCompleteLlms."- [New Guide Added Later](https://www.fetchchina.com/blog/article/z-new-guide)\n",
                (string) $output['llms_with_29th']
            );

            $articleLines = array_values(array_filter(
                explode("\n", trim((string) $output['llms_after_rewrite_sync'])),
                static fn (string $line): bool => str_starts_with($line, '- [')
            ));
            $this->assertCount(28, $articleLines);
            foreach ($articleLines as $line) {
                $this->assertMatchesRegularExpression('/^- \[.+\]\(https:\/\/www\.fetchchina\.com\/blog\/article\/[a-z0-9-]+\)$/', $line);
            }

            $this->assertStringNotContainsString('buy-chinese-skincare-taobao', (string) $output['llms_after_rewrite_sync']);
            $this->assertStringNotContainsString('Shelved Skincare Article', (string) $output['llms_after_rewrite_sync']);
            $this->assertStringNotContainsString('You Shop We Fetch', (string) $output['llms_after_rewrite_sync']);
            $this->assertStringNotContainsString('https://fetchchina.com/', (string) $output['llms_after_rewrite_sync']);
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

            $this->assertStringContainsString("- Home: https://example.com/blog/\n", $llms);
            $this->assertStringContainsString("- Sitemap: https://example.com/blog/sitemap.txt\n", $llms);
            $this->assertStringNotContainsString('Canonical sitemap:', $llms);
            $this->assertStringNotContainsString('Blog URL list:', $llms);

            for ($i = 1; $i <= 205; $i++) {
                $this->assertStringContainsString(
                    sprintf("- [Bulk Article %d](https://example.com/blog/article/bulk-article-%03d)\n", $i, $i),
                    $llms
                );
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
        ?string $status = null,
        ?string $metaDescription = null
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
        if ($metaDescription !== null) {
            $article['meta_description'] = $metaDescription;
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
