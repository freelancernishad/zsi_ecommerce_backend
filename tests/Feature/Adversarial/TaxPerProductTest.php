<?php

namespace Tests\Feature\Adversarial;

use App\Models\Order;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The tax shown per product always adds up to the tax that is charged. */
class TaxPerProductTest extends TestCase
{
    use AdversarialHarness;

    private const ADDRESS = ['country' => 'United States', 'state' => 'New York', 'city' => 'New York', 'postalCode' => '10118'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        config(['services.stripe.secret' => null]);
        SiteSetting::where('key', 'stripe_secret_key')->delete();
        SiteSetting::setValue('tax_source_amazon', '1', 'tax_sources');
        foreach (['United States' => 'New York', 'US' => 'NY'] as $country => $state) {
            DB::table('taxes')->insert(['country' => $country, 'state' => $state, 'tax_rate' => 8.875]);
        }
    }

    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function line(string $source, float $price, int $quantity = 1, array $attributes = []): array
    {
        $product = $this->makeProduct(['import_source' => $source, 'price' => $price] + $attributes);

        return ['product_id' => $product->id, 'price' => $price, 'quantity' => $quantity];
    }

    private function calculate(array $items, ?float $amount = null): array
    {
        $amount ??= array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $items));
        $r = $this->postJson('/api/payment/stripe/calculate-tax',
            ['amount' => $amount, 'address_data' => self::ADDRESS, 'items' => $items])->assertOk();

        return $r->json('data') ?? $r->json();
    }

    /** Stripe answers with this tax (in cents) for each line it is sent. */
    private function fakeStripe(array $lineTax, ?int $total = null, bool $short = false): void
    {
        config(['services.stripe.secret' => 'sk_test_fake']);
        \Stripe\ApiRequestor::setHttpClient(new class($lineTax, $total ?? array_sum($lineTax), $short) implements \Stripe\HttpClient\ClientInterface {
            public function __construct(private array $lineTax, private int $total, private bool $short) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $lines = [];
                foreach ($this->lineTax as $reference => $cents) {
                    $lines[] = ['id' => $reference, 'object' => 'tax.calculation_line_item', 'reference' => $reference, 'amount_tax' => $cents];
                }
                if (str_contains($absUrl, '/line_items')) {
                    return [json_encode(['object' => 'list', 'data' => $lines, 'has_more' => false]), 200, []];
                }
                $body = ['id' => 'taxcalc_1', 'object' => 'tax.calculation', 'tax_amount_exclusive' => $this->total, 'tax_breakdown' => []];
                if (in_array('line_items', $params['expand'] ?? [], true)) {
                    $body['line_items'] = ['object' => 'list', 'has_more' => $this->short,
                        'data' => $this->short ? array_slice($lines, 0, 1) : $lines];
                }

                return [json_encode($body), 200, []];
            }
        });
    }

    public function test_only_products_of_an_enabled_channel_carry_tax(): void
    {
        $d = $this->calculate([$this->line('amazon', 10), $this->line('walmart', 10), $this->line('amazon', 10, 1, ['charge_tax' => 0])]);

        $this->assertEquals(0.89, $d['tax_amount']);
        $this->assertEquals([0.89, 0, 0], array_column($d['tax_items'], 'tax_amount'));
        $this->assertArrayNotHasKey('source', $d['tax_items'][0], 'the shopper is not told the supplier');
        $this->assertArrayNotHasKey('reason', $d['tax_items'][1]);
    }

    public function test_cents_add_up_to_the_total(): void
    {
        foreach ([[3.33, 3.33, 3.33], [0.05, 0.05, 0.05, 0.05, 0.05], [19.99, 0.01, 7.77]] as $prices) {
            foreach ([1.0, 0.5] as $discount) {
                $d = $this->calculate(array_map(fn ($p) => $this->line('amazon', $p), $prices), array_sum($prices) * $discount);
                $this->assertEquals($d['tax_amount'], round(array_sum(array_column($d['tax_items'], 'tax_amount')), 2));
            }
        }
    }

    public function test_cart_without_taxable_products_lists_every_line_at_zero(): void
    {
        $d = $this->calculate([$this->line('walmart', 10), $this->line('cj', 10)]);
        $this->assertSame('rules', $d['source']);
        $this->assertEquals([0, 0], array_column($d['tax_items'], 'tax_amount'));
    }

    public function test_stripe_line_tax_lands_on_the_right_product(): void
    {
        $this->fakeStripe(['Item_3' => 44, 'Item_1' => 89]);
        $d = $this->calculate([$this->line('amazon', 10), $this->line('walmart', 10), $this->line('amazon', 5)]);
        $this->assertSame('stripe', $d['source']);
        $this->assertEquals(1.33, $d['tax_amount']);
        $this->assertEquals([0.89, 0, 0.44], array_column($d['tax_items'], 'tax_amount'));
    }

    public function test_a_long_cart_uses_the_full_stripe_list(): void
    {
        $tax = [];
        for ($i = 1; $i <= 12; $i++) $tax["Item_$i"] = $i;
        $this->fakeStripe($tax, null, true);
        $d = $this->calculate(array_map(fn () => $this->line('amazon', 10), $tax));
        $this->assertCount(12, $d['tax_items']);
        $this->assertEquals(0.12, $d['tax_items'][11]['tax_amount']);
    }

    public function test_lines_that_do_not_add_up_are_hidden_but_the_total_stays(): void
    {
        $this->fakeStripe(['Item_1' => 89], 95);
        $d = $this->calculate([$this->line('amazon', 10)]);
        $this->assertEquals(0.95, $d['tax_amount']);
        $this->assertNull($d['tax_items']);
    }

    public function test_order_keeps_the_tax_channel_and_reason_per_product(): void
    {
        $items = [$this->line('amazon', 10, 2), $this->line('walmart', 10), $this->line('amazon', 10, 1, ['charge_tax' => 0])];
        $r = $this->postJson('/api/user/orders/place-order', array_merge(
            ['items' => $items, 'payment_method' => 'cod', 'shipping_method' => 'Free Shipping'], $this->guestAddress()))->assertOk();

        $order = Order::findOrFail($r->json('order_id') ?? $r->json('data.order_id'));
        $rows = $order->tax_details['items'];
        $this->assertEquals(1.78, $order->tax);
        $this->assertEquals([1.78, 0, 0], array_column($rows, 'tax_amount'));
        $this->assertSame(['amazon', 'walmart', 'amazon'], array_column($rows, 'source'));
        $this->assertSame([null, 'source_off', 'product_off'], array_column($rows, 'reason'));
        $this->assertSame(array_column($items, 'product_id'), array_column($rows, 'product_id'));
        $this->assertNotEmpty($rows[0]['name']);
    }
}
