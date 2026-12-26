<?php
namespace Tests\Feature\Adversarial;

use App\Models\Cart;
use App\Models\Order;
use App\Models\SiteSetting;
use App\Services\Gateways\StripeWebhookService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Audit issues 2, 10, 45, 74, 93, 116 and 121. Stripe and ZSI Pay are replaced by local fakes. */
class OnePaymentOneOrderTest extends TestCase
{
    use AdversarialHarness;

    private object $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        SiteSetting::setValue('stripe_secret_key', 'sk_test_fake', 'payments');
        Schema::dropIfExists('stripe_logs');
        Schema::create('stripe_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('plan_id')->nullable();
            foreach (['type', 'stripe_customer_id', 'session_id', 'subscription_id', 'payment_intent_id', 'currency', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->decimal('amount', 12, 2)->nullable(); $t->json('payload')->nullable(); $t->json('meta_data')->nullable(); $t->timestamps();
        });
        $this->stripe = new class implements \Stripe\HttpClient\ClientInterface {
            public array $intents = [];
            public int $created = 0;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $path = (string) parse_url($absUrl, PHP_URL_PATH);
                if ($path === '/v1/customers') {
                    return [json_encode(['id' => 'cus_guest', 'object' => 'customer']), 200, []];
                }
                if ($path === '/v1/payment_intents' && strtolower($method) === 'get') {
                    return [json_encode(['object' => 'list', 'has_more' => false, 'url' => $path, 'data' => array_values($this->intents)]), 200, []];
                }
                if ($path === '/v1/payment_intents') {
                    $id = 'pi_new' . (++$this->created);
                    $this->intents[$id] = ['id' => $id, 'object' => 'payment_intent', 'status' => 'requires_payment_method',
                        'amount' => $params['amount'], 'currency' => 'usd', 'client_secret' => $id . '_secret', 'metadata' => $params['metadata']];

                    return [json_encode($this->intents[$id]), 200, []];
                }
                if (preg_match('#^/v1/payment_intents/(pi_\w+)(/cancel)?$#', $path, $m) && isset($this->intents[$m[1]])) {
                    if (isset($m[2])) {
                        $this->intents[$m[1]]['status'] = 'canceled';
                    }

                    return [json_encode($this->intents[$m[1]]), 200, []];
                }

                return [json_encode(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such payment_intent: secret detail']]), 404, []];
            }
        };
        \Stripe\ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function paidIntent(string $id, Order $order, array $over = []): string
    {
        $cents = (int) round((float) $order->total * 100);
        $this->stripe->intents[$id] = array_replace([
            'id' => $id, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $cents, 'amount_received' => $cents,
            'currency' => 'usd', 'latest_charge' => ['id' => 'ch_1', 'object' => 'charge', 'refunded' => false, 'amount_refunded' => 0],
            'metadata' => ['order_id' => (string) $order->id, 'order_number' => $order->order_number, 'tenant_db' => 'testdb_goldenmark'],
        ], $over);

        return $id;
    }

    private function place(array $payload)
    {
        return $this->postJson('/api/user/orders/place-order', array_merge(
            ['payment_method' => 'card', 'payment_gateway' => 'stripe', 'shipping_method' => 'Free Shipping'], $this->guestAddress(), $payload));
    }

    private function webhook(Order $order, string $id, ?int $cents = null): void
    {
        app(StripeWebhookService::class)->markOrderPaidFromStripe(
            ['order_id' => (string) $order->id, 'order_number' => $order->order_number], $id, 'payment_intent.succeeded',
            ['stripe_payment_intent_id' => $id], $cents ?? (int) round((float) $order->total * 100), 'usd');
    }

    private function confirm(Order $order, string $id, array $body = [], array $headers = [])
    {
        return $this->postJson("/api/user/orders/{$order->id}/confirm-payment",
            $body + ['transaction_id' => $id, 'order_number' => $order->order_number], $headers);
    }

    public function test_the_payment_of_one_order_cannot_pay_a_second_order(): void
    {
        $items = ['items' => [['product_id' => $this->makeProduct(['price' => 40])->id, 'quantity' => 1]]];
        $a = Order::findOrFail($this->place($items)->assertOk()->json('data.order_id'));
        $id = $this->paidIntent('pi_a', $a);

        $this->place($items + ['transaction_id' => $id, 'payment_status' => 'paid'])->assertStatus(422);
        $this->assertSame(1, Order::count());

        // An order that is placed normally stays unpaid and cannot be confirmed with the other payment.
        $b = Order::findOrFail($this->place($items + ['payment_status' => 'paid'])->assertOk()->json('data.order_id'));
        $this->assertSame('pending', $b->payment_status);
        $this->confirm($b, $id)->assertStatus(422);
        $this->assertSame('pending', $b->fresh()->payment_status);

        $this->confirm($a, $id)->assertOk()->assertJsonPath('data.payment_status', 'paid');
        $this->webhook($b, $id);
        $this->assertSame(['paid', 'pending'], [$a->fresh()->payment_status, $b->fresh()->payment_status]);
        $this->assertNull($a->fresh()->payment_details['refund_needed'] ?? null);
    }

    public function test_a_payment_of_another_store_or_one_that_was_sent_back_is_refused(): void
    {
        $order = $this->makeOrder(['total' => 40]);
        $meta = ['order_id' => (string) $order->id, 'order_number' => $order->order_number];
        $this->paidIntent('pi_store', $order, ['metadata' => $meta + ['tenant_db' => 'testdb_pet']]);
        $this->paidIntent('pi_number', $order, ['metadata' => ['order_number' => 'ORD-OTHER'] + $meta]);
        $this->paidIntent('pi_back', $order, ['latest_charge' => ['id' => 'ch_1', 'object' => 'charge', 'refunded' => true, 'amount_refunded' => 4000]]);
        $this->paidIntent('pi_less', $order, ['amount' => 3000, 'amount_received' => 3000]);
        foreach (['pi_store', 'pi_number', 'pi_back', 'pi_less'] as $id) {
            $this->confirm($order, $id)->assertStatus(422);
            $this->assertSame('pending', $order->fresh()->payment_status, $id);
        }
    }

    public function test_confirm_payment_needs_the_order_number_and_tells_strangers_nothing(): void
    {
        $owner = $this->makeUser();
        $paid = $this->makeOrder(['user_id' => $owner->id, 'payment_status' => 'paid', 'total' => 40]);
        $open = $this->makeOrder(['total' => 40]);

        $wrong = $this->confirm($paid, 'pi_x', ['order_number' => 'ORD-GUESS'])->assertStatus(404);
        $this->assertStringNotContainsString($paid->order_number, $wrong->getContent());
        $this->postJson("/api/user/orders/{$paid->id}/confirm-payment", ['transaction_id' => 'pi_x'])->assertStatus(404);
        $this->postJson('/api/user/orders/999999/confirm-payment', ['transaction_id' => 'pi_x'])->assertStatus(404);

        $unknown = $this->confirm($open, 'pi_unknown')->assertStatus(422);
        $this->assertStringNotContainsString('No such payment_intent', $unknown->getContent());

        $this->postJson("/api/user/orders/{$paid->id}/confirm-payment", ['transaction_id' => 'pi_x'],
            $this->bearer($this->userToken($owner)))->assertOk()->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_a_second_payment_for_a_paid_order_goes_on_the_refund_list_once(): void
    {
        $order = $this->makeOrder(['total' => 40]);
        $this->webhook($order, 'pi_first');
        $this->webhook($order, 'pi_first');
        $this->assertNull($order->fresh()->payment_details['refund_needed'] ?? null);

        $this->webhook($order, 'pi_second');
        $this->webhook($order, 'pi_second');
        $fresh = $order->fresh();
        $this->assertSame(['paid', 'pi_first'], [$fresh->payment_status, $fresh->transaction_id]);
        $list = array_values($fresh->payment_details['refund_needed']);
        $this->assertCount(1, $list);
        $this->assertSame(['pi_second', 40, 'second_payment_for_paid_order'],
            [$list[0]['transaction_id'], (int) $list[0]['amount'], $list[0]['reason']]);

        // Settled by hand: the same message must not ask for the money again.
        \App\Services\OrderRefundService::settleManualRefund($fresh, 1);
        $this->webhook($order, 'pi_second');
        $this->assertArrayNotHasKey('refund_needed', $order->fresh()->payment_details);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_a_repeated_message_does_not_ask_for_a_refund_that_was_already_made(): void
    {
        $order = $this->makeOrder(['total' => 40, 'status' => 'cancelled', 'delivery_status' => 'cancelled', 'payment_status' => 'refunded',
            'transaction_id' => 'pi_first', 'payment_details' => json_encode(['refund_id' => 're_1', 'refund_amount' => 40])]);
        $this->webhook($order, 'pi_first');
        $this->assertArrayNotHasKey('refund_needed', $order->fresh()->payment_details);

        $this->webhook($order, 'pi_late');
        $this->assertSame('pi_late', array_values($order->fresh()->payment_details['refund_needed'])[0]['transaction_id']);
        $this->assertSame('refunded', $order->fresh()->payment_status);
    }

    public function test_a_payment_for_an_order_that_was_marked_paid_by_hand_is_shown_to_the_admin(): void
    {
        $order = $this->makeOrder(['total' => 40, 'payment_status' => 'paid', 'transaction_id' => null]);
        $this->webhook($order, 'pi_online');
        $this->webhook($order, 'pi_online');
        $fresh = $order->fresh();
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertStringContainsString('pi_online', json_encode($fresh->payment_details['payments_to_check'] ?? []));
        $this->assertCount(1, $fresh->payment_details['payments_to_check']);
    }

    public function test_two_late_payments_of_a_cancelled_order_both_go_on_the_refund_list(): void
    {
        $order = $this->makeOrder(['total' => 40, 'status' => 'cancelled', 'delivery_status' => 'cancelled']);
        foreach (['pi_late1', 'pi_late1', 'pi_late2', 'pi_late1', 'pi_late2'] as $id) {
            $this->webhook($order, $id);
        }
        $ids = array_column($order->fresh()->payment_details['refund_needed'], 'transaction_id');
        sort($ids);
        $this->assertSame(['pi_late1', 'pi_late2'], $ids);
    }

    public function test_an_order_has_only_one_open_payment(): void
    {
        $order = $this->makeOrder(['total' => 40]);
        $body = ['order_id' => $order->id, 'order_number' => $order->order_number];
        $first = $this->postJson('/api/payment/stripe/payment-intent', $body)->assertOk()->json('data.payment_intent_id');
        $this->assertSame($first, $this->postJson('/api/payment/stripe/payment-intent', $body)->assertOk()->json('data.payment_intent_id'));
        $this->assertSame(1, $this->stripe->created);

        // Another total: the old payment is closed, so an old tab cannot pay it.
        $order->update(['total' => 55]);
        $second = $this->postJson('/api/payment/stripe/payment-intent', $body)->assertOk()->json('data.payment_intent_id');
        $this->assertNotSame($first, $second);
        $this->assertSame('canceled', $this->stripe->intents[$first]['status']);

        $this->stripe->intents[$second]['status'] = 'processing';
        $this->postJson('/api/payment/stripe/payment-intent', $body)->assertStatus(409)->assertJsonPath('data.code', 'payment_processing');
        $this->assertSame('processing', $order->fresh()->payment_status);
        $this->assertSame(2, $this->stripe->created);
    }

    public function test_a_payment_that_already_succeeded_is_booked_instead_of_charging_again(): void
    {
        $order = $this->makeOrder(['total' => 40]);
        $body = ['order_id' => $order->id, 'order_number' => $order->order_number];
        $id = $this->postJson('/api/payment/stripe/payment-intent', $body)->assertOk()->json('data.payment_intent_id');
        $this->stripe->intents[$id] = ['status' => 'succeeded', 'amount_received' => 4000] + $this->stripe->intents[$id];

        $this->postJson('/api/payment/stripe/payment-intent', $body)->assertStatus(409)->assertJsonPath('data.code', 'already_paid');
        $this->assertSame(['paid', $id], [$order->fresh()->payment_status, $order->fresh()->transaction_id]);
    }

    public function test_an_order_that_is_paid_already_says_so_when_a_payment_is_started(): void
    {
        foreach (['zsi_pay_enabled' => '1', 'zsi_pay_api_key' => 'test', 'zsi_pay_api_secret' => 'test'] as $key => $value) {
            SiteSetting::setValue($key, $value, 'payments');
        }
        foreach (['paid' => 'already_paid', 'processing' => 'payment_processing', 'refunded' => 'not_payable'] as $status => $code) {
            $order = $this->makeOrder(['total' => 40, 'payment_status' => $status]);
            foreach (['/api/payment/stripe/payment-intent', '/api/payment/zsipay/checkout'] as $url) {
                $this->postJson($url, ['order_id' => $order->id, 'order_number' => $order->order_number])
                    ->assertStatus(409)->assertJsonPath('data.code', $code);
            }
        }
        $this->assertSame(0, $this->stripe->created);
    }

    public function test_the_check_command_books_only_payments_that_belong_to_an_order_here(): void
    {
        [$missed, $refunded, $wrongNumber, $paidTwice] = array_map(fn () => $this->makeOrder(['total' => 40]), range(1, 4));
        $this->webhook($paidTwice, 'pi_first');
        $this->paidIntent('pi_missed', $missed);
        $this->paidIntent('pi_back', $refunded, ['latest_charge' => ['id' => 'ch_2', 'object' => 'charge', 'refunded' => true, 'amount_refunded' => 4000]]);
        $this->paidIntent('pi_number', $wrongNumber, ['metadata' => ['order_id' => (string) $wrongNumber->id, 'order_number' => 'ORD-OTHER']]);
        $this->paidIntent('pi_first', $paidTwice);
        $this->paidIntent('pi_again', $paidTwice);
        $statuses = fn () => array_map(fn ($o) => $o->fresh()->payment_status, [$missed, $refunded, $wrongNumber, $paidTwice]);

        $this->artisan('orders:reconcile-stripe')->assertSuccessful();
        $this->assertSame(['pending', 'pending', 'pending', 'paid'], $statuses());

        foreach ([1, 2] as $run) {
            $this->artisan('orders:reconcile-stripe', ['--fix' => true])->assertSuccessful();
            $this->assertSame(['paid', 'pending', 'pending', 'paid'], $statuses());
            $this->assertSame(['pi_again'], array_column($paidTwice->fresh()->payment_details['refund_needed'], 'transaction_id'));
        }
        $this->assertSame('pi_missed', $missed->fresh()->transaction_id);
    }

    public function test_the_shared_secret_goes_only_to_our_own_shop(): void
    {
        config(['services.revalidate.secret' => 'shared-test-secret', 'app.frontend_url' => 'https://shop.example.test']);
        Http::fake(['*' => Http::response(['routes' => []], 500)]);
        \App\Services\PageSeoSyncService::fetchStorefrontRoutes('https://typed-in-settings.example.org');

        $sent = Http::recorded()->mapWithKeys(fn ($pair) => [
            parse_url($pair[0]->url(), PHP_URL_HOST) => $pair[0]->hasHeader('x-revalidate-secret', 'shared-test-secret'),
        ])->all();
        $this->assertSame(['typed-in-settings.example.org' => false, 'shop.example.test' => true, '127.0.0.1' => true, 'localhost' => true], $sent);
    }

    public function test_only_the_ordered_items_leave_the_cart(): void
    {
        SiteSetting::setValue('cod_enabled', '1', 'payments');
        $user = $this->makeUser();
        [$bought, $kept] = [$this->makeProduct(['price' => 40]), $this->makeProduct(['price' => 10])];
        foreach ([[$bought->id, 3], [$kept->id, 2]] as [$productId, $quantity]) {
            Cart::create(['user_id' => $user->id, 'product_id' => $productId, 'quantity' => $quantity]);
        }
        $this->postJson('/api/user/orders/place-order', ['payment_method' => 'cod', 'shipping_method' => 'Free Shipping',
            'items' => [['product_id' => $bought->id, 'quantity' => 1]]] + $this->guestAddress(), $this->bearer($this->userToken($user)))->assertOk();
        $this->assertSame([$bought->id => 2, $kept->id => 2], Cart::where('user_id', $user->id)->orderBy('id')->pluck('quantity', 'product_id')->all());

        $order = $this->makeOrder(['user_id' => $user->id, 'total' => 80], [['product_id' => $bought->id, 'quantity' => 2]]);
        $this->webhook($order, 'pi_cart');
        $this->assertSame([$kept->id => 2], Cart::where('user_id', $user->id)->pluck('quantity', 'product_id')->all());
    }

    public function test_a_changed_total_is_shown_before_anything_is_saved(): void
    {
        $product = $this->makeProduct(['price' => 40]);
        $stock = DB::table('products')->where('id', $product->id)->value('stock_quantity');
        $items = ['items' => [['product_id' => $product->id, 'quantity' => 1]]];
        $changed = $this->place($items + ['expected_total' => 35])->assertStatus(409)->assertJsonPath('data.code', 'total_changed');
        $this->assertSame(40.0, (float) $changed->json('data.total'));
        $this->assertSame(0, Order::count());
        $this->assertSame($stock, DB::table('products')->where('id', $product->id)->value('stock_quantity'));
        $this->place($items + ['expected_total' => 40])->assertOk();
    }

    public function test_a_zsi_payment_of_another_store_does_not_pay_an_order_here(): void
    {
        SiteSetting::setValue('zsi_pay_api_key', 'test', 'payments');
        $order = $this->makeOrder(['total' => 40, 'payment_method' => 'zsi_pay', 'payment_gateway' => 'zsi_pay']);
        $answer = fn (array $meta) => ['data' => ['status' => 'completed', 'amount' => 40, 'currency' => 'USD', 'tracking_id' => '1234567890123', 'metadata' => $meta]];
        $right = ['order_id' => (string) $order->id, 'order_number' => $order->order_number, 'tenant_db' => 'testdb_goldenmark'];
        $answers = [
            $answer(['order_number' => 'ORD-STOREB', 'tenant_db' => 'testdb_pet'] + $right),
            $answer(['order_number' => 'ORD-STOREB'] + $right),
            $answer(['tenant_db' => 'testdb_pet'] + $right),
            $answer($right),
        ];
        $current = 0;
        Http::fake(function () use (&$current, $answers) {
            return Http::response($answers[$current]);
        });
        foreach ([0, 1, 2] as $current) {
            $this->getJson('/api/payment/zsipay/verify/1234567890123')->assertStatus(404);
            $this->assertSame('pending', $order->fresh()->payment_status);
        }
        $current = 3;
        $this->getJson('/api/payment/zsipay/verify/1234567890123')->assertOk()->assertJsonPath('data.is_paid', true);
        $this->assertSame('paid', $order->fresh()->payment_status);

        // The number is already saved on this order: another order cannot use it.
        $other = $this->makeOrder(['total' => 40, 'payment_method' => 'zsi_pay', 'payment_gateway' => 'zsi_pay']);
        $answers[3] = $answer(['order_id' => (string) $other->id, 'order_number' => $other->order_number]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($answers[3])]);
        $this->getJson('/api/payment/zsipay/verify/1234567890123')->assertStatus(409);
        $this->assertSame('pending', $other->fresh()->payment_status);
    }

    public function test_30_a_cancelled_zsi_payment_keeps_the_cart_and_can_be_tried_again(): void
    {
        foreach (['zsi_pay_enabled' => '1', 'zsi_pay_api_key' => 'test', 'zsi_pay_api_secret' => 'test'] as $key => $value) {
            SiteSetting::setValue($key, $value, 'payments');
        }
        $user = $this->makeUser();
        $product = $this->makeProduct(['price' => 40]);
        Cart::create(['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 2]);
        $inCart = fn () => (int) Cart::where('user_id', $user->id)->sum('quantity');
        $signedIn = $this->bearer($this->userToken($user));
        $place = fn (string $key) => $this->postJson('/api/user/orders/place-order', [
            'payment_method' => 'zsi_pay', 'shipping_method' => 'Free Shipping',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ] + $this->guestAddress(), $signedIn + ['Idempotency-Key' => $key])->assertOk();

        $first = $place('chk-issue-30-first-try');
        $order = Order::findOrFail($first->json('data.order_id'));
        $this->assertSame(2, $inCart());

        // Back with the Cancel button: the same unpaid order is used again.
        $place('chk-issue-30-first-try')->assertJsonPath('data.order_id', $order->id)->assertJsonPath('data.is_closed', false);

        // ZSI Pay says that the payment was cancelled: this order is closed, the cart stays.
        Http::fake(['*' => Http::response(['data' => ['status' => 'cancelled', 'amount' => 80, 'currency' => 'USD', 'metadata' => [
            'order_id' => (string) $order->id, 'order_number' => $order->order_number, 'tenant_db' => 'testdb_goldenmark']]])]);
        $this->getJson('/api/payment/zsipay/verify/' . $order->order_number)->assertOk()->assertJsonPath('data.is_paid', false);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(2, $inCart());
        $place('chk-issue-30-first-try')->assertJsonPath('data.order_id', $order->id)->assertJsonPath('data.is_closed', true);
        $order->update(['payment_status' => 'pending']);
        $this->postJson('/api/payment/zsipay/checkout', ['order_id' => $order->id, 'order_number' => $order->order_number], $signedIn)
            ->assertStatus(409)->assertJsonPath('data.code', 'not_payable');

        $second = $place('chk-issue-30-second-try');
        $this->assertNotSame($order->id, $second->json('data.order_id'));

        // Only a payment that arrived takes the items out of the cart.
        $paid = Order::findOrFail($second->json('data.order_id'));
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['data' => ['status' => 'completed', 'amount' => (float) $paid->total, 'currency' => 'USD',
            'tracking_id' => '9876543210123', 'metadata' => ['order_id' => (string) $paid->id, 'order_number' => $paid->order_number, 'tenant_db' => 'testdb_goldenmark']]])]);
        $this->getJson('/api/payment/zsipay/verify/' . $paid->order_number)->assertOk()->assertJsonPath('data.is_paid', true);
        $this->assertSame(0, $inCart());
    }

    public function test_the_database_refuses_the_same_payment_on_two_orders(): void
    {
        $migration = require database_path('migrations/2026_12_31_000001_add_unique_transaction_id_to_orders.php');
        [$a, $b] = [$this->makeOrder(['transaction_id' => 'pi_same']), $this->makeOrder(['transaction_id' => 'pi_same'])];
        try {
            $migration->up();
            $this->fail('Shared payments must stop the migration.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($b->order_number, $e->getMessage());
        }
        $b->update(['transaction_id' => null]);
        $this->makeOrder(['transaction_id' => null]);
        $migration->up();
        $migration->up();
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $b->update(['transaction_id' => 'pi_same']);
    }
}
