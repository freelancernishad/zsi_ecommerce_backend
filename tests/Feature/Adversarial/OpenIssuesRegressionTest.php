<?php

namespace Tests\Feature\Adversarial;

use AliExpress\Services\AliExpressService;
use App\Models\SiteSetting;
use App\Services\InventorySyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Regression tests for the issues left open on 23 Dec 2026. Fake data only. */
class OpenIssuesRegressionTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    public function test_removed_supplier_products_do_not_block_the_sync_queue(): void
    {
        $settings = ['rate_limit_delay_ms' => '0', 'batch_limit' => '3', 'retry_attempts' => '1'];
        foreach ($settings as $key => $value) {
            SiteSetting::setValue($key, $value, 'inventory_sync');
        }
        foreach (['DEAD' => 30, 'LIVE' => 5] as $type => $days) {
            foreach ([1, 2, 3] as $i) {
                $this->makeProduct([
                    'name' => "{$type} {$i}", 'slug' => strtolower("{$type}-{$i}"),
                    'is_aliexpress_product' => 1, 'aliexpress_product_id' => "{$type}{$i}",
                    'aliexpress_synced_at' => now()->subDays($days),
                ]);
            }
        }
        $calls = [];
        $this->mock(AliExpressService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('getProductDetail')->andReturnUsing(function ($id) use (&$calls) {
                $calls[] = $id;
                if (str_starts_with($id, 'DEAD')) {
                    throw new \Exception("AliExpress product not found (removed): {$id}", 404);
                }
                return ['productId' => $id, 'title' => 'Live', 'costPrice' => 5, 'stock' => 9, 'variants' => []];
            });
        });

        $service = app(InventorySyncService::class);
        $service->syncAll('aliexpress');
        $this->assertSame(['DEAD1', 'DEAD2', 'DEAD3'], $calls);

        $calls = [];
        $service->syncAll('aliexpress');
        $this->assertSame(['LIVE1', 'LIVE2', 'LIVE3'], $calls);

        // Removed products still get another turn later, in case they come back.
        $this->travel(1)->hours();
        $calls = [];
        $service->syncAll('aliexpress');
        $this->assertSame(['DEAD1', 'DEAD2', 'DEAD3'], $calls);
    }

    public function test_only_server_side_calls_are_publicly_cacheable(): void
    {
        $this->makeProduct(['name' => 'CacheWidget']);
        $url = '/api/ecommerce/products?tenant=goldenmarkstore.com';

        $this->assertStringNotContainsString('public', (string) $this->getJson($url)->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', (string) $this->getJson($url . '&ssr=1')->headers->get('Cache-Control'));
    }

    public function test_rate_limits_are_per_route_and_per_real_visitor(): void
    {
        $user = $this->makeUser();
        for ($i = 0; $i < 16; $i++) {
            $last = $this->postJson('/api/auth/user/refresh');
        }
        $last->assertStatus(429);

        // Another route still has its own full limit.
        $login = $this->postJson('/api/auth/user/login', ['email' => $user->email, 'password' => 'wrong-password']);
        $this->assertNotSame(429, $login->status());

        // Two shoppers behind the same Cloudflare address do not share a limit.
        $remaining = fn (string $client, string $socket) => $this
            ->withServerVariables(['REMOTE_ADDR' => $socket])
            ->postJson('/api/auth/user/refresh', [], ['X-Forwarded-For' => $client])
            ->headers->get('X-RateLimit-Remaining');
        $this->assertSame('14', $remaining('203.0.113.1', '172.64.0.5'));
        $this->assertSame('14', $remaining('203.0.113.2', '172.64.0.5'));

        // A visitor who is not behind Cloudflare cannot fake the header.
        $this->assertSame('14', $remaining('203.0.113.3', '198.51.100.9'));
        $this->assertSame('13', $remaining('203.0.113.4', '198.51.100.9'));
    }

    public function test_every_email_template_used_in_code_exists(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Common/SupportAndConnect/ContactMessageController.php'));
        preg_match_all("/'(emails\.[A-Za-z._]+)'/", $controller, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach (array_unique($matches[1]) as $view) {
            // Exact spelling on disk: Linux servers are case-sensitive, Windows is not.
            $folder = resource_path('views');
            foreach (explode('.', $view) as $i => $part) {
                $names = array_map(fn ($n) => str_replace('.blade.php', '', $n), scandir($folder));
                $this->assertContains($part, $names, $view);
                $folder .= '/' . $part;
            }
        }
    }

    public function test_changing_the_password_keeps_this_browser_signed_in(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['password' => \Illuminate\Support\Facades\Hash::make('Old-pass-123')])->save();
        $old = $this->userToken($user);
        $this->travel(5)->seconds();

        $response = $this->postJson('/api/auth/user/change-password', [
            'current_password' => 'Old-pass-123',
            'new_password' => 'New-pass-123',
            'new_password_confirmation' => 'New-pass-123',
        ], $this->bearer($old))->assertOk();
        $new = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'user_token' && $c->getValue())?->getValue();
        $this->assertNotEmpty($new);

        app('auth')->forgetGuards();
        $this->getJson('/api/auth/user/me', $this->bearer($new))->assertOk();
        app('auth')->forgetGuards();
        $this->getJson('/api/auth/user/me', $this->bearer($old))->assertStatus(401);
    }

    public function test_password_otp_answers_do_not_reveal_accounts(): void
    {
        Mail::fake();
        $user = $this->makeUser();
        $this->postJson('/api/user/password/otp/send', ['email' => $user->email])->assertOk();

        for ($i = 1; $i <= 6; $i++) {
            $known = $this->postJson('/api/user/password/otp/verify', ['email' => $user->email, 'otp' => '000000']);
            $unknown = $this->postJson('/api/user/password/otp/verify', ['email' => 'nobody@example.com', 'otp' => '000000']);
            $this->assertSame($unknown->status(), $known->status());
            $this->assertSame($unknown->getContent(), $known->getContent());
        }
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('otp'));
    }

    public function test_returns_list_shows_the_refund_after_coupon(): void
    {
        $admin = $this->makeAdmin(['role' => 'super_admin']);
        $user = $this->makeUser();
        $product = $this->makeProduct(['price' => 50]);
        $order = $this->makeOrder([
            'user_id' => $user->id, 'subtotal' => 100, 'discount' => 50, 'tax' => 5, 'total' => 55,
            'payment_status' => 'paid', 'status' => 'delivered', 'delivery_status' => 'delivered',
        ]);
        $itemId = DB::table('order_items')->insertGetId([
            'order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 50,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_returns')->insert([
            'order_id' => $order->id, 'order_item_id' => $itemId, 'user_id' => $user->id,
            'reason' => 'Damaged', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->getJson('/api/admin/returns?status=approved', $this->bearer($this->adminToken($admin)))->assertOk();

        // 50 - 25 coupon share + 2.50 tax share.
        $this->assertEqualsWithDelta(27.5, $response->json('data.data.0.refund_amount'), 0.001);
        $this->assertArrayNotHasKey('payment_details', $response->json('data.data.0.order'));
    }
}
