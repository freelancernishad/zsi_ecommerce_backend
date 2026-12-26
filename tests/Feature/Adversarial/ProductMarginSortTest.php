<?php

namespace Tests\Feature\Adversarial;

use App\Http\Controllers\Admin\Products\ProductController;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** The admin product list sorts "Profit Margin" by the real margin (price - cost), not by the saved rule. */
class ProductMarginSortTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    #[DataProvider('orders')]
    public function test_sorts_by_the_real_margin(string $order, array $expected): void
    {
        $rule = ['sync_markup_type' => 'fixed', 'sync_markup_value' => -1];
        $this->makeProduct(['name' => 'rule', 'price' => 378, 'cost_per_item' => 379] + $rule);
        $this->makeProduct(['name' => 'loss', 'price' => 8.97, 'cost_per_item' => 49.77] + $rule);
        $this->makeProduct(['name' => 'gain', 'price' => 41.97, 'cost_per_item' => 2.47] + $rule);
        $this->makeProduct(['name' => 'nocost', 'price' => 500, 'cost_per_item' => null] + $rule);
        $this->makeProduct(['name' => 'rule2', 'price' => 9, 'cost_per_item' => 10] + $rule);

        $query = (new ReflectionMethod(ProductController::class, 'buildFilteredProductsQuery'))->invoke(
            app(ProductController::class),
            Request::create('/', 'GET', ['sort_by' => 'profit_margin', 'sort_order' => $order, 'status' => 'all']),
            [],
            false
        );

        $this->assertSame($expected, $query->pluck('name')->all());
    }

    public static function orders(): array
    {
        return [
            'desc' => ['desc', ['gain', 'rule2', 'rule', 'loss', 'nocost']],
            'asc' => ['asc', ['loss', 'rule2', 'rule', 'gain', 'nocost']],
        ];
    }
}
