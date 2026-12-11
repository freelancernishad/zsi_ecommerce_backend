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
        $this->assertEquals(18.99, (float) $resynced->fresh()->price);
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
}
