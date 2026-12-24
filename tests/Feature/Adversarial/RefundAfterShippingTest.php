<?php

namespace Tests\Feature\Adversarial;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A full refund cancels and restocks an order only while the goods are still with the store. */
class RefundAfterShippingTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        config(['services.stripe.secret' => 'sk_test_fake']);
        \Stripe\ApiRequestor::setHttpClient(new class implements \Stripe\HttpClient\ClientInterface {
            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return [json_encode(['id' => 're_test', 'object' => 'refund', 'status' => 'succeeded']), 200, []];
            }
        });
    }

    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function paidOrder(string $status): array
    {
        $product = $this->makeProduct(['stock_quantity' => 9]);
        $order = $this->makeOrder(['status' => $status, 'delivery_status' => $status, 'payment_status' => 'paid',
            'total' => 50, 'transaction_id' => 'pi_test_1', 'stock_deducted' => 1], [['product_id' => $product->id]]);

        return [$order, $product, $this->bearer($this->adminToken($this->makeAdmin()))];
    }

    private function assertOrder(Order $order, $product, string $status, string $payment, int $stock): void
    {
        $fresh = $order->fresh();
        $this->assertSame([$status, $status, $payment], [$fresh->status, $fresh->delivery_status, $fresh->payment_status]);
        $this->assertSame($stock, (int) DB::table('products')->where('id', $product->id)->value('stock_quantity'));
    }

    public function test_full_refund_before_shipping_cancels_and_restocks(): void
    {
        [$order, $product, $auth] = $this->paidOrder('processing');
        $this->postJson("/api/admin/orders/{$order->id}/refund", [], $auth)->assertOk();
        $this->assertOrder($order, $product, 'cancelled', 'refunded', 10);
    }

    #[DataProvider('sentStatuses')]
    public function test_full_refund_after_shipping_keeps_status_and_stock_until_returned(string $status): void
    {
        [$order, $product, $auth] = $this->paidOrder($status);
        $this->postJson("/api/admin/orders/{$order->id}/refund", ['amount' => 20], $auth)->assertOk();
        $this->assertOrder($order, $product, $status, 'partially_refunded', 9);
        $this->postJson("/api/admin/orders/{$order->id}/refund", [], $auth)->assertOk();
        $this->assertOrder($order, $product, $status, 'refunded', 9);

        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'returned'], $auth)->assertOk();
        $this->assertOrder($order, $product, 'returned', 'refunded', 10);
    }

    public static function sentStatuses(): array
    {
        return [['shipped'], ['out_for_delivery'], ['delivered'], ['completed']];
    }

    public function test_a_parcel_refunded_on_the_way_can_arrive_and_be_returned_from_the_timeline(): void
    {
        [$order, $product, $auth] = $this->paidOrder('shipped');
        $this->postJson("/api/admin/orders/{$order->id}/refund", [], $auth)->assertOk();
        $timeline = fn (string $label) => $this->postJson("/api/admin/orders/{$order->id}/history", ['status' => $label], $auth)->assertSuccessful();
        $timeline('Out for Delivery');
        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'delivered'], $auth)->assertOk();
        $this->assertOrder($order, $product, 'delivered', 'refunded', 9);
        $timeline('Returned to Origin');
        $this->assertOrder($order, $product, 'returned', 'refunded', 10);
    }

    public function test_item_return_then_order_returned_restocks_once(): void
    {
        [$order, $product, $auth] = $this->paidOrder('delivered');
        $this->postJson("/api/admin/orders/{$order->id}/refund", [], $auth)->assertOk();
        $user = $this->makeUser();
        $return = DB::table('order_returns')->insertGetId(['order_id' => $order->id, 'user_id' => $user->id,
            'order_item_id' => DB::table('order_items')->where('order_id', $order->id)->value('id'),
            'reason' => 'x', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson("/api/admin/returns/{$return}/status", ['status' => 'completed'], $auth)->assertOk();
        $this->assertOrder($order, $product, 'returned', 'refunded', 10);
        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'returned'], $auth);
        $this->assertOrder($order, $product, 'returned', 'refunded', 10);
    }
}
