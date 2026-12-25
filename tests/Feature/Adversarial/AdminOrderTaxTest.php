<?php

namespace Tests\Feature\Adversarial;

use App\Models\Order;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Orders created or edited in the admin panel are taxed like the checkout. The live `taxes` table is empty. */
class AdminOrderTaxTest extends TestCase
{
    use AdversarialHarness;

    private array $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        SiteSetting::where('key', 'stripe_secret_key')->delete();
        SiteSetting::setValue('tax_source_amazon', '1', 'tax_sources');
        $this->auth = $this->bearer($this->adminToken($this->makeAdmin()));
    }

    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    /** Stripe taxes every line it gets at 10%, or is down. */
    private function stripe(bool $up = true): void
    {
        config(['services.stripe.secret' => 'sk_test_fake']);
        \Stripe\ApiRequestor::setHttpClient(new class($up) implements \Stripe\HttpClient\ClientInterface {
            public function __construct(private bool $up) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                if (!$this->up) return [json_encode(['error' => ['message' => 'no head office']]), 400, []];
                $lines = array_map(fn ($l) => ['object' => 'tax.calculation_line_item', 'reference' => $l['reference'],
                    'amount_tax' => (int) round($l['amount'] / 10)], $params['line_items']);

                return [json_encode(['id' => 'taxcalc_1', 'object' => 'tax.calculation',
                    'tax_amount_exclusive' => array_sum(array_column($lines, 'amount_tax')),
                    'tax_breakdown' => [['taxable_amount' => 1, 'amount' => 1, 'tax_rate_details' => ['percentage_decimal' => '10']]],
                    'line_items' => ['object' => 'list', 'has_more' => false, 'data' => $lines]]), 200, []];
            }
        });
    }

    private function order(array $attrs, array $items): Order
    {
        return $this->makeOrder($attrs, array_map(function ($i) {
            $source = $i['source'] ?? 'amazon';
            unset($i['source']);

            return ['product_id' => $this->makeProduct(['import_source' => $source])->id] + $i;
        }, $items));
    }

    private function edit(Order $order, array $change = [], array $body = [])
    {
        $items = $order->items()->orderBy('id')->get()->map(fn ($i, $n) => ($change[$n] ?? []) + [
            'id' => $i->id, 'quantity' => $i->quantity, 'price' => $i->price,
            'regular_price' => $i->regular_price ?: $i->price, 'discount_price' => $i->discount_price ?: 0])->all();

        return $this->putJson("/api/admin/orders/{$order->id}", ['items' => $items] + $body, $this->auth);
    }

    public function test_edit_recalculates_with_stripe(): void
    {
        $this->stripe();
        $order = $this->order(['subtotal' => 100, 'tax' => 5, 'total' => 105], [['price' => 50], ['price' => 50, 'source' => 'walmart']]);
        $this->edit($order, [0 => ['quantity' => 3]])->assertOk();

        $order->refresh();
        $this->assertEquals([200, 15, 215], [$order->subtotal, $order->tax, $order->total], 'only the taxable channel is taxed');
        $this->assertEquals([15, 0], array_column($order->tax_details['items'], 'tax_amount'));
        $this->assertSame('source_off', $order->tax_details['items'][1]['reason']);
    }

    public function test_changing_only_shipping_keeps_the_charged_tax(): void
    {
        $this->stripe();
        $order = $this->order(['subtotal' => 50, 'tax' => 4.44, 'tax_rate' => 8.875, 'total' => 54.44, 'tax_details' => json_encode(['items' => ['x']])], [['price' => 50]]);
        $this->edit($order, [], ['shipping_cost' => 6])->assertOk();
        $order->refresh();
        $this->assertEquals([4.44, 60.44, ['items' => ['x']]], [$order->tax, $order->total, $order->tax_details]);
    }

    public function test_nothing_is_saved_when_stripe_gives_no_tax(): void
    {
        $this->stripe(false);
        // A local rate is not used in Stripe's place either.
        DB::table('taxes')->insert(['country' => 'US', 'state' => 'NY', 'tax_rate' => 7]);
        $order = $this->order(['subtotal' => 100, 'tax' => 8, 'total' => 108], [['price' => 50, 'quantity' => 2]]);
        $this->assertStringContainsString('exact tax', $this->edit($order, [0 => ['quantity' => 1]])->assertStatus(422)->getContent());
        $order->refresh();
        $this->assertEquals([100, 8, 108, 2], [$order->subtotal, $order->tax, $order->total, $order->items()->first()->quantity]);

        // Shipping does not touch the tax, so it can still be changed.
        $this->edit($order, [], ['shipping_cost' => 6])->assertOk();
        $this->assertEquals([8, 114], [$order->refresh()->tax, $order->total]);

        $line = ['product_id' => $order->items()->first()->product_id, 'price' => 50, 'quantity' => 1];
        $this->postJson('/api/admin/orders/tax-preview', ['order_id' => $order->id, 'items' => [$line]], $this->auth)->assertStatus(422);
    }

    public function test_manual_order_is_not_created_without_an_exact_tax(): void
    {
        $this->stripe(false);
        $p = $this->makeProduct(['import_source' => 'amazon', 'price' => 30, 'stock_quantity' => 9]);
        $body = fn (int $id) => ['items' => [['product_id' => $id, 'quantity' => 2]], 'shipping_first_name' => 'A', 'shipping_last_name' => 'B',
            'shipping_email' => 'a@example.com', 'shipping_street_address' => '1 Main St', 'shipping_city' => 'NYC',
            'shipping_state' => 'NY', 'shipping_zip_code' => '10001', 'shipping_country' => 'US'];
        $this->postJson('/api/admin/orders', $body($p->id), $this->auth)->assertStatus(422);
        $this->assertSame(0, Order::count());
        $this->assertSame(9, (int) DB::table('products')->where('id', $p->id)->value('stock_quantity'), 'stock is given back');

        // Nothing taxable in the order: Stripe is not needed.
        $this->postJson('/api/admin/orders', $body($this->makeProduct(['import_source' => 'walmart'])->id), $this->auth)->assertCreated();
    }

    public function test_a_charged_tax_is_not_replaced_by_zero_when_there_is_no_address(): void
    {
        $this->stripe();
        $order = $this->order(['subtotal' => 50, 'tax' => 4, 'total' => 54, 'shipping_country' => null, 'shipping_state' => null], [['price' => 50]]);
        $this->edit($order, [0 => ['quantity' => 2]])->assertStatus(422);
        $this->assertEquals([4, 54], [$order->refresh()->tax, $order->total]);
    }

    public function test_discount_lowers_the_tax(): void
    {
        $this->stripe();
        $order = $this->order(['subtotal' => 100, 'tax' => 10, 'total' => 110], [['price' => 100]]);
        $this->edit($order, [], ['discount' => 20])->assertOk();
        $order->refresh();
        $this->assertEquals([8, 88], [$order->tax, $order->total]);
        $this->edit($order, [], ['discount' => 500])->assertOk();
        $order->refresh();
        $this->assertEquals([0, 0], [$order->tax, $order->total]);
    }

    public function test_edit_keeps_a_sale_price_and_accepts_a_new_price_every_time(): void
    {
        $this->stripe();
        $order = $this->order(['subtotal' => 80, 'total' => 80], [['price' => 80, 'regular_price' => 100, 'discount_price' => 80]]);
        $price = fn () => (float) DB::table('order_items')->where('order_id', $order->id)->value('price');
        $this->edit($order)->assertOk();
        $this->assertSame(80.0, $price());
        foreach ([70.0, 120.0, 60.0] as $new) {
            $this->edit($order, [0 => ['price' => $new]])->assertOk();
            $this->assertSame($new, $price());
            $this->assertEquals($new, $order->refresh()->subtotal);
        }
    }

    public function test_manual_order_is_taxed_and_the_preview_says_the_same(): void
    {
        $this->stripe();
        $a = $this->makeProduct(['import_source' => 'amazon', 'price' => 30]);
        $w = $this->makeProduct(['import_source' => 'walmart', 'price' => 10]);
        $lines = [['product_id' => $a->id, 'price' => 30, 'quantity' => 2], ['product_id' => $w->id, 'price' => 10, 'quantity' => 1]];
        $preview = $this->postJson('/api/admin/orders/tax-preview', ['items' => $lines, 'discount' => 7,
            'country' => 'US', 'state' => 'NY', 'city' => 'NYC', 'postalCode' => '10001'], $this->auth)->assertOk();

        $this->postJson('/api/admin/orders', ['items' => $lines, 'discount' => 7, 'shipping_cost' => 5,
            'shipping_first_name' => 'A', 'shipping_last_name' => 'B', 'shipping_email' => 'a@example.com', 'shipping_street_address' => '1 Main St',
            'shipping_city' => 'NYC', 'shipping_state' => 'NY', 'shipping_zip_code' => '10001', 'shipping_country' => 'US'], $this->auth)->assertCreated();
        $order = Order::latest('id')->first();
        $this->assertEquals([5.4, 73.4], [$order->tax, $order->total]);
        $this->assertEquals($order->tax, $preview->json('data.tax') ?? $preview->json('data.data.tax'));
        $this->assertCount(2, $order->tax_details['items']);
    }

    public function test_preview_of_an_edit_matches_the_saved_tax_and_needs_an_admin(): void
    {
        $this->stripe();
        $order = $this->order(['subtotal' => 50, 'tax' => 4, 'total' => 54], [['price' => 50]]);
        $line = ['product_id' => $order->items[0]->product_id, 'price' => 50, 'quantity' => 1];
        $ask = fn (array $l) => $this->postJson('/api/admin/orders/tax-preview', ['order_id' => $order->id, 'items' => [$l]], $this->auth)->assertOk()->json('data');
        $this->assertEquals(['kept', 4], [$ask($line)['source'], $ask($line)['tax']]);
        $this->assertEquals(10, $ask(['quantity' => 2] + $line)['tax']);
        $this->assertEquals(4, $order->refresh()->tax, 'a preview saves nothing');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/admin/orders/tax-preview', ['items' => [$line]])->assertStatus(401);
    }
}
