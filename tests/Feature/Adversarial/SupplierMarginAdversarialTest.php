<?php
namespace Tests\Feature\Adversarial;

use App\Services\ProductDescriptionFallback;
use App\Services\ProductDuplicateGuard;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Supplier import / margin / duplicate / placeholder adversarial angles.
 * Live supplier APIs are not called; validation and service guards only.
 */
class SupplierMarginAdversarialTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    public function test_issue11_C9_margin_validation_never_below_cost(): void
    {
        $super = $this->makeAdmin(['role' => 'super_admin']);
        $h = $this->bearer($this->adminToken($super));
        foreach ([-1, -100, 100000] as $margin) {
            $r = $this->postJson('/api/admin/alibaba/settings', ['alibaba_default_profit_margin' => $margin], $h);
            $this->assertSame(422, $r->status(), "alibaba margin {$margin}");
        }
        $this->assertContains($this->postJson('/api/admin/alibaba/settings', ['alibaba_default_profit_margin' => 25], $h)->status(), [200, 201]);
        $this->postJson('/api/admin/alibaba/settings', ['alibaba_default_profit_margin' => 0], $h)->assertSuccessful();
        // Bulk profit margin on products: negative/zero refused, guest refused.
        $p = $this->makeProduct(['cost_per_item' => 40, 'price' => 50]);
        $this->postJson('/api/admin/products/bulk-profit-margin',
            ['product_ids' => [$p->id], 'profit_margin' => -50])->assertStatus(401);
        foreach ([0, -10] as $margin) {
            $r = $this->postJson('/api/admin/products/bulk-profit-margin',
                ['product_ids' => [$p->id], 'profit_margin' => $margin], $h);
            $this->assertContains($r->status(), [200, 422]);
            $this->assertGreaterThanOrEqual(40, (float) DB::table('products')->where('id', $p->id)->value('price'),
                'price must never drop to/below cost via margin');
        }
        // Amazon per-product markup: negative markup that goes below cost refused or floored.
        $amz = $this->makeProduct(['cost_per_item' => 80, 'price' => 100]);
        DB::table('products')->where('id', $amz->id)->update(['is_amazon_product' => 1, 'amazon_asin' => 'B000TEST01']);
        foreach ([-50, -1000] as $markup) {
            $r = $this->postJson('/api/admin/settings/amazon-sync/product-markup',
                ['product_id' => $amz->id, 'markup_type' => 'fixed', 'markup_value' => $markup], $h);
            $this->assertContains($r->status(), [200, 422, 404]);
            $this->assertGreaterThanOrEqual(80, (float) DB::table('products')->where('id', $amz->id)->value('price'),
                'amazon markup must not price below cost');
        }
    }

    public function test_issue54_73_76_duplicate_description_placeholder_guards(): void
    {
        $existing = $this->makeProduct(['name' => 'Wireless Mouse Pro']);
        $this->assertNotNull(ProductDuplicateGuard::findPossibleDuplicate('wireless mouse pro!!'));
        $this->assertNotNull(ProductDuplicateGuard::findPossibleDuplicate('Wireless  Mouse   Pro'));
        $this->assertNull(ProductDuplicateGuard::findPossibleDuplicate('Completely Different Gadget'));
        $this->assertNull(ProductDuplicateGuard::findPossibleDuplicate(''));
        foreach (['AliExpress Product 12345', 'Alibaba Product #99', 'CJ Product', 'Walmart Item 42', 'Amazon Product', ''] as $name) {
            $this->assertTrue(ProductDuplicateGuard::isPlaceholderName($name), $name);
        }
        foreach (['Wireless Mouse Pro', 'AliExpress Style Mouse'] as $name) {
            $this->assertFalse(ProductDuplicateGuard::isPlaceholderName($name), $name);
        }
        // Description fallback: empty/short/script-only becomes safe useful text.
        foreach (['', 'Hi', '<script>alert(1)</script>', str_repeat('x', 10)] as $desc) {
            $out = ProductDescriptionFallback::ensure('Cool Gadget', $desc, ['USB-C', '<b>Fast</b>']);
            $this->assertGreaterThanOrEqual(30, strlen(strip_tags($out)));
            $this->assertStringNotContainsString('<script', $out);
        }
        $good = '<p>' . str_repeat('A genuinely detailed product description. ', 3) . '</p>';
        $this->assertSame($good, ProductDescriptionFallback::ensure('X', $good));
    }

    public function test_issue37_admin_product_publish_guards_and_mass_assignment(): void
    {
        $admin = $this->makeAdmin();
        $h = $this->bearer($this->adminToken($admin));
        $p = $this->makeProduct(['status' => 'draft', 'price' => 0]);
        // Publishing a zero-price product refused.
        $r = $this->putJson("/api/admin/products/{$p->id}", ['status' => 'published'], $h);
        $this->assertContains($r->status(), [200, 422]);
        $this->assertSame('draft', DB::table('products')->where('id', $p->id)->value('status'));
        // Invalid status refused.
        $r = $this->putJson("/api/admin/products/{$p->id}", ['status' => 'hacked', 'price' => 10], $h);
        $this->assertContains($r->status(), [200, 422]);
        $this->assertNotSame('hacked', DB::table('products')->where('id', $p->id)->value('status'));
        // Negative price refused.
        $r = $this->putJson("/api/admin/products/{$p->id}", ['price' => -5], $h);
        $this->assertContains($r->status(), [200, 422]);
        $this->assertGreaterThanOrEqual(0, (float) DB::table('products')->where('id', $p->id)->value('price'));
        // Guest/customer cannot update.
        $this->putJson("/api/admin/products/{$p->id}", ['price' => 1])->assertStatus(401);
        $user = $this->makeUser();
        $this->assertContains($this->putJson("/api/admin/products/{$p->id}", ['price' => 1],
            $this->bearer($this->userToken($user)))->status(), [401, 403]);
    }

    public function test_issue18_R5_quick_payment_never_completed_without_gateway(): void
    {
        // No Stripe secret in harness: store must not complete, verify must not succeed.
        foreach ([0, -5, 10000000, 'abc'] as $amount) {
            $this->assertContains($this->postJson('/api/quick-payments', ['name' => 'A', 'reason' => 'Test', 'amount' => $amount])->status(), [400, 422]);
        }
        $r = $this->postJson('/api/quick-payments', ['name' => 'A', 'reason' => 'Test', 'amount' => 25,
            'frontend_url' => 'https://evil.example/phish']);
        $this->assertContains($r->status(), [201, 422, 502]);
        $this->assertStringNotContainsString('evil.example', $r->getContent());
        $this->assertSame(0, DB::table('quick_payments')->where('status', 'completed')->count());
        // Pending payment with a known session id: verify must NOT report success.
        DB::table('quick_payments')->insert([
            'name' => 'Payer', 'email' => 'p@example.com', 'reason' => 'Invoice', 'amount' => 25,
            'currency' => 'USD', 'status' => 'pending', 'payment_method' => 'stripe',
            'transaction_id' => 'cs_test_pending123', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('quick_payments')->max('id');
        $r = $this->getJson('/api/quick-payments/verify-session?session_id=cs_test_pending123&payment_id=' . $id);
        $this->assertNotSame(true, $r->json('success'), 'pending session must not verify as success');
        $this->assertSame('pending', DB::table('quick_payments')->where('id', $id)->value('status'));
        // Wrong session / wrong token / idor invoice.
        $this->assertContains($this->getJson('/api/quick-payments/verify-session?session_id=cs_wrong&payment_id=' . $id)->status(), [400, 403, 404]);
        $this->assertContains($this->getJson("/api/quick-payments/invoice/{$id}")->status(), [400, 401, 403, 404]);
        $this->assertContains($this->getJson("/api/quick-payments/invoice/{$id}?token=" . str_repeat('a', 64))->status(), [400, 401, 403, 404]);
        // Completed payment invoice needs the real receipt token.
        DB::table('quick_payments')->where('id', $id)->update(['status' => 'completed']);
        $this->assertContains($this->getJson("/api/quick-payments/invoice/{$id}")->status(), [400, 401, 403, 404]);
        // Admin list guest/cashier refused, per_page bounded.
        $this->getJson('/api/admin/quick-payments')->assertStatus(401);
        $admin = $this->makeAdmin();
        $r = $this->getJson('/api/admin/quick-payments?per_page=100000', $this->bearer($this->adminToken($admin)));
        $r->assertOk();
        $perPage = $r->json('data.per_page') ?? $r->json('per_page');
        if ($perPage) $this->assertLessThanOrEqual(200, (int) $perPage);
    }

    public function test_stripe_tax_and_pi_update_bounds_R6_gateway(): void
    {
        // Tax endpoint bounds: negative/huge refused, no 500.
        foreach ([
            ['amount' => -100],
            ['amount' => 10000000000],
            ['amount' => 50, 'items' => array_fill(0, 500, ['price' => 10, 'quantity' => 1])],
            ['amount' => 50, 'items' => [['price' => -10, 'quantity' => -5]]],
        ] as $payload) {
            $r = $this->postJson('/api/payment/stripe/calculate-tax', $payload);
            $this->assertContains($r->status(), [200, 400, 422], json_encode($payload));
            $tax = $r->json('tax_amount') ?? $r->json('data.tax_amount') ?? $r->json('tax');
            if (is_numeric($tax)) $this->assertGreaterThanOrEqual(0, (float) $tax);
        }
        // PI update without a real PI / guest: never 200 with metadata overwrite.
        $user = $this->makeUser();
        $r = $this->postJson('/api/payment/stripe/update-payment-intent',
            ['payment_intent_id' => 'pi_fake123', 'data' => ['metadata' => ['order_id' => '999'], 'amount' => 1]],
            $this->bearer($this->userToken($user)));
        $this->assertNotSame(200, $r->status());
    }
}
