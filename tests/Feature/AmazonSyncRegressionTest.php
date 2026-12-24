<?php

namespace Tests\Feature;

use Amazon\Services\AmazonImportService;
use Amazon\Services\AmazonScraperService;
use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AmazonSyncRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Storage::fake('local');

        // Mock AmazonCustomScraperService so tests never hit live scraper API (R3)
        $customScraper = $this->createMock(\Amazon\Services\AmazonCustomScraperService::class);
        $customScraper->method('getBaseUrl')->willReturn('https://amazon-scraper-api.invalid');
        $customScraper->method('fullResyncProduct')->willThrowException(
            new \Exception('CAPTCHA page detected while scraping Amazon (test double)')
        );
        $customScraper->method('fetchPriceStock')->willReturn(['results' => []]);
        $customScraper->method('fetchVariantGalleryImages')->willReturn([]);
        $this->app->instance(\Amazon\Services\AmazonCustomScraperService::class, $customScraper);
    }

    public function test_sync_import_does_not_fail_with_unknown_column_last_sync_variant_changes_when_price_updates(): void
    {
        // Exercises the EXACT code path that previously threw:
        // SQLSTATE[42S22]: Column not found: 1054 Unknown column 'last_sync_variant_changes' in 'field list'
        $mockScraper = $this->createMock(AmazonScraperService::class);
        $mockScraper->method('extractAsin')->willReturn('B0SYNCTEST1');
        $mockScraper->method('getProductDetail')->willReturn([
            'asin' => 'B0SYNCTEST1',
            'title' => 'JLab Go Air Pop+ Earbuds, Dual Connect, EQ3 Sound, Black',
            'url' => 'https://www.amazon.com/dp/B0SYNCTEST1',
            'price' => 24.99,
            'original_price' => 29.99,
            'description' => '<p>Great earbuds.</p>}); }));',
            'brand' => 'JLab',
            'images' => ['https://m.media-amazon.com/images/I/test-main.jpg'],
            'variants' => [
                [
                    'asin' => 'B0SYNCTEST1',
                    'sku' => 'AMZ-B0SYNCTEST1',
                    'title' => 'Go Air Pop+ / Matte-Teal',
                    'price' => 19.99,
                    'stock' => 20,
                    'available' => true,
                    'image' => 'https://m.media-amazon.com/images/I/test-teal.jpg',
                    'attributes' => ['Option 1' => 'Go Air Pop+', 'Color' => 'Matte-Teal'],
                ],
                [
                    'asin' => 'B0SYNCTEST2',
                    'sku' => 'AMZ-B0SYNCTEST2',
                    'title' => 'Go Air Pop+ / Matte-Black',
                    'price' => 21.99,
                    'stock' => 20,
                    'available' => true,
                    'image' => 'https://m.media-amazon.com/images/I/test-black.jpg',
                    'attributes' => ['Option 1' => 'Go Air Pop+', 'Color' => 'Matte-Black'],
                ],
            ],
        ]);

        $category = \App\Models\Category::create([
            'name' => 'Electronics',
            'slug' => 'electronics',
            'status' => 'active',
        ]);

        $importService = new AmazonImportService($mockScraper);

        $product = $importService->importAmazonProduct('B0SYNCTEST1', 0.0, $category->id, 20, 'published', 'fixed', -1.0);
        $this->assertNotNull($product->id);
        $this->assertArrayNotHasKey('last_sync_variant_changes', $product->getAttributes());

        $changes = $importService->getLastSyncVariantChanges((int) $product->id);
        $this->assertCount(2, $changes['added']);

        // Force a price difference so syncLowestVariantPrice() MUST call $product->save() on re-sync
        $product->price = 99.99;
        $product->save();

        $resynced = $importService->importAmazonProduct('B0SYNCTEST1', 0.0, $category->id, 20, 'published', 'fixed', -1.0);
        $this->assertEquals(18.99, (float) $resynced->fresh()->price); // the saved -1 markup is used, no margin is added
        $this->assertEquals(-1.0, (float) $resynced->fresh()->sync_markup_value);
        $this->assertStringNotContainsString('}); }));', (string) $resynced->fresh()->description);
    }

    public function test_captcha_page_detected_returns_graceful_retryable_status_and_preserves_product(): void
    {
        $mockScraper = $this->createMock(AmazonScraperService::class);
        $mockScraper->method('extractAsin')->willReturn('B0GLQQ8JR1');
        $mockScraper->method('getProductDetail')->willThrowException(
            new \Exception('CAPTCHA page detected while scraping Amazon')
        );
        $this->app->instance(AmazonScraperService::class, $mockScraper);

        $product = Product::create([
            'name' => 'Pampers Gift Set, Disposable Diapers',
            'slug' => 'pampers-gift-set-test',
            'price' => 28.97,
            'cost_per_item' => 29.97,
            'sku' => 'AMZ-B0GLQQ8JR1',
            'stock_quantity' => 2,
            'status' => 'published',
            'is_amazon_product' => true,
            'import_source' => 'amazon',
            'amazon_asin' => 'B0GLQQ8JR1',
        ]);

        $syncService = app(AmazonSmartSyncService::class);
        $result = $syncService->syncSingleManualProduct($product);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('captcha_blocked', $result['error_code']);
        $this->assertTrue($result['retryable']);
        $this->assertStringContainsString('CAPTCHA', $result['error']);
        $this->assertEquals(28.97, (float) $product->fresh()->price);
    }

    public function test_pampers_gift_set_sync_replaces_mismatched_splashers_description(): void
    {
        $category = \App\Models\Category::create([
            'name' => 'Baby',
            'slug' => 'baby',
            'status' => 'active',
        ]);

        $mockScraper = $this->createMock(AmazonScraperService::class);
        $mockScraper->method('extractAsin')->willReturn('B0GLQQ8JR1');
        $mockScraper->method('getProductDetail')->willReturn([
            'asin' => 'B0GLQQ8JR1',
            'title' => 'Pampers Gift Set, Disposable Diapers, Sensitive Wipes, & Milestone Gifts',
            'url' => 'https://www.amazon.com/dp/B0GLQQ8JR1',
            'price' => 29.97,
            'original_price' => 29.97,
            'description' => '<p>Make a Splash with Pampers Splashers Swim Diapers Size 3, 84 Count!</p>',
            'brand' => 'Pampers',
            'images' => ['https://m.media-amazon.com/images/I/pampers-gift.jpg'],
            'variants' => [
                [
                    'asin' => 'B0GLQQ8JR1',
                    'sku' => 'AMZ-B0GLQQ8JR1',
                    'title' => 'Default Title',
                    'price' => 29.97,
                    'stock' => 20,
                    'available' => true,
                    'image' => 'https://m.media-amazon.com/images/I/pampers-gift.jpg',
                    'attributes' => [],
                ],
            ],
        ]);

        $importService = new AmazonImportService($mockScraper);
        $product = $importService->importAmazonProduct('B0GLQQ8JR1', 0.0, $category->id, 20, 'published', 'fixed', -1.0);

        $this->assertStringNotContainsString('Splashers', (string) $product->fresh()->description);
        $this->assertStringContainsString('Pampers Gift Set', (string) $product->fresh()->description);
    }

    public function test_single_variant_manual_retry_repairs_only_target_variant(): void
    {
        $product = Product::create([
            'name' => 'eos Shea Better Body Lotion- Vanilla Cashmere, 16 fl oz',
            'slug' => 'eos-lotion-test',
            'price' => 8.97,
            'cost_per_item' => 9.97,
            'sku' => 'AMZ-B0D466J46H',
            'stock_quantity' => 20,
            'status' => 'published',
            'is_amazon_product' => true,
            'import_source' => 'amazon',
            'amazon_asin' => 'B0D466J46H',
            'variant_options' => [
                ['name' => '1', 'values' => ['Vanilla Cashmere', 'Strawberry Dream']],
                ['name' => 'Option 2', 'values' => ['16 Fl Oz (Pack of 1)']],
            ],
        ]);
        \App\Models\ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'https://m.media-amazon.com/images/I/eos-main.jpg',
            'is_primary' => true,
        ]);
        $variant = \App\Models\ProductVariant::create([
            'product_id' => $product->id,
            'combination_label' => 'Strawberry Dream / 16 Fl Oz (Pack of 1)',
            'title' => null,
            'image' => '',
            'price' => 8.97,
            'stock' => 20,
            'available_quantity' => 20,
            'sku' => 'AMZ-B0D466J46H',
            'amazon_asin' => 'B0D466J46H',
        ]);

        // Stub out external HTTP call so unit test is offline-safe
        $syncService = $this->getMockBuilder(AmazonSmartSyncService::class)
            ->onlyMethods(['fetchSingleVariantDataForAsin'])
            ->getMock();
        $syncService->method('fetchSingleVariantDataForAsin')->willReturn(null);

        $res = $syncService->syncSingleVariantManual($product, $variant->id);
        $this->assertSame('success', $res['status']);
        $this->assertStringContainsString('Strawberry Dream', (string) $variant->fresh()->title);
        $this->assertNotEmpty($variant->fresh()->image);
    }

    /**
     * Regression: Admin Sync Now HTTP/controller path on a 55-variant product (Kitchen Mats / Swaddlers shape)
     * must return structured JSON, commit DB updates, update Last sync, and name deferred variants with reasons.
     */
    public function test_admin_sync_now_path_syncs_55_variant_product_with_structured_per_variant_results(): void
    {
        $baseAsin = 'B0KITCH000';
        $product = Product::create([
            'name' => 'Kitchen Mats for Floor 2PCS, Black Kitchen Rugs',
            'slug' => 'kitchen-mats-55v-' . uniqid(),
            'sku' => 'AMZ-' . $baseAsin,
            'price' => 29.99,
            'stock_quantity' => 550,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => $baseAsin,
            'amazon_synced_at' => now()->subDays(10),
        ]);

        $scrapedVariants = [];
        for ($i = 1; $i <= 55; $i++) {
            $vAsin = sprintf('B0KITCH%03d', $i);
            $color = $i % 2 === 0 ? 'Black' : 'Grey';
            $size = "{$i}x{$i}in";
            \App\Models\ProductVariant::create([
                'product_id' => $product->id,
                'combination_label' => "{$color} / {$size}",
                'title' => "Kitchen Mats for Floor 2PCS, {$color} {$size}",
                'image' => "https://m.media-amazon.com/images/I/mat{$i}.jpg",
                'price' => 29.99,
                'stock' => 10,
                'available_quantity' => 10,
                'sku' => 'AMZ-' . $vAsin,
                'amazon_asin' => $vAsin,
            ]);
            $scrapedVariants[] = [
                'asin' => $vAsin,
                'sku' => 'AMZ-' . $vAsin,
                'title' => "{$color} / {$size}",
                'product_title' => $i <= 52 ? "Kitchen Mats for Floor 2PCS, {$color} {$size}" : null,
                'title_sync_status' => $i <= 52 ? 'fetched' : 'deferred_budget',
                'price' => 24.99 + ($i * 0.1),
                'cost_price' => 24.99 + ($i * 0.1),
                'available' => true,
                'stock' => 20,
                'image' => "https://m.media-amazon.com/images/I/mat{$i}.jpg",
                'attributes' => ['Color' => $color, 'Size' => $size],
            ];
        }

        $scraperMock = $this->createMock(AmazonScraperService::class);
        $scraperMock->method('getProductDetail')->willReturn([
            'asin' => $baseAsin,
            'title' => 'Kitchen Mats for Floor 2PCS, Black Kitchen Rugs',
            'price' => 25.09,
            'cost_price' => 25.09,
            'description' => '<p>Cushioned anti-fatigue kitchen mats.</p>',
            'images' => ['https://m.media-amazon.com/images/I/mat1.jpg'],
            'variants' => $scrapedVariants,
            'brand' => 'Lahome',
            'available' => true,
            'stock' => 20,
        ]);
        $this->app->instance(AmazonScraperService::class, $scraperMock);

        $controller = app(\App\Http\Controllers\Admin\InventorySyncController::class);
        $req = \Illuminate\Http\Request::create('/api/admin/settings/inventory-sync/retry-product', 'POST', [
            'product_id' => $product->id,
        ]);
        $resp = $controller->retryProduct($req);
        $json = $resp->getData(true);

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertTrue($json['success']);
        $this->assertSame('running', $json['data']['status']);
        $this->assertCount(55, $json['data']['variant_results']);
        $this->assertCount(3, $json['data']['failed_variants']);
        $this->assertContains('deferred_by_web_time_budget', $json['data']['failed_variants'][0]['issues']);
        $this->assertNotEmpty($json['data']['background_job']);
        $this->assertSame('queued', $json['data']['background_job']['status']);
        $this->assertCount(3, $json['data']['background_job']['pending_variant_ids']);

        // Automatic background continuation via productSyncStatus(?tick=1) completes all 55 variants with NO manual Retry
        $syncStub = $this->getMockBuilder(AmazonSmartSyncService::class)
            ->onlyMethods(['fetchSingleVariantDataForAsin'])
            ->getMock();
        $syncStub->method('fetchSingleVariantDataForAsin')->willReturn(null);
        $this->app->instance(AmazonSmartSyncService::class, $syncStub);

        $pollReq = \Illuminate\Http\Request::create("/api/admin/settings/inventory-sync/product-status/{$product->id}", 'GET', [
            'tick' => '1',
        ]);
        $pollResp = $controller->productSyncStatus($pollReq, $product->id);
        $pollJson = $pollResp->getData(true);

        $this->assertSame(200, $pollResp->getStatusCode());
        $this->assertTrue($pollJson['success']);
        $this->assertSame('stale_snapshot', $pollJson['data']['job']['status']);
        $this->assertSame('stored_snapshot', $pollJson['data']['job']['source']);
        $this->assertTrue($pollJson['data']['job']['stale_snapshot']);
        $this->assertSame(55, $pollJson['data']['job']['synced_count']);
        $this->assertSame(0, $pollJson['data']['job']['pending_count']);
        $this->assertEmpty($pollJson['data']['job']['failed_variants']);
        $this->assertNotNull($product->fresh()->amazon_synced_at);
        $this->assertTrue(\Carbon\Carbon::parse($product->fresh()->amazon_synced_at)->greaterThan(now()->subMinutes(2)));
        $this->assertSame(55, $product->fresh()->variants()->count());

        // Single-variant manual retry still works when explicitly invoked
        $targetVariantId = (int) $json['data']['failed_variants'][0]['variant_id'];
        $retryReq = \Illuminate\Http\Request::create('/api/admin/settings/inventory-sync/retry-product', 'POST', [
            'product_id' => $product->id,
            'variant_id' => $targetVariantId,
        ]);
        $retryResp = $controller->retryProduct($retryReq);
        $retryJson = $retryResp->getData(true);

        $this->assertSame(200, $retryResp->getStatusCode());
        $this->assertTrue($retryJson['success']);
        $this->assertSame('success', $retryJson['data']['status']);
        $this->assertSame($targetVariantId, $retryJson['data']['variant_id']);
        $this->assertEmpty($retryJson['data']['failed_variants']);
    }

    /**
     * Regression: Resumable worker-restart test — processes batch 1 (leaves pending variants on disk),
     * simulates a worker restart, and resumes cleanly to 100% completion without duplicating variants.
     */
    public function test_background_variant_sync_survives_worker_restart_and_resumes_idempotently(): void
    {
        $product = Product::create([
            'name' => 'eos Shea Better Body Lotion - Vanilla Cashmere',
            'slug' => 'eos-resume-test-' . uniqid(),
            'sku' => 'AMZ-B0EOSBASE0',
            'price' => 8.97,
            'stock_quantity' => 100,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0EOSBASE0',
        ]);

        $variantIds = [];
        for ($i = 1; $i <= 5; $i++) {
            $v = \App\Models\ProductVariant::create([
                'product_id' => $product->id,
                'combination_label' => "Scent {$i} / 16 Fl Oz (Pack of 1)",
                'title' => null,
                'size' => null,
                'image' => "https://m.media-amazon.com/images/I/eos{$i}.jpg",
                'price' => 8.97,
                'stock' => 20,
                'available_quantity' => 20,
                'sku' => sprintf('AMZ-B0EOS0000%d', $i),
                'amazon_asin' => sprintf('B0EOS0000%d', $i),
            ]);
            $variantIds[] = $v->id;
        }

        $jobService = app(\App\Services\AmazonVariantSyncJobService::class);
        $initial = $jobService->enqueueContinuation($product, [], $variantIds, [], 'deferred_by_web_time_budget', true);
        $this->assertSame('queued', $initial['status']);
        $this->assertCount(5, $initial['pending_variant_ids']);

        // Batch 1 processes only 2 variants (simulating worker stop/restart mid-job)
        $afterBatch1 = $jobService->processNextBatch($product->id, null, 2, 10.0);
        $this->assertSame('running', $afterBatch1['status']);
        $this->assertCount(2, $afterBatch1['synced_variant_ids']);
        $this->assertCount(3, $afterBatch1['pending_variant_ids']);

        // Worker restart resumes from persisted JSON state and completes remaining 3 variants
        $afterBatch2 = $jobService->processNextBatch($product->id, null, 5, 10.0);
        $this->assertSame('stale_snapshot', $afterBatch2['status']);
        $this->assertSame('stored_snapshot', $afterBatch2['source']);
        $this->assertTrue($afterBatch2['stale_snapshot']);
        $this->assertSame(5, $afterBatch2['synced_count']);
        $this->assertSame(0, $afterBatch2['pending_count']);
        $this->assertSame(5, $product->fresh()->variants()->count());
        // Verify Size was also populated from combination_label segment
        $this->assertSame('16 Fl Oz (Pack of 1)', $product->fresh()->variants()->first()->size);
    }

    /**
     * Regression: When live Amazon scraping times out or is restricted (JLab / Lahome shape),
     * admin Sync Now returns HTTP 200 structured JSON and queues automatic snapshot-fallback completion.
     */
    public function test_admin_sync_now_queues_snapshot_fallback_when_live_scrape_is_restricted(): void
    {
        $product = Product::create([
            'name' => 'Lahome Moroccan Front Door Mat',
            'slug' => 'lahome-fallback-test-' . uniqid(),
            'sku' => 'AMZ-B0LAHOME00',
            'price' => 24.99,
            'stock_quantity' => 60,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0LAHOME00',
        ]);

        for ($i = 1; $i <= 3; $i++) {
            \App\Models\ProductVariant::create([
                'product_id' => $product->id,
                'combination_label' => "Charcoal / {$i}' X 5' (Runner)",
                'title' => null,
                'image' => "https://m.media-amazon.com/images/I/mat{$i}.jpg",
                'price' => 24.99 + $i,
                'stock' => 20,
                'available_quantity' => 20,
                'sku' => sprintf('AMZ-B0LAHOM00%d', $i),
                'amazon_asin' => sprintf('B0LAHOM00%d', $i),
            ]);
        }

        $scraperMock = $this->createMock(AmazonScraperService::class);
        $scraperMock->method('getProductDetail')->willThrowException(
            new \Exception('Unable to scrape Amazon product page for ASIN: B0LAHOME00. The upstream request timed out or was temporarily restricted by Amazon.', 429)
        );
        $this->app->instance(AmazonScraperService::class, $scraperMock);

        $controller = app(\App\Http\Controllers\Admin\InventorySyncController::class);
        $req = \Illuminate\Http\Request::create('/api/admin/settings/inventory-sync/retry-product', 'POST', [
            'product_id' => $product->id,
        ]);
        $resp = $controller->retryProduct($req);
        $json = $resp->getData(true);

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertTrue($json['success']);
        $this->assertSame('queued', $json['data']['status']);
        $this->assertTrue($json['data']['fallback_mode']);
        $this->assertCount(3, $json['data']['background_job']['pending_variant_ids']);

        // Poll tick completes all 3 variants cleanly using stored snapshot data
        $pollReq = \Illuminate\Http\Request::create("/api/admin/settings/inventory-sync/product-status/{$product->id}", 'GET', [
            'tick' => '1',
        ]);
        $pollResp = $controller->productSyncStatus($pollReq, $product->id);
        $pollJson = $pollResp->getData(true);

        $this->assertSame('stale_snapshot', $pollJson['data']['job']['status']);
        $this->assertSame('stored_snapshot', $pollJson['data']['job']['source']);
        $this->assertSame(3, $pollJson['data']['job']['synced_count']);
        $this->assertNull($product->fresh()->amazon_synced_at);
    }

    /**
     * Regression: Forced extraction timeout or PHP Throwable during admin Sync Now
     * must return a structured JSON error with the actual reason (never a generic banner or HTML 500).
     */
    public function test_admin_sync_now_surfaces_named_honest_error_on_forced_extraction_failure(): void
    {
        $product = Product::create([
            'name' => 'JLab Go Air Pop+ True Wireless Earbuds',
            'slug' => 'jlab-err-test-' . uniqid(),
            'sku' => 'AMZ-B0JLABERR1',
            'price' => 24.99,
            'stock_quantity' => 40,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0JLABERR1',
        ]);

        $scraperMock = $this->createMock(AmazonScraperService::class);
        $scraperMock->method('getProductDetail')->willThrowException(
            new \TypeError('Simulated upstream extraction TypeError on B0JLABERR1')
        );
        $this->app->instance(AmazonScraperService::class, $scraperMock);

        $controller = app(\App\Http\Controllers\Admin\InventorySyncController::class);
        $req = \Illuminate\Http\Request::create('/api/admin/settings/inventory-sync/retry-product', 'POST', [
            'product_id' => $product->id,
        ]);
        $resp = $controller->retryProduct($req);
        $json = $resp->getData(true);

        $this->assertFalse($json['success']);
        $this->assertSame('failed', $json['data']['status']);
        $this->assertStringContainsString('Simulated upstream extraction TypeError on B0JLABERR1', (string) $json['message']);
        $this->assertTrue((bool) ($json['data']['retryable'] ?? false));
    }

    /**
     * Regression: Queued sync persists on server across Admin page reload (Kitchen Mats 53v shape)
     * and is surfaced by GET /admin/settings/inventory-sync/active-jobs.
     */
    public function test_active_sync_jobs_endpoint_preserves_queued_state_across_page_reload(): void
    {
        $product = Product::create([
            'name' => 'Kitchen Mats for Floor 2PCS, Black Kitchen Rugs',
            'slug' => 'kitchen-mats-reload-' . uniqid(),
            'sku' => 'AMZ-B0RELOAD00',
            'price' => 29.99,
            'stock_quantity' => 100,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0RELOAD00',
        ]);

        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $v = \App\Models\ProductVariant::create([
                'product_id' => $product->id,
                'combination_label' => "Black / {$i}x{$i}",
                'title' => null,
                'image' => "https://m.media-amazon.com/images/I/km{$i}.jpg",
                'price' => 29.99,
                'stock' => 20,
                'available_quantity' => 20,
                'sku' => sprintf('AMZ-B0REL0000%d', $i),
                'amazon_asin' => sprintf('B0REL0000%d', $i),
            ]);
            $ids[] = $v->id;
        }

        $jobService = app(\App\Services\AmazonVariantSyncJobService::class);
        $jobService->enqueueContinuation($product, [], $ids, [], 'high_variant_async_queue', true);

        // Simulate Admin reload calling GET /active-jobs
        $controller = app(\App\Http\Controllers\Admin\InventorySyncController::class);
        $activeResp = $controller->activeSyncJobs();
        $activeJson = $activeResp->getData(true);

        $this->assertSame(200, $activeResp->getStatusCode());
        $this->assertTrue($activeJson['success']);
        $this->assertArrayHasKey($product->id, $activeJson['data']['jobs']);
        $this->assertSame('queued', $activeJson['data']['jobs'][$product->id]['status']);
        $this->assertCount(5, $activeJson['data']['jobs'][$product->id]['pending_variant_ids']);

        // Poll completes all 5 variants cleanly
        $pollReq = \Illuminate\Http\Request::create("/api/admin/settings/inventory-sync/product-status/{$product->id}", 'GET', ['tick' => '1']);
        $pollJson = $controller->productSyncStatus($pollReq, $product->id)->getData(true);
        $this->assertSame('stale_snapshot', $pollJson['data']['job']['status']);
        $this->assertSame('stored_snapshot', $pollJson['data']['job']['source']);
        $this->assertSame(5, $pollJson['data']['job']['synced_count']);
    }

    /**
     * Regression: Amazon CAPTCHA on a multi-variant product (Lahome 107v shape) completes cleanly
     * from stored scraper snapshot and reports source=stored_snapshot + snapshot_date.
     */
    public function test_captcha_on_multi_variant_product_completes_from_stored_snapshot(): void
    {
        $product = Product::create([
            'name' => 'Lahome Moroccan Front Door Mat',
            'slug' => 'lahome-captcha-snap-' . uniqid(),
            'sku' => 'AMZ-B0CAPSNAP0',
            'price' => 24.99,
            'stock_quantity' => 60,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0CAPSNAP0',
            'amazon_synced_at' => now()->subDays(10),
        ]);

        for ($i = 1; $i <= 3; $i++) {
            \App\Models\ProductVariant::create([
                'product_id' => $product->id,
                'combination_label' => "Terracotta / {$i}' X 5' (Runner)",
                'title' => null,
                'image' => "https://m.media-amazon.com/images/I/lah{$i}.jpg",
                'price' => 24.99 + $i,
                'stock' => 20,
                'available_quantity' => 20,
                'sku' => sprintf('AMZ-B0CAP0000%d', $i),
                'amazon_asin' => sprintf('B0CAP0000%d', $i),
            ]);
        }

        $scraperMock = $this->createMock(AmazonScraperService::class);
        $scraperMock->method('getProductDetail')->willThrowException(
            new \Exception('CAPTCHA page detected while scraping Amazon ASIN B0CAPSNAP0')
        );
        $this->app->instance(AmazonScraperService::class, $scraperMock);

        $controller = app(\App\Http\Controllers\Admin\InventorySyncController::class);
        $req = \Illuminate\Http\Request::create('/api/admin/settings/inventory-sync/retry-product', 'POST', [
            'product_id' => $product->id,
        ]);
        $json = $controller->retryProduct($req)->getData(true);

        $this->assertTrue($json['success']);
        $this->assertSame('queued', $json['data']['status']);
        $this->assertSame('stored_snapshot', $json['data']['source']);
        $this->assertNotEmpty($json['data']['snapshot_date']);

        $pollReq = \Illuminate\Http\Request::create("/api/admin/settings/inventory-sync/product-status/{$product->id}", 'GET', ['tick' => '1']);
        $pollJson = $controller->productSyncStatus($pollReq, $product->id)->getData(true);
        $this->assertSame('stale_snapshot', $pollJson['data']['job']['status']);
        $this->assertSame('stored_snapshot', $pollJson['data']['job']['source']);
        $this->assertSame(3, $pollJson['data']['job']['synced_count']);
        $this->assertTrue(\Carbon\Carbon::parse($product->fresh()->amazon_synced_at)->lessThan(now()->subDays(9)));
    }

    /**
     * Regression: Omitted/null-title variant (e.g. eos Cozy Comfort / 16 Fl Oz) gets a clean
     * resolved fallback title during sync instead of failing with [missing_title].
     */
    public function test_missing_title_variant_resolves_via_fallback_during_sync(): void
    {
        $product = Product::create([
            'name' => 'eos Shea Better Body Lotion - Vanilla Cashmere',
            'slug' => 'eos-cozy-title-' . uniqid(),
            'sku' => 'AMZ-B0EOSCOZY0',
            'price' => 8.97,
            'stock_quantity' => 40,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0EOSCOZY0',
            'variant_options' => [
                ['name' => '1', 'values' => ['Vanilla Cashmere', 'Cozy Comfort']],
                ['name' => 'Option 2', 'values' => ['16 Fl Oz (Pack of 1)']],
            ],
        ]);

        $cozy = \App\Models\ProductVariant::create([
            'product_id' => $product->id,
            'combination_label' => 'Cozy Comfort / 16 Fl Oz (Pack of 1)',
            'title' => null,
            'image' => 'https://m.media-amazon.com/images/I/cozy.jpg',
            'price' => 8.97,
            'stock' => 20,
            'available_quantity' => 20,
            'sku' => 'AMZ-B0COZY0001',
            'amazon_asin' => 'B0COZY0001',
        ]);

        // Live scrape omits Cozy Comfort; sync must still resolve Cozy Comfort's fallback title
        $scraperMock = $this->createMock(AmazonScraperService::class);
        $scraperMock->method('getProductDetail')->willReturn([
            'asin' => 'B0EOSCOZY0',
            'title' => 'eos Shea Better Body Lotion - Vanilla Cashmere',
            'price' => 8.97,
            'cost_price' => 8.97,
            'description' => '<p>24H hydration body lotion.</p>',
            'images' => ['https://m.media-amazon.com/images/I/cozy.jpg'],
            'variants' => [[
                'asin' => 'B0EOSCOZY0',
                'sku' => 'AMZ-B0EOSCOZY0',
                'title' => 'Vanilla Cashmere / 16 Fl Oz (Pack of 1)',
                'product_title' => 'eos Shea Better Body Lotion - Vanilla Cashmere, 16 Fl Oz (Pack of 1)',
                'price' => 8.97,
                'cost_price' => 8.97,
                'available' => true,
                'stock' => 20,
                'image' => 'https://m.media-amazon.com/images/I/cozy.jpg',
                'attributes' => ['Scent' => 'Vanilla Cashmere', 'Size' => '16 Fl Oz (Pack of 1)'],
            ]],
            'brand' => 'eos',
            'available' => true,
            'stock' => 20,
        ]);
        $this->app->instance(AmazonScraperService::class, $scraperMock);

        $syncRes = app(AmazonSmartSyncService::class)->syncSingleManualProduct($product);
        $this->assertSame('success', $syncRes['status']);
        $this->assertEmpty($syncRes['failed_variants']);
        $this->assertStringContainsString('Cozy Comfort', (string) $cozy->fresh()->title);
    }

    /**
     * Regression: Storefront detail-view sync runs on-demand per selected variant with per-variant cooldown
     * (never triggers eager bulk remaining-variant scraping; repeat clicks within cooldown make 0 API calls).
     */
    public function test_detail_view_on_demand_variant_sync_respects_per_variant_cooldown(): void
    {
        $product = Product::create([
            'name' => 'Beats Flex Wireless Earbuds - Black',
            'slug' => 'beats-ondemand-' . uniqid(),
            'sku' => 'AMZ-B0BEATS001',
            'price' => 39.99,
            'cost_per_item' => 30.00,
            'stock_quantity' => 40,
            'status' => 'published',
            'description' => '<p>Beats Flex wireless earbuds with all-day comfort.</p>',
            'variant_options' => [['name' => 'Color', 'values' => ['Black', 'Flame Blue']]],
            'is_amazon_product' => true,
            'amazon_asin' => 'B0BEATS001',
            'amazon_synced_at' => now()->subDays(2),
        ]);
        \App\Models\ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'https://m.media-amazon.com/images/I/beats1.jpg',
        ]);
        $v1 = \App\Models\ProductVariant::create([
            'product_id' => $product->id,
            'combination_label' => 'Black',
            'title' => 'Beats Flex Wireless Earbuds - Black',
            'image' => 'https://m.media-amazon.com/images/I/beats1.jpg',
            'price' => 39.99,
            'stock' => 20,
            'available_quantity' => 20,
            'sku' => 'AMZ-B0BEATS001',
            'amazon_asin' => 'B0BEATS001',
        ]);
        $v2 = \App\Models\ProductVariant::create([
            'product_id' => $product->id,
            'combination_label' => 'Flame Blue',
            'title' => 'Beats Flex Wireless Earbuds - Flame Blue',
            'image' => 'https://m.media-amazon.com/images/I/beats2.jpg',
            'price' => 44.99,
            'stock' => 20,
            'available_quantity' => 20,
            'sku' => 'AMZ-B0BEATS002',
            'amazon_asin' => 'B0BEATS002',
        ]);

        \App\Models\SiteSetting::updateOrCreate(
            ['key' => 'amazon_sync_on_product_view'],
            ['value' => '1']
        );
        $baseConfig = app(AmazonSmartSyncService::class)->getConfig();
        $syncMock = $this->getMockBuilder(AmazonSmartSyncService::class)
            ->onlyMethods(['fetchSingleAsinPriceStock', 'getConfig'])
            ->getMock();
        $syncMock->method('getConfig')->willReturn(array_merge($baseConfig, [
            'jit_sync_enabled' => true,
            'jit_on_product_view' => true,
            'sync_provider' => 'brightdata_lightweight',
            'detail_view_cooldown_hours' => 6,
            'default_stock' => 20,
            'daily_request_cap_enabled' => false,
            'daily_request_cap' => 5000,
        ]));
        $syncMock->expects($this->exactly(2))
            ->method('fetchSingleAsinPriceStock')
            ->willReturnCallback(function (string $asin) {
                return [
                    'api_calls' => 1,
                    'data' => [
                        'price' => $asin === 'B0BEATS001' ? 37.99 : 42.99,
                        'stock' => 20,
                        'available' => true,
                    ],
                ];
            });

        // 1. Page load (primary) syncs ONLY v1 and returns has_remaining = false
        $product->load(['images', 'variants']);
        $res1 = $syncMock->syncSingleOnDetailView($product, 'primary', [], $v1->id);
        $this->assertTrue($res1['synced'], 'res1=' . json_encode($res1));
        $this->assertFalse($res1['has_remaining']);

        // 2. Re-selecting v1 within 6h cooldown makes ZERO API calls
        $res1Again = $syncMock->syncSingleOnDetailView($product, 'variant', [], $v1->id);
        $this->assertFalse($res1Again['synced']);
        $this->assertTrue($res1Again['fresh']);
        $this->assertSame('variant_recently_synced', $res1Again['reason']);

        // 3. Selecting v2 syncs ONLY v2 (2nd and final API call)
        $res2 = $syncMock->syncSingleOnDetailView($product, 'variant', [], $v2->id);
        $this->assertTrue($res2['synced']);
        $this->assertFalse($res2['has_remaining']);
    }

    /**
     * Regression: Storefront listing/search aligns card title, price, image, and matched_variant_sku
     * to the lowest-priced variant on general listing (Option 1) AND to the matched variant on
     * variant-specific search like "Swaddlers Size 3" (Option 2), while keeping payload slim.
     */
    public function test_storefront_search_aligns_card_to_lowest_variant_and_matches_variant_queries(): void
    {
        $product = Product::create([
            'name' => 'Pampers Swaddlers Diapers, Size 0 (up to 10 lbs), 84 Count',
            'slug' => 'pampers-swaddlers-search-' . uniqid(),
            'sku' => 'AMZ-B0SIZE0084',
            'price' => 8.97,
            'stock_quantity' => 60,
            'status' => 'published',
            'is_amazon_product' => true,
            'amazon_asin' => 'B0SIZE0084',
            'variant_options' => [
                ['name' => '1', 'values' => ['Newborn', 'Size 3']],
                ['name' => 'Option 2', 'values' => ['31', '136']],
            ],
        ]);
        \App\Models\ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'https://m.media-amazon.com/images/I/base.jpg',
        ]);
        \App\Models\ProductVariant::create([
            'product_id' => $product->id,
            'combination_label' => 'Newborn / 31',
            'title' => null,
            'image' => 'https://m.media-amazon.com/images/I/newborn31.jpg',
            'price' => 8.97,
            'stock' => 20,
            'available_quantity' => 20,
            'sku' => 'AMZ-B0NEWBORN1',
            'amazon_asin' => 'B0NEWBORN1',
        ]);
        \App\Models\ProductVariant::create([
            'product_id' => $product->id,
            'combination_label' => 'Size 3 / 136',
            'title' => null,
            'image' => 'https://m.media-amazon.com/images/I/size3136.jpg',
            'price' => 39.29,
            'stock' => 20,
            'available_quantity' => 20,
            'sku' => 'AMZ-B0SIZE3136',
            'amazon_asin' => 'B0SIZE3136',
        ]);

        $controller = app(\App\Http\Controllers\Common\ProductController::class);

        // Option 1: General search ("Swaddlers") -> aligns title, price, image, and SKU to lowest-priced variant ($8.97 Newborn / 31)
        $genReq = \Illuminate\Http\Request::create('/api/ecommerce/products', 'GET', ['q' => 'Swaddlers']);
        $genJson = $controller->index($genReq)->getData(true);
        $genItem = collect($genJson['data']['data'])->firstWhere('id', $product->id);

        $this->assertNotNull($genItem);
        $this->assertEquals(8.97, (float) $genItem['price']);
        $this->assertSame('AMZ-B0NEWBORN1', $genItem['matched_variant_sku']);
        $this->assertStringContainsString('Newborn', $genItem['name']);
        $this->assertStringContainsString('31 Count', $genItem['name']);
        $this->assertStringNotContainsString('Size 0', $genItem['name']);
        $this->assertSame('https://m.media-amazon.com/images/I/newborn31.jpg', $genItem['images'][0]['image_path']);
        $this->assertArrayNotHasKey('variants', $genItem);

        // Option 2: Variant-specific search ("Swaddlers Size 3") -> aligns card to Size 3 / 136 ($39.29)
        $varReq = \Illuminate\Http\Request::create('/api/ecommerce/products', 'GET', ['q' => 'Swaddlers Size 3']);
        $varJson = $controller->index($varReq)->getData(true);
        $varItem = collect($varJson['data']['data'])->firstWhere('id', $product->id);

        $this->assertNotNull($varItem);
        $this->assertEquals(39.29, (float) $varItem['price']);
        $this->assertSame('AMZ-B0SIZE3136', $varItem['matched_variant_sku']);
        $this->assertStringContainsString('Size 3', $varItem['name']);
        $this->assertStringContainsString('136 Count', $varItem['name']);
        $this->assertSame('https://m.media-amazon.com/images/I/size3136.jpg', $varItem['images'][0]['image_path']);
    }

    /**
     * Regression: Temporarily out-of-stock variant (e.g. Pampers Ultraclean Pack of 2 B0CMK2VXFH)
     * extracts its real $6.97 twister-slot price while staying available=false / stock=0.
     */
    public function test_temporarily_out_of_stock_variant_extracts_twister_slot_price_without_faking_stock(): void
    {
        $twisterJson = json_encode([
            'sortedDimValuesForAllDims' => [[
                [
                    'defaultAsin' => 'B0CMK2VXFH',
                    'dimensionValueState' => 'SELECTED',
                    'slots' => [['displayData' => ['priceWithoutCurrencySymbol' => '6.97']]],
                ],
                [
                    'defaultAsin' => 'B0CVH1SPNX',
                    'dimensionValueState' => 'AVAILABLE',
                    'slots' => [['displayData' => ['priceWithoutCurrencySymbol' => '34.23']]],
                ],
            ]],
        ]);
        $html = '<html><body>'
            . '<div id="availability"><span>Temporarily out of stock.</span></div>'
            . '<script type="a-state" data-a-state=\'{"key":"twister-sort-filter-data"}\'>' . $twisterJson . '</script>'
            . '</body></html>';

        $service = app(AmazonSmartSyncService::class);
        $method = new \ReflectionMethod(AmazonSmartSyncService::class, 'parseLightweightHtml');
        $method->setAccessible(true);
        $parsed = $method->invoke($service, $html, 20);

        $this->assertIsArray($parsed);
        $this->assertEquals(6.97, (float) $parsed['price']);
        $this->assertFalse((bool) $parsed['available']);
        $this->assertSame(0, (int) $parsed['stock']);
    }

    public function test_scheduled_sync_stops_at_once_when_both_providers_refuse_the_account(): void
    {
        foreach (['B0ACCOUNT01', 'B0ACCOUNT02', 'B0ACCOUNT03'] as $i => $asin) {
            $p = new Product();
            $p->forceFill(['name' => "Item {$i}", 'slug' => "item-acc-{$i}", 'price' => 10, 'stock_quantity' => 5, 'status' => 'published',
                'is_amazon_product' => true, 'amazon_asin' => $asin])->save();
        }
        $scraper = $this->createMock(\Amazon\Services\AmazonCustomScraperService::class);
        $scraper->method('fetchPriceStock')->willReturnCallback(fn (array $asins) => ['results' => array_map(
            fn ($a) => ['asin' => $a, 'error' => "price_stock {$a}: ConnectionError: CONNECT tunnel failed, response 402."], $asins)]);
        $scraper->expects($this->never())->method('fullResyncProduct');
        $this->app->instance(\Amazon\Services\AmazonCustomScraperService::class, $scraper);

        $sync = $this->getMockBuilder(AmazonSmartSyncService::class)->setConstructorArgs([])
            ->onlyMethods(['fetchViaBrightDataLightweight', 'throttleAutoSyncGap', 'resolveDetailViewProviders', 'hasCustomScraperApi'])->getMock();
        $sync->method('resolveDetailViewProviders')->willReturn(['primary' => 'custom_scraper_api', 'secondary' => 'brightdata_lightweight']);
        $sync->method('hasCustomScraperApi')->willReturn(true);
        $sync->expects($this->once())->method('fetchViaBrightDataLightweight')
            ->willThrowException(new \Exception('BrightData returned HTTP 401 for B0ACCOUNT01'));

        $summary = $sync->runScheduledAutoSync();
        $this->assertStringContainsString('402', $summary['message']);
        $this->assertStringContainsString('401', $summary['message']);
        $this->assertSame(3, Product::where('is_amazon_product', true)->where('stock_quantity', 5)->where('status', 'published')->count());
    }
}
