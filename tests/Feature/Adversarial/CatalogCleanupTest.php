<?php

namespace Tests\Feature\Adversarial;

use AliExpress\Services\AliExpressService;
use App\Models\Product;
use App\Services\InventorySyncService;
use App\Services\ProductDescriptionFallback;
use App\Models\SiteSetting;
use CjDropshipping\Services\CjDropshippingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Removed / duplicate / undescribed products, sync timing and ZSI cents. Fake data only. */
class CatalogCleanupTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Storage::fake('local');
        Http::preventStrayRequests();
        if (!Schema::hasTable('blog_posts')) {
            Schema::create('blog_posts', function ($t) {
                $t->id(); $t->string('title'); $t->text('content')->nullable(); $t->text('excerpt')->nullable();
                $t->string('meta_title')->nullable(); $t->string('meta_description')->nullable(); $t->timestamps();
            });
        }
    }

    private function log(int $productId, string $supplier, string $status, int $hoursAgo, ?string $error = null): void
    {
        DB::table('inventory_sync_logs')->insert([
            'product_id' => $productId, 'supplier' => $supplier, 'status' => $status, 'error_message' => $error,
            'created_at' => now()->subHours($hoursAgo), 'updated_at' => now(),
        ]);
    }

    private function missing(int $productId, array $hours, string $error = 'Timeout/Error: CJ Dropshipping API returned empty details for PID 1'): void
    {
        foreach ($hours as $h) {
            $this->log($productId, 'cjdropshipping', 'error', $h, $error);
        }
    }

    private function images(Product $p, array $names): void
    {
        foreach ($names as $n) {
            DB::table('product_images')->insert(['product_id' => $p->id, 'image_path' => "https://img.example.com/{$n}.jpg"]);
        }
    }

    public function test_repeated_missing_answers_need_enough_failures_time_and_a_working_supplier(): void
    {
        $sync = app(InventorySyncService::class);
        $p = $this->makeProduct();
        $other = $this->makeProduct();

        $this->missing($p->id, [100, 80, 60, 40]);
        $this->log($other->id, 'cjdropshipping', 'success', 50);
        $this->assertFalse($sync->hasRepeatedMissingAnswers($p, 'cjdropshipping'), 'four answers');
        $this->missing($p->id, [20]);
        $this->assertTrue($sync->hasRepeatedMissingAnswers($p, 'cjdropshipping'));

        $this->log($p->id, 'cjdropshipping', 'success', 10);
        $this->assertFalse($sync->hasRepeatedMissingAnswers($p, 'cjdropshipping'), 'synced since');

        $fast = $this->makeProduct();
        $this->missing($fast->id, [55, 54, 53, 52, 49]);
        $this->assertFalse($sync->hasRepeatedMissingAnswers($fast, 'cjdropshipping'), 'within a few hours');

        $timeouts = $this->makeProduct();
        $this->missing($timeouts->id, [100, 80, 60, 40, 20], 'Timeout/Error: cURL error 28: SSL connection timeout');
        $this->assertFalse($sync->hasRepeatedMissingAnswers($timeouts, 'cjdropshipping'), 'timeouts');

        DB::table('inventory_sync_logs')->where('status', 'success')->delete();
        $this->assertFalse($sync->hasRepeatedMissingAnswers($p, 'cjdropshipping'), 'whole supplier down');
    }

    public function test_cj_removed_message_reaches_the_sync_and_hides_the_product(): void
    {
        $cj = new class extends CjDropshippingService {
            public function __construct() {}
            public function getAccessToken(...$a): string { return 'test'; }
        };
        Http::fake(['*product/query*' => Http::response(['code' => 1602002, 'result' => false,
            'message' => 'Product has been removed from shelves, pid:2109691388335042562', 'data' => null])]);
        $this->assertNull($cj->getProductDetail('2109691388335042562', 1));
        $this->assertStringContainsString('removed from shelves', $cj->lastProductError);

        $this->app->instance(CjDropshippingService::class, $cj);
        $this->app->forgetInstance(InventorySyncService::class);
        $p = $this->makeProduct(['is_cj_product' => 1, 'cj_product_id' => '2109691388335042562']);
        $sync = app(InventorySyncService::class);
        $res = $sync->syncSingleCjProduct($p, $sync->getConfig());
        $this->assertTrue($res['supplier_removed'] ?? false);
        $this->assertSame('draft', $p->fresh()->status);
    }

    public function test_one_empty_answer_never_hides_a_product(): void
    {
        $ali = $this->createMock(AliExpressService::class);
        $ali->expects($this->once())->method('getProductDetail')
            ->willThrowException(new \Exception('No product details found in AliExpress response for ID: 1'));
        $this->app->instance(AliExpressService::class, $ali);
        $this->app->forgetInstance(InventorySyncService::class);
        $p = $this->makeProduct(['is_aliexpress_product' => 1, 'aliexpress_product_id' => '1']);
        $sync = app(InventorySyncService::class);
        $sync->syncSingleAliExpressProduct($p, $sync->getConfig());
        $this->assertSame('published', $p->fresh()->status);
        $this->assertSame(100, (int) $p->fresh()->stock_quantity);
    }

    public function test_cleanup_is_dry_by_default_and_can_be_undone(): void
    {
        $gone = $this->makeProduct();
        $this->missing($gone->id, [100, 80, 60, 40, 20]);
        $this->log($this->makeProduct()->id, 'cjdropshipping', 'success', 50);

        $size = json_encode([['name' => 'Size', 'values' => ['S', 'M']]]);
        $a = $this->makeProduct(['name' => 'Wool Hat', 'variant_options' => $size]);
        $copy = $this->makeProduct(['name' => 'Wool  hat', 'variant_options' => $size]);
        $sold = $this->makeProduct(['name' => 'Wool Hat', 'variant_options' => $size]);
        foreach ([$a, $copy, $sold] as $p) {
            $this->images($p, ['wool-hat-front-1', 'wool-hat-front-2']);
        }
        DB::table('order_items')->insert(['order_id' => 1, 'product_id' => $sold->id, 'quantity' => 1, 'price' => 5]);
        // Same name, only the size chart in common: a different model.
        $model = $this->makeProduct(['name' => 'Wool Hat', 'variant_options' => $size]);
        $this->images($model, ['wool-hat-front-1', 'other-model-aa', 'other-model-bb', 'other-model-cc']);
        // Same pictures but an option the kept one does not have.
        $extra = $this->makeProduct(['name' => 'Wool Hat', 'variant_options' => json_encode([['name' => 'Size', 'values' => ['XXL']]])]);
        $this->images($extra, ['wool-hat-front-1', 'wool-hat-front-2']);

        $pic = $this->makeProduct(['name' => 'Desk Lamp', 'description' => '<p><img src="https://img.example.com/lamp.jpg"></p>',
            'variant_options' => json_encode([['name' => 'Color', 'values' => ['Red', 'Blue']]])]);
        DB::table('blog_posts')->insert(['title' => 'Geyser Guide', 'excerpt' => 'How to choose.',
            'meta_title' => 'SEO Meta Title', 'meta_description' => 'SEO Meta Description']);
        $prices = DB::table('products')->pluck('price', 'id')->all();

        $this->artisan('catalog:cleanup')->assertSuccessful();
        $this->assertSame(0, DB::table('products')->where('status', '!=', 'published')->count());

        $this->artisan('catalog:cleanup', ['--apply' => true])->assertSuccessful();
        $this->assertSame('draft', $gone->fresh()->status);
        $this->assertSame('archived', $a->fresh()->status);
        $this->assertSame('archived', $copy->fresh()->status);
        foreach ([$sold, $model, $extra] as $p) {
            $this->assertSame('published', $p->fresh()->status);
        }
        $description = $pic->fresh()->description;
        $this->assertStringContainsString('Options to choose from: Color.', $description);
        $this->assertStringContainsString('lamp.jpg', $description);
        $this->assertGreaterThanOrEqual(30, ProductDescriptionFallback::textLength($description));
        $this->assertSame('Geyser Guide', DB::table('blog_posts')->value('meta_title'));
        $this->assertSame('How to choose.', DB::table('blog_posts')->value('meta_description'));
        $this->assertSame($prices, DB::table('products')->pluck('price', 'id')->all());

        $file = basename(Storage::disk('local')->files('catalog-cleanup')[0]);
        DB::table('products')->where('id', $copy->id)->update(['status' => 'published']); // changed by an admin since
        $this->artisan('catalog:cleanup', ['--undo' => $file])->assertSuccessful();
        $this->assertSame(0, DB::table('products')->where('status', '!=', 'published')->count());
        $this->assertSame(100, (int) $gone->fresh()->stock_quantity);
        $this->assertStringNotContainsString('Options to choose', $pic->fresh()->description);
    }

    public function test_same_named_products_get_different_names_and_keep_their_links(): void
    {
        $color = fn ($c) => json_encode([['name' => 'Color', 'values' => [$c]]]);
        $white = $this->makeProduct(['name' => 'Rocking Horse', 'variant_options' => $color('White')]);
        $brown = $this->makeProduct(['name' => 'Rocking Horse', 'variant_options' => $color('brown')]);
        $one = $this->makeProduct(['name' => 'Long Trousers']);
        $two = $this->makeProduct(['name' => 'Long Trousers']);
        $three = $this->makeProduct(['name' => 'long  trousers']);
        $this->makeProduct(['name' => 'Long Trousers - Style 2']);
        $slugs = DB::table('products')->pluck('slug', 'id')->all();

        $this->artisan('catalog:cleanup', ['--only' => 'names', '--apply' => true])->assertSuccessful();
        $this->assertSame('Rocking Horse', $white->fresh()->name);
        $this->assertSame('Rocking Horse - Brown', $brown->fresh()->name);
        $this->assertSame('Long Trousers', $one->fresh()->name);
        $this->assertSame('Long Trousers - Style 3', $two->fresh()->name);
        $names = DB::table('products')->pluck('name')->map(fn ($n) => \App\Services\ProductDuplicateGuard::normalizeName($n));
        $this->assertSame($names->count(), $names->unique()->count());
        $this->assertSame($slugs, DB::table('products')->pluck('slug', 'id')->all());
    }

    public function test_product_list_pages_have_the_right_total_order_and_no_repeats(): void
    {
        foreach (range(1, 7) as $i) {
            $this->makeProduct(['price' => $i * 10]);
        }
        $this->makeProduct(['price' => 1, 'status' => 'draft']);
        $seen = [];
        foreach ([1 => [10, 20, 30], 2 => [40, 50, 60], 3 => [70], 4 => []] as $page => $prices) {
            $data = $this->getJson("/api/ecommerce/products?sort=price_asc&limit=3&page={$page}")->assertOk()->json('data');
            $this->assertSame(7, $data['total']);
            $this->assertSame(3, $data['last_page']);
            $this->assertEquals($prices, array_map(fn ($p) => (float) $p['price'], $data['data']));
            $seen = array_merge($seen, array_column($data['data'], 'id'));
        }
        $this->assertCount(7, array_unique($seen));
    }

    public function test_sync_commands_measure_the_time_since_the_last_sync_forwards(): void
    {
        $this->assertLessThan(0, now()->diffInHours(now()->subHours(30)), 'Carbon 3 is signed');
        foreach (['app/Console/Commands/SyncInventoryCommand.php', 'walmart/Commands/SyncWalmartInventoryCommand.php'] as $f) {
            $this->assertStringNotContainsString('now()->diffInHours(', file_get_contents(base_path($f)));
        }
    }

    public function test_zsi_refuses_a_total_with_cents_instead_of_rounding(): void
    {
        SiteSetting::setValue('zsi_pay_enabled', '1', 'payments');
        SiteSetting::setValue('zsi_pay_api_secret', 'test', 'payments');
        SiteSetting::setValue('zsi_pay_api_key', 'test', 'payments');
        Http::fake(['*' => Http::response([], 500)]);
        $order = $this->makeOrder(['total' => 18.49, 'payment_status' => 'pending', 'payment_method' => 'zsi_pay']);
        $res = $this->postJson('/api/payment/zsipay/checkout', ['order_id' => $order->id, 'order_number' => $order->order_number]);
        $res->assertStatus(422);
        $this->assertStringContainsString('whole-dollar', $res->json('message') ?? json_encode($res->json()));
        Http::assertNothingSent();
    }
}
