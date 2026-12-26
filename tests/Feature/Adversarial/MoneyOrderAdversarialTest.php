<?php
namespace Tests\Feature\Adversarial;

use App\Models\Coupon\Coupon;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Money / order adversarial angles: tampering, boundary, IDOR, replay,
 * double-submit, coupon burn, return/refund double-count.
 * Issue ids are in method names for the ADV-BACKEND report mapping.
 */
class MoneyOrderAdversarialTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    private function placeCod(array $payload, array $headers = [])
    {
        return $this->postJson('/api/user/orders/place-order', array_merge([
            'payment_method' => 'cod',
            'shipping_method' => 'Free Shipping',
        ], $this->guestAddress(), $payload), $headers);
    }

    public function test_issue4_R11_blocked_and_over90_coupons_rejected_at_validate_and_checkout(): void
    {
        $p = $this->makeProduct(['price' => 100]);
        foreach (['SIHABTEST' => 100, 'TEST94' => 94, 'MAX95' => 95, 'SAVE91' => 91, 'sihabtest' => 100, ' TEST94 ' => 94] as $code => $val) {
            DB::table('coupons')->insertOrIgnore(['code' => trim(strtoupper($code)) . ($val === 100 && $code !== 'SIHABTEST' ? 'X' : ''),
                'type' => 'percentage', 'value' => $val, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $r = $this->postJson('/api/user/cart/coupons/validate', ['coupon_code' => $code, 'product_amount' => 100]);
            $this->assertContains($r->status(), [400, 403, 422], "validate {$code}");
            $r2 = $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'coupon_code' => $code]);
            $this->assertSame(422, $r2->status(), "checkout {$code}");
        }
        $this->assertSame(0, Order::count());
        // 90% exactly is the allowed ceiling and discounts exactly 90.
        DB::table('coupons')->insert(['code' => 'SAVE90', 'type' => 'percentage', 'value' => 90, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $ok = $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'coupon_code' => 'save90']);
        $ok->assertOk();
        $this->assertSame(10.0, (float) Order::first()->total);
        // Fixed coupon larger than cart can never make total negative / profit.
        DB::table('coupons')->insert(['code' => 'FIXED999', 'type' => 'fixed', 'value' => 9999, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $ok2 = $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'coupon_code' => 'FIXED999']);
        $ok2->assertOk();
        $this->assertSame(0.0, (float) Order::latest('id')->first()->total);
        // Negative-value legacy coupon gives no discount (never adds money).
        $neg = new Coupon(['code' => 'NEG', 'type' => 'fixed', 'value' => -50, 'is_active' => true]);
        $this->assertSame(0.0, $neg->getDiscountAmount(100));
        $this->assertSame(0.0, $neg->getDiscountAmount(-100));
    }

    public function test_C4_R3_coupon_not_burned_by_unpaid_or_cancelled_but_cod_counts(): void
    {
        $user = $this->makeUser();
        $p = $this->makeProduct(['price' => 50]);
        DB::table('coupons')->insert(['code' => 'ONCE', 'type' => 'percentage', 'value' => 10, 'is_active' => 1,
            'usage_limit' => 1, 'per_user_limit' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $coupon = Coupon::where('code', 'ONCE')->first();
        $headers = $this->bearer($this->userToken($user));
        $payload = ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'coupon_code' => 'ONCE'];

        // Unpaid card order: usage row exists but must not count.
        $r = $this->postJson('/api/user/orders/place-order', array_merge($payload, [
            'payment_method' => 'card', 'shipping_method' => 'Free Shipping',
        ], $this->guestAddress()), $headers);
        $r->assertOk();
        $this->assertFalse($coupon->fresh()->hasUsageLimit(), 'unpaid must not burn usage_limit');
        $this->assertFalse($coupon->fresh()->hasPerUserLimitReached($user->id), 'unpaid must not burn per-user');

        // COD order is a real confirmed order: it MUST count (else limit bypass by COD spam).
        $r2 = $this->placeCod($payload, $headers);
        $r2->assertOk();
        $this->assertTrue($coupon->fresh()->hasUsageLimit(), 'COD must count toward usage_limit');
        $this->assertTrue($coupon->fresh()->hasPerUserLimitReached($user->id), 'COD must count per-user');

        // Third attempt (any method) is refused.
        $this->placeCod($payload, $headers)->assertStatus(422);
        $this->postJson('/api/user/cart/coupons/validate', ['coupon_code' => 'ONCE', 'product_amount' => 50], $headers)
            ->assertStatus(400);

        // Guest cannot use per-user coupon at validate or checkout.
        DB::table('coupons')->insert(['code' => 'ONCE2', 'type' => 'percentage', 'value' => 10, 'is_active' => 1,
            'per_user_limit' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/user/cart/coupons/validate', ['coupon_code' => 'ONCE2', 'product_amount' => 50])->assertStatus(403);
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'coupon_code' => 'ONCE2'])->assertStatus(422);

        // Cancelled order usage does not count.
        $cancelled = $this->makeOrder(['user_id' => $user->id, 'status' => 'cancelled', 'delivery_status' => 'cancelled',
            'payment_status' => 'paid', 'payment_method' => 'cod']);
        DB::table('coupons')->insert(['code' => 'CXL', 'type' => 'percentage', 'value' => 10, 'is_active' => 1,
            'usage_limit' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $cxl = Coupon::where('code', 'CXL')->first();
        DB::table('coupon_usages')->insert(['coupon_id' => $cxl->id, 'user_id' => $user->id, 'order_id' => $cancelled->id, 'used_at' => now()]);
        $this->assertFalse($cxl->hasUsageLimit());
    }

    public function test_coupon_validate_server_base_and_bounds(): void
    {
        $p = $this->makeProduct(['price' => 40]);
        DB::table('coupons')->insert(['code' => 'TEN', 'type' => 'percentage', 'value' => 10, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        // Client-inflated product_amount with real items: discount from server prices only.
        $r = $this->postJson('/api/user/cart/coupons/validate', [
            'coupon_code' => 'TEN', 'product_amount' => 100000,
            'items' => [['product_id' => $p->id, 'quantity' => 2]],
        ]);
        $r->assertOk();
        $this->assertSame(8.0, (float) $r->json('data.discount_amount'));
        // Boundary payloads.
        foreach ([
            ['coupon_code' => 'TEN', 'product_amount' => -1],
            ['coupon_code' => '', 'product_amount' => 10],
            ['coupon_code' => 'TEN', 'product_amount' => 'abc'],
            ['coupon_code' => 'TEN', 'product_amount' => 10, 'items' => [['product_id' => $p->id, 'quantity' => 100000]]],
            ['coupon_code' => 'TEN', 'product_amount' => 10, 'items' => [['product_id' => $p->id, 'quantity' => 0]]],
            ['coupon_code' => str_repeat('A', 500), 'product_amount' => 10],
        ] as $bad) {
            $this->assertContains($this->postJson('/api/user/cart/coupons/validate', $bad)->status(), [400, 422]);
        }
        // Product-restricted coupon: discount only on eligible line, at validate and checkout.
        $other = $this->makeProduct(['price' => 60]);
        $cid = DB::table('coupons')->insertGetId(['code' => 'ONLYP', 'type' => 'percentage', 'value' => 50, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('coupon_associations')->insert(['coupon_id' => $cid, 'item_type' => 'product', 'item_id' => $p->id]);
        $r2 = $this->placeCod(['items' => [
            ['product_id' => $p->id, 'quantity' => 1], ['product_id' => $other->id, 'quantity' => 1],
        ], 'coupon_code' => 'ONLYP']);
        $r2->assertOk();
        $this->assertSame(20.0, (float) Order::first()->discount); // 50% of eligible 40, not of 100
        $this->assertSame(80.0, (float) Order::first()->total);
    }

    public function test_money_tamper_client_totals_tax_shipping_discount_ignored(): void
    {
        // More than ten tries in a row: the request limit has its own test.
        $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsPerRoute::class);
        $p = $this->makeProduct(['price' => 100, 'sale_price' => 80]);
        DB::table('taxes')->insert(['country' => 'US', 'state' => 'NY', 'tax_rate' => 10]);
        $r = $this->placeCod([
            'items' => [['product_id' => $p->id, 'quantity' => 2, 'price' => 0.01]],
            'subtotal' => 0.02, 'total' => 0.01, 'discount' => 9999, 'tax' => 0, 'tax_rate' => 0,
            'shipping_cost' => 0, 'shipping_method' => 'Standard',
            'payment_status' => 'paid', 'coupon_value' => 9999, 'coupon_type' => 'fixed',
        ]);
        $r->assertOk();
        $o = Order::first();
        $this->assertSame(160.0, (float) $o->subtotal);
        $this->assertSame(0.0, (float) $o->discount);
        $this->assertSame(6.90, (float) $o->shipping_cost);
        $this->assertGreaterThanOrEqual(0.0, (float) $o->tax);
        $this->assertSame(round(160 + 6.90 + (float) $o->tax, 2), (float) $o->total);
        $this->assertNotSame('paid', $o->payment_status, 'client payment_status=paid must not stick for COD');
        // Unknown / inactive / free-by-name shipping tricks.
        foreach (['Free', 'free shipping ', 'STANDARD', "Standard\x00", str_repeat('S', 300)] as $m) {
            $res = $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'shipping_method' => $m]);
            if (trim($m) === 'free shipping' || $m === 'STANDARD' || $m === "Standard\x00") {
                // Null byte is trimmed by middleware and the real Standard
                // method is charged (never free) — acceptable normalization.
                $res->assertOk(); // case/space-insensitive match to a real method is fine
            } else {
                $this->assertContains($res->status(), [422, 500], 'shipping method '.json_encode($m).' => '.$res->getContent());
                $this->assertNotSame(200, $res->status());
            }
        }
        // Payment method case/space + disabled-method + junk values.
        foreach (['COD', ' cod ', 'Cash_On_Delivery'] as $m) {
            $this->postJson('/api/user/orders/place-order', array_merge(
                ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => $m, 'shipping_method' => 'Free Shipping'],
                $this->guestAddress()))->assertOk();
        }
        foreach (['free', '', 'stripe', 'cod;drop', str_repeat('c', 100)] as $m) {
            $this->postJson('/api/user/orders/place-order', array_merge(
                ['items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => $m, 'shipping_method' => 'Free Shipping'],
                $this->guestAddress()))->assertStatus(422);
        }
    }

    public function test_issue35_tax_on_discounted_base(): void
    {
        $p = $this->makeProduct(['price' => 100]);
        DB::table('taxes')->insert(['country' => 'US', 'state' => 'NY', 'tax_rate' => 10]);
        DB::table('coupons')->insert(['code' => 'HALF', 'type' => 'percentage', 'value' => 50, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        // Force local-tax path by making Stripe tax unavailable (no secret configured).
        $r = $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'coupon_code' => 'HALF']);
        $r->assertOk();
        $o = Order::first();
        $this->assertSame(50.0, (float) $o->discount);
        $this->assertLessThanOrEqual(5.01, (float) $o->tax, 'tax must be on discounted 50, not full 100');
        $this->assertSame(round(50 + (float) $o->tax, 2), (float) $o->total);
    }

    public function test_boundary_items_quantity_variant_and_stock_aggregation(): void
    {
        // More than ten tries in a row: the request limit has its own test.
        $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsPerRoute::class);
        $p = $this->makeProduct(['price' => 10, 'stock_quantity' => 5]);
        $draft = $this->makeProduct(['price' => 10, 'status' => 'draft']);
        $zero = $this->makeProduct(['price' => 0]);
        $other = $this->makeProduct(['price' => 10]);
        $vid = DB::table('product_variants')->insertGetId(['product_id' => $other->id, 'price' => 1, 'available_quantity' => 99, 'created_at' => now(), 'updated_at' => now()]);
        $badPayloads = [
            ['items' => []],
            ['items' => [['product_id' => $p->id, 'quantity' => 0]]],
            ['items' => [['product_id' => $p->id, 'quantity' => -1]]],
            ['items' => [['product_id' => $p->id, 'quantity' => 1.5]]],
            ['items' => [['product_id' => $p->id, 'quantity' => 100000]]],
            ['items' => [['product_id' => 999999, 'quantity' => 1]]],
            ['items' => [['product_id' => $draft->id, 'quantity' => 1]]],
            ['items' => [['product_id' => $zero->id, 'quantity' => 1]]],
            ['items' => [['product_id' => $p->id, 'quantity' => 1, 'variant_id' => $vid]]], // other product's cheap variant
            ['items' => [['product_id' => $p->id, 'quantity' => 3], ['product_id' => $p->id, 'quantity' => 3]]], // aggregate > stock 5
            ['items' => array_fill(0, 101, ['product_id' => $p->id, 'quantity' => 1])],
            ['items' => [['product_id' => '1 OR 1=1', 'quantity' => 1]]],
            ['items' => [['quantity' => 1]]],
        ];
        foreach ($badPayloads as $i => $payload) {
            $this->assertContains($this->placeCod($payload)->status(), [422, 404], "bad payload {$i}");
        }
        $this->assertSame(0, Order::count());
        $this->assertSame(5, (int) DB::table('products')->where('id', $p->id)->value('stock_quantity'));
        // Exact stock succeeds once; replay of same purchase then fails (no oversell).
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 5]]])->assertOk();
        $this->assertSame(0, (int) DB::table('products')->where('id', $p->id)->value('stock_quantity'));
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]]])->assertStatus(422);
        // Guest address boundary: missing/space-only/oversized/no email.
        foreach ([
            ['address_data' => ['fullName' => '  ', 'email' => 'g@example.com', 'phone' => '1', 'country' => 'US', 'addressLine1' => 'x', 'city' => 'y', 'state' => 'NY', 'postalCode' => '1']],
            ['address_data' => ['fullName' => 'G', 'phone' => '1', 'country' => 'US', 'addressLine1' => 'x', 'city' => 'y', 'state' => 'NY', 'postalCode' => '1']],
            ['shipping_address_id' => 1], // guest with only a saved-address id
        ] as $addr) {
            $this->postJson('/api/user/orders/place-order', array_merge(
                ['items' => [['product_id' => $other->id, 'quantity' => 1]], 'payment_method' => 'cod', 'shipping_method' => 'Free Shipping'], $addr
            ))->assertStatus(422);
        }
    }

    public function test_idor_saved_address_and_idempotency_replay(): void
    {
        $victim = $this->makeUser(); $attacker = $this->makeUser();
        $p = $this->makeProduct(['price' => 20]);
        $addrId = DB::table('addresses')->insertGetId(['user_id' => $victim->id, 'first_name' => 'Vic', 'last_name' => 'Tim',
            'email' => 'vic@example.com', 'phone' => '1', 'street_address' => 'Secret St', 'city' => 'NYC', 'state' => 'NY',
            'zip_code' => '10001', 'country' => 'US', 'created_at' => now(), 'updated_at' => now()]);
        // Attacker using victim's address id.
        $this->postJson('/api/user/orders/place-order', [
            'items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'cod',
            'shipping_method' => 'Free Shipping', 'shipping_address_id' => $addrId,
        ], $this->bearer($this->userToken($attacker)))->assertStatus(422);
        $this->assertSame(0, Order::count());

        // Idempotency: same key+payload replays same order, stock deducted once.
        $key = 'adv-key-0123456789abcdef';
        $payload = ['items' => [['product_id' => $p->id, 'quantity' => 2]], 'idempotency_key' => $key];
        $first = $this->placeCod($payload); $first->assertOk();
        $stockAfter = (int) DB::table('products')->where('id', $p->id)->value('stock_quantity');
        $second = $this->placeCod($payload); $second->assertOk();
        $this->assertSame($first->json('data.order_id') ?? $first->json('order_id'), $second->json('data.order_id') ?? $second->json('order_id'));
        $this->assertSame(1, Order::count());
        $this->assertSame($stockAfter, (int) DB::table('products')->where('id', $p->id)->value('stock_quantity'));
        // Same key, different payload -> 409, no new order.
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 3]], 'idempotency_key' => $key])->assertStatus(409);
        // Same key, different address -> must not silently return first order as success for new address.
        $diffAddr = $this->postJson('/api/user/orders/place-order', array_merge([
            'items' => [['product_id' => $p->id, 'quantity' => 2]], 'payment_method' => 'cod',
            'shipping_method' => 'Free Shipping', 'idempotency_key' => $key,
        ], $this->guestAddress(['addressLine1' => '999 Other St', 'city' => 'Boston'])));
        $this->assertSame(409, $diffAddr->status(), 'idempotency hash must cover address');
        $this->assertSame(1, Order::count());
        // Malformed keys.
        foreach (['short', str_repeat('a', 200), 'bad key with spaces!!'] as $badKey) {
            $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'idempotency_key' => $badKey])->assertStatus(422);
        }
        // A Stripe payment belongs to an order that exists already, so a new order can never bring one.
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]], 'transaction_id' => 'pi_reuse_me'])->assertStatus(422);
        $this->assertSame(1, Order::count());
    }

    public function test_R1_issue69_guest_track_owner_idor_and_cancelled_status(): void
    {
        $owner = $this->makeUser(); $other = $this->makeUser();
        $order = $this->makeOrder(['user_id' => $owner->id, 'shipping_email' => 'owner@example.com',
            'status' => 'cancelled', 'delivery_status' => 'cancelled', 'total' => 42]);
        DB::table('order_items')->insert(['order_id' => $order->id, 'product_id' => $this->makeProduct()->id,
            'quantity' => 1, 'price' => 42, 'created_at' => now(), 'updated_at' => now()]);
        // Guest with correct email (case/space variants) sees summary incl. cancelled.
        foreach (['owner@example.com', 'OWNER@example.com', ' owner@example.com '] as $email) {
            $r = $this->getJson('/api/user/orders/' . $order->order_number . '?email=' . urlencode($email));
            $r->assertOk();
            $this->assertSame('cancelled', $r->json('data.status'));
            $this->assertArrayNotHasKey('shipping_street_address', (array) $r->json('data'));
        }
        // Guest wrong/no email, enumeration by numeric id, other logged-in user.
        $this->getJson('/api/user/orders/' . $order->order_number)->assertStatus(401);
        $this->getJson('/api/user/orders/' . $order->order_number . '?email=wrong@example.com')->assertStatus(401);
        $this->getJson('/api/user/orders/' . $order->id)->assertStatus(404);
        $this->getJson('/api/user/orders/' . $order->id, $this->bearer($this->userToken($other)))->assertStatus(404);
        $this->getJson('/api/user/orders/' . $order->order_number, $this->bearer($this->userToken($other)))->assertStatus(404);
        // Owner sees full order; order list contains only own.
        $this->getJson('/api/user/orders/' . $order->id, $this->bearer($this->userToken($owner)))->assertOk();
        $list = $this->getJson('/api/user/orders', $this->bearer($this->userToken($other)));
        $list->assertOk();
        $this->assertStringNotContainsString($order->order_number, $list->getContent());
        // Injection-ish ids do not 500 / leak.
        foreach (['1 OR 1=1', '../../etc', str_repeat('A', 500), '#'] as $id) {
            $this->assertContains($this->getJson('/api/user/orders/' . urlencode($id))->status(), [401, 404, 422]);
        }
    }

    public function test_C1_C2_R7_return_restock_once_and_prorated_refund(): void
    {
        $admin = $this->makeAdmin();
        $user = $this->makeUser();
        $p1 = $this->makeProduct(['price' => 50, 'stock_quantity' => 10]);
        $p2 = $this->makeProduct(['price' => 50, 'stock_quantity' => 10]);
        // 2x$50, 50% coupon => paid 50 (+0 tax/shipping). Returning one line refunds 25, not 50.
        $order = $this->makeOrder(['user_id' => $user->id, 'subtotal' => 100, 'discount' => 50, 'total' => 50,
            'status' => 'delivered', 'delivery_status' => 'delivered', 'payment_status' => 'paid',
            'payment_method' => 'cod', 'payment_gateway' => null, 'stock_deducted' => 1], [
            ['product_id' => $p1->id, 'quantity' => 1, 'price' => 50],
            ['product_id' => $p2->id, 'quantity' => 1, 'price' => 50],
        ]);
        $item1 = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->first();
        $item2 = DB::table('order_items')->where('order_id', $order->id)->orderByDesc('id')->first();
        $headers = $this->bearer($this->adminToken($admin));
        $mkReturn = function ($itemId) use ($order, $user) {
            return DB::table('order_returns')->insertGetId(['order_id' => $order->id, 'order_item_id' => $itemId,
                'user_id' => $user->id, 'reason' => 'damaged', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        };
        $ret1 = $mkReturn($item1->id);
        // Invalid transitions first: approved -> pending refused, no stock change.
        $this->putJson("/api/admin/returns/{$ret1}/status", ['status' => 'pending'], $headers)->assertStatus(422);
        $this->putJson("/api/admin/returns/{$ret1}/status", ['status' => 'completed'], $headers)->assertOk();
        $this->assertSame(11, (int) DB::table('products')->where('id', $p1->id)->value('stock_quantity'));
        $details = json_decode(DB::table('orders')->where('id', $order->id)->value('payment_details'), true);
        $this->assertSame(25.0, (float) ($details['refund_needed'][(string) $ret1]['amount'] ?? -1), 'prorated refund');
        $this->assertSame(25.0, (float) $details['refund_amount']);
        // Replay complete: refused / no double restock, no double refund flag.
        $this->putJson("/api/admin/returns/{$ret1}/status", ['status' => 'completed'], $headers);
        $this->assertSame(11, (int) DB::table('products')->where('id', $p1->id)->value('stock_quantity'));
        // Second return keeps first refund_needed entry (list keyed by return id).
        $ret2 = $mkReturn($item2->id);
        $this->putJson("/api/admin/returns/{$ret2}/status", ['status' => 'completed'], $headers)->assertOk();
        $details = json_decode(DB::table('orders')->where('id', $order->id)->value('payment_details'), true);
        $this->assertCount(2, $details['refund_needed']);
        $this->assertSame(50.0, (float) $details['refund_amount'], 'total refunds never exceed paid total');
        $this->assertSame(11, (int) DB::table('products')->where('id', $p2->id)->value('stock_quantity'));
        // Admin refund_amount override is capped at remaining paid total.
        $order2 = $this->makeOrder(['user_id' => $user->id, 'subtotal' => 20, 'total' => 20, 'status' => 'delivered',
            'delivery_status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cod', 'payment_gateway' => null,
            'stock_deducted' => 1], [['product_id' => $p1->id, 'quantity' => 1, 'price' => 20]]);
        $item3 = DB::table('order_items')->where('order_id', $order2->id)->first();
        $ret3 = DB::table('order_returns')->insertGetId(['order_id' => $order2->id, 'order_item_id' => $item3->id,
            'user_id' => $user->id, 'reason' => 'x', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson("/api/admin/returns/{$ret3}/status", ['status' => 'completed', 'refund_amount' => 99999], $headers)->assertOk();
        $d3 = json_decode(DB::table('orders')->where('id', $order2->id)->value('payment_details'), true);
        $this->assertLessThanOrEqual(20.0, (float) $d3['refund_amount']);
        // Negative / junk refund amount refused.
        $this->putJson("/api/admin/returns/{$ret3}/status", ['status' => 'completed', 'refund_amount' => -5], $headers)->assertStatus(422);
        // Guest / customer cannot drive admin return transitions.
        $this->putJson("/api/admin/returns/{$ret3}/status", ['status' => 'approved'])->assertStatus(401);
        $this->assertContains($this->putJson("/api/admin/returns/{$ret3}/status", ['status' => 'approved'], $this->bearer($this->userToken($user)))->status(), [401, 403]);
    }

    public function test_return_create_idor_duplicate_and_undelivered(): void
    {
        $owner = $this->makeUser(); $other = $this->makeUser();
        $p = $this->makeProduct();
        $order = $this->makeOrder(['user_id' => $owner->id, 'status' => 'delivered', 'delivery_status' => 'delivered'],
            [['product_id' => $p->id]]);
        $item = DB::table('order_items')->where('order_id', $order->id)->first();
        $payload = ['order_id' => $order->id, 'order_item_id' => $item->id, 'reason' => 'broken'];
        $this->postJson('/api/user/returns', $payload)->assertStatus(401);
        $this->postJson('/api/user/returns', $payload, $this->bearer($this->userToken($other)))->assertStatus(404);
        $r = $this->postJson('/api/user/returns', $payload, $this->bearer($this->userToken($owner)));
        $this->assertSame(201, $r->status(), $r->getContent());
        // Double-submit duplicate refused.
        $this->postJson('/api/user/returns', $payload, $this->bearer($this->userToken($owner)))->assertStatus(422);
        $this->assertSame(1, DB::table('order_returns')->count());
        // Undelivered + item-from-other-order + boundary reason.
        $pending = $this->makeOrder(['user_id' => $owner->id], [['product_id' => $p->id]]);
        $pItem = DB::table('order_items')->where('order_id', $pending->id)->first();
        $this->postJson('/api/user/returns', ['order_id' => $pending->id, 'order_item_id' => $pItem->id, 'reason' => 'x'],
            $this->bearer($this->userToken($owner)))->assertStatus(422);
        $this->postJson('/api/user/returns', ['order_id' => $order->id, 'order_item_id' => $pItem->id, 'reason' => 'x'],
            $this->bearer($this->userToken($owner)))->assertStatus(422);
        $this->postJson('/api/user/returns', ['order_id' => $order->id, 'order_item_id' => $item->id, 'reason' => str_repeat('x', 300)],
            $this->bearer($this->userToken($owner)))->assertStatus(422);
    }

    public function test_R2_cancel_paid_refunds_or_flags_and_invalid_transition_never_refunds(): void
    {
        $admin = $this->makeAdmin();
        $headers = $this->bearer($this->adminToken($admin));
        $p = $this->makeProduct(['stock_quantity' => 10]);
        // Paid COD/manual order: cancel restocks once + flags manual payout for full remaining.
        $order = $this->makeOrder(['subtotal' => 80, 'total' => 80, 'payment_status' => 'paid', 'payment_method' => 'cod',
            'payment_gateway' => null, 'stock_deducted' => 1], [['product_id' => $p->id, 'quantity' => 2, 'price' => 40]]);
        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'cancelled'], $headers)->assertOk();
        $fresh = Order::find($order->id);
        $this->assertSame('cancelled', $fresh->delivery_status);
        $this->assertSame(12, (int) DB::table('products')->where('id', $p->id)->value('stock_quantity'));
        $details = $fresh->payment_details;
        $this->assertNotEmpty($details['refund_needed'] ?? null, 'manual refund must be flagged');
        $flagged = collect($details['refund_needed'])->sum('amount');
        $this->assertSame(80.0, (float) $flagged);
        $this->assertSame(80.0, (float) ($details['refund_amount'] ?? 0), 'manual flag must count as refunded for later caps');
        // Replay cancel: no double restock / double flag.
        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'cancelled'], $headers);
        $this->assertSame(12, (int) DB::table('products')->where('id', $p->id)->value('stock_quantity'));
        // Cancelled is terminal.
        $this->putJson("/api/admin/orders/{$order->id}/status", ['delivery_status' => 'processing'], $headers)->assertStatus(422);
        // Shipped paid order: cancel is an invalid transition and must NOT refund/flag first.
        $shipped = $this->makeOrder(['subtotal' => 60, 'total' => 60, 'payment_status' => 'paid', 'payment_method' => 'cod',
            'payment_gateway' => null, 'status' => 'shipped', 'delivery_status' => 'shipped', 'stock_deducted' => 1],
            [['product_id' => $p->id, 'quantity' => 1, 'price' => 60]]);
        $this->putJson("/api/admin/orders/{$shipped->id}/status", ['delivery_status' => 'cancelled'], $headers)->assertStatus(422);
        $sf = Order::find($shipped->id);
        $this->assertSame('shipped', $sf->delivery_status);
        $this->assertEmpty($sf->payment_details['refund_needed'] ?? null, 'invalid cancel must not flag refund');
        // Unpaid order cannot ship; tracking_url javascript: refused; status mismatch refused.
        $unpaid = $this->makeOrder(['payment_status' => 'pending']);
        $this->putJson("/api/admin/orders/{$unpaid->id}/status", ['delivery_status' => 'processing'], $headers)->assertOk();
        $this->putJson("/api/admin/orders/{$unpaid->id}/status", ['delivery_status' => 'shipped'], $headers)->assertStatus(422);
        $this->putJson("/api/admin/orders/{$unpaid->id}/status", ['tracking_url' => 'javascript:alert(1)'], $headers)->assertStatus(422);
        $this->putJson("/api/admin/orders/{$unpaid->id}/status", ['status' => 'shipped', 'delivery_status' => 'pending'], $headers)->assertStatus(422);
        // Direct refunded payment_status refused; junk statuses refused.
        foreach ([['payment_status' => 'refunded'], ['delivery_status' => 'hacked'], ['payment_status' => 'PAID']] as $bad) {
            $this->assertContains($this->putJson("/api/admin/orders/{$unpaid->id}/status", $bad, $headers)->status(), [422]);
        }
    }

    public function test_admin_refund_caps_and_non_stripe_refusal(): void
    {
        $admin = $this->makeAdmin(); $headers = $this->bearer($this->adminToken($admin));
        $order = $this->makeOrder(['total' => 50, 'payment_status' => 'paid', 'payment_gateway' => null, 'payment_method' => 'cod']);
        foreach ([['amount' => 999], ['amount' => -1], ['amount' => 0], ['amount' => 'abc'], []] as $payload) {
            $this->assertContains($this->postJson("/api/admin/orders/{$order->id}/refund", $payload, $headers)->status(), [422]);
        }
        $unpaid = $this->makeOrder(['total' => 50, 'payment_status' => 'pending']);
        $this->postJson("/api/admin/orders/{$unpaid->id}/refund", [], $headers)->assertStatus(422);
        $this->postJson("/api/admin/orders/{$order->id}/refund", [])->assertStatus(401);
    }

    public function test_S4_supplier_check_fail_closed_and_S5_queue(): void
    {
        // Dropship product whose JIT sync throws / fails must not be orderable.
        $p = $this->makeProduct(['price' => 30, 'is_aliexpress_product' => 1, 'aliexpress_product_id' => 'AE-1', 'stock_quantity' => 5]);
        $mock = \Mockery::mock(\App\Services\InventorySyncService::class);
        $mock->shouldReceive('jitSyncProduct')->andReturn(['synced' => false, 'fresh' => false, 'reason' => 'supplier_timeout']);
        $this->app->instance(\App\Services\InventorySyncService::class, $mock);
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]]])->assertStatus(422);
        $this->assertSame(0, Order::count());
        // sync_in_progress is not verification either.
        $mock2 = \Mockery::mock(\App\Services\InventorySyncService::class);
        $mock2->shouldReceive('jitSyncProduct')->andReturn(['synced' => false, 'fresh' => false, 'reason' => 'sync_in_progress']);
        $this->app->instance(\App\Services\InventorySyncService::class, $mock2);
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]]])->assertStatus(422);
        // Fresh verified stock passes.
        $mock3 = \Mockery::mock(\App\Services\InventorySyncService::class);
        $mock3->shouldReceive('jitSyncProduct')->andReturn(['synced' => true, 'fresh' => true, 'reason' => 'ok']);
        $this->app->instance(\App\Services\InventorySyncService::class, $mock3);
        $this->placeCod(['items' => [['product_id' => $p->id, 'quantity' => 1]]])->assertOk();
        // S5: paid dropship order appears in supplier queue for admin, not for guest/customer.
        $admin = $this->makeAdmin();
        $q = $this->getJson('/api/admin/orders/supplier-queue', $this->bearer($this->adminToken($admin)));
        $q->assertOk();
        $this->assertStringContainsString('aliexpress', $q->getContent());
        $this->getJson('/api/admin/orders/supplier-queue')->assertStatus(401);
    }

    public function test_confirm_payment_and_payable_order_guards(): void
    {
        $owner = $this->makeUser(); $other = $this->makeUser();
        $order = $this->makeOrder(['user_id' => $owner->id, 'total' => 50]);
        // Non-PI / junk transaction ids refused without touching order.
        foreach (['x', 'cs_123', '', str_repeat('p', 300)] as $tx) {
            $this->assertContains($this->postJson("/api/user/orders/{$order->id}/confirm-payment", ['transaction_id' => $tx],
                $this->bearer($this->userToken($owner)))->status(), [422, 404]);
        }
        // Other user cannot confirm owner's order.
        $this->postJson("/api/user/orders/{$order->id}/confirm-payment", ['transaction_id' => 'pi_123'],
            $this->bearer($this->userToken($other)))->assertStatus(404);
        // Guest tampering payment_method on someone else's order must not persist.
        $this->postJson("/api/user/orders/{$order->id}/confirm-payment",
            ['transaction_id' => 'pi_123', 'payment_method' => 'hacked', 'payment_method_name' => 'Hacked']);
        $this->assertNotSame('hacked', Order::find($order->id)->payment_method);
        // Payable-order resolution: cancelled / COD / paid orders are not payable via Stripe.
        $stripe = app(\App\Http\Controllers\Gateways\StripeController::class);
        $ref = new \ReflectionMethod($stripe, 'resolvePayableOrder'); $ref->setAccessible(true);
        foreach ([
            ['status' => 'cancelled', 'delivery_status' => 'cancelled', 'payment_status' => 'pending'],
            ['payment_method' => 'cod', 'payment_status' => 'pending'],
            ['payment_status' => 'paid'],
            ['status' => 'returned', 'delivery_status' => 'returned', 'payment_status' => 'pending'],
        ] as $attrs) {
            $o = $this->makeOrder($attrs);
            [$resolved, $error] = $ref->invoke($stripe, Request::create('/', 'POST', ['order_id' => $o->id, 'order_number' => $o->order_number]), null);
            $this->assertNull($resolved);
            $this->assertNotNull($error);
        }
        $okOrder = $this->makeOrder(['payment_status' => 'pending']);
        [$resolved, $error] = $ref->invoke($stripe, Request::create('/', 'POST', ['order_id' => $okOrder->id, 'order_number' => $okOrder->order_number]), null);
        $this->assertNotNull($resolved);
        // Wrong order_number (guest proof) refused; missing fields refused.
        [$r2, $e2] = $ref->invoke($stripe, Request::create('/', 'POST', ['order_id' => $okOrder->id, 'order_number' => 'ORD-WRONG']), null);
        $this->assertNull($r2);
        [$r3, $e3] = $ref->invoke($stripe, Request::create('/', 'POST', []), null);
        $this->assertNull($r3);
    }
}
