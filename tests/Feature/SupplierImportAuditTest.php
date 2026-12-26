<?php

namespace Tests\Feature;

use Alibaba\Services\AlibabaAuthService;
use Alibaba\Services\AlibabaImportService;
use Alibaba\Services\AlibabaService;
use AliExpress\Services\AliExpressImportService;
use AliExpress\Services\AliExpressService;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use CjDropshipping\Services\CjDropshippingService;
use CjDropshipping\Services\CjImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Audit 25 Dec 2026: importing supplier products again. The number in each test name is the issue number. */
class SupplierImportAuditTest extends TestCase
{
    use RefreshDatabase;

    private array $options = [];
    private mixed $cost = 10.0;

    protected function setUp(): void
    {
        parent::setUp();
        Category::forceCreate(['name' => 'Test', 'slug' => 'test']);
    }

    /** Imports product P1 with $this->options: [supplier id, SKU or null, name, cost, stock]. */
    private function import(string $supplier): Product
    {
        $row = fn (array $keys) => array_map(fn (array $o) => array_filter(array_combine($keys, $o), fn ($v) => $v !== null), $this->options);

        if ($supplier === 'cj') {
            $api = $this->createMock(CjDropshippingService::class);
            $api->method('getProductDetail')->willReturn(['pid' => 'P1', 'productNameEn' => 'Desk lamp', 'productSku' => 'P1', 'sellPrice' => $this->cost,
                'variants' => $row(['vid', 'variantSku', 'variantKeyEn', 'variantSellPrice', 'stock'])]);

            return (new CjImportService($api))->importCjProduct('P1', 50)->fresh();
        }
        if ($supplier === 'aliexpress') {
            $api = $this->createMock(AliExpressService::class);
            $api->method('getProductDetail')->willReturn(['productId' => 'P1', 'title' => 'Desk lamp', 'costPrice' => $this->cost,
                'variants' => $row(['sku_id', 'x', 'name', 'cost_price', 'stock'])]);

            return (new AliExpressImportService($api))->importAliExpressProduct('P1', 50)->fresh();
        }
        $auth = $this->createMock(AlibabaAuthService::class);
        $auth->method('getConfiguration')->willReturn(['default_profit_margin' => 25, 'default_stock' => 5]);
        $api = $this->createMock(AlibabaService::class);
        $api->method('getProductDetail')->willReturn(['product_id' => 'P1', 'title' => 'Desk lamp', 'price' => $this->cost,
            'variants' => $row(['sku_id', 'sku_code', 'title', 'price', 'stock'])]);

        return (new AlibabaImportService($api, $auth))->importProduct('P1', 50)->fresh();
    }

    public static function suppliers(): array
    {
        return ['cj' => ['cj'], 'aliexpress' => ['aliexpress'], 'alibaba' => ['alibaba']];
    }

    #[DataProvider('suppliers')]
    public function test_25_importing_again_removes_a_sale_price_below_the_new_cost(string $supplier): void
    {
        $product = $this->import($supplier);
        $product->update(['sale_price' => 12]);
        $this->assertEquals(12, (float) $this->import($supplier)->sale_price);

        $this->cost = 20.0;
        $product = $this->import($supplier);

        $this->assertNull($product->sale_price);
        $this->assertEquals(30, (float) $product->price);
        $log = \App\Models\InventorySyncLog::where('product_id', $product->id)->sole();
        $this->assertEquals([['label' => 'product', 'sale_price' => 12, 'cost' => 20]], $log->details['sale_removed_below_cost']);
    }

    #[DataProvider('suppliers')]
    public function test_55_a_second_import_keeps_the_options(string $supplier): void
    {
        $this->options = [['V1', 'S1', 'Red', 10, 5], ['V2', 'S2', 'Blue', 10, 5], ['V3', 'S3', 'Green', 10, 5], ['V4', 'S4', 'Black', 10, 5]];
        $product = $this->import($supplier);
        $ids = $product->variants()->pluck('id', 'combination_label');
        $user = User::factory()->create();
        foreach (['Red', 'Green'] as $name) {
            Cart::create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $ids[$name], 'quantity' => 1]);
        }
        $product->update(['status' => 'draft']);

        // Other order, new prices, Red has another name, Green and Black are gone.
        $this->options = [['V2', 'S2', 'Blue', 20, 3], ['V1', 'S1', 'Crimson', 20, 2]];
        $product = $this->import($supplier);

        $now = $product->variants()->get()->keyBy('id');
        $this->assertEqualsCanonicalizing([$ids['Red'], $ids['Blue'], $ids['Green']], $now->keys()->all());
        $this->assertSame(['Crimson', 2, 30.0], [$now[$ids['Red']]->combination_label, (int) $now[$ids['Red']]->available_quantity, (float) $now[$ids['Red']]->price]);
        $this->assertSame(0, (int) $now[$ids['Green']]->available_quantity);
        $this->assertSame(2, Cart::count());
        $this->assertSame('draft', $product->status, 'an import does not publish a product that was taken offline');

        // Black is back: the same option again, not a second one.
        $this->options[] = ['V4', 'S4', 'Black', 10, 7];
        $this->assertSame($ids['Black'], $this->import($supplier)->variants()->where('combination_label', 'Black')->sole()->id);
    }

    #[DataProvider('suppliers')]
    public function test_55_options_without_a_supplier_number_are_matched_by_name(string $supplier): void
    {
        $this->options = [[null, null, 'Red', 10, 5], [null, null, 'Blue', 10, 5]];
        $ids = $this->import($supplier)->variants()->pluck('id', 'combination_label')->all();
        $this->options = array_reverse($this->options);

        $this->assertEquals($ids, $this->import($supplier)->variants()->pluck('id', 'combination_label')->all());
    }

    public function test_100_a_cj_option_without_a_price_costs_what_the_product_costs(): void
    {
        $this->cost = '2.00-10.00';
        $this->options = [['V1', 'S1', 'Red', null, 5], ['V2', 'S2', 'Blue', '4-6', 5]];
        $product = $this->import('cj');

        $this->assertSame(['Blue' => 9.0, 'Red' => 15.0], $product->variants()->pluck('price', 'combination_label')->map(fn ($p) => (float) $p)->sortKeys()->all());
        $this->assertSame(9.0, (float) $product->price);

        $this->cost = 0;
        $this->options = [['V9', 'S9', 'Grey', null, 5]];
        $product = $this->import('cj');
        $this->assertSame('draft', $product->status);
        $this->assertFalse($product->variants()->where('combination_label', 'Grey')->exists());
    }
}
