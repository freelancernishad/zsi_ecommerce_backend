<?php

namespace Tests\Feature\Adversarial;

use App\Models\PageSeoMeta;
use App\Support\SafeRemoteImage;
use App\Services\OrderRefundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Regression tests for the high and medium findings of the 24 Dec 2026 security audit. */
class SecurityFixesTest extends TestCase
{
    use AdversarialHarness;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
    }

    /** Fetcher whose DNS answers come from a table, so no test needs the internet. */
    private function fetcher(array $dns): SafeRemoteImage
    {
        return new class($dns) extends SafeRemoteImage {
            public function __construct(private array $dns) {}
            protected function resolve(string $host): array
            {
                return $this->dns[$host] ?? parent::resolve($host);
            }
        };
    }

    public static function blockedUrls(): array
    {
        return array_map(fn ($u) => [$u], [
            'http://127.0.0.1/a.png', 'http://localhost/a.png', 'http://10.0.0.5/a.png', 'http://192.168.1.1/a.png',
            'http://172.16.0.1/a.png', 'http://169.254.169.254/latest/meta-data/', 'http://100.64.0.1/a.png',
            'http://0.0.0.0/a.png', 'http://[::1]/a.png', 'http://127.1/a.png', 'http://2130706433/a.png',
            'http://0x7f.0.0.1/a.png', 'http://0177.0.0.1/a.png', 'http://internal.example/a.png',
            'http://mixed.example/a.png', 'http://images.example:8000/a.png', 'http://user:pw@images.example/a.png',
            'http://images.example\\@127.0.0.1/a.png', 'http://localhost./a.png', 'ftp://images.example/a.png', 'file:///etc/passwd',
        ]);
    }

    #[DataProvider('blockedUrls')]
    public function test_image_search_never_contacts_internal_addresses(string $url): void
    {
        Http::fake();
        $fetcher = $this->fetcher(['images.example' => ['93.184.215.14'], 'internal.example' => ['10.1.2.3'],
            'mixed.example' => ['93.184.215.14', '127.0.0.1']]);

        $this->assertNull($fetcher->fetch($url));
        Http::assertNothingSent();
    }

    public function test_redirects_are_checked_again_and_real_images_still_work(): void
    {
        Http::fake([
            'images.example/ok.png' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'text/plain']),
            'images.example/moved' => Http::response('', 302, ['Location' => '/ok.png']),
            'images.example/evil' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            'images.example/page' => Http::response('<html>secret</html>', 200, ['Content-Type' => 'image/png']),
            '*' => Http::response(base64_decode(self::PNG)),
        ]);
        $fetcher = $this->fetcher(['images.example' => ['93.184.215.14']]);

        $this->assertSame('image/png', $fetcher->fetch('https://images.example/ok.png')['mime']);
        $this->assertNotNull($fetcher->fetch('https://images.example/moved'));
        $this->assertNull($fetcher->fetch('https://images.example/evil'));
        $this->assertNull($fetcher->fetch('https://images.example/page'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254'));
    }

    public function test_image_search_endpoint_refuses_an_internal_url(): void
    {
        Http::fake();
        $this->postJson('/api/ecommerce/products/image-search', ['image_url' => 'http://127.0.0.1/a.png'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_page_discovery_is_limited_and_refuses_odd_paths(): void
    {
        if (!Schema::hasTable('page_seo_metas')) {
            (require database_path('migrations/2026_12_07_000001_create_page_seo_metas_table.php'))->up();
        }
        // The storefront's own list of pages.
        Http::fake(['*/api/internal/seo-routes' => Http::response(['routes' => [['path' => '/new-page'], ['path' => '/one-too-many']]])]);
        $discover = fn (string $path) => $this->postJson('/api/ecommerce/page-meta/discover', ['path' => $path]);

        $discover('/new-page')->assertOk()->assertJsonPath('data.registered', true);
        $discover('/invented-page')->assertOk()->assertJsonPath('data.registered', false);
        $this->assertFalse(PageSeoMeta::where('path', '/invented-page')->exists());
        $discover('/<script>')->assertStatus(422);

        $now = now();
        PageSeoMeta::insert(array_map(fn ($i) => ['path' => "/fill-{$i}", 'name' => 'x',
            'source_type' => 'auto_discovered', 'created_at' => $now, 'updated_at' => $now], range(1, 499)));
        $discover('/one-too-many')->assertOk()->assertJsonPath('data.registered', false);

        for ($i = 0; $i < 56; $i++) {
            $discover('/new-page');
        }
        $discover('/new-page')->assertStatus(429);
    }

    public function test_refund_done_by_hand_leaves_the_list_and_is_not_flagged_again(): void
    {
        $product = $this->makeProduct();
        $order = $this->makeOrder(['status' => 'cancelled', 'delivery_status' => 'cancelled', 'payment_status' => 'paid', 'total' => 20,
            'payment_details' => json_encode(['refund_amount' => 20, 'refund_needed' => ['cancel-1' =>
                ['amount' => 20, 'currency' => 'USD', 'transaction_id' => 'tx_1', 'reason' => 'order_cancelled']]])], [['product_id' => $product->id]]);
        $auth = $this->bearer($this->adminToken($admin = $this->makeAdmin()));

        $this->postJson("/api/admin/orders/{$order->id}/refund-done")->assertStatus(401);
        $this->postJson("/api/admin/orders/{$order->id}/refund-done", [], $auth)->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('refunded', $fresh->payment_status);
        $this->assertArrayNotHasKey('refund_needed', $fresh->payment_details);
        $this->assertSame([$admin->id, 'tx_1'], [$fresh->payment_details['refund_done'][0]['done_by_admin_id'], $fresh->payment_details['refund_done'][0]['transaction_id']]);
        $this->assertSame(20, (int) $fresh->payment_details['refund_amount']);
        $this->assertTrue(OrderRefundService::isSettled($fresh->payment_details, 'tx_1'));
        $this->assertFalse(OrderRefundService::isSettled($fresh->payment_details, 'tx_2'));
        $this->assertSame(1, DB::table('order_status_histories')->where('order_id', $order->id)->count());

        $this->postJson("/api/admin/orders/{$order->id}/refund-done", [], $auth)->assertStatus(422);
        $list = $this->getJson('/api/admin/orders?status=refund_needed', $auth)->assertOk();
        $this->assertStringNotContainsString($order->order_number, $list->getContent());
    }

    public function test_money_for_a_cancelled_unpaid_order_does_not_change_the_payment_status(): void
    {
        $order = $this->makeOrder(['status' => 'cancelled', 'payment_status' => 'pending', 'payment_details' => json_encode(['refund_needed' =>
            ['amount' => 20, 'transaction_id' => 'pi_1', 'reason' => 'payment_received_for_cancelled_order']])], [['product_id' => $this->makeProduct()->id]]);

        $this->assertTrue(OrderRefundService::settleManualRefund($order->fresh(), 1));
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_media_details_are_only_for_the_owner_and_admins(): void
    {
        foreach (glob(database_path('migrations/*media*')) as $file) {
            (require $file)->up();
        }
        $owner = $this->makeUser();
        $id = DB::table('media_files')->insertGetId(['name' => 'private', 'original_url' => 'https://images.example/a.png', 'uploaded_by_user_id' => $owner->id]);
        $url = "/api/user/media/{$id}";
        $adminUrl = "/api/admin/media/{$id}";

        $this->getJson("/api/media/{$id}")->assertStatus(404)->assertDontSee($owner->email);
        $this->getJson($url)->assertStatus(401)->assertDontSee($owner->email);
        $this->getJson($url, $this->bearer($this->userToken($this->makeUser())))->assertStatus(404);
        $this->getJson($url, $this->bearer($this->userToken($owner)))->assertOk();
        $this->getJson($adminUrl, $this->bearer($this->userToken($owner)))->assertStatus(401);
        $this->getJson($adminUrl, $this->bearer($this->adminToken($this->makeAdmin())))->assertOk();
    }

    public function test_opening_a_link_no_longer_changes_the_server(): void
    {
        $this->get('/run-migrate')->assertStatus(404);
        $this->get('/clear-cache')->assertStatus(404);
        $this->postJson('/api/admin/clear-cache')->assertStatus(401);
    }
}
