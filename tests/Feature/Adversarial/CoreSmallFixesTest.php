<?php
namespace Tests\Feature\Adversarial;

use App\Mail\OrderConfirmationMail;
use App\Mail\OrderShippedMail;
use App\Models\SiteSetting;
use App\Services\Gateways\StripeService;
use App\Services\OrderStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Smaller findings of the audit of 2026-12-25 in the shop part of the API. */
class CoreSmallFixesTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Cache::flush();
        Cache::store('file')->flush();
        Schema::table('categories', function (Blueprint $t) {
            $t->string('status')->default('active');
            $t->text('description')->nullable();
            $t->boolean('show_on_home')->default(false);
            $t->integer('home_order')->default(0);
        });
        Schema::table('brands', function (Blueprint $t) {
            $t->string('status')->default('active');
            $t->boolean('show_on_home')->default(false);
            $t->integer('home_order')->default(0);
            $t->string('logo')->nullable();
        });
    }

    /** 145: the public part of the home page is built once for everybody, not once per visitor number. */
    public function test_a_new_visitor_number_does_not_build_the_home_page_again(): void
    {
        // Own cache: the one on disk is shared with other test runs at the same moment.
        config(['cache.stores.file' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('file');
        $this->makeProduct();
        $this->getJson('/api/home?session_id=visitor-1')->assertOk();

        DB::enableQueryLog();
        $answer = $this->getJson('/api/home?session_id=visitor-2')->assertOk();
        $home = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'home_') || str_contains($q['query'], 'brands'));
        DB::disableQueryLog();

        $this->assertCount(0, $home, 'the public part was read from the database again');
        $this->assertCount(1, $answer->json('data.products.recommended_for_you'));
        $this->getJson('/api/home?session_id[]=x')->assertOk();
        $this->getJson('/api/home?session_id=' . str_repeat('x', 5000))->assertOk();
    }

    public function test_a_changed_setting_is_on_the_home_page_at_once(): void
    {
        $title = fn () => $this->getJson('/api/home?session_id=visitor-1')->assertOk()->json('data.sections.hero.slides.0.title');
        $title();
        SiteSetting::updateOrCreate(['key' => 'home_hero'], ['value' => ['slides' => [['title' => 'New banner', 'image' => '/a.webp']]], 'type' => 'json', 'group' => 'home']);
        $this->assertSame('New banner', $title());
    }

    /** 141: the AI writer knows the banner of the store, and its key is not part of the address. */
    public function test_the_ai_writer_reads_the_banner_and_hides_its_key(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '<p>Hello</p>']]]]]])]);
        SiteSetting::updateOrCreate(['key' => 'gemini_api_key'], ['value' => 'test-gemini-key', 'type' => 'text', 'group' => 'ai']);
        DB::table('categories')->insert(['name' => 'Garden Tools', 'slug' => 'garden-tools', 'status' => 'active']);
        $auth = $this->bearer($this->adminToken($this->makeAdmin()));

        foreach ([
            ['slides' => [['title' => 'Spring Sale', 'image' => 'a.webp']]],
            ['title' => 'Spring Sale', 'subtitle' => 'Old banner', 'discount' => '20%'],
            ['slides' => []],
        ] as $hero) {
            SiteSetting::updateOrCreate(['key' => 'home_hero'], ['value' => $hero, 'type' => 'json', 'group' => 'home']);
            $this->postJson('/api/admin/ai/generate-content', ['title' => 'About us', 'type' => 'page'], $auth)->assertOk();
        }

        $sent = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(3, $sent);
        foreach ($sent as $request) {
            $this->assertStringNotContainsString('test-gemini-key', $request->url());
            $this->assertSame(['test-gemini-key'], $request->header('x-goog-api-key'));
            $this->assertStringContainsString('Garden Tools', $request->body());
        }
        $this->assertStringContainsString('CURRENT CAMPAIGN: Spring Sale', $sent[0]->body());
        $this->assertStringContainsString('Spring Sale - Old banner (20% OFF)', $sent[1]->body());
        $this->assertStringNotContainsString('CURRENT CAMPAIGN', $sent[2]->body());
    }

    /** 132: asking for paths that do not exist leaves nothing behind. */
    public function test_unknown_page_paths_are_not_saved_in_the_cache(): void
    {
        if (!Schema::hasTable('page_seo_metas')) {
            (require database_path('migrations/2026_12_07_000001_create_page_seo_metas_table.php'))->up();
        }
        $this->getJson('/api/ecommerce/page-meta?path=/invented')->assertOk();
        $this->assertFalse(Cache::has(\App\Models\PageSeoMeta::cacheKeyForPath('/invented')));
        $this->getJson('/api/ecommerce/page-meta?path[]=x')->assertOk();
    }

    /** 114: the product's own stock number stays the sum of its variants after every kind of order change. */
    public function test_product_stock_follows_its_variants(): void
    {
        Mail::fake();
        $product = $this->makeProduct(['stock_quantity' => 15]);
        $variant = fn (int $qty) => DB::table('product_variants')->insertGetId([
            'product_id' => $product->id, 'combination_label' => 'V' . $qty, 'price' => 50, 'available_quantity' => $qty, 'created_at' => now(), 'updated_at' => now()]);
        $a = $variant(10);
        $variant(5);
        $total = fn () => (int) DB::table('products')->where('id', $product->id)->value('stock_quantity');
        $stock = app(OrderStockService::class);

        $order = $this->makeOrder([], [['product_id' => $product->id, 'variant_id' => $a, 'quantity' => 3]]);
        $this->assertTrue($stock->deductOnce($order));
        $this->assertSame(12, $total());
        $this->assertTrue($stock->restockOnce($order->fresh()));
        $this->assertSame(15, $total());
        $stock->applyDelta($a, $product->id, 4);
        $this->assertSame(11, $total());
        $stock->applyDelta($a, $product->id, -4);
        $this->assertSame(15, $total());

        $this->postJson('/api/user/orders/place-order', array_merge([
            'items' => [['product_id' => $product->id, 'variant_id' => $a, 'quantity' => 2]],
            'payment_method' => 'cod', 'shipping_method' => 'Free Shipping',
        ], $this->guestAddress()))->assertSuccessful();
        $this->assertSame(13, $total());
    }

    /** 151: the address of the customer is behind the #, so servers and statistics never see it. */
    public function test_track_links_in_mails_do_not_send_the_email_to_the_server(): void
    {
        $order = $this->makeOrder(['shipping_email' => 'buyer+1@example.com']);
        foreach ([new OrderConfirmationMail($order), new OrderShippedMail($order)] as $mail) {
            $this->assertStringEndsWith("/track-order?order_number={$order->order_number}#email=buyer%2B1%40example.com", $mail->trackOrderUrl);
        }
    }

    /** 127: a subscription costs what the plan costs, whatever the browser sends. */
    public function test_a_subscription_takes_its_price_from_the_plan(): void
    {
        Schema::table('plans', fn (Blueprint $t) => $t->decimal('discounted_price', 10, 2)->default(0));
        $plan = DB::table('plans')->insertGetId(['name' => 'Gold', 'duration' => 3, 'discounted_price' => 19.99]);
        $sent = null;
        $this->mock(StripeService::class, function ($mock) use (&$sent) {
            $mock->shouldReceive('createSubscriptionSession')->never();
            $mock->shouldReceive('createCustomSubscriptionSession')->once()->andReturnUsing(function ($user, $price) use (&$sent) {
                $sent = $price;

                return (object) ['id' => 'cs_1', 'url' => 'https://checkout.example.test'];
            });
        });
        $auth = $this->bearer($this->userToken($this->makeUser()));
        $own = ['amount' => 1, 'interval' => 'year', 'product_name' => 'Mine', 'price_id' => 'price_other'];

        $this->postJson('/api/payment/stripe/subscribe', $own, $auth)->assertStatus(422);
        $this->postJson('/api/payment/stripe/subscribe', $own + ['plan_id' => 999], $auth)->assertStatus(422);
        $this->postJson('/api/payment/stripe/subscribe', $own + ['plan_id' => $plan], $auth)->assertOk();
        $this->assertSame(['amount' => 1999, 'currency' => 'usd', 'interval' => 'month', 'interval_count' => 3, 'product_name' => 'Gold'], $sent);
    }

    /** 128: visitors see a general text with a number, the details are only in the log. */
    public function test_internal_errors_are_not_shown(): void
    {
        $secret = "SQLSTATE[HY000] [2002] host 10.0.0.5 database shop_two";
        $this->mock(StripeService::class, function ($mock) use ($secret) {
            $mock->shouldReceive('createSetupIntent')->once()->andThrow(new \RuntimeException($secret));
            $mock->shouldReceive('calculateTax')->once()->andThrow(new \RuntimeException($secret));
            $mock->shouldReceive('createSetupIntent')->once()->andThrow(\Stripe\Exception\CardException::factory('Your card was declined.'));
        });
        $logged = [];
        Event::listen(MessageLogged::class, function ($event) use (&$logged) { $logged[] = $event->message; });
        $auth = $this->bearer($this->userToken($this->makeUser()));

        foreach ([
            $this->postJson('/api/payment/stripe/save-card', [], $auth),
            $this->postJson('/api/payment/stripe/calculate-tax', ['amount' => 10]),
        ] as $answer) {
            $answer->assertStatus(400);
            $this->assertStringNotContainsString('10.0.0.5', $answer->getContent());
            $this->assertSame(1, preg_match('/Reference: ([A-Z0-9]{8})/', $answer->getContent(), $found), $answer->getContent());
            $this->assertStringContainsString("[{$found[1]}] {$secret}", implode("\n", $logged));
        }
        // What Stripe writes for the card owner stays.
        $this->assertStringContainsString('Your card was declined.', $this->postJson('/api/payment/stripe/save-card', [], $auth)->getContent());
    }
}
