<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\Settings\AdminSiteSettingController;
use App\Http\Middleware\AuthenticateAdmin;
use App\Models\Category;
use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\SiteSetting;
use App\Services\SupplierPriceCompareService;
use App\Services\TenantDatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;
use Walmart\Exceptions\WalmartRateLimitException;
use Walmart\Helpers\WalmartHelper;
use Walmart\Services\WalmartApiService;
use Walmart\Services\WalmartAuthService;
use Walmart\Services\WalmartImportService;
use Walmart\Services\WalmartInventoryService;
use Walmart\Services\WalmartProductService;

class WalmartIntegrationTest extends TestCase
{
    protected string $rsaPrivatePem = '';
    protected string $rsaPublicPem = '';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->withoutMiddleware([AuthenticateAdmin::class, \App\Http\Middleware\RequireAdminRole::class]);

        Config::set('tenants.domains', [
            'tenant-a.test' => 'tenant_a_db',
            'tenant-b.test' => 'tenant_b_db',
        ]);
        Config::set('tenants.fallback', 'tenant_a_db');
        Config::set('tenants.current_database', 'tenant_a_db');
        Config::set('database.connections.mysql.database', 'tenant_a_db');

        $this->createTestSchema();

        Category::create([
            'name' => 'Electronics',
            'slug' => 'electronics',
            'status' => 'active',
        ]);

