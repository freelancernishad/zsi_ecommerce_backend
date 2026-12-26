<?php

namespace Tests\Feature\Adversarial;

use Amazon\Services\AmazonDatasetImportService;
use Amazon\Services\AmazonImportService;
use Amazon\Services\AmazonScraperService;
use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use App\Services\InventorySyncService;
use App\Support\SyncPriceRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** An Amazon import with a minus markup sells below cost on purpose; without a markup it sells at the Amazon price. */
class AmazonMinusMarkupTest extends TestCase
{
    use AdversarialHarness, RefreshDatabase;

    private array $headers;

    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => 'test-only-jwt-secret-for-local-pest-suite-0123456789', 'tenants.domains' => ['localhost' => 'testdb_goldenmark'],
            'tenants.fallback' => 'testdb_goldenmark', 'tenants.original_default_database' => 'testdb_goldenmark',
            'tenants.current_database' => 'testdb_goldenmark', 'database.connections.mysql.database' => 'testdb_goldenmark']);
        $this->headers = $this->bearer($this->adminToken($this->makeAdmin(['role' => 'super_admin'])));
        $this->categoryId = \App\Models\Category::create(['name' => 'Lamps', 'slug' => 'lamps'])->id;
        $scraper = $this->createMock(AmazonScraperService::class);
        $scraper->method('extractAsin')->willReturnArgument(0);
        $scraper->method('getProductDetail')->willReturnCallback(fn (string $asin) => $this->amazonData($asin));
        $this->app->instance(AmazonScraperService::class, $scraper);
        $this->app->forgetInstance(AmazonImportService::class);
    }

    private function amazonData(string $asin): array
    {
        $data = ['asin' => $asin, 'title' => "Lamp {$asin} for desks", 'price' => 100.00, 'variants' => []];
        if (str_ends_with($asin, 'V')) { // two options
            foreach (['Red' => 100.00, 'Blue' => 4.00] as $color => $price) {
                $data['variants'][] = ['id' => $color, 'asin' => 'B0OPTION' . strtoupper(substr($color . 'X', 0, 2)), 'title' => $color,
                    'attributes' => ['Color' => $color], 'price' => $price, 'stock' => 3, 'available' => true];
            }
        }

        return $data;
    }

    private function product(string $asin): ?Product
    {
        return Product::with('variants')->where('amazon_asin', $asin)->first();
    }

    public static function markups(): array
    {
        return [
            'percent' => [['markup_type' => 'percentage', 'profit_margin_percent' => -1], 99.00, 'percentage', -1],
            'fixed' => [['markup_type' => 'fixed', 'fixed_markup_amount' => -2.5], 97.50, 'fixed', -2.5],
            'zero' => [['markup_type' => 'percentage', 'profit_margin_percent' => 0], 100.00, 'percentage', 0],
            'fixed zero' => [['markup_type' => 'fixed', 'fixed_markup_amount' => 0], 100.00, 'percentage', 0],
            'nothing' => [[], 100.00, 'percentage', 0],
            'normal' => [['markup_type' => 'percentage', 'profit_margin_percent' => 10], 110.00, 'percentage', 10],
        ];
    }

    #[DataProvider('markups')]
    public function test_single_bulk_and_dataset_import(array $markup, float $price, string $type, float $value): void
    {
        $this->postJson('/api/admin/amazon/import', ['category_id' => $this->categoryId, 'asin_or_url' => 'B0MINUS001'] + $markup, $this->headers)->assertOk();
        $this->postJson('/api/admin/amazon/bulk-import', ['category_id' => $this->categoryId, 'asins_or_urls' => ['B0MINUS002', 'B0MINUS003'], 'sync' => true] + $markup, $this->headers)
            ->assertOk()->assertJsonPath('data.successful', 2);
        $this->viaDataset('B0MINUS004', $markup);

        foreach (['B0MINUS001', 'B0MINUS002', 'B0MINUS003', 'B0MINUS004'] as $asin) {
            $product = $this->product($asin);
            $this->assertEqualsWithDelta($price, (float) $product->price, 0.001, $asin);
            $this->assertSame($type, $product->sync_markup_type, $asin);
            $this->assertEqualsWithDelta($value, (float) $product->sync_markup_value, 0.001, $asin);
            $this->assertEqualsWithDelta(100, (float) $product->cost_per_item, 0.001, $asin);
        }
    }

    private function viaDataset(string $asin, array $markup): void
    {
        $dataset = $this->app->make(AmazonDatasetImportService::class);
        (new ReflectionMethod($dataset, 'persistProduct'))->invoke($dataset, $this->amazonData($asin), $markup,
            ['default_stock' => 5, 'default_status' => 'published', 'affiliate_tag' => '']);
    }

    public function test_every_option_gets_the_minus(): void
    {
        $markup = ['markup_type' => 'percentage', 'profit_margin_percent' => -10];
        $this->postJson('/api/admin/amazon/import', ['category_id' => $this->categoryId, 'asin_or_url' => 'B0MINUS01V'] + $markup, $this->headers)->assertOk();
        $this->viaDataset('B0MINUS02V', $markup);
        foreach (['B0MINUS01V', 'B0MINUS02V'] as $asin) {
            $this->assertEqualsWithDelta([3.60, 90.00], $this->product($asin)->variants->pluck('price')->map(fn ($p) => (float) $p)->sort()->values()->all(), 0.001);
        }
    }

    public function test_a_minus_as_large_as_the_price_is_refused(): void
    {
        $this->postJson('/api/admin/amazon/import', ['category_id' => $this->categoryId, 'asin_or_url' => 'B0MINUS001', 'markup_type' => 'percentage', 'profit_margin_percent' => -100], $this->headers)
            ->assertStatus(422);
        // The cheapest option costs $4.
        $markup = ['markup_type' => 'fixed', 'fixed_markup_amount' => -4];
        $response = $this->postJson('/api/admin/amazon/import', ['category_id' => $this->categoryId, 'asin_or_url' => 'B0MINUS01V'] + $markup, $this->headers)->assertStatus(422);
        $this->assertStringContainsString('$4.00', $response->json('message'));
        try {
            $this->viaDataset('B0MINUS02V', $markup);
            $this->fail('The dataset import accepted it.');
        } catch (\Exception $e) {
            $this->assertSame(422, $e->getCode());
        }
        $this->assertSame(0, Product::whereIn('amazon_asin', ['B0MINUS001', 'B0MINUS01V', 'B0MINUS02V'])->count());
    }

    public function test_every_sync_keeps_the_minus_and_never_sells_for_a_cent(): void
    {
        $this->postJson('/api/admin/amazon/import', ['category_id' => $this->categoryId, 'asin_or_url' => 'B0MINUS001', 'markup_type' => 'fixed', 'fixed_markup_amount' => -5], $this->headers)->assertOk();
        $product = $this->product('B0MINUS001');
        $smart = $this->app->make(AmazonSmartSyncService::class);
        $inventory = $this->app->make(InventorySyncService::class);
        $smartPrice = new ReflectionMethod($smart, 'calculateTargetRetailPrice');
        $inventoryPrice = new ReflectionMethod($inventory, 'resolveTargetRetailPrice');
        foreach ([[50.0, 45.0], [5.0, 5.0], [4.0, 4.0]] as [$cost, $expected]) {
            $this->assertEqualsWithDelta($expected, $smartPrice->invoke($smart, $product, $cost, 95.0, $smart->getConfig()), 0.001);
            $this->assertEqualsWithDelta($expected, $inventoryPrice->invoke($inventory, $product, $cost, 95.0, 'amazon', $inventory->getConfig()), 0.001);
        }

        // A full re-sync goes through the importer with the saved markup, also when Amazon became cheaper than the minus.
        $import = $this->app->make(AmazonImportService::class);
        foreach ([[60.0, 55.0], [4.0, 4.0]] as [$cost, $expected]) {
            $import->persistNormalizedProduct(['price' => $cost] + $this->amazonData('B0MINUS001'), 'B0MINUS001', 0.0, null, 20, 'published', 'fixed', -5.0);
            $again = $this->product('B0MINUS001');
            $this->assertEqualsWithDelta($expected, (float) $again->price, 0.001);
            $this->assertEqualsWithDelta(-5, (float) $again->sync_markup_value, 0.001);
        }
    }

    public function test_zero_is_kept_and_the_shop_default_is_not_used(): void
    {
        \App\Models\SiteSetting::setValue('default_markup_percent', 25, 'amazon_sync');
        $this->postJson('/api/admin/amazon/import', ['category_id' => $this->categoryId, 'asin_or_url' => 'B0MINUS001'], $this->headers)->assertOk();
        $product = $this->product('B0MINUS001');
        $this->assertEqualsWithDelta(100, (float) $product->price, 0.001);

        $smart = $this->app->make(AmazonSmartSyncService::class);
        $inventory = $this->app->make(InventorySyncService::class);
        $this->assertEqualsWithDelta(110, (new ReflectionMethod($smart, 'calculateTargetRetailPrice'))->invoke($smart, $product, 110.0, 100.0, $smart->getConfig()), 0.001);
        $this->assertEqualsWithDelta(110, (new ReflectionMethod($inventory, 'resolveTargetRetailPrice'))->invoke($inventory, $product, 110.0, 100.0, 'amazon', $inventory->getConfig()), 0.001);
    }

    public function test_retail_price(): void
    {
        $this->assertSame(99.0, SyncPriceRule::retailPrice('percentage', -1, 100));
        $this->assertSame(120.0, SyncPriceRule::retailPrice(null, 20, 100));
        $this->assertSame(4.0, SyncPriceRule::retailPrice('fixed', -5, 4));
        $this->assertSame(0.01, SyncPriceRule::retailPrice('percentage', 0, 0));
    }
}
