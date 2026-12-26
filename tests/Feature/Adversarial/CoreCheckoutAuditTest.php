<?php
namespace Tests\Feature\Adversarial;

use App\Models\Order;
use App\Models\SiteSetting;
use App\Support\StreetAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Audit of 2026-12-25: checkout, order money and the Amazon keys. */
class CoreCheckoutAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Cache::flush();
        Cache::store('file')->flush();
        Mail::fake();
    }

    private function codOrder(array $address = [], array $extra = []): array
    {
        $guest = $this->guestAddress();
        $guest['address_data'] = array_merge($guest['address_data'], $address);

        return array_merge([
            'items' => [['product_id' => $this->makeProduct()->id, 'quantity' => 1]],
            'payment_method' => 'cod',
            'shipping_method' => 'Free Shipping',
        ], $guest, $extra);
    }

    /** 13: the Amazon and Keepa keys never leave the server. */
    public function test_amazon_sync_answers_never_hold_the_keys(): void
    {
        foreach (['paapi_access_key' => 'AKDUMMY1', 'paapi_secret_key' => 'SKDUMMY2', 'keepa_api_key' => 'KPDUMMY3'] as $key => $value) {
            SiteSetting::setValue($key, $value, 'amazon_sync');
        }
        $normal = $this->bearer($this->adminToken($this->makeAdmin(['role' => 'admin'])));
        $url = '/api/admin/settings/amazon-sync';

        $answer = $this->getJson("$url/status", $normal)->assertOk();
        foreach (['AKDUMMY1', 'SKDUMMY2', 'KPDUMMY3', json_encode(base_path())] as $secret) {
            $this->assertStringNotContainsString($secret, $answer->getContent());
        }
        $this->assertTrue($answer->json('data.config.has_keepa_api_key'));
        $this->assertNull($answer->json('data.server_environment'));
    }

    /** 13: saving with empty key fields keeps the keys, clear_secrets removes one. */
    public function test_empty_amazon_keys_are_kept_and_can_be_removed(): void
    {
        SiteSetting::setValue('keepa_api_key', 'KPDUMMY3', 'amazon_sync');
        SiteSetting::setValue('paapi_secret_key', 'SKDUMMY2', 'amazon_sync');
        $super = $this->bearer($this->adminToken($this->makeAdmin()));
        $post = collect(app('router')->getRoutes())->first(fn ($r) => str_ends_with($r->getActionName(), 'AmazonSyncSettingsController@updateSettings'));
        $method = $post->methods()[0];
        $save = fn (array $body) => $this->json($method, '/' . $post->uri(), $body, $super)->assertOk();

        $this->assertNotEmpty($this->getJson('/api/admin/settings/amazon-sync/status', $super)->assertOk()->json('data.server_environment.cron_command'));
        $answer = $save(['keepa_api_key' => '', 'paapi_secret_key' => '', 'batch_limit' => 20]);
        $this->assertStringNotContainsString('DUMMY', $answer->getContent());
        $this->assertSame('KPDUMMY3', SiteSetting::getValue('keepa_api_key'));
        $save(['clear_secrets' => ['keepa_api_key']]);
        $this->assertSame('', (string) SiteSetting::getValue('keepa_api_key'));
        $this->assertSame('SKDUMMY2', SiteSetting::getValue('paapi_secret_key'));
    }

    /** 18 */
    public function test_the_apartment_number_is_saved_with_the_order(): void
    {
        $id = $this->postJson('/api/user/orders/place-order', $this->codOrder(['addressLine1' => '12 Main St', 'addressLine2' => 'Apt 4B']))
            ->assertOk()->json('data.order_id');
        $this->assertSame('12 Main St, Apt 4B', Order::find($id)->shipping_street_address);

        $user = $this->makeUser();
        $id = $this->postJson('/api/user/orders/place-order', $this->codOrder(['addressLine1' => '9 Oak Rd', 'addressLine2' => 'Suite 100']),
            $this->bearer($this->userToken($user)))->assertOk()->json('data.order_id');
        $this->assertSame('9 Oak Rd, Suite 100', Order::find($id)->shipping_street_address);
        $this->assertSame('9 Oak Rd, Suite 100', DB::table('addresses')->where('user_id', $user->id)->value('street_address'));

        // Too long for the street field: a clear 422 instead of a database error.
        $this->postJson('/api/user/orders/place-order', $this->codOrder(['addressLine1' => str_repeat('a', 200), 'addressLine2' => str_repeat('b', 100)]))
            ->assertStatus(422);
    }

    /** 18: a saved address longer than the column gets a 422, not a database error. */
    public function test_a_saved_address_has_to_fit_the_street_field(): void
    {
        $user = $this->bearer($this->userToken($this->makeUser()));
        $address = ['first_name' => 'Anna', 'email' => 'anna@example.com', 'phone' => '+15125550100',
            'city' => 'Austin', 'state' => 'TX', 'zip_code' => '78701', 'country' => 'United States'];

        $this->postJson('/api/user/addresses', $address + ['street_address' => str_repeat('a', 256)], $user)
            ->assertStatus(422)->assertJsonValidationErrors('street_address');
        $id = $this->postJson('/api/user/addresses', $address + ['street_address' => '12 Main St, Apt 4B'], $user)
            ->assertSuccessful()->json('data.id');
        $this->putJson("/api/user/addresses/$id", ['street_address' => str_repeat('a', 256)], $user)->assertStatus(422);
        $this->assertSame('12 Main St, Apt 4B', DB::table('addresses')->where('id', $id)->value('street_address'));
    }

    public function test_line_two_is_not_added_twice_and_never_lost(): void
    {
        $this->assertSame('12 Main St, Apt 4B', StreetAddress::join('12 Main St, Apt 4B', 'apt 4b'));
        $this->assertSame('12 Main St Apt 4B', StreetAddress::join('12 Main St Apt 4B', 'Apt 4B'));
        $this->assertSame('Route 14, 4', StreetAddress::join('Route 14', '4'));
        $this->assertSame('Highway 4, 4', StreetAddress::join('Highway 4', '4'));
        $this->assertSame('Main St', StreetAddress::join('Main St', ' '));
        $this->assertSame('', StreetAddress::join('', 'Apt 1'));
    }

    /** 19 */
    public function test_orders_lookups_and_payments_have_a_request_limit(): void
    {
        $body = $this->codOrder();
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/user/orders/place-order', $body)->assertOk();
        }
        $this->postJson('/api/user/orders/place-order', $body)->assertStatus(429);
        $this->assertSame(10, Order::count());

        for ($i = 1; $i <= 20; $i++) {
            $this->getJson('/api/user/orders/ORD-UNKNOWN?email=a@example.com')->assertStatus(404);
        }
        $this->getJson('/api/user/orders/ORD-UNKNOWN?email=a@example.com')->assertStatus(429);

        foreach (['checkout', 'payment-intent'] as $path) {
            for ($i = 1; $i <= 10; $i++) {
                $this->assertNotSame(429, $this->postJson("/api/payment/stripe/$path", [])->getStatusCode());
            }
            $this->postJson("/api/payment/stripe/$path", [])->assertStatus(429);
        }
    }

    /** 19: changing the minute does not help a script for long. */
    public function test_orders_also_have_an_hourly_limit(): void
    {
        $body = $this->codOrder();
        for ($i = 1; $i <= 30; $i++) {
            if ($i % 10 === 1) {
                $this->travel(61)->seconds();
            }
            $this->postJson('/api/user/orders/place-order', $body)->assertOk();
        }
        $this->travel(61)->seconds();
        $this->postJson('/api/user/orders/place-order', $body)->assertStatus(429);
    }

    private function setPayment(string $key, string $value): void
    {
        SiteSetting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'payments']);
    }

    private function edit(Order $order, array $item, array $body, array $auth)
    {
        $line = $order->items()->first();

        return $this->putJson("/api/admin/orders/{$order->id}", ['items' => [$item + [
            'id' => $line->id, 'quantity' => $line->quantity, 'price' => $line->price]]] + $body, $auth);
    }

    /** 50: a missing switch means off. */
    public function test_cash_on_delivery_is_off_until_it_is_switched_on(): void
    {
        SiteSetting::where('key', 'cod_enabled')->delete();
        $this->postJson('/api/user/orders/place-order', $this->codOrder())->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    /** 63: the fee is part of the total, of the comparison with the shown total and of every edit. */
    public function test_the_cash_on_delivery_fee_is_charged_and_kept(): void
    {
        $this->setPayment('cod_extra_fee', '3.50');
        $order = $this->codOrder();
        $price = (float) \App\Models\Product::find($order['items'][0]['product_id'])->price;
        $this->postJson('/api/user/orders/place-order', $order + ['expected_total' => $price])->assertStatus(409)
            ->assertJsonPath('data.total', $price + 3.5);

        $answer = $this->postJson('/api/user/orders/place-order', $order + ['expected_total' => $price + 3.5])->assertOk();
        $this->assertEquals([3.5, $price + 3.5], [$answer->json('data.payment_fee'), $answer->json('data.total')]);

        $saved = Order::find($answer->json('data.order_id'));
        $this->assertEquals([3.5, $price + 3.5], [$saved->payment_fee, (float) $saved->total]);
        $this->assertStringContainsString('Cash on Delivery fee', (new \App\Mail\OrderConfirmationMail($saved))->render());

        $auth = $this->bearer($this->adminToken($this->makeAdmin()));
        $this->edit($saved, ['quantity' => 2], [], $auth)->assertOk()->assertJsonPath('data.payment_fee', 3.5);
        $this->assertEquals(2 * $price + 3.5, (float) $saved->fresh()->total);
    }

    /** 63: other payment methods pay no fee. */
    public function test_a_card_order_has_no_cash_on_delivery_fee(): void
    {
        $this->setPayment('cod_extra_fee', '3.50');
        $this->setPayment('stripe_enabled', '1');
        $id = $this->postJson('/api/user/orders/place-order', ['payment_method' => 'card', 'payment_gateway' => 'stripe'] + $this->codOrder())
            ->assertOk()->json('data.order_id');
        $this->assertEquals(0, Order::find($id)->payment_fee);
    }

    /** 54 */
    public function test_a_paid_order_keeps_its_total(): void
    {
        $auth = $this->bearer($this->adminToken($this->makeAdmin()));
        foreach (['paid', 'partially_refunded', 'processing'] as $state) {
            $order = $this->makeOrder(['subtotal' => 100, 'total' => 107.13, 'payment_status' => $state],
                [['product_id' => $this->makeProduct()->id, 'price' => 100]]);
            foreach ([[['quantity' => 2], []], [['price' => 90], []], [[], ['shipping_cost' => 5]], [[], ['discount' => 5]]] as [$item, $body]) {
                $this->edit($order, $item, $body, $auth)->assertStatus(422)
                    ->assertJsonPath('message', 'This order is already paid. Refund the difference or create a new order for extra items.');
            }
            $this->assertEquals([1, 100], [$order->items()->first()->quantity, (float) $order->items()->first()->price]);

            // Only a note: fine, and the paid total is not recalculated.
            $this->edit($order, [], ['notes' => 'Call first'], $auth)->assertOk();
            $this->assertEquals(['Call first', 107.13], [$order->fresh()->notes, (float) $order->fresh()->total]);
        }

        $open = $this->makeOrder(['subtotal' => 100, 'total' => 100, 'payment_status' => 'pending'], [['product_id' => $this->makeProduct()->id, 'price' => 100]]);
        $this->edit($open, ['quantity' => 2], [], $auth)->assertOk();
        $this->assertEquals(200, (float) $open->fresh()->total);
    }

    /** 64 */
    public function test_a_refund_by_hand_is_recorded(): void
    {
        $admin = $this->makeAdmin();
        $auth = $this->bearer($this->adminToken($admin));
        $order = $this->makeOrder(['total' => 100, 'payment_status' => 'paid', 'payment_gateway' => 'zsi_pay', 'transaction_id' => 'ZSI-1'],
            [['product_id' => $this->makeProduct()->id, 'price' => 100]]);
        $refund = fn (array $body, $o = null) => $this->postJson('/api/admin/orders/' . ($o ?? $order)->id . '/refund', $body, $auth);

        $refund(['amount' => 40])->assertStatus(422);
        $refund(['amount' => 140, 'manual' => true])->assertStatus(422);
        $refund(['amount' => 40, 'reason' => 'Broken', 'manual' => true])->assertOk();
        $order->refresh();
        $this->assertSame('partially_refunded', $order->payment_status);
        $this->assertEquals([40, true, $admin->id, 'Broken'], [$order->payment_details['refund_amount'], $order->payment_details['refund_manual'],
            $order->payment_details['refund_admin_id'], $order->payment_details['refund_reason']]);
        $this->assertStringContainsString('by hand', $order->statusHistories()->first()->description);

        $refund(['amount' => 61, 'manual' => true])->assertStatus(422);
        $refund(['manual' => true])->assertOk();
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertEquals(100, $order->fresh()->payment_details['refund_amount']);

        $stripe = $this->makeOrder(['total' => 100, 'payment_status' => 'paid', 'payment_gateway' => 'stripe', 'transaction_id' => 'pi_1'], []);
        $refund(['amount' => 10, 'manual' => true], $stripe)->assertStatus(422);
        $this->assertSame('paid', $stripe->fresh()->payment_status);
    }

    /** 72 */
    public function test_a_till_sale_is_taxed_at_the_store_address(): void
    {
        SiteSetting::where('key', 'stripe_secret_key')->delete();
        config(['services.stripe.secret' => null]);
        SiteSetting::setValue('tax_source_amazon', '1', 'tax_sources');
        DB::table('taxes')->insert(['country' => 'United States', 'state' => 'Texas', 'tax_rate' => 8]);
        $auth = $this->bearer($this->adminToken($this->makeAdmin(['role' => 'cashier'])));
        $product = $this->makeProduct(['price' => 100, 'import_source' => 'amazon']);
        $sale = ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'card', 'tax_amount' => 0];
        $preview = ['items' => [['product_id' => $product->id, 'variant_id' => 0, 'price' => 100, 'quantity' => 1]], 'discount' => 5];

        // Tax is set up, but the address is missing: no guess, no sale.
        $this->postJson('/api/admin/pos/tax-preview', $preview, $auth)->assertStatus(422);
        $this->postJson('/api/admin/pos/orders', $sale, $auth)->assertStatus(422);
        $this->assertSame(0, Order::count());

        SiteSetting::setValue('store_address', '12 Main St, Austin, TX 78701', 'general');
        $this->postJson('/api/admin/pos/tax-preview', $preview, $auth)->assertOk()
            ->assertJson(['data' => ['tax' => 7.6, 'rate' => 8, 'total' => 102.6]]);
        $answer = $this->postJson('/api/admin/pos/orders', $sale + ['discount_amount' => 5], $auth)->assertOk();
        $this->assertEquals([7.6, 102.6], [$answer->json('data.tax'), $answer->json('data.total')]);
        $this->assertEquals([7.6, 102.6, 'TX'], [Order::first()->tax, (float) Order::first()->total, Order::first()->shipping_state]);

        $this->postJson('/api/admin/pos/tax-preview', $preview)->assertStatus(401);
    }

    /** 72 */
    public function test_the_store_address_is_read_in_its_usual_forms(): void
    {
        $read = function (string $text) {
            $a = \App\Support\StoreAddress::parse($text);

            return $a ? implode('|', [$a['country'], $a['state'] ?? '', $a['city'] ?? '', $a['postalCode'] ?? '']) : null;
        };
        $this->assertSame('US|TX|Austin|78701', $read('12 Main St, Austin, TX 78701'));
        $this->assertSame('US|NY|New York|10001-1234', $read("5 Fifth Ave\nNew York, New York 10001-1234\nUSA"));
        $this->assertSame('US|WV|Charleston|25301', $read('1 A St, Charleston, West Virginia, 25301, United States'));
        $this->assertSame('US|GA|Atlanta|', $read('1 A St, Atlanta, GA, USA'));
        $this->assertSame('BD||Dhaka|1205', $read('House 5, Road 2, Dhaka 1205, Bangladesh'));
        $this->assertNull($read('Shop 4, Main Road'));
        $this->assertNull($read(''));
    }

    /** 90, C14 */
    public function test_guests_need_the_long_order_number(): void
    {
        $owner = $this->makeUser();
        $order = $this->makeOrder(['user_id' => $owner->id, 'shipping_email' => 'guest@example.com', 'transaction_id' => 'pi_known']);
        $url = '/api/user/orders/';
        $mail = ['X-Order-Email' => 'Guest@example.com'];

        $this->getJson($url . $order->id . '?email=guest@example.com')->assertStatus(404);
        $this->getJson($url . $order->id, $mail)->assertStatus(404);
        $this->getJson($url . 'pi_known', $mail)->assertStatus(401);
        $this->getJson($url . $order->order_number, $mail)->assertOk()->assertJsonMissingPath('data.shipping_email');
        $this->getJson($url . $order->order_number . '?email=guest@example.com')->assertOk();
        $this->getJson($url . $order->order_number, ['X-Order-Email' => 'other@example.com'])->assertStatus(401);
        $this->getJson($url . $order->order_number)->assertStatus(401);
        $this->getJson($url . $order->id, $this->bearer($this->userToken($owner)))->assertOk();
    }

    /** 110 */
    public function test_every_cash_method_gets_a_confirmation_mail(): void
    {
        foreach (['cod', 'cash_on_delivery', 'cash'] as $method) {
            $this->mock(\App\Services\OrderEmailService::class)->shouldReceive('sendOrderConfirmation')->once();
            $this->postJson('/api/user/orders/place-order', ['payment_method' => $method] + $this->codOrder())->assertOk();
        }
    }
}
