<?php

namespace Tests\Feature\Adversarial;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SiteSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Audit 25 Dec 2026: product, stock, category and import issues. The number in each test name is the issue number. */
class CatalogAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    private function adminHeaders(string $role = 'super_admin'): array
    {
        return $this->bearer($this->adminToken($this->makeAdmin(['role' => $role]))) + ['Accept' => 'application/json'];
    }

    private function makeVariant(Product $product, array $attrs = []): ProductVariant
    {
        $id = DB::table('product_variants')->insertGetId(array_merge([
            'product_id' => $product->id, 'combination_label' => 'Red', 'price' => 20, 'available_quantity' => 0, 'stock' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));

        return ProductVariant::findOrFail($id);
    }

    public static function importFolders(): array
    {
        return ['amazon' => ['amazon'], 'cj' => ['cj'], 'aliexpress' => ['aliexpress'], 'alibaba' => ['alibaba']];
    }

    #[DataProvider('importFolders')]
    public function test_152_an_import_of_another_store_is_not_shown_or_started(string $supplier): void
    {
        Storage::fake('local');
        $other = json_encode(['batch_id' => 'batch_b', 'status' => 'completed', 'database' => 'testdb_pet']);
        Storage::disk('local')->put("{$supplier}_imports/batch_b.json", $other);
        Storage::disk('local')->put("{$supplier}_imports/batch_a.json", json_encode(['batch_id' => 'batch_a', 'status' => 'completed', 'database' => 'testdb_goldenmark']));
        $headers = $this->adminHeaders();

        $this->getJson("/api/admin/{$supplier}/bulk-import-status/batch_a", $headers)->assertOk()->assertJsonPath('data.batch_id', 'batch_a');
        $this->getJson("/api/admin/{$supplier}/bulk-import-status/batch_b", $headers)->assertStatus(404);
        $this->postJson("/api/admin/{$supplier}/process-batch/batch_b", [], $headers)->assertStatus(404);
        $this->assertSame($other, Storage::disk('local')->get("{$supplier}_imports/batch_b.json"));
    }

    public function test_114_product_total_follows_the_options(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 0]);
        $red = $this->makeVariant($product);
        $blue = $this->makeVariant($product, ['combination_label' => 'Blue', 'sku' => 'BLUE-1']);
        $headers = $this->adminHeaders();

        $this->putJson("/api/admin/products/inventory/{$red->id}/quantity", ['quantity' => 5], $headers)->assertOk();
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
        $this->assertSame(5, (int) DB::table('product_variants')->where('id', $red->id)->value('stock'));

        $this->postJson('/api/admin/products/inventory/bulk-update', ['variant_ids' => [$red->id, $blue->id], 'action' => 'add', 'quantity' => 2], $headers)->assertOk();
        $this->assertSame(9, (int) $product->fresh()->stock_quantity);

        // An empty cell leaves the option alone, a zero sells it out.
        $csv = "Variant ID,Product Name,Variant Combination,SKU,Barcode,Available Stock,Price\n{$red->id},P,Red,,,,20\n{$blue->id},P,Blue,BLUE-1,,0,20\n";
        $this->post('/api/admin/products/inventory/import-csv', ['file' => UploadedFile::fake()->createWithContent('stock.csv', $csv)], $headers)
            ->assertOk();
        $this->assertSame(0, (int) $blue->fresh()->available_quantity);
        $this->assertSame(7, (int) $red->fresh()->available_quantity);
        $this->assertSame(7, (int) $product->fresh()->stock_quantity);
    }

    public function test_114_a_sold_out_option_is_not_in_stock(): void
    {
        // The checkout lowers only available_quantity.
        $soldOut = $this->makeProduct(['name' => 'Sold out', 'stock_quantity' => 3]);
        $variant = $this->makeVariant($soldOut, ['available_quantity' => 0, 'stock' => 3]);
        $simple = $this->makeProduct(['name' => 'Simple', 'stock_quantity' => 3]);
        $withOption = $this->makeProduct(['name' => 'With option', 'stock_quantity' => 0]);
        $this->makeVariant($withOption, ['available_quantity' => 4]);

        $this->assertSame(0, (int) $variant->stock);
        $ids = collect($this->getJson('/api/ecommerce/products?in_stock=1&per_page=50')->assertOk()->json('data.data') ?? [])->pluck('id')->sort()->values()->all();
        $this->assertSame([$simple->id, $withOption->id], $ids);
    }

    public function test_81_public_lists_come_in_pages(): void
    {
        Schema::table('categories', fn ($t) => $t->string('status')->default('active'));
        $category = \App\Models\Category::forceCreate(['name' => 'Home', 'slug' => 'home', 'status' => 'active']);
        $product = $this->makeProduct(['category_id' => $category->id]);
        foreach (range(1, 60) as $i) {
            $this->makeProduct(['category_id' => $category->id]);
            DB::table('reviews')->insert(['product_id' => $product->id, 'user_id' => $i, 'rating' => 5, 'comment' => "Nr $i", 'status' => 'active', 'created_at' => now()->addMinutes($i), 'updated_at' => now()]);
        }

        $answer = $this->getJson('/api/ecommerce/categories/home')->assertOk()->json('data');
        $this->assertSame([50, 61, 2], [count($answer['products']), $answer['products_pagination']['total'], $answer['products_pagination']['last_page']]);
        $this->assertCount(11, $this->getJson('/api/ecommerce/categories/home?page=2')->json('data.products'));
        $this->assertArrayNotHasKey('products', $this->getJson('/api/ecommerce/categories/home?lite=1')->json('data'));

        $reviews = $this->getJson("/api/ecommerce/products/{$product->id}/reviews")->assertOk()->json('data');
        $this->assertSame([50, 'Nr 60'], [count($reviews), $reviews[0]['comment']]);
        $this->assertCount(10, $this->getJson("/api/ecommerce/products/{$product->id}/reviews?page=2")->json('data.data'));

        DB::table('categories')->update(['status' => 'inactive']);
        $this->getJson('/api/ecommerce/categories/home')->assertNotFound();
    }

    public function test_81_text_search_is_limited_per_visitor(): void
    {
        $key = 'catalog-search:' . \App\Services\TenantDatabaseManager::currentDatabase() . ':127.0.0.1';
        $this->getJson('/api/ecommerce/products/suggestions?q=lamp')->assertOk();
        \Illuminate\Support\Facades\RateLimiter::increment($key, 60, 300);
        $this->getJson('/api/ecommerce/products/suggestions?q=lamp')->assertStatus(429);
        $this->getJson('/api/ecommerce/products/suggestions')->assertOk();
    }

    /** A sync service whose outside calls are fakes that write down each call. */
    private function fakeAmazonSync(array $answer): object
    {
        return new class($answer) extends \App\Services\AmazonSmartSyncService {
            public array $calls = [];

            public function __construct(public array $answer)
            {
            }

            protected function fetchBatchViaCustomScraperApi(array $asins, array $config, bool $fresh = false): array
            {
                $this->calls[] = 'custom';

                return array_fill_keys($asins, $this->answer);
            }

            protected function fetchViaBrightDataLightweight(string $asin, string $url, array $config): ?array
            {
                $this->calls[] = 'brightdata';
                throw new \Exception('Bright Data is down');
            }

            protected function fetchViaDirectHttp(string $asin, string $url, array $config): ?array
            {
                return null;
            }
        };
    }

    public function test_78_the_checkout_check_uses_the_chosen_provider_and_counts_once(): void
    {
        $setting = fn (string $key, $value) => SiteSetting::setValue($key, $value, \App\Services\AmazonSmartSyncService::SETTINGS_GROUP);
        $count = fn () => (int) SiteSetting::where('key', 'amazon_sync_daily_count')->value('value');
        $product = $this->makeProduct(['is_amazon_product' => true, 'amazon_asin' => 'B0TEST0001', 'price' => 12, 'cost_per_item' => 10]);

        $setting('sync_provider', 'custom_scraper_api');
        $sync = $this->fakeAmazonSync(['price' => 10.0, 'available' => true, 'stock' => 4]);
        $this->assertTrue($sync->jitSyncProduct($product->id)['synced']);
        $this->assertSame([['custom'], 1, 4], [$sync->calls, $count(), (int) $product->fresh()->stock_quantity]);

        DB::table('products')->update(['amazon_synced_at' => null]);
        $setting('sync_provider', 'brightdata_lightweight');
        $this->assertSame('Bright Data is down', $sync->jitSyncProduct($product->id)['error']);
        $this->assertSame(2, $count(), 'a failed call counts once');

        $setting('sync_provider', 'old_provider');
        $this->assertStringContainsString("Unknown Amazon sync provider 'old_provider'", $sync->jitSyncProduct($product->id)['error']);
        $this->assertSame([['custom', 'brightdata'], 2], [$sync->calls, $count()]);
    }

    private function amazonSetting(string $key, $value): void
    {
        SiteSetting::setValue($key, $value, \App\Services\AmazonSmartSyncService::SETTINGS_GROUP);
    }

    /** A complete Amazon product with one option in stock and one sold out, checked long ago. */
    private function amazonProductWithSoldOutOption(array $answer): array
    {
        SiteSetting::setValue('amazon_sync_on_product_view', '1', 'amazon');
        $this->amazonSetting('sync_provider', 'custom_scraper_api');
        $this->amazonSetting('custom_scraper_api_url', 'http://scraper.test');
        $this->amazonSetting('custom_scraper_api_key', 'fake');
        Http::preventStrayRequests();
        $product = $this->makeProduct([
            'is_amazon_product' => true, 'amazon_asin' => 'B0TEST0001', 'price' => 12, 'cost_per_item' => 10,
            'description' => '<p>A long enough description of a lamp for the living room.</p>',
            'variant_options' => json_encode([['name' => 'Color', 'values' => ['Red', 'Blue']]]),
        ]);
        DB::table('product_images')->insert(['product_id' => $product->id, 'image_path' => 'https://img.test/1.jpg', 'created_at' => now(), 'updated_at' => now()]);
        $this->makeVariant($product, ['amazon_asin' => 'B0TEST0001', 'sku' => 'A1', 'available_quantity' => 5, 'stock' => 5, 'image' => 'https://img.test/1.jpg']);
        $soldOut = $this->makeVariant($product, ['amazon_asin' => 'B0TEST0002', 'sku' => 'A2', 'combination_label' => 'Blue', 'image' => 'https://img.test/2.jpg']);
        $sync = $this->fakeAmazonSync($answer);
        $this->app->instance(\App\Services\AmazonSmartSyncService::class, $sync);

        return [$product, $soldOut, $sync];
    }

    public static function supplierAnswers(): array
    {
        return ['still sold out' => [['price' => 0.0, 'available' => false, 'stock' => 0]], 'no answer' => [[]]];
    }

    #[DataProvider('supplierAnswers')]
    public function test_29_opening_a_sold_out_option_again_does_not_ask_the_supplier_again(array $answer): void
    {
        [$product, $soldOut, $sync] = $this->amazonProductWithSoldOutOption($answer);
        $open = fn () => $this->postJson("/api/ecommerce/products/{$product->id}/view-sync", ['stage' => 'variant', 'variant_id' => $soldOut->id])->assertOk();

        $open();
        $first = count($sync->calls);
        $this->assertGreaterThan(0, $first);
        for ($i = 0; $i < 4; $i++) {
            $open();
        }
        $this->assertCount($first, $sync->calls);
        $this->assertGreaterThanOrEqual(1, (int) SiteSetting::where('key', 'amazon_sync_daily_count')->value('value'), 'an empty answer is counted too');

        $this->travel(16)->minutes();
        $open();
        $this->assertGreaterThan($first, count($sync->calls));
    }

    public function test_29_a_visitor_and_the_page_views_of_a_day_have_a_limit(): void
    {
        [$product, $soldOut, $sync] = $this->amazonProductWithSoldOutOption(['price' => 0.0, 'available' => false, 'stock' => 0]);
        $view = fn () => $this->postJson("/api/ecommerce/products/{$product->id}/view-sync", ['stage' => 'variant', 'variant_id' => $soldOut->id]);

        $this->amazonSetting('detail_view_daily_cap', 1);
        $view()->assertOk();
        $calls = count($sync->calls);
        $this->travel(16)->minutes();
        $view()->assertOk();
        $this->assertCount($calls, $sync->calls, 'the page view cap of the day is used up');
        $this->assertNotSame('daily_cap_reached', $sync->jitSyncProduct($product->id, 'checkout')['reason'] ?? null);

        for ($i = 0; $i < 60; $i++) {
            $last = $view();
        }
        $last->assertStatus(429);
    }

    public function test_29_the_last_part_of_the_daily_cap_is_for_checkout(): void
    {
        [$product, , $sync] = $this->amazonProductWithSoldOutOption(['price' => 10.0, 'available' => true, 'stock' => 4]);
        $this->amazonSetting('daily_request_cap_enabled', '1');
        $this->amazonSetting('daily_request_cap', 10);
        SiteSetting::setValue('amazon_sync_daily_date', now()->format('Y-m-d'), \App\Services\AmazonSmartSyncService::USAGE_GROUP);
        $used = fn (int $n) => SiteSetting::setValue('amazon_sync_daily_count', $n, \App\Services\AmazonSmartSyncService::USAGE_GROUP);

        $used(7);
        $this->assertFalse($sync->isDailyCapReached());
        $used(8);
        $this->assertTrue($sync->isDailyCapReached());
        $this->assertSame('daily_cap_reached', $sync->jitSyncProduct($product->id, 'cart')['reason']);
        $this->assertSame([], $sync->calls);
        $this->assertTrue($sync->jitSyncProduct($product->id, 'checkout')['synced']);
        $used(10);
        $this->assertTrue($sync->isDailyCapReached(null, true));
    }

    public function test_61_an_order_is_sent_to_cj_once_and_complete(): void
    {
        Schema::table('product_variants', fn ($t) => $t->string('cj_vid')->nullable());
        SiteSetting::setValue('cj_api_key', 'fake', 'cj');
        SiteSetting::setValue('cj_base_url', 'https://cj.test', 'cj');
        $lamp = $this->makeProduct(['name' => 'Lamp']);
        $own = $this->makeProduct(['name' => 'Own mug']);
        $order = $this->makeOrder(['payment_status' => 'paid', 'shipping_country' => 'United States', 'shipping_state' => 'New York'], [
            ['product_id' => $lamp->id, 'variant_id' => $this->makeVariant($lamp, ['cj_vid' => 'V1'])->id, 'quantity' => 2],
            ['product_id' => $own->id],
        ]);
        $headers = $this->adminHeaders();
        $url = "/api/admin/cj/orders/{$order->id}/fulfill";
        $sent = [];
        Http::preventStrayRequests();
        Http::fake([
            'cj.test/authentication/*' => Http::response(['data' => ['accessToken' => 't']]),
            'cj.test/logistic/*' => Http::response(['code' => 200, 'data' => [['logisticName' => 'Fast', 'logisticPrice' => 20], ['logisticName' => 'Slow', 'logisticPrice' => 4]]]),
            'cj.test/shopping/order/create' => function ($request) use (&$sent, $url, $headers) {
                $sent[] = $request->data();
                if (count($sent) === 1) {
                    $this->postJson($url, [], $headers)->assertStatus(409); // the second click, while CJ is still answering
                }

                return Http::response(['code' => 200, 'data' => ['orderId' => 'CJ1']]);
            },
        ]);

        $answer = $this->postJson($url, [], $headers)->assertOk()->json('data');
        $this->postJson($url, [], $headers)->assertOk();

        $this->assertCount(1, $sent);
        $this->assertSame(['US', 'New York', 'Slow', [['vid' => 'V1', 'quantity' => 2]]],
            [$sent[0]['shippingCountryCode'], $sent[0]['shippingProvince'], $sent[0]['logisticName'], $sent[0]['products']]);
        $this->assertSame(['Own mug'], array_column($answer['skipped_items'], 'name'));
        $this->assertSame('CJ1', $order->fresh()->cj_order_id);

        $unknown = $this->makeOrder(['payment_status' => 'paid', 'shipping_country' => 'Atlantis'], [
            ['product_id' => $lamp->id, 'variant_id' => ProductVariant::first()->id],
        ]);
        $this->postJson("/api/admin/cj/orders/{$unknown->id}/fulfill", [], $headers)->assertStatus(422);
        $this->assertCount(1, $sent);
    }

    private function importShopify(string $csv, array $fields = []): \Illuminate\Testing\TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);
        $category = \App\Models\Category::firstOrCreate(['slug' => 'home'], ['name' => 'Home'])->id;

        return $this->post('/api/admin/products/import-shopify', $fields + ['file' => $file, 'category_id' => $category, 'default_stock' => 10], $this->adminHeaders());
    }

    public function test_65_shopify_file_decides_stock_and_visibility(): void
    {
        $head = "Handle,Title,Published,Option1 Name,Option1 Value,Variant SKU,Variant Inventory Qty,Variant Price\n";
        $this->importShopify($head
            . "oak-stool,Oak stool,false,Title,Default Title,OAK-1,0,10\n"
            . "pine-shelf,Pine shelf,true,Title,Default Title,PINE-1,,10\n"
            . "ash-table,Ash table,true,Title,Default Title,ASH-1,-3,10\n", ['price_markup' => -10])->assertOk();

        $oak = Product::where('url_handle', 'oak-stool')->firstOrFail();
        $this->assertSame(['draft', 0, 9.0], [$oak->status, (int) $oak->stock_quantity, (float) $oak->price]);
        $this->assertSame(0, (int) $oak->variants()->first()->available_quantity);
        $pine = Product::where('url_handle', 'pine-shelf')->firstOrFail();
        $this->assertSame(['published', 10], [$pine->status, (int) $pine->stock_quantity]);
        $this->assertSame(0, (int) Product::where('url_handle', 'ash-table')->value('stock_quantity'));

        // A status the admin chose wins over the file.
        $this->importShopify($head . "oak-stool,Oak stool,false,Title,Default Title,OAK-1,4,10\n", ['status' => 'published'])->assertOk();
        $this->assertSame(['published', 4], [$oak->fresh()->status, (int) $oak->fresh()->stock_quantity]);

        // A preview lists what would be replaced and saves nothing.
        $this->importShopify($head . "oak-stool,Changed name,false,Title,Default Title,OAK-1,1,99\n", ['preview' => 1])
            ->assertOk()->assertJsonPath('data.data.updated_products.0.id', $oak->id);
        $this->assertSame(['Oak stool', 4], [$oak->fresh()->name, (int) $oak->fresh()->stock_quantity]);
    }

    public function test_55_shopify_import_keeps_the_options_in_carts_and_orders(): void
    {
        $head = "Handle,Title,Option1 Name,Option1 Value,Variant SKU,Variant Inventory Qty,Variant Price\n";
        $this->importShopify($head . "mug,Clay mug,Color,Red,,5,10\nmug,,,Blue,,5,10\nmug,,,Green,,5,10\nmug,,,Black,,5,10\n")->assertOk();
        $product = Product::where('url_handle', 'mug')->firstOrFail();
        $ids = $product->variants()->pluck('id', 'combination_label');
        $user = $this->makeUser();
        foreach (['Red', 'Green'] as $color) {
            DB::table('carts')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $ids[$color], 'quantity' => 1]);
        }

        // Other order in the file, Green and Black are gone.
        $this->importShopify($head . "mug,Clay mug,Color,Blue,,3,12\nmug,,,Red,,2,12\n")->assertOk();

        $now = $product->variants()->get()->keyBy('combination_label');
        $this->assertEqualsCanonicalizing(['Red', 'Blue', 'Green'], $now->keys()->all());
        $this->assertSame([$ids['Red'], $ids['Blue'], $ids['Green']], [$now['Red']->id, $now['Blue']->id, $now['Green']->id]);
        $this->assertSame([2, 3, 0], [(int) $now['Red']->available_quantity, (int) $now['Blue']->available_quantity, (int) $now['Green']->available_quantity]);
        $this->assertSame(12.0, (float) $now['Red']->price);
        $this->assertSame(2, DB::table('carts')->count());
    }
}
