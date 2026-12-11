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
}
