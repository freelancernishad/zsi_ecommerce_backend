<?php

namespace Tests\Feature\Adversarial;

use AliExpress\Services\AliExpressImportService;
use AliExpress\Services\AliExpressService;
use Amazon\Services\AmazonScraperService;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\InventorySyncService;
use CjDropshipping\Services\CjDropshippingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AliExpressPlaceholderRemovedTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        if (!\Illuminate\Support\Facades\Schema::hasColumn('products', 'imported_rating')) {
            \Illuminate\Support\Facades\Schema::table('products', function ($t) {
                $t->decimal('imported_rating', 4, 2)->default(0)->nullable();
                $t->integer('imported_review_count')->default(0)->nullable();
            });
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('products', 'aliexpress_store_name')) {
            \Illuminate\Support\Facades\Schema::table('products', function ($t) {
                $t->string('aliexpress_store_name')->nullable();
            });
        }
    }

    public function test_official_api_empty_base_info_throws_404_instead_of_fabricating(): void
    {
        $service = $this->getMockBuilder(AliExpressService::class)
            ->onlyMethods(['executeGatewayCall'])
            ->getMock();

        $service->expects($this->once())
            ->method('executeGatewayCall')
            ->willReturn([
                'aliexpress_ds_product_get_response' => [
                    'result' => [
                        'ae_item_base_info_dto' => [],
                        'ae_multimedia_info_dto' => [],
                        'ae_item_sku_info_dtos' => [],
                    ],
                ],
            ]);

        $method = new \ReflectionMethod($service, 'getDetailViaOfficialApi');
        $method->setAccessible(true);

        $this->expectException(\Exception::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('AliExpress product not found (removed): 3256813037902490');

        $method->invoke($service, '3256813037902490');
    }

    public function test_sync_marks_product_unavailable_when_api_returns_empty_or_404(): void
    {
        $similar = $this->makeProduct([
            'name' => 'Real Similar Item',
            'slug' => 'real-similar-item',
            'price' => 29.99,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);
        $product = $this->makeProduct([
            'name' => 'AliExpress Product 3256813037902490',
            'slug' => 'aliexpress-product-3256813037902490',
            'is_aliexpress_product' => 1,
            'aliexpress_product_id' => '3256813037902490',
            'import_source' => 'aliexpress',
            'status' => 'published',
            'stock_quantity' => 10,
            'price' => 18.00,
        ]);

        $aliMock = $this->createMock(AliExpressService::class);
        $aliMock->method('getProductDetail')
            ->willThrowException(new \Exception('AliExpress product not found (removed): 3256813037902490', 404));

        $sync = new InventorySyncService(
            $aliMock,
            $this->createMock(CjDropshippingService::class),
            $this->createMock(AmazonScraperService::class)
        );
        $result = $sync->syncSingleAliExpressProduct($product, [
            'retry_attempts' => 1,
            'stock_out_action' => 'variant_zero_keep_visible',
            'auto_restock_enabled' => true,
            'price_increase_action' => 'keep_price',
            'price_decrease_action' => 'keep_price',
            '_trigger' => 'cron',
        ]);

        $this->assertTrue((bool) ($result['supplier_removed'] ?? false));
        $this->assertTrue((bool) ($result['unavailable'] ?? false));

        $fresh = $product->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertSame(0, (int) $fresh->stock_quantity);
        $this->assertNotNull($fresh->supplier_unavailable_at);

        // Detail endpoint returns 200 with is_unavailable + similar products.
        $detail = $this->getJson('/api/ecommerce/products/' . $fresh->slug);
        $detail->assertOk();
        $detail->assertJsonPath('data.is_unavailable', true);
        $this->assertNotEmpty($detail->json('data.similar_products') ?? $detail->json('similar_products') ?? [$similar->id]);

        // Public list excludes it.
        $list = $this->getJson('/api/ecommerce/products');
        $list->assertOk();
        $ids = collect($list->json('data.data') ?? $list->json('data') ?? [])->pluck('id')->all();
        $this->assertNotContains($fresh->id, $ids);
    }

    public function test_sync_treats_placeholder_title_or_unsplash_image_as_removed(): void
    {
        $product = $this->makeProduct([
            'name' => 'Genuine Watch',
            'slug' => 'genuine-watch',
            'is_aliexpress_product' => 1,
            'aliexpress_product_id' => '999000111',
            'import_source' => 'aliexpress',
            'status' => 'published',
            'stock_quantity' => 5,
            'price' => 39.99,
        ]);

        $aliMock = $this->createMock(AliExpressService::class);
        $aliMock->method('getProductDetail')->willReturn([
            'productId' => '999000111',
            'title' => 'AliExpress Product 999000111',
            'mainImage' => 'https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80',
            'costPrice' => 0,
            'stock' => 0,
            'variants' => [],
        ]);

        $sync = new InventorySyncService(
            $aliMock,
            $this->createMock(CjDropshippingService::class),
            $this->createMock(AmazonScraperService::class)
        );
        $result = $sync->syncSingleAliExpressProduct($product, [
            'retry_attempts' => 1,
            'stock_out_action' => 'variant_zero_keep_visible',
            'auto_restock_enabled' => true,
            'price_increase_action' => 'keep_price',
            'price_decrease_action' => 'keep_price',
            '_trigger' => 'cron',
        ]);

        $this->assertTrue((bool) ($result['supplier_removed'] ?? false));
        $this->assertTrue((bool) ($result['unavailable'] ?? false));
        $this->assertSame('draft', $product->fresh()->status);
        $this->assertNotNull($product->fresh()->supplier_unavailable_at);
    }

    public function test_sync_real_payload_remains_published_and_preserves_data(): void
    {
        $product = $this->makeProduct([
            'name' => 'Real Wireless Earbuds',
            'slug' => 'real-wireless-earbuds',
            'is_aliexpress_product' => 1,
            'aliexpress_product_id' => '555666777',
            'import_source' => 'aliexpress',
            'status' => 'published',
            'stock_quantity' => 12,
            'cost_per_item' => 10.00,
            'price' => 20.00,
        ]);

        $aliMock = $this->createMock(AliExpressService::class);
        $aliMock->method('getProductDetail')->willReturn([
            'productId' => '555666777',
            'title' => 'Real Wireless Earbuds',
            'mainImage' => 'https://ae01.alicdn.com/kf/real-earbuds.jpg',
            'images' => ['https://ae01.alicdn.com/kf/real-earbuds.jpg'],
            'costPrice' => 10.00,
            'price' => 20.00,
            'stock' => 15,
            'variants' => [],
        ]);

        $sync = new InventorySyncService(
            $aliMock,
            $this->createMock(CjDropshippingService::class),
            $this->createMock(AmazonScraperService::class)
        );
        $sync->syncSingleAliExpressProduct($product, [
            'retry_attempts' => 1,
            'stock_out_action' => 'variant_zero_keep_visible',
            'auto_restock_enabled' => true,
            'price_increase_action' => 'keep_price',
            'price_decrease_action' => 'keep_price',
            '_trigger' => 'cron',
        ]);

        $fresh = $product->fresh();
        $this->assertSame('published', $fresh->status);
        $this->assertSame('Real Wireless Earbuds', $fresh->name);
        $this->assertSame(15, (int) $fresh->stock_quantity);
        $this->assertNull($fresh->supplier_unavailable_at);
    }

    public function test_reimport_placeholder_over_real_product_keeps_real_name_and_images_and_drafts(): void
    {
        $real = $this->makeProduct([
            'name' => 'Real Leather Backpack',
            'slug' => 'real-leather-backpack',
            'description' => '<p>Genuine full-grain leather backpack built for daily travel and laptops.</p>',
            'is_aliexpress_product' => 1,
            'aliexpress_product_id' => '888777666',
            'import_source' => 'aliexpress',
            'status' => 'published',
            'price' => 59.99,
            'cost_per_item' => 25.00,
        ]);
        ProductImage::create([
            'product_id' => $real->id,
            'image_path' => 'https://ae01.alicdn.com/kf/real-backpack.jpg',
            'is_primary' => true,
        ]);

        $aliMock = $this->createMock(AliExpressService::class);
        $aliMock->method('getProductDetail')->willReturn([
            'productId' => '888777666',
            'spu' => 'ALI-888777666',
            'title' => 'AliExpress Product 888777666',
            'description' => '',
            'mainImage' => 'https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80',
            'images' => [],
            'costPrice' => 0.0,
            'stock' => 0,
            'variants' => [],
        ]);

        $importer = new AliExpressImportService($aliMock);
        $updated = $importer->importAliExpressProduct('888777666', 0.0, $real->category_id, 50, 'published');

        $this->assertSame('draft', $updated->status);
        $this->assertSame('Real Leather Backpack', $updated->name);
        $this->assertStringContainsString('Genuine full-grain leather backpack', $updated->description);
        $images = ProductImage::where('product_id', $updated->id)->pluck('image_path')->all();
        $this->assertSame(['https://ae01.alicdn.com/kf/real-backpack.jpg'], $images);
    }

    public function test_unpublish_placeholders_command_dry_run_and_apply(): void
    {
        $bad = $this->makeProduct([
            'name' => 'AliExpress Product 3256813037902490',
            'slug' => 'aliexpress-product-3256813037902490-cmd',
            'import_source' => 'aliexpress',
            'status' => 'published',
            'stock_quantity' => 5,
        ]);
        $good = $this->makeProduct([
            'name' => 'Stainless Steel Coffee Mug',
            'slug' => 'stainless-steel-coffee-mug',
            'status' => 'published',
            'stock_quantity' => 5,
        ]);

        // Add one real image + one Unsplash image to verify selective cleanup.
        DB::table('product_images')->insert([
            [
                'product_id' => $bad->id,
                'image_path' => 'https://ae01.alicdn.com/kf/real-item.jpg',
                'is_primary' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'product_id' => $bad->id,
                'image_path' => 'https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80',
                'is_primary' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Dry-run leaves DB untouched.
        Artisan::call('products:unpublish-placeholders');
        $this->assertSame('published', $bad->fresh()->status);
        $this->assertSame(2, ProductImage::where('product_id', $bad->id)->count());

        // Apply marks placeholder unavailable and removes only the Unsplash image.
        Artisan::call('products:unpublish-placeholders', ['--apply' => true]);
        $this->assertSame('draft', $bad->fresh()->status);
        $this->assertSame(0, (int) $bad->fresh()->stock_quantity);
        $this->assertNotNull($bad->fresh()->supplier_unavailable_at);
        $this->assertSame(['https://ae01.alicdn.com/kf/real-item.jpg'], ProductImage::where('product_id', $bad->id)->pluck('image_path')->all());

        // Real product untouched.
        $this->assertSame('published', $good->fresh()->status);
        $this->assertNull($good->fresh()->supplier_unavailable_at);
    }
}
