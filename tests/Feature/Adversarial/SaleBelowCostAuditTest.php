<?php

namespace Tests\Feature\Adversarial;

use Alibaba\Services\AlibabaAuthService;
use Alibaba\Services\AlibabaInventoryService;
use Alibaba\Services\AlibabaService;
use Amazon\Services\AmazonImportService;
use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use App\Services\InventorySyncService;
use App\Support\SyncPriceRule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\Services\WalmartInventoryService;

/** Audit 25 Dec 2026, issue 25: when the supplier cost rises, a sale price must not stay below it. */
class SaleBelowCostAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    public static function engines(): array
    {
        return ['cj' => ['cj'], 'aliexpress' => ['aliexpress'], 'amazon' => ['amazon'], 'walmart' => ['walmart'], 'alibaba' => ['alibaba']];
    }

    /** The example of the issue: cost 10, price 15, sale price 12. */
    private function product(string $engine, ?string $option = null): Product
    {
        $product = $this->makeProduct([
            'price' => 15, 'original_price' => 15, 'sale_price' => 12, 'cost_per_item' => 10, 'stock_quantity' => 5,
            'sync_markup_type' => 'percentage', 'sync_markup_value' => 50, 'amazon_asin' => 'B0SINGLE01', 'walmart_item_id' => 'W1',
            'alibaba_product_id' => 'A1', 'is_alibaba_product' => $engine === 'alibaba',
        ]);
        if ($option !== null) {
            DB::table('product_variants')->insert([
                'product_id' => $product->id, 'combination_label' => $option, 'sku' => 'SKU-1', 'amazon_asin' => 'B0SINGLE01', 'alibaba_sku_id' => 'SKU-1',
                'price' => 15, 'discount_price' => 12, 'available_quantity' => 5, 'stock' => 5, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $product;
    }

    private function sync(string $engine, Product $product, float $cost, string $onIncrease = 'auto_update_markup'): Product
    {
        $product = Product::with('variants')->findOrFail($product->id);
        $actions = ['price_increase_action' => $onIncrease, 'price_decrease_action' => 'keep_higher_margin'];
        if ($engine === 'amazon') {
            $service = app(AmazonSmartSyncService::class);
            (new ReflectionMethod($service, 'applyProductUpdate'))->invoke($service, $product, ['price' => $cost, 'stock' => 5, 'variants' => []],
                array_merge($service->getConfig(), $actions, ['sync_variant_stock' => true]), 'keepa');
        } elseif ($engine === 'walmart') {
            $service = app(WalmartInventoryService::class);
            (new ReflectionMethod($service, 'applyProductSyncChanges'))
                ->invoke($service, $product, new WalmartProductDTO('W1', 'Item', price: $cost, availability: true, stock: 5), $actions, []);
        } elseif ($engine === 'alibaba') {
            $variants = $product->variants->map(fn ($v) => ['sku_id' => $v->alibaba_sku_id, 'price' => $cost, 'stock' => 5])->all();
            $api = $this->createStub(AlibabaService::class);
            $api->method('getLivePriceAndStock')->willReturn(['price' => $cost, 'stock' => 5, 'variants' => $variants]);
            $auth = $this->createStub(AlibabaAuthService::class);
            $auth->method('getConfiguration')->willReturn(['default_profit_margin' => 20]);
            $this->assertSame('success', (new AlibabaInventoryService($api, $auth))->syncProduct($product)['status']);
        } else {
            $service = app(InventorySyncService::class);
            (new ReflectionMethod($service, 'applyStockAndPriceChanges'))->invoke($service, $product, ['cost_price' => $cost, 'sellPrice' => $cost, 'stock' => 5],
                $engine === 'cj' ? 'cjdropshipping' : $engine, 'S1', array_merge($service->getConfig(), $actions));
        }

        return $product->fresh('variants');
    }

    private function lastLog(Product $product): object
    {
        return DB::table('inventory_sync_logs')->where('product_id', $product->id)->latest('id')->first();
    }

    private function checkoutPrice(Product $product): float
    {
        $response = $this->postJson('/api/user/orders/place-order', [
            'items' => [['product_id' => $product->id, 'variant_id' => $product->variants->first()?->id, 'quantity' => 1]],
            'payment_method' => 'cod', 'shipping_method' => 'Free Shipping',
        ] + $this->guestAddress());
        $this->assertSame(200, $response->status(), (string) $response->getContent());

        return (float) DB::table('order_items')->latest('id')->value('price');
    }

    #[DataProvider('engines')]
    public function test_25_a_cost_rise_removes_the_sale_price_and_tells_the_admin(string $engine): void
    {
        $product = $this->sync($engine, $this->product($engine), 20);

        $this->assertNull($product->sale_price);
        $this->assertEquals(30, (float) $product->price);
        $this->assertEquals(30, $this->checkoutPrice($product));
        $log = $this->lastLog($product);
        $this->assertEquals([['label' => 'product', 'sale_price' => 12, 'cost' => 20]], json_decode($log->details, true)['sale_removed_below_cost']);
        $this->assertEquals(1, $log->changes_detected);
    }

    #[DataProvider('engines')]
    public function test_25_the_same_for_the_sale_price_of_an_option(string $engine): void
    {
        $product = $this->sync($engine, $this->product($engine, 'Default'), 20);

        $this->assertNull($product->variants->first()->discount_price);
        $this->assertEquals(30, (float) $product->variants->first()->price);
        $this->assertEquals(30, $this->checkoutPrice($product));
    }

    #[DataProvider('engines')]
    public function test_25_a_sale_price_that_still_covers_the_cost_stays(string $engine): void
    {
        $product = $this->sync($engine, $this->product($engine), 11);

        $this->assertEquals(12, (float) $product->sale_price);
        $this->assertStringNotContainsString('sale_removed_below_cost', (string) DB::table('inventory_sync_logs')->where('product_id', $product->id)->value('details'));
    }

    public function test_25_a_removed_sale_counts_as_a_change_when_the_price_itself_stays(): void
    {
        // The normal price already covers the cost, only the sale price does not.
        $product = $this->product('cj');
        $product->update(['price' => 30, 'original_price' => 30, 'cost_per_item' => 20]);
        $product = $this->sync('cj', $product, 20);

        $this->assertNull($product->sale_price);
        $this->assertEquals(30, (float) $product->price);
        $this->assertEquals(1, $this->lastLog($product)->changes_detected);
    }

    public function test_25_an_import_over_an_existing_product_does_the_same(): void
    {
        $product = $this->product('amazon');
        $product->fill(['price' => 30, 'cost_per_item' => 20]);
        AmazonImportService::finishPriceRule($product, SyncPriceRule::start($product, [], 20));

        $this->assertNull($product->fresh()->sale_price);
        $this->assertArrayHasKey('sale_removed_below_cost', json_decode($this->lastLog($product)->details, true));
    }
}
