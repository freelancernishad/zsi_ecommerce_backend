<?php

namespace Tests\Feature\Adversarial;

use App\Http\Controllers\Gateways\StripeController;
use App\Http\Controllers\QuickPaymentController;
use App\Models\Order;
use App\Models\QuickPayment;
use App\Models\SiteSetting;
use App\Services\AmazonSmartSyncService;
use App\Services\Gateways\StripeWebhookService;
use App\Services\InventorySyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Regression tests for the problems found in the 24 Dec 2026 pre-launch test. Fake data only. */
class PreLaunchFixesTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Mail::fake();
    }

    private function stripeSession(QuickPayment $payment, array $over = []): \Stripe\Checkout\Session
    {
        return \Stripe\Checkout\Session::constructFrom(array_merge([
            'id' => 'cs_test_1', 'object' => 'checkout.session', 'payment_status' => 'paid',
            'amount_total' => 10000, 'currency' => 'usd', 'payment_intent' => 'pi_test_1',
            'metadata' => ['payment_id' => (string) $payment->id, 'type' => 'quick_payment'],
        ], $over));
    }

    public function test_quick_payment_matches_a_real_stripe_session_object(): void
    {
        $payment = QuickPayment::create(['name' => 'A', 'email' => 'a@example.com', 'reason' => 'x',
            'amount' => 100, 'currency' => 'USD', 'status' => 'pending', 'transaction_id' => 'cs_test_1']);
        $controller = new QuickPaymentController();
        $matches = new \ReflectionMethod($controller, 'sessionMatchesPayment');

        $this->assertTrue($matches->invoke($controller, $payment, $this->stripeSession($payment)));
        foreach ([['payment_status' => 'unpaid'], ['amount_total' => 9999], ['currency' => 'eur'],
            ['metadata' => ['payment_id' => '999']], ['metadata' => null]] as $bad) {
            $this->assertFalse($matches->invoke($controller, $payment, $this->stripeSession($payment, $bad)), json_encode($bad));
        }
    }

    public function test_verified_receipt_has_name_and_reason_but_unverified_data_does_not(): void
    {
        $payment = QuickPayment::create(['name' => 'Ann Payer', 'email' => 'a@example.com', 'reason' => 'Deposit',
            'amount' => 100, 'currency' => 'USD', 'status' => 'completed', 'transaction_id' => 'cs_test_1']);
        $data = new \ReflectionMethod(QuickPaymentController::class, 'minimalData');
        $receipt = $data->invoke(new QuickPaymentController(), $payment, true);

        $this->assertSame(['Ann Payer', 'Deposit'], [$receipt['name'], $receipt['reason']]);
        $this->assertArrayNotHasKey('email', $receipt);
        $this->assertArrayNotHasKey('name', $data->invoke(new QuickPaymentController(), $payment));
        $this->getJson('/api/quick-payments/verify-session?payment_id=' . $payment->id)->assertStatus(400);
        $this->getJson('/api/quick-payments/verify-session?session_id=cs_wrong&payment_id=' . $payment->id)
            ->assertStatus(403)->assertDontSee('Ann Payer');
    }

    public function test_signed_quick_payment_webhook_completes_the_payment(): void
    {
        SiteSetting::setValue('stripe_webhook_secret', 'whsec_fake_for_test', 'payments');
        $payment = QuickPayment::create(['name' => 'A', 'email' => 'a@example.com', 'reason' => 'x',
            'amount' => 100, 'currency' => 'USD', 'status' => 'pending', 'transaction_id' => 'cs_test_1']);
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'checkout.session.completed',
            'data' => ['object' => $this->stripeSession($payment)->toArray()]]);
        $time = time();
        $signature = "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$payload}", 'whsec_fake_for_test');

        $response = (new QuickPaymentController())->webhook(Request::create('/api/quick-payments/webhook', 'POST',
            [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature], $payload));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame('pi_test_1', $payment->fresh()->transaction_id);
    }

    public function test_declined_order_can_be_paid_again_but_not_when_cancelled_or_processing(): void
    {
        $controller = app(StripeController::class);
        $resolve = new \ReflectionMethod($controller, 'resolvePayableOrder');
        $payable = fn (array $attrs) => $resolve->invoke($controller, Request::create('/', 'POST', (function ($o) {
            return ['order_id' => $o->id, 'order_number' => $o->order_number];
        })($this->makeOrder($attrs))), null)[0] !== null;

        $this->assertTrue($payable(['payment_status' => 'failed']));
        $this->assertFalse($payable(['payment_status' => 'failed', 'status' => 'cancelled', 'delivery_status' => 'cancelled']));
        $this->assertFalse($payable(['payment_status' => 'failed', 'status' => 'cancelled']));
        $this->assertFalse($payable(['payment_status' => 'processing']));
        $this->assertFalse($payable(['payment_status' => 'paid']));

        // A retry that is still processing takes the order out of 'failed'.
        Schema::dropIfExists('stripe_logs');
        Schema::create('stripe_logs', function (Blueprint $t) { $t->id(); $t->string('payment_intent_id')->nullable(); });
        $order = $this->makeOrder(['payment_status' => 'failed']);
        $service = app(StripeWebhookService::class);
        (new \ReflectionMethod($service, 'handlePaymentIntentProcessing'))->invoke($service,
            \Stripe\PaymentIntent::constructFrom(['id' => 'pi_2', 'object' => 'payment_intent', 'status' => 'processing',
                'metadata' => ['order_id' => (string) $order->id, 'order_number' => $order->order_number]]),
            'payment_intent.processing');
        $this->assertSame('processing', $order->fresh()->payment_status);
    }

    public function test_public_product_api_shows_only_the_reviewer_name(): void
    {
        $user = $this->makeUser(['name' => 'Rina', 'email' => 'private@example.com', 'phone' => '5550199',
            'stripe_id' => 'cus_private', 'notes' => 'private note', 'last_login_at' => now()]);
        $product = $this->makeProduct();
        DB::table('reviews')->insert(['user_id' => $user->id, 'product_id' => $product->id, 'rating' => 4,
            'comment' => 'Nice', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->getJson("/api/ecommerce/products/{$product->id}")->assertOk()
            ->assertJsonPath('data.reviews.0.user.name', 'Rina');
        foreach (['private@example.com', '5550199', 'cus_private', 'private note', 'last_login_at'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_saving_inventory_sync_keeps_amazon_sync_settings(): void
    {
        SiteSetting::setValue('batch_limit', 77, 'amazon_sync');
        SiteSetting::setValue('stock_out_action', 'unpublish_product', 'amazon_sync');
        SiteSetting::setValue('last_sync_at', '2026-12-01 00:00:00', 'inventory_sync'); // saved by the old code
        $inventory = app(InventorySyncService::class);
        $this->assertSame('2026-12-01 00:00:00', $inventory->getConfig()['last_sync_at']);

        $saved = $inventory->saveConfig(['batch_limit' => 5, 'stock_out_action' => 'variant_zero_keep_visible']);

        $this->assertSame(5, $saved['batch_limit']);
        $amazon = app(AmazonSmartSyncService::class);
        $this->assertSame(77, $amazon->getConfig()['batch_limit']);
        $this->assertSame('unpublish_product', SiteSetting::getValue('stock_out_action'));
        $amazon->saveConfig(['batch_limit' => 88]);
        $this->assertSame(5, $inventory->getConfig()['batch_limit']);
    }

    private function createManualOrder(int $productId, ?int $variantId)
    {
        return $this->postJson('/api/admin/orders', [
            'items' => [['product_id' => $productId, 'variant_id' => $variantId, 'quantity' => 2]],
            'shipping_first_name' => 'A', 'shipping_last_name' => 'B', 'shipping_email' => 'a@example.com',
            'shipping_street_address' => '1 Main St', 'shipping_city' => 'NYC', 'shipping_country' => 'US',
        ], $this->bearer($this->adminToken($this->makeAdmin())));
    }

    public function test_manual_order_needs_an_option_and_reduces_its_stock(): void
    {
        $product = $this->makeProduct();
        $variant = fn (string $size, int $productId, float $price = 20) => DB::table('product_variants')->insertGetId([
            'product_id' => $productId, 'size' => $size, 'price' => $price, 'available_quantity' => 10,
            'created_at' => now(), 'updated_at' => now()]);
        $stock = fn (int $id) => (int) DB::table('product_variants')->where('id', $id)->value('available_quantity');
        $small = $variant('S', $product->id);
        $large = $variant('L', $product->id);

        $this->createManualOrder($product->id, null)->assertStatus(422);
        $this->assertSame(0, Order::count());

        $this->createManualOrder($product->id, $large)->assertCreated();
        $this->assertSame($large, (int) DB::table('order_items')->latest('id')->value('variant_id'));
        $this->assertSame([10, 8], [$stock($small), $stock($large)]);

        // One option only: used automatically, at the product price if it has none.
        $single = $this->makeProduct(['price' => 35]);
        $only = $variant('One', $single->id, 0);
        $this->createManualOrder($single->id, null)->assertCreated();
        $this->assertSame($only, (int) DB::table('order_items')->latest('id')->value('variant_id'));
        $this->assertSame(8, $stock($only));
        $this->assertSame(70.0, (float) Order::latest('id')->first()->subtotal);

        // No options at all still works.
        $plain = $this->makeProduct();
        $this->createManualOrder($plain->id, null)->assertCreated();
        $this->assertSame(98, (int) $plain->fresh()->stock_quantity);
    }

    public function test_cod_order_can_be_delivered_and_paid_in_one_step(): void
    {
        $product = $this->makeProduct();
        $order = $this->makeOrder(['payment_method' => 'cod', 'payment_gateway' => null, 'status' => 'shipped',
            'delivery_status' => 'shipped', 'stock_deducted' => 1], [['product_id' => $product->id]]);
        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'delivered', 'payment_status' => 'paid',
            'fulfillment_status' => 'fulfilled'], $this->bearer($this->adminToken($this->makeAdmin())))->assertOk();
        $order->refresh();
        $this->assertSame(['delivered', 'paid'], [$order->delivery_status, $order->payment_status]);
        $this->assertSame(100, (int) $product->fresh()->stock_quantity);
    }

    public function test_orders_that_still_need_a_refund_can_be_listed(): void
    {
        $product = $this->makeProduct();
        $flagged = $this->makeOrder(['status' => 'cancelled', 'delivery_status' => 'cancelled',
            'payment_details' => json_encode(['refund_needed' => ['amount' => 20, 'currency' => 'USD']])], [['product_id' => $product->id]]);
        $this->makeOrder(['payment_details' => json_encode(['note' => 'ok'])], [['product_id' => $product->id]]);

        $response = $this->getJson('/api/admin/orders?status=refund_needed', $this->bearer($this->adminToken($this->makeAdmin())))->assertOk();
        $ids = array_column($response->json('data.data.data') ?? $response->json('data.data') ?? [], 'id');
        $this->assertSame([$flagged->id], $ids);
    }
}
