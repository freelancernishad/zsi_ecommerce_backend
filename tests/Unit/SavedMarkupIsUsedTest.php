<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\AmazonSmartSyncService;
use App\Services\InventorySyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A supplier sync uses the markup saved on the product and never adds its own margin. */
class SavedMarkupIsUsedTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'saved 0 percent stays at cost' => ['percentage', 0, 10.00, 10.00, 12.00, 12.00],
            'saved fixed 0 stays at cost' => ['fixed', 0, 10.00, 10.00, 12.00, 12.00],
            'saved +$2 stays +$2' => ['fixed', 2, 10.00, 12.00, 20.00, 22.00],
            'saved -$1 stays -$1' => ['fixed', -1, 10.00, 9.00, 20.00, 19.00],
            'saved 5 percent stays 5 percent' => ['percentage', 5, 10.00, 10.50, 20.00, 21.00],
            'nothing saved, sold at cost' => [null, null, 10.00, 10.00, 12.00, 12.00],
            'nothing saved, keeps the 10 percent it has' => [null, null, 9.00, 9.90, 18.00, 19.80],
        ];
    }

    #[DataProvider('cases')]
    public function test_saved_markup_is_used(?string $type, ?float $value, float $cost, float $price, float $newCost, float $expected): void
    {
        $product = new Product();
        $product->forceFill(['sync_markup_type' => $type, 'sync_markup_value' => $value, 'cost_per_item' => $cost, 'price' => $price]);

        $inventory = $this->callProtected(InventorySyncService::class, 'resolveTargetRetailPrice', [$product, $newCost, $price, 'aliexpress', ['default_markup_percent' => 20.0]]);
        $amazon = $this->callProtected(AmazonSmartSyncService::class, 'calculateTargetRetailPrice', [$product, $newCost, $price, []]);

        $this->assertEqualsWithDelta($expected, $inventory, 0.02);
        $this->assertEqualsWithDelta($expected, $amazon, 0.02);

        if ($type !== null) {
            $walmart = $this->callProtected(\Walmart\Services\WalmartInventoryService::class, 'resolveSyncedPrice',
                [$product, $newCost, $price, 'auto_update_markup', 'update_lower_price', ['default_profit_margin' => 20.0]]);
            $this->assertEqualsWithDelta($expected, $walmart, 0.001);
        }
    }

    private function callProtected(string $class, string $method, array $args): float
    {
        return (new \ReflectionMethod($class, $method))->invokeArgs((new \ReflectionClass($class))->newInstanceWithoutConstructor(), $args);
    }
}
