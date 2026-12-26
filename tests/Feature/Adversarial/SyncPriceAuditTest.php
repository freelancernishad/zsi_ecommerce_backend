<?php

namespace Tests\Feature\Adversarial;

use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use App\Services\InventorySyncService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Audit 25 Dec 2026, issue 24: a supplier sync must not multiply prices when no markup is saved. */
class SyncPriceAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    public static function engines(): array
    {
        return ['cj' => ['cj'], 'aliexpress' => ['aliexpress'], 'amazon' => ['amazon']];
    }

    /** Option A is sold out, option B is in stock. */
    private function productWithOptions(float $priceA, float $priceB, float $parentPrice, float $parentCost, array $attrs = []): Product
    {
        $product = $this->makeProduct($attrs + [
            'price' => $parentPrice, 'original_price' => $parentPrice, 'sale_price' => null, 'cost_per_item' => $parentCost,
            'sync_markup_type' => null, 'sync_markup_value' => null, 'stock_quantity' => 5, 'amazon_asin' => 'B0PARENT01',
        ]);
        foreach (['A' => [$priceA, 0], 'B' => [$priceB, 5]] as $label => [$price, $stock]) {
            DB::table('product_variants')->insert([
                'product_id' => $product->id, 'combination_label' => $label, 'sku' => "SKU-{$label}", 'amazon_asin' => "B0OPTION0{$label}",
                'price' => $price, 'available_quantity' => $stock, 'stock' => $stock, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $product;
    }

    private function sync(string $engine, Product $product, float $costA, float $costB): Product
    {
        $product = Product::with('variants')->findOrFail($product->id);
        $actions = ['price_increase_action' => 'auto_update_markup', 'price_decrease_action' => 'keep_higher_margin'];
        if ($engine === 'amazon') {
            $service = app(AmazonSmartSyncService::class);
            $data = ['price' => 0, 'stock' => 5, 'variants' => [
                'B0OPTION0A' => ['price' => $costA, 'stock' => 0, 'available' => false],
                'B0OPTION0B' => ['price' => $costB, 'stock' => 5, 'available' => true],
            ]];
            (new ReflectionMethod($service, 'applyProductUpdate'))
                ->invoke($service, $product, $data, array_merge($service->getConfig(), $actions, ['sync_variant_stock' => true]), 'keepa');
        } else {
            $service = app(InventorySyncService::class);
            $variants = [];
            foreach (['A' => [$costA, 0], 'B' => [$costB, 5]] as $label => [$cost, $stock]) {
                $variants[] = ['variantSku' => "SKU-{$label}", 'sku' => "SKU-{$label}", 'name' => $label, 'variantSellPrice' => $cost, 'price' => $cost, 'cost_price' => $cost, 'stock' => $stock];
            }
            (new ReflectionMethod($service, 'applyStockAndPriceChanges'))
                ->invoke($service, $product, ['variants' => $variants], $engine === 'cj' ? 'cjdropshipping' : $engine, 'S1', array_merge($service->getConfig(), $actions));
        }

        return $product->fresh('variants');
    }

    private function optionPrice(Product $product, string $label): float
    {
        return (float) $product->variants->firstWhere('combination_label', $label)->price;
    }

    private function lastDetails(Product $product): array
    {
        return json_decode((string) DB::table('inventory_sync_logs')->where('product_id', $product->id)->latest('id')->value('details'), true);
    }

    #[DataProvider('engines')]
    public function test_24_three_syncs_with_unchanged_costs_keep_the_price(string $engine): void
    {
        // As an older sync left it: the price of B, the cost of A.
        $product = $this->productWithOptions(12, 60, 60, 10);
        for ($i = 1; $i <= 3; $i++) {
            $product = $this->sync($engine, $product, 10, 50);
            $this->assertEquals(60, (float) $product->price, "sync {$i}");
            $this->assertEquals(12, $this->optionPrice($product, 'A'), "sync {$i}");
            $this->assertEquals(60, $this->optionPrice($product, 'B'), "sync {$i}");
        }
        $this->assertSame('percentage', $product->sync_markup_type);
        $this->assertEquals(20, (float) $product->sync_markup_value);
        $this->assertEquals(50, (float) $product->cost_per_item);
    }

    #[DataProvider('engines')]
    public function test_24_a_small_cost_change_uses_the_same_markup(string $engine): void
    {
        $product = $this->sync($engine, $this->productWithOptions(12, 60, 60, 10), 10, 50);
        $product = $this->sync($engine, $product, 10, 55);

        $this->assertEquals(66, (float) $product->price);
        $this->assertEquals(12, $this->optionPrice($product, 'A'));
        $this->assertEquals(20, (float) $product->sync_markup_value);
    }

    #[DataProvider('engines')]
    public function test_24_a_large_rise_from_a_guessed_markup_waits_for_an_admin(string $engine): void
    {
        // The product price comes from A (300% markup). For B that guess would mean 200 instead of 60.
        $product = $this->productWithOptions(40, 60, 40, 10);
        $product = $this->sync($engine, $product, 10, 50);

        $this->assertEquals(60, $this->optionPrice($product, 'B'));
        $this->assertNull($product->sync_markup_type);
        $held = $this->lastDetails($product)['price_rise_needs_admin'];
        $this->assertEquals(60, $held[0]['price']);
        $this->assertGreaterThan(90, $held[0]['suggested_price']);
    }

    public function test_24_auto_saves_the_real_markup_of_a_product_without_options(): void
    {
        $product = $this->makeProduct([
            'price' => 12, 'cost_per_item' => 10, 'is_amazon_product' => true, 'amazon_asin' => 'B0SINGLE01', 'sync_markup_type' => 'fixed', 'sync_markup_value' => 7,
        ]);
        app(AmazonSmartSyncService::class)->updateProductMarkup($product->id, 'auto', null);

        $product->refresh();
        $this->assertSame('percentage', $product->sync_markup_type);
        $this->assertEquals(20, (float) $product->sync_markup_value);
    }
}
