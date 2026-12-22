<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Models\SystemSetting;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderTrackingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        Config::set('tenants.domains', [
            'goldenmarkstore.com' => 'mustgyyu_zsi_ecommerce_db',
            'localhost' => 'goldenmarkstore_db',
        ]);
        Config::set('tenants.fallback', 'goldenmarkstore_db');
        Config::set('tenants.original_default_database', 'goldenmarkstore_db');

        foreach ([
            'carts',
            'order_status_histories',
            'order_items',
            'orders',
            'product_variants',
            'product_images',
            'products',
            'addresses',
            'site_settings',
            'system_settings',
            'allowed_origins',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('user');
            $table->timestamps();
        });

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->nullable();
            $table->string('type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('allowed_origins', function (Blueprint $table) {
            $table->id();
            $table->string('origin_url')->unique();
            $table->timestamps();
        });

        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('country')->nullable();
            $table->string('street_address')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('zip_code')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('image_path');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('color')->nullable();
            $table->string('size')->nullable();
            $table->string('combination_label')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number')->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('original_subtotal', 10, 2)->default(0);
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('discount', 10, 2)->default(0);
            $table->string('coupon_code')->nullable();
            $table->decimal('shipping_cost', 10, 2)->default(0);
            $table->decimal('tax', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->string('status')->default('pending');
            $table->string('delivery_status')->default('pending');
            $table->string('payment_method')->nullable();
            $table->string('payment_method_name')->nullable();
            $table->string('payment_status')->default('pending');
            $table->string('transaction_id')->nullable();
            $table->text('payment_details')->nullable();
            $table->string('shipping_method')->nullable();
            $table->unsignedBigInteger('shipping_address_id')->nullable();
            $table->string('shipping_first_name')->nullable();
            $table->string('shipping_last_name')->nullable();
            $table->string('shipping_email')->nullable();
            $table->string('shipping_phone')->nullable();
            $table->string('shipping_country')->nullable();
            $table->string('shipping_street_address')->nullable();
            $table->string('shipping_city')->nullable();
            $table->string('shipping_state')->nullable();
            $table->string('shipping_zip_code')->nullable();
            $table->string('courier_name')->nullable();
            $table->string('tracking_number')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('price', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('status');
            $table->string('location')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->json('selected_options')->nullable();
            $table->integer('quantity')->default(1);
            $table->timestamps();
        });
    }

    public function test_resolve_tenant_urls_prefers_site_settings_and_ignores_invalid_or_non_storefront_urls(): void
    {
        $settings = collect([
            'store_url' => '"https://goldenmarkstore.com/"',
        ]);
        $systemSettings = collect([
            'FRONTEND_URL' => 'https://api.goldenmarkstore.com',
            'STORE_URL' => 'https://admin.goldenmarkstore.com',
        ]);

        $urls = AppServiceProvider::resolveTenantUrls($settings, $systemSettings);
        $this->assertSame('https://goldenmarkstore.com', $urls['storeUrl']);

        // Invalid/quoted garbage or api.* in system_settings should be skipped in favor of canonical_url
        $settingsWithCanonical = collect([
            'store_url' => 'not a valid url!!!',
            'canonical_url' => 'https://goldenmarkstore.com',
        ]);
        $urls2 = AppServiceProvider::resolveTenantUrls($settingsWithCanonical, $systemSettings);
        $this->assertSame('https://goldenmarkstore.com', $urls2['storeUrl']);
    }

    public function test_order_confirmation_mail_renders_bulletproof_track_order_button(): void
    {
        SiteSetting::setValue('store_name', 'GoldenMark');
        SiteSetting::setValue('store_url', 'https://goldenmarkstore.com');
        SystemSetting::setValue('FRONTEND_URL', 'https://api.goldenmarkstore.com');

        $user = User::create([
            'name' => 'Mustafizur Moosa',
            'email' => 'customer@example.com',
        ]);

        $product = Product::create([
            'name' => 'Crest Toothpaste',
            'slug' => 'crest-toothpaste',
            'price' => 2.99,
        ]);

        $order = Order::create([
            'order_number' => 'ORD-TEST123456',
            'user_id' => $user->id,
            'subtotal' => 2.99,
            'original_subtotal' => 2.99,
            'discount' => 0,
            'shipping_cost' => 6.90,
            'tax' => 0.27,
            'total' => 10.16,
            'status' => 'pending',
            'payment_method' => 'card',
            'payment_status' => 'paid',
            'shipping_first_name' => 'Mustafizur',
            'shipping_last_name' => 'Moosa',
            'shipping_email' => 'customer@example.com',
            'shipping_country' => 'United States',
            'shipping_state' => 'New York',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 2.99,
        ]);

        $mailable = new OrderConfirmationMail($order);
        $html = $mailable->build()->render();

        $this->assertSame('https://goldenmarkstore.com/track-order?order_number=ORD-TEST123456', $mailable->trackOrderUrl);
        $this->assertStringContainsString('href="https://goldenmarkstore.com/track-order?order_number=ORD-TEST123456"', $html);
        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('Track Your Order', $html);
    }

    public function test_order_tracking_endpoint_resolves_by_order_number_even_when_other_user_authenticated_and_returns_404_when_missing(): void
    {
        $owner = User::create([
            'name' => 'Order Owner',
            'email' => 'owner@example.com',
        ]);
        $otherUser = User::create([
            'name' => 'Other User',
            'email' => 'other@example.com',
        ]);

        $product = Product::create([
            'name' => 'Archived Product',
            'slug' => 'archived-product',
            'price' => 2.99,
        ]);
        $product->delete();

        $order = Order::create([
            'order_number' => 'ORD-TEST123456',
            'user_id' => $owner->id,
            'subtotal' => 2.99,
            'original_subtotal' => 2.99,
            'total' => 7.32,
            'status' => 'pending',
            'payment_status' => 'paid',
            'shipping_email' => 'owner@example.com',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 2.99,
        ]);

        // Unauthenticated lookup without email is rejected
        $this->getJson('/api/user/orders/ORD-TEST123456')->assertStatus(401);

        // Unauthenticated lookup by order_number + matching email returns summary view without PII (F12)
        $res1 = $this->getJson('/api/user/orders/ORD-TEST123456?email=owner@example.com');
        $res1->assertStatus(200)
            ->assertJsonMissingPath('data.id')
            ->assertJsonMissingPath('data.shipping_email')
            ->assertJsonMissingPath('data.shipping_street_address')
            ->assertJsonPath('data.order_number', 'ORD-TEST123456')
            ->assertJsonPath('data.items.0.product.name', 'Archived Product');

        // Authenticated as a different user without matching email cannot read another user's order
        $this->actingAs($otherUser, 'api');
        $this->getJson('/api/user/orders/%23ord-test123456')->assertStatus(404);

        // Authenticated as a different user WITH matching email resolves summary tracking (no PII)
        $res2 = $this->getJson('/api/user/orders/%23ord-test123456?email=owner@example.com');
        $res2->assertStatus(200)
            ->assertJsonMissingPath('data.id')
            ->assertJsonPath('data.order_number', 'ORD-TEST123456');

        // Numeric lookup remains scoped to authenticated user (cannot read another user's order by numeric ID)
        $resOtherNumeric = $this->getJson('/api/user/orders/' . $order->id);
        $resOtherNumeric->assertStatus(404);

        // Non-existent order number must return 404, not fall back to another order
        $resMissing = $this->getJson('/api/user/orders/DOES-NOT-EXIST');
        $resMissing->assertStatus(404);
    }
}
