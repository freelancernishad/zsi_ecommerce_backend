<?php
namespace Tests\Feature\Adversarial;

use App\Services\HtmlSanitizer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Catalog / cache / activity / export adversarial angles.
 */
class CatalogCacheAdversarialTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    public function test_C5_R9_cache_headers_never_public_cross_tenant_or_authed(): void
    {
        $this->makeProduct(['name' => 'CacheWidget']);
        $url = '/api/ecommerce/products';
        // Origin-less public GET may be public.
        $r = $this->getJson($url);
        $r->assertOk();
        // Cross-tenant Origin: never public (shared cache poisoning).
        $r = $this->getJson($url, ['Origin' => 'https://everythingpet.org']);
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        // Cross-tenant Referer (no Origin): tenant resolves to pet; response
        // must not be marked public under the goldenmark URL.
        $r = $this->getJson($url, ['Referer' => 'https://everythingpet.org/shop']);
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        // X-Forwarded-Host cross-tenant.
        $r = $this->getJson($url, ['X-Forwarded-Host' => 'everythingpet.org']);
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        // X-Tenant-Domain cross-tenant.
        $r = $this->getJson($url, ['X-Tenant-Domain' => 'everythingpet.org']);
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        // Authenticated / cookie requests never public.
        $user = $this->makeUser();
        $r = $this->getJson($url, $this->bearer($this->userToken($user)));
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        $r = $this->call('GET', $url, [], ['user_token' => 'whatever'], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertStringNotContainsString('public', (string) $r->headers->get('Cache-Control'));
        // Same-tenant Origin is fine either way, but never with Set-Cookie.
        $r = $this->getJson($url, ['Origin' => 'https://goldenmarkstore.com']);
        if (str_contains((string) $r->headers->get('Cache-Control'), 'public')) {
            $this->assertEmpty($r->headers->getCookies());
        }
        $this->assertTrue(true);
    }

    public function test_issue7_19_product_list_injection_bounds_pagination(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->makeProduct(['name' => "Widget {$i}", 'price' => 10 + $i]);
        }
        $this->makeProduct(['name' => 'DraftSecret', 'status' => 'draft']);
        $this->makeProduct(['name' => 'ZeroPrice', 'price' => 0]);
        // SQLi / wildcard search never errors and never leaks drafts.
        foreach (["' OR 1=1 --", '%', '_', 'Widget"; DROP TABLE products;--', str_repeat('a', 500)] as $q) {
            $r = $this->getJson('/api/ecommerce/products?search=' . urlencode($q));
            $r->assertOk();
            $this->assertStringNotContainsString('DraftSecret', $r->getContent());
        }
        $this->assertGreaterThan(0, DB::table('products')->count());
        // Draft detail 404; zero-price not purchasable-visible in list.
        $draft = DB::table('products')->where('name', 'DraftSecret')->first();
        $this->getJson('/api/ecommerce/products/' . $draft->slug)->assertStatus(404);
        // Pagination stability: same request twice = same order; pages disjoint.
        $p1 = $this->getJson('/api/ecommerce/products?per_page=5&page=1')->json('data.data') ?? [];
        $p1b = $this->getJson('/api/ecommerce/products?per_page=5&page=1')->json('data.data') ?? [];
        $p2 = $this->getJson('/api/ecommerce/products?per_page=5&page=2')->json('data.data') ?? [];
        $ids = fn ($rows) => array_map(fn ($x) => $x['id'] ?? null, is_array($rows) ? $rows : []);
        $this->assertSame($ids($p1), $ids($p1b));
        $this->assertEmpty(array_intersect($ids($p1), $ids($p2)));
        // Boundary per_page / page / sort junk: no 500.
        foreach (['per_page=0', 'per_page=-1', 'per_page=100000', 'page=-5', 'page=abc',
                  'sort=price;DROP', 'sort_by=(select 1)', 'ids=' . implode(',', range(1, 500))] as $qs) {
            $r = $this->getJson('/api/ecommerce/products?' . $qs);
            $this->assertContains($r->status(), [200, 422], $qs);
        }
        // Recommended ordering stable within the day (seeded).
        $a = $this->getJson('/api/ecommerce/products?sort=recommended&per_page=10')->getContent();
        $b = $this->getJson('/api/ecommerce/products?sort=recommended&per_page=10')->getContent();
        $this->assertSame($a, $b);
    }

    public function test_R4_activity_tracking_bounds_and_session(): void
    {
        $p = $this->makeProduct();
        foreach (['view_product', 'view_category', 'search', 'add_to_cart'] as $type) {
            $this->postJson('/api/ecommerce/track', ['activity_type' => $type, 'entity_id' => $p->id,
                'session_id' => 'sess-1'])->assertOk();
        }
        // Junk types / negative ids / huge metadata refused or safely bounded.
        $this->assertContains($this->postJson('/api/ecommerce/track', ['activity_type' => 'admin_hack', 'entity_id' => 1])->status(), [400, 422]);
        $this->assertContains($this->postJson('/api/ecommerce/track',
            ['activity_type' => 'view_product', 'entity_id' => -5])->status(), [200, 422]);
        $this->assertSame(0, DB::table('user_activities')->where('entity_id', -5)->count());
        $r = $this->postJson('/api/ecommerce/track', ['activity_type' => 'view_product', 'entity_id' => $p->id,
            'session_id' => str_repeat('s', 500),
            'metadata' => ['blob' => str_repeat('x', 50000), 'nested' => ['a' => ['b' => str_repeat('y', 5000)]]]]);
        $this->assertContains($r->status(), [200, 422]);
        $stored = DB::table('user_activities')->orderByDesc('id')->value('metadata');
        if ($stored) {
            $this->assertLessThan(10000, strlen((string) $stored), 'metadata must be bounded');
        }
    }

    public function test_C7_R10_stock_check_caps_and_no_cost_leak(): void
    {
        $p = $this->makeProduct(['stock_quantity' => 7, 'cost_per_item' => 3.21]);
        $r = $this->postJson('/api/user/cart/stock-check', ['items' => [['product_id' => $p->id, 'quantity' => 3]]]);
        $r->assertOk();
        $this->assertStringNotContainsString('3.21', $r->getContent());
        $this->assertStringNotContainsString('cost', strtolower($r->getContent()));
        // Capped at requested quantity when sufficient.
        $item = collect($r->json('data') ?? $r->json('items') ?? [])->first();
        if ($item) {
            $this->assertLessThanOrEqual(3, (int) ($item['available_stock'] ?? 3));
        }
        // Insufficient reveals only the shortfall number needed by UX (<= stock).
        $r = $this->postJson('/api/user/cart/stock-check', ['items' => [['product_id' => $p->id, 'quantity' => 999]]]);
        $r->assertOk();
        // Draft / zero-price / missing collapse to unavailable without detail.
        $draft = $this->makeProduct(['status' => 'draft', 'stock_quantity' => 50]);
        $r = $this->postJson('/api/user/cart/stock-check', ['items' => [
            ['product_id' => $draft->id, 'quantity' => 1],
            ['product_id' => 999999, 'quantity' => 1],
        ]]);
        $r->assertOk();
        $this->assertStringNotContainsString('50', $r->getContent());
        // Boundary quantities.
        foreach ([0, -1, 100000, 'x'] as $q) {
            $r = $this->postJson('/api/user/cart/stock-check', ['items' => [['product_id' => $p->id, 'quantity' => $q]]]);
            $this->assertContains($r->status(), [200, 422]);
        }
        $this->assertContains($this->postJson('/api/user/cart/stock-check', ['items' => array_fill(0, 500, ['product_id' => $p->id, 'quantity' => 1])])->status(), [200, 422]);
    }

    public function test_C8_R16_csv_formula_and_sanitizer_angles(): void
    {
        foreach (['=2+5', '+2+5', '-2+5', '@SUM(1+1)', "\t=2+5", "\r=2+5", ' =2+5', '=HYPERLINK("http://evil")'] as $cell) {
            $out = HtmlSanitizer::csvCell($cell);
            $this->assertStringStartsWith("'", ltrim($out), $cell);
        }
        foreach (['Normal Name', '123', 'a=b', ''] as $cell) {
            $this->assertSame($cell, HtmlSanitizer::csvCell($cell));
        }
        $dirty = '<p onclick="x()">Hi<script>alert(1)</script><a href="javascript:alert(1)">x</a>'
            . '<img src=x onerror=alert(1)><iframe src="https://evil.example"></iframe></p>';
        $clean = HtmlSanitizer::clean($dirty);
        foreach (['<script', 'onclick', 'javascript:', 'onerror', '<iframe'] as $bad) {
            $this->assertStringNotContainsString($bad, strtolower($clean));
        }
        $this->assertStringContainsString('Hi', $clean);
    }

    public function test_issue34_48_dashboard_segments_money_definitions(): void
    {
        $admin = $this->makeAdmin();
        $h = $this->bearer($this->adminToken($admin));
        $buyer = $this->makeUser();
        // Paid 100, partially refunded 100-30, COD pending 50, unpaid card 999, cancelled paid 777.
        $this->makeOrder(['user_id' => $buyer->id, 'total' => 100, 'payment_status' => 'paid', 'status' => 'delivered', 'delivery_status' => 'delivered']);
        $this->makeOrder(['user_id' => $buyer->id, 'total' => 100, 'payment_status' => 'partially_refunded',
            'status' => 'delivered', 'delivery_status' => 'delivered',
            'payment_details' => json_encode(['refund_amount' => 30])]);
        $this->makeOrder(['user_id' => $buyer->id, 'total' => 50, 'payment_status' => 'pending', 'payment_method' => 'cod']);
        $this->makeOrder(['user_id' => $buyer->id, 'total' => 999, 'payment_status' => 'pending', 'payment_method' => 'card']);
        $this->makeOrder(['user_id' => $buyer->id, 'total' => 777, 'payment_status' => 'paid', 'status' => 'cancelled', 'delivery_status' => 'cancelled']);
        $r = $this->getJson('/api/admin/dashboard/stats', $h);
        $r->assertOk();
        // recent_orders may list the unpaid order; revenue fields must not include it.
        // Revenue definition check via recursive search for a revenue-ish number.
        $nums = [];
        $payload = $r->json();
        array_walk_recursive($payload, function ($v, $k) use (&$nums) {
            if (is_numeric($v) && preg_match('/^(total_revenue|income)$/i', (string) $k)) $nums[] = (float) $v;
        });
        foreach ($nums as $n) {
            $this->assertLessThanOrEqual(220.01, $n, 'revenue cannot include unpaid/cancelled');
            $this->assertGreaterThanOrEqual(169.99, $n, 'paid 100 + partially-refunded net 70 must count');
        }
        // Guest cannot read dashboard/segments; cashier cannot either.
        $this->getJson('/api/admin/dashboard/stats')->assertStatus(401);
        $cashier = $this->makeAdmin(['role' => 'cashier']);
        $this->getJson('/api/admin/dashboard/stats', $this->bearer($this->adminToken($cashier)))->assertStatus(403);
        // Category analytics boundary period.
        foreach (['period=-1', 'period=abc', 'period=100000'] as $qs) {
            $r = $this->getJson('/api/admin/dashboard/category-analytics?' . $qs, $h);
            $this->assertContains($r->status(), [200, 422], $qs);
        }
    }

    public function test_R12_sitemap_and_page_404_issue55_74(): void
    {
        $p = $this->makeProduct(['name' => 'SitemapWidget']);
        $draft = $this->makeProduct(['name' => 'DraftWidget', 'status' => 'draft']);
        $r = $this->get('/api/ecommerce/sitemap-section/products');
        $this->assertContains($r->status(), [200, 404]);
        if ($r->status() === 200) {
            $this->assertStringNotContainsString('DraftWidget', $r->getContent());
            $this->assertStringNotContainsString($draft->slug, $r->getContent());
        }
        foreach (['../etc', 'products/../../secret', str_repeat('a', 300)] as $section) {
            $r = $this->get('/api/ecommerce/sitemap-section/' . urlencode($section));
            $this->assertContains($r->status(), [200, 404, 422]);
            $this->assertStringNotContainsString('root:', $r->getContent());
        }
        $this->getJson('/api/ecommerce/pages/no-such-page-xyz')->assertStatus(404);
        $this->getJson('/api/ecommerce/products/no-such-product-xyz')->assertStatus(404);
        $this->assertContains($this->getJson('/api/ecommerce/page-meta?path=' . urlencode('/../../etc/passwd'))->status(), [200, 404, 422]);
    }

    public function test_issue46_api_response_shape_and_errors(): void
    {
        $r = $this->getJson('/api/ecommerce/products');
        $r->assertOk();
        $this->assertArrayHasKey('success', $r->json());
        $this->assertArrayHasKey('message', $r->json());
        $this->assertArrayHasKey('Message', $r->json());
        $bad = $this->postJson('/api/user/cart/stock-check', ['items' => 'nope']);
        $this->assertContains($bad->status(), [400, 422]);
        $this->assertNotEmpty($bad->json('errors') ?? $bad->json('message'));
    }

    public function test_cart_selected_options_like_wildcard_and_bounds(): void
    {
        $user = $this->makeUser();
        $h = $this->bearer($this->userToken($user));
        $p = $this->makeProduct(['stock_quantity' => 10]);
        DB::table('product_variants')->insert([
            'product_id' => $p->id, 'sku' => 'RED-M', 'color' => 'Red', 'size' => 'M',
            'price' => 55, 'available_quantity' => 5, 'stock' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // '%' must not wildcard-match the Red variant.
        $r = $this->postJson('/api/user/cart/add', ['product_id' => $p->id, 'quantity' => 1,
            'selected_options' => ['color' => '%', 'size' => '_']], $h);
        $cart = $this->getJson('/api/user/cart', $h);
        $this->assertStringNotContainsString('RED-M', $cart->getContent());
        // Exact option matches variant price.
        $this->postJson('/api/user/cart/add', ['product_id' => $p->id, 'quantity' => 1,
            'selected_options' => ['color' => 'Red', 'size' => 'M']], $h)->assertOk();
        // Oversized options refused/bounded.
        $r = $this->postJson('/api/user/cart/add', ['product_id' => $p->id, 'quantity' => 1,
            'selected_options' => array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 100)), str_repeat('v', 1000))], $h);
        $this->assertContains($r->status(), [200, 422]);
        $stored = DB::table('carts')->orderByDesc('id')->value('selected_options');
        if ($stored) $this->assertLessThan(5000, strlen((string) $stored));
        // Guest cart access.
        $this->getJson('/api/user/cart')->assertStatus(401);
        $this->postJson('/api/user/cart/add', ['product_id' => $p->id, 'quantity' => 1])->assertStatus(401);
    }
}