        // Generate an ephemeral RSA key pair for testing Walmart I/O RSA-SHA256 signing
        $opensslOpts = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $res = @openssl_pkey_new($opensslOpts);
        if ($res === false) {
            foreach ([
                'C:/xampp/php/extras/openssl/openssl.cnf',
                'C:/xampp/php/extras/ssl/openssl.cnf',
                'C:/xampp/apache/conf/openssl.cnf',
            ] as $cnf) {
                if (file_exists($cnf)) {
                    $opensslOpts['config'] = $cnf;
                    $res = @openssl_pkey_new($opensslOpts);
                    if ($res !== false) {
                        break;
                    }
                }
            }
        }
        $this->assertNotFalse($res, 'Failed to generate ephemeral RSA key pair for test');
        openssl_pkey_export($res, $privOut, null, $opensslOpts);
        $details = openssl_pkey_get_details($res);
        $this->rsaPrivatePem = $privOut;
        $this->rsaPublicPem = $details['key'];
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('walmart_imports');
        parent::tearDown();
    }

    protected function createTestSchema(): void
    {
        foreach ([
            'inventory_sync_logs',
            'product_variants',
            'product_images',
            'products',
            'brands',
            'categories',
            'site_settings',
            'system_settings',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->nullable();
            $table->string('type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->longText('description')->nullable();
            $table->text('short_description')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->decimal('original_price', 10, 2)->nullable();
            $table->decimal('cost_per_item', 10, 2)->nullable();
            $table->string('sync_markup_type')->nullable();
            $table->decimal('sync_markup_value', 10, 2)->nullable();
            $table->integer('stock_quantity')->default(0);
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('status')->default('draft');
            $table->decimal('rating', 4, 2)->default(0);
            $table->integer('review_count')->default(0);
            $table->text('variant_options')->nullable();
            $table->boolean('is_physical')->default(true);
            $table->string('import_source')->nullable();
            $table->boolean('is_cj_product')->default(false);
            $table->string('cj_product_id')->nullable();
            $table->timestamp('cj_synced_at')->nullable();
            $table->boolean('is_amazon_product')->default(false);
            $table->string('amazon_asin')->nullable();
            $table->timestamp('amazon_synced_at')->nullable();
            $table->boolean('is_aliexpress_product')->default(false);
            $table->string('aliexpress_product_id')->nullable();
            $table->timestamp('aliexpress_synced_at')->nullable();
            $table->string('walmart_item_id')->nullable()->index();
            $table->text('walmart_product_url')->nullable();
            $table->timestamp('walmart_synced_at')->nullable();
            $table->boolean('is_walmart_product')->default(false)->index();
            $table->string('walmart_upc')->nullable()->index();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->text('image_path');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('combination_label')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('discount_price', 10, 2)->nullable();
            $table->string('sku')->nullable();
            $table->integer('available_quantity')->default(0);
            $table->integer('stock')->default(0);
            $table->string('color')->nullable();
            $table->string('size')->nullable();
            $table->text('image')->nullable();
            $table->string('walmart_variant_id')->nullable()->index();
            $table->string('walmart_variant_sku')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('inventory_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('product_name')->nullable();
            $table->string('supplier')->index();
            $table->string('supplier_id')->nullable();
            $table->string('status')->default('success');
            $table->boolean('changes_detected')->default(false);
            $table->integer('old_stock')->nullable();
            $table->integer('new_stock')->nullable();
            $table->decimal('old_price', 10, 2)->nullable();
            $table->decimal('new_price', 10, 2)->nullable();
            $table->text('details')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function test_walmart_io_rsa_signature_authentication(): void
    {
        $auth = app(WalmartAuthService::class);
        $auth->saveSettings([
            'walmart_provider' => 'walmart_io',
            'walmart_api_enabled' => true,
            'walmart_client_id' => 'consumer-1234',
            'walmart_key_version' => '2',
            'walmart_private_key' => $this->rsaPrivatePem,
        ]);

        $cfg = $auth->getConfiguration();
        $headers = $auth->buildWalmartIoHeaders($cfg, 1700000000123);

        $this->assertSame('consumer-1234', $headers['WM_CONSUMER.ID']);
        $this->assertSame('1700000000123', $headers['WM_CONSUMER.INTIMESTAMP']);
        $this->assertSame('2', $headers['WM_SEC.KEY_VERSION']);

        $stringToSign = "consumer-1234\n1700000000123\n2\n";
        $verified = openssl_verify(
            $stringToSign,
            base64_decode($headers['WM_SEC.AUTH_SIGNATURE']),
            $this->rsaPublicPem,
            OPENSSL_ALGO_SHA256
        );
        $this->assertSame(1, $verified);
    }

    public function test_marketplace_oauth_token_caching_expiration_and_tenant_isolation(): void
    {
        Http::fake([
            'https://marketplace.walmartapis.com/v3/token' => Http::sequence()
                ->push(['access_token' => 'token_tenant_a_1', 'expires_in' => 900], 200)
                ->push(['access_token' => 'token_tenant_b_1', 'expires_in' => 900], 200)
                ->push(['access_token' => 'token_tenant_a_refreshed', 'expires_in' => 900], 200),
        ]);

        $auth = app(WalmartAuthService::class);
        $cfgA = [
            'provider' => 'walmart_marketplace',
            'environment' => 'production',
            'api_base_url' => 'https://marketplace.walmartapis.com',
            'client_id' => 'shared_client',
            'client_secret' => 'secret_a',
            'timeout' => 10,
            'service_name' => 'Walmart Marketplace',
        ];

        // Tenant A: first call hits /v3/token, second uses cache
        Config::set('tenants.current_database', 'tenant_a_db');
        $tok1 = $auth->getMarketplaceAccessToken($cfgA);
        $tok2 = $auth->getMarketplaceAccessToken($cfgA);
        $this->assertSame('token_tenant_a_1', $tok1);
        $this->assertSame('token_tenant_a_1', $tok2);

        // Tenant B: isolated cache must request its own token
        Config::set('tenants.current_database', 'tenant_b_db');
        $tokB = $auth->getMarketplaceAccessToken($cfgA);
        $this->assertSame('token_tenant_b_1', $tokB);

        // Tenant A forced refresh after expiration
        Config::set('tenants.current_database', 'tenant_a_db');
        $tokRefreshed = $auth->getMarketplaceAccessToken($cfgA, true);
        $this->assertSame('token_tenant_a_refreshed', $tokRefreshed);

        Http::assertSentCount(3);
    }

    public function test_settings_encryption_and_secret_redaction_in_admin_endpoints(): void
    {
        $auth = app(WalmartAuthService::class);
        $saved = $auth->saveSettings([
            'walmart_provider' => 'walmart_marketplace',
            'walmart_api_enabled' => true,
            'walmart_client_id' => 'cid_xyz',
            'walmart_client_secret' => 'super_secret_value_999',
        ]);

        // Database must store encrypted value
        $rawRow = SiteSetting::where('key', 'walmart_client_secret')->first();
        $this->assertNotNull($rawRow);
        $this->assertStringStartsWith('enc::', (string) $rawRow->value);
        $this->assertStringNotContainsString('super_secret_value_999', (string) $rawRow->value);

        // Sanitized admin response must never leak secret
        $this->assertTrue($saved['has_client_secret']);
        $this->assertArrayNotHasKey('client_secret', $saved);
        $this->assertStringNotContainsString('super_secret_value_999', json_encode($saved));

        // Blank update preserves existing secret
        $auth->saveSettings([
            'walmart_client_id' => 'cid_xyz',
            'walmart_client_secret' => '',
        ]);
        $this->assertSame('super_secret_value_999', $auth->getConfiguration()['client_secret']);

        // Generic AdminSiteSettingController must also redact Walmart secrets
        $genericResp = app(AdminSiteSettingController::class)->index('walmart');
        $this->assertStringNotContainsString('super_secret_value_999', $genericResp->getContent());
    }

    public function test_ssrf_and_walmart_url_validation(): void
    {
        $this->assertSame(
            '123456789',
            WalmartHelper::extractItemIdFromUrl('https://www.walmart.com/ip/Wireless-Mouse/123456789?athbdg=L1100')
        );
        $this->assertNull(WalmartHelper::extractItemIdFromUrl('http://127.0.0.1/ip/123456789'));
        $this->assertNull(WalmartHelper::extractItemIdFromUrl('https://evil.example.com/ip/123456789'));

        $this->expectException(InvalidArgumentException::class);
        WalmartHelper::validateExternalApiBaseUrl('http://169.254.169.254/latest/meta-data');
    }

    public function test_product_search_normalization_missing_fields_and_preview_warnings(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/search*' => Http::response([
                'totalResults' => 1,
                'items' => [
                    [
                        'itemId' => 555001,
                        'name' => 'Minimal Walmart Product <script>alert(1)</script>',
                        'upc' => '012345678905',
                        // Intentionally omit salePrice, stock, availableOnline, and images
                    ],
                ],
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/555001*' => Http::response([
                'itemId' => 555001,
                'name' => 'Minimal Walmart Product',
                'upc' => '012345678905',
            ], 200),
        ]);

        /** @var WalmartProductService $productService */
        $productService = app(WalmartProductService::class);
        $search = $productService->search(['query' => 'minimal']);

        $this->assertCount(1, $search->items);
        $dto = $search->items[0];
        $this->assertSame('555001', $dto->productId);
        $this->assertNull($dto->price);
        $this->assertNull($dto->availability);
        $this->assertNull($dto->stock);
        $this->assertNull($dto->mainImage);
        $this->assertSame('walmart_io', $dto->dataSource);
        $this->assertNotEmpty($dto->retrievedAt);
        $this->assertStringNotContainsString('<script>', $dto->title);

        $preview = $productService->preview('555001', 'item_id');
        $this->assertFalse($preview['has_price']);
        $this->assertFalse($preview['has_stock_info']);
        $this->assertNotEmpty($preview['warnings']);
    }

    public function test_rate_limit_and_api_failure_behavior(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/search*' => Http::response([
                'message' => 'Too Many Requests',
            ], 429, ['Retry-After' => '30']),
        ]);

        $this->expectException(WalmartRateLimitException::class);
        app(WalmartProductService::class)->search(['query' => 'headphones']);
    }

    public function test_single_import_images_variants_pricing_and_duplicate_reimport_preserves_slug_and_category(): void
    {
        $this->configureMockWalmartIo();

        $cat2 = Category::create([
            'name' => 'Audio',
            'slug' => 'audio',
            'status' => 'active',
        ]);

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/777100*' => Http::response([
                'itemId' => 777100,
                'name' => 'Studio Wireless Headphones',
                'brandName' => 'SoundMax',
                'shortDescription' => 'Crisp audio.',
                'longDescription' => '<p>Crisp wireless audio.</p><script>bad()</script>',
                'salePrice' => 50.00,
                'msrp' => 70.00,
                'upc' => '035000521019',
                'availableOnline' => true,
                'stock' => 'Available',
                'largeImage' => 'https://i5.walmartimages.com/asr/main.jpeg',
                'imageEntities' => [
                    ['largeImage' => 'https://i5.walmartimages.com/asr/main.jpeg'], // duplicate should be deduped
                    ['largeImage' => 'https://i5.walmartimages.com/asr/gallery2.jpeg'],
                ],
                'variants' => [777101, 777102],
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items?ids=*' => Http::response([
                'items' => [
                    [
                        'itemId' => 777101,
                        'name' => 'Studio Wireless Headphones - Black',
                        'color' => 'Black',
                        'size' => 'Standard',
                        'salePrice' => 50.00,
                        'availableOnline' => true,
                        'largeImage' => 'https://i5.walmartimages.com/asr/black.jpeg',
                    ],
                    [
                        'itemId' => 777102,
                        'name' => 'Studio Wireless Headphones - Silver',
                        'color' => 'Silver',
                        'size' => 'Standard',
                        'salePrice' => 55.00,
                        'availableOnline' => false,
                        'largeImage' => 'https://i5.walmartimages.com/asr/silver.jpeg',
                    ],
                ],
            ], 200),
        ]);

        /** @var WalmartImportService $importService */
        $importService = app(WalmartImportService::class);
        $first = $importService->importProduct('777100', [
            'markup_type' => 'percentage',
            'markup_value' => 20,
            'category_id' => $cat2->id,
            'default_stock' => 15,
            'status' => 'published',
        ]);

        /** @var Product $product */
        $product = $first['product'];
        $this->assertSame('created', $first['action']);
        $this->assertSame('walmart', $product->import_source);
        $this->assertTrue((bool) $product->is_walmart_product);
        $this->assertSame('777100', $product->walmart_item_id);
        $this->assertSame(60.00, (float) $product->price); // 50 * 1.20
        $this->assertSame(50.00, (float) $product->cost_per_item);
        $this->assertSame($cat2->id, (int) $product->category_id);
        $this->assertStringNotContainsString('<script>', (string) $product->description);

        // Verify images ordered & deduplicated with primary flag
        $images = ProductImage::where('product_id', $product->id)->orderBy('id')->get();
        $this->assertCount(2, $images);
        $this->assertTrue((bool) $images[0]->is_primary);
        $this->assertFalse((bool) $images[1]->is_primary);
        $this->assertSame('https://i5.walmartimages.com/asr/main.jpeg', $images[0]->image_path);

        // Verify variants mapped cleanly
        $variants = ProductVariant::where('product_id', $product->id)->get();
        $this->assertCount(2, $variants);
        $this->assertSame(15, (int) $variants->firstWhere('walmart_variant_id', '777101')->stock);
        $this->assertSame(0, (int) $variants->firstWhere('walmart_variant_id', '777102')->stock);

        // Duplicate detection when allow_reimport = false
        $dup = $importService->importProduct('777100', ['allow_reimport' => false]);
        $this->assertTrue($dup['duplicate']);

        // Customize slug and re-import without category_id; verify slug & category preserved + fixed markup
        $product->update(['slug' => 'custom-studio-slug']);
        $reimport = $importService->importProduct('777100', [
            'markup_type' => 'fixed',
            'markup_value' => 12.50,
            'allow_reimport' => true,
        ]);
        $this->assertSame('updated', $reimport['action']);
        $this->assertSame('custom-studio-slug', $reimport['product']->slug);
        $this->assertSame($cat2->id, (int) $reimport['product']->category_id);
        $this->assertSame(62.50, (float) $reimport['product']->price);
    }

    public function test_bulk_import_command_partial_failure_recovery_and_tenant_isolation(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/900001*' => Http::response([
                'itemId' => 900001,
                'name' => 'Bulk Item One',
                'salePrice' => 25.00,
                'availableOnline' => true,
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/900002*' => Http::sequence()
                ->push(['message' => 'Not found'], 404)
                ->push([
                    'itemId' => 900002,
                    'name' => 'Bulk Item Two Recovered',
                    'salePrice' => 30.00,
                    'availableOnline' => true,
                ], 200),
        ]);

        // Create bulk batch via controller endpoint
        $resp = $this->postJson('/api/admin/walmart/bulk-import', [
            'product_ids_or_urls' => ['900001', '900002'],
            'markup_type' => 'percentage',
            'markup_value' => 10,
            'category_id' => Category::where('slug', 'electronics')->value('id'),
            'sync' => true,
        ]);

        $resp->assertStatus(200);
        $batch = $resp->json('data');
        $this->assertSame('partially_completed', $batch['status']);
        $this->assertSame(1, $batch['successful_count']);
        $this->assertSame(1, $batch['failed_count']);

        $batchId = $batch['batch_id'];
        $this->assertTrue(Storage::disk('local')->exists("walmart_imports/{$batchId}.json"));

        // Retry failed item via retry-batch endpoint
        $retryResp = $this->postJson("/api/admin/walmart/retry-batch/{$batchId}");
        $retryResp->assertStatus(200);
        $retried = $retryResp->json('data');
        $this->assertSame('completed', $retried['status']);
        $this->assertSame(2, $retried['successful_count']);
        $this->assertSame(0, $retried['failed_count']);

        // Tenant isolation: Tenant B must not see Tenant A's batch
        $listB = $this->withHeaders(['X-Tenant-Domain' => 'tenant-b.test'])
            ->getJson('/api/admin/walmart/bulk-import-batches');
        $listB->assertStatus(200);
        $this->assertCount(0, $listB->json('data'));

        $statusB = $this->withHeaders(['X-Tenant-Domain' => 'tenant-b.test'])
            ->getJson("/api/admin/walmart/bulk-import-status/{$batchId}");
        $statusB->assertStatus(404);
    }

    public function test_inventory_sync_preserves_stock_on_api_failure_and_updates_when_available(): void
    {
        $this->configureMockWalmartIo();

        $product = Product::create([
            'name' => 'Synced Walmart Item',
            'slug' => 'synced-walmart-item',
            'price' => 48.00,
            'cost_per_item' => 40.00,
            'sync_markup_type' => 'percentage',
            'sync_markup_value' => 20,
            'stock_quantity' => 25,
            'sku' => 'WMT-888001',
            'status' => 'published',
            'import_source' => 'walmart',
            'is_walmart_product' => true,
            'walmart_item_id' => '888001',
        ]);

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/888001*' => Http::sequence()
                ->push(['message' => 'Upstream Error'], 500)
                ->push(['message' => 'Upstream Error'], 500)
                ->push(['message' => 'Upstream Error'], 500)
                ->push([
                    'itemId' => 888001,
                    'name' => 'Synced Walmart Item',
                    'salePrice' => 50.00,
                    'availableOnline' => false,
                    'stock' => 'Not available',
                ], 200),
        ]);

        /** @var WalmartInventoryService $invService */
        $invService = app(WalmartInventoryService::class);

        // 1. Failure must NEVER zero stock
        $failRes = $invService->syncSingleProduct($product, ['retry_attempts' => 1]);
        $this->assertSame('failed', $failRes['status']);
        $product->refresh();
        $this->assertSame(25, (int) $product->stock_quantity);
        $this->assertSame(48.00, (float) $product->price);

        // 2. Successful sync with explicit availableOnline=false updates stock=0 & price=60.00
        $okRes = $invService->syncSingleProduct($product, ['price_increase_action' => 'auto_update_markup']);
        $this->assertSame('success', $okRes['status']);
        $product->refresh();
        $this->assertSame(0, (int) $product->stock_quantity);
        $this->assertSame(60.00, (float) $product->price);
        $this->assertGreaterThanOrEqual(2, InventorySyncLog::where('supplier', 'walmart')->count());
    }

    public function test_price_compare_includes_walmart_and_never_treats_missing_price_as_zero(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items?upc=035000521019*' => Http::response([
                'items' => [
                    [
                        'itemId' => 321001,
                        'name' => 'Acme Protein Shaker 24 oz',
                        'brandName' => 'Acme',
                        'upc' => '035000521019',
                        'salePrice' => 14.99,
                        'availableOnline' => true,
                        'largeImage' => 'https://i5.walmartimages.com/asr/shaker.jpeg',
                    ],
                    [
                        'itemId' => 321002,
                        'name' => 'Acme Protein Shaker 24 oz Unpriced',
                        'brandName' => 'Acme',
                        'upc' => '035000521019',
                        // Missing price should become null, NEVER 0
                    ],
                ],
            ], 200),
            '*' => Http::response([], 200),
        ]);

        /** @var SupplierPriceCompareService $compareService */
        $compareService = app(SupplierPriceCompareService::class);
        $result = $compareService->compare([
            'source_supplier' => 'store',
            'title' => 'Acme Protein Shaker 24 oz',
            'price' => 24.99,
            'brand' => 'Acme',
            'upc' => '035000521019',
            'custom_query' => '',
        ]);

        $this->assertArrayHasKey('walmart', $result['suppliers']);
        $wmtBucket = $result['suppliers']['walmart'];
        $this->assertSame('found', $wmtBucket['status']);
        $this->assertSame(14.99, $wmtBucket['best_match']['price']);
        $this->assertSame('high', $wmtBucket['best_match']['confidence_level']);

        $unpriced = collect($wmtBucket['items'])->firstWhere('product_id', '321002');
        $this->assertNotNull($unpriced);
        $this->assertNull($unpriced['price']);
        $this->assertNull($unpriced['total_cost']);
        $this->assertSame('walmart', $result['summary']['best_supplier']);
        $this->assertSame(14.99, $result['summary']['lowest_price']);
    }

    public function test_zip_code_and_store_id_localization_for_walmart_io(): void
    {
        $this->configureMockWalmartIo();

        app(WalmartAuthService::class)->saveSettings([
            'walmart_address' => '74-09 37TH Avenue, Suite 203B, Jackson Heights, NY 11372',
            'walmart_zip_code' => '',
            'walmart_store_id' => '',
        ]);

        $savedCfg = app(WalmartAuthService::class)->getConfiguration();
        $this->assertSame('11372', $savedCfg['zip_code']);

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/stores?zip=11372*' => Http::response([
                [
                    'no' => 3795,
                    'name' => 'North bergen Supercenter',
                    'streetAddress' => '2100 88TH ST',
                    'city' => 'North bergen',
                    'stateProvCode' => 'NJ',
                    'zip' => '07047',
                    'phoneNumber' => '201-758-2810',
                ],
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/19993468839*storeId=3795*' => Http::response([
                'itemId' => 19993468839,
                'name' => 'White Paper Snowflake Christmas Ornament, 5.5 in, by Holiday Time',
                'salePrice' => 1.97,
                'availableOnline' => true,
                'stock' => 'Available',
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/search*storeId=3795*' => Http::response([
                'totalResults' => 1,
                'items' => [
                    [
                        'itemId' => 19993468839,
                        'name' => 'White Paper Snowflake Christmas Ornament, 5.5 in, by Holiday Time',
                        'salePrice' => 1.97,
                        'availableOnline' => false,
                        'stock' => 'Not available',
                    ],
                ],
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items?ids=19993468839*storeId=3795*' => Http::response([
                'items' => [
                    [
                        'itemId' => 19993468839,
                        'name' => 'White Paper Snowflake Christmas Ornament, 5.5 in, by Holiday Time',
                        'salePrice' => 1.97,
                        'availableOnline' => true,
                        'stock' => 'Available',
                    ],
                ],
            ], 200),
        ]);

        // 1. Nearby stores endpoint (wrapped by ApiResponse middleware)
        $storesRes = $this->getJson('/api/admin/walmart/stores?zip=11372');
        $storesRes->assertOk()
            ->assertJsonPath('isError', false)
            ->assertJsonPath('data.zip', '11372')
            ->assertJsonPath('data.stores.0.store_id', '3795');

        // 2. Detail lookup automatically uses storeId=3795 resolved from ZIP 11372
        /** @var WalmartProductService $productService */
        $productService = app(WalmartProductService::class);
        $detail = $productService->getProductDetail('19993468839', 'item_id');
        $this->assertSame(1.97, $detail->price);
        $this->assertTrue($detail->availability);

        // 3. Search enriches stale availableOnline=false via /items?ids=...&storeId=3795
        $search = $productService->search(['query' => 'White Paper Snowflake', 'size' => 5]);
        $this->assertCount(1, $search->items);
        $this->assertSame(1.97, $search->items[0]->price);
        $this->assertTrue($search->items[0]->availability);
    }

    public function test_real_stock_policy_never_fabricates_stock_on_out_of_stock_or_unknown(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/601001*' => Http::response([
                'itemId' => 601001,
                'name' => 'Out of Stock Item With MaxItems',
                'salePrice' => 10.00,
                'availableOnline' => false,
                'stock' => 'Not available',
                'maxItemsInOrder' => 99,
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/601002*' => Http::response([
                'itemId' => 601002,
                'name' => 'Unknown Availability Item',
                'salePrice' => 15.00,
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/601003*' => Http::response([
                'itemId' => 601003,
                'name' => 'In Stock Real Qty Item',
                'salePrice' => 1.97,
                'availableOnline' => true,
                'stock' => 'Available',
                'maxItemsInOrder' => 12,
            ], 200),
        ]);

        /** @var WalmartImportService $importService */
        $importService = app(WalmartImportService::class);

        $oos = $importService->importProduct('601001');
        $this->assertSame(0, (int) $oos['product']->stock_quantity);

        $unknown = $importService->importProduct('601002');
        $this->assertSame(0, (int) $unknown['product']->stock_quantity);

        $inStock = $importService->importProduct('601003');
        $this->assertSame(12, (int) $inStock['product']->stock_quantity);
    }

    public function test_variants_include_current_item_when_listed_in_walmart_variants_array(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/21362815600*' => Http::response([
                'itemId' => 21362815600,
                'parentItemId' => 21314309401,
                'name' => 'Christmas Pizza 2D Ornament',
                'color' => 'B',
                'size' => 'Slice',
                'salePrice' => 4.12,
                'availableOnline' => true,
                'stock' => 'Available',
                'maxItemsInOrder' => 12,
                'largeImage' => 'https://i5.walmartimages.com/asr/b.jpeg',
                'variants' => [21314309401, 21362815600],
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items?ids=21314309401*' => Http::response([
                'items' => [
                    [
                        'itemId' => 21314309401,
                        'name' => 'Christmas Pizza 2D Ornament',
                        'color' => 'A',
                        'salePrice' => 6.16,
                        'availableOnline' => true,
                        'stock' => 'Available',
                        'maxItemsInOrder' => 12,
                        'largeImage' => 'https://i5.walmartimages.com/asr/a.jpeg',
                    ],
                ],
            ], 200),
        ]);

        /** @var WalmartProductService $productService */
        $productService = app(WalmartProductService::class);
        $dto = $productService->getProductDetail('21362815600', 'item_id');

        $this->assertCount(2, $dto->variants);
        $this->assertSame('21314309401', $dto->variants[0]->variantId);
        $this->assertSame(6.16, $dto->variants[0]->price);
        $this->assertSame('21362815600', $dto->variants[1]->variantId);
        $this->assertSame(4.12, $dto->variants[1]->price);

        /** @var WalmartImportService $importService */
        $importService = app(WalmartImportService::class);
        $imported = $importService->importProduct('21362815600', [
            'markup_type' => 'percentage',
            'markup_value' => 0,
        ]);

        $product = $imported['product'];
        $this->assertEqualsWithDelta((float) $product->cost_per_item, (float) $product->price, 0.001, 'a chosen 0% sells at cost');
        $this->assertSame(24, (int) $product->stock_quantity);
        $this->assertCount(2, $product->variants);
        $this->assertSame(12, (int) $product->variants->firstWhere('walmart_variant_id', '21314309401')->stock);
        $this->assertSame(12, (int) $product->variants->firstWhere('walmart_variant_id', '21362815600')->stock);

        // Audit issue 25: importing again removes sale prices below the supplier cost and keeps the others.
        $product->update(['sale_price' => 1]);
        $product->variants()->where('walmart_variant_id', '21314309401')->update(['price' => 9, 'discount_price' => 5]);
        $product->variants()->where('walmart_variant_id', '21362815600')->update(['price' => 9, 'discount_price' => 4.12]);
        $again = $importService->importProduct('21362815600', ['markup_type' => 'percentage', 'markup_value' => 50])['product']->fresh('variants');
        $this->assertNull($again->sale_price);
        $this->assertNull($again->variants->firstWhere('walmart_variant_id', '21314309401')->discount_price);
        $this->assertEquals(4.12, (float) $again->variants->firstWhere('walmart_variant_id', '21362815600')->discount_price);

        // Nothing or 0 chosen: the saved 50% stays.
        foreach ([[], ['markup_type' => 'fixed', 'markup_value' => 0]] as $options) {
            $kept = $importService->importProduct('21362815600', $options)['product']->fresh();
            $this->assertSame('percentage', $kept->sync_markup_type);
            $this->assertEquals(50, (float) $kept->sync_markup_value);
        }
    }

    public function test_walmart_jit_sync_on_detail_view_cart_and_checkout(): void
    {
        $this->configureMockWalmartIo();

        $cat = Category::first();
        $product = Product::create([
            'name' => 'Walmart JIT Item',
            'slug' => 'walmart-jit-item',
            'price' => 24.00,
            'cost_per_item' => 20.00,
            'sync_markup_type' => 'percentage',
            'sync_markup_value' => 20,
            'stock_quantity' => 10,
            'sku' => 'WMT-990011',
            'category_id' => $cat->id,
            'status' => 'published',
            'import_source' => 'walmart',
            'is_walmart_product' => true,
            'walmart_item_id' => '990011',
            'walmart_synced_at' => now()->subHours(10),
        ]);
        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'https://i5.walmartimages.com/asr/jit.jpeg',
            'is_primary' => true,
        ]);

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/items/990011*' => Http::sequence()
                ->push([
                    'itemId' => 990011,
                    'name' => 'Walmart JIT Item',
                    'salePrice' => 25.00,
                    'availableOnline' => true,
                    'stock' => 'Available',
                    'maxItemsInOrder' => 8,
                ], 200)
                ->push([
                    'itemId' => 990011,
                    'name' => 'Walmart JIT Item',
                    'salePrice' => 25.00,
                    'availableOnline' => false,
                    'stock' => 'Not available',
                ], 200),
        ]);

        /** @var \App\Services\InventorySyncService $syncService */
        $syncService = app(\App\Services\InventorySyncService::class);
        $auth = app(WalmartAuthService::class);

        // 1. Detail view sync disabled -> skipped
        $auth->saveSettings(['walmart_sync_on_product_view' => false]);
        $disabledRes = $syncService->syncProductOnDetailView($product);
        $this->assertFalse($disabledRes['synced']);
        $this->assertSame('walmart_view_sync_disabled', $disabledRes['reason']);

        // 2. Detail view sync enabled -> syncs price ($30.00) & stock (8), then respects cooldown
        $auth->saveSettings(['walmart_sync_on_product_view' => true]);
        $viewRes = $syncService->syncProductOnDetailView($product);
        $this->assertTrue($viewRes['synced']);
        $this->assertSame('walmart', $viewRes['supplier']);

        $product->refresh();
        $this->assertSame(8, (int) $product->stock_quantity);
        $this->assertSame(30.00, (float) $product->price);

        $cooldownRes = $syncService->syncProductOnDetailView($product);
        $this->assertFalse($cooldownRes['synced']);
        $this->assertSame('recently_synced', $cooldownRes['reason']);

        // 3. Cart JIT sync skips fresh, and when stale + enabled updates out-of-stock (0)
        $freshCart = $syncService->jitSyncProduct($product->id, 'cart');
        $this->assertFalse($freshCart['synced']);
        $this->assertSame('still_fresh', $freshCart['reason']);

        $product->update(['walmart_synced_at' => now()->subHours(10)]);
        $auth->saveSettings(['walmart_sync_on_add_to_cart' => false, 'walmart_sync_on_checkout' => true]);
        $cartDisabled = $syncService->jitSyncProduct($product->id, 'cart');
        $this->assertFalse($cartDisabled['synced']);
        $this->assertSame('walmart_cart_sync_disabled', $cartDisabled['reason']);

        $checkoutRes = $syncService->jitSyncProduct($product->id, 'checkout');
        $this->assertTrue($checkoutRes['synced']);
        $this->assertSame('walmart', $checkoutRes['supplier']);
        $this->assertSame(0, (int) $checkoutRes['stock_quantity']);
    }

    public function test_walmart_search_filters_and_taxonomy_categories(): void
    {
        $this->configureMockWalmartIo();

        Http::fake([
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/taxonomy*' => Http::response([
                'categories' => [
                    ['id' => '4044', 'name' => 'Home', 'path' => 'Home', 'children' => []],
                    ['id' => '5438', 'name' => 'Clothing', 'path' => 'Clothing', 'children' => []],
                ],
            ], 200),
            'https://developer.api.walmart.com/api-proxy/service/affil/product/v2/search*' => Http::response([
                'totalResults' => 3,
                'items' => [
                    [
                        'itemId' => 810001,
                        'name' => 'Hanes Hoodie Mid',
                        'brandName' => 'Hanes',
                        'salePrice' => 24.00,
                        'availableOnline' => true,
                        'maxItemsInOrder' => 12,
                    ],
                    [
                        'itemId' => 810002,
                        'name' => 'Hanes Hoodie Low',
                        'brandName' => 'Hanes',
                        'salePrice' => 15.00,
                        'availableOnline' => true,
                        'maxItemsInOrder' => 12,
                    ],
                    [
                        'itemId' => 810003,
                        'name' => 'Hanes Hoodie OOS',
                        'brandName' => 'Hanes',
                        'salePrice' => 18.00,
                        'availableOnline' => false,
                        'stock' => 'Not available',
                    ],
                ],
            ], 200),
        ]);

        // 1. Taxonomy categories endpoint (sorted alphabetically)
        $catRes = $this->getJson('/api/admin/walmart/categories');
        $catRes->assertOk()
            ->assertJsonPath('isError', false)
            ->assertJsonPath('data.0.id', '5438')
            ->assertJsonPath('data.0.name', 'Clothing')
            ->assertJsonPath('data.1.id', '4044');

        // 2. Search with category_id, brand, min/max price, in_stock_only, and price_asc sort
        /** @var WalmartProductService $productService */
        $productService = app(WalmartProductService::class);
        $res = $productService->search([
            'query' => 'hoodie',
            'category_id' => '5438',
            'brand' => 'Hanes',
            'min_price' => 10,
            'max_price' => 30,
            'in_stock_only' => true,
            'sort' => 'price_asc',
        ]);

        $this->assertCount(2, $res->items);
        $this->assertSame('810002', $res->items[0]->productId);
        $this->assertSame(15.00, $res->items[0]->price);
        $this->assertSame('810001', $res->items[1]->productId);
        $this->assertSame(24.00, $res->items[1]->price);

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/search')) {
                return false;
            }
            $data = $request->data();
            return ($data['categoryId'] ?? null) === '5438'
                && ($data['facet'] ?? null) === 'on'
                && ($data['facet.filter'] ?? null) === 'brand:Hanes'
                && ($data['facet.range'] ?? null) === 'price:[10 TO 30]'
                && !array_key_exists('order', $data);
        });
    }

    protected function configureMockWalmartIo(): void
    {
        app(WalmartAuthService::class)->saveSettings([
            'walmart_provider' => 'walmart_io',
            'walmart_api_enabled' => true,
            'walmart_client_id' => 'test-consumer-id',
            'walmart_key_version' => '1',
            'walmart_private_key' => $this->rsaPrivatePem,
            'walmart_rate_limit_delay_ms' => 100,
        ]);
    }
}
