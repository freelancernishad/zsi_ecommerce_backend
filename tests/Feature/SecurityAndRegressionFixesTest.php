<?php

namespace Tests\Feature;

use App\Http\Controllers\Gateways\ZsiPayController;
use App\Models\Admin;
use App\Models\Cart;
use App\Models\Coupon\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\Plan\Plan;
use App\Models\Product;
use App\Models\Review;
use App\Models\SiteSetting;
use App\Models\SupportAndConnect\Ticket\SupportTicket;
use App\Models\User;
use App\Services\TenantDatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class SecurityAndRegressionFixesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('jwt.secret', 'test_jwt_secret_for_qa_regression_suite_32chars');
        Config::set('tenants.domains', [
            'ebsdeals.com' => 'mustgyyu_ebsdeals',
            'everythingpet.org' => 'mustgyyu_everythingpet',
        ]);
        Config::set('tenants.fallback', 'mustgyyu_ebsdeals');
        Config::set('tenants.original_default_database', 'mustgyyu_ebsdeals');
        Config::set('database.connections.mysql.database', 'mustgyyu_ebsdeals');

        foreach ([
            'order_returns',
            'reviews',
            'order_status_histories',
            'order_items',
            'orders',
            'carts',
            'products',
            'taxes',
            'shipping_methods',
            'coupons',
            'plan_subscriptions',
            'plan_features',
            'plans',
            'support_ticket_replies',
            'support_tickets',
            'site_settings',
            'system_settings',
            'allowed_origins',
            'user_photos',
            'admins',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default('user');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('otp')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->string('email_verification_hash')->nullable();
            $table->timestamps();
        });

        Schema::create('allowed_origins', function (Blueprint $table) {
            $table->id();
            $table->string('origin')->nullable();
            $table->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('group')->default('general');
            $table->string('type')->default('text');
            $table->timestamps();
        });

        Schema::create('taxes', function (Blueprint $table) {
            $table->id();
            $table->string('country')->nullable();
            $table->string('state')->nullable();
            $table->decimal('tax_rate', 8, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('cost', 10, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('start_date')->nullable();
            $table->timestamp('end_date')->nullable();
            $table->timestamps();
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('type')->default('percentage');
            $table->decimal('value', 10, 2)->default(10);
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('usage_limit')->nullable();
            $table->decimal('min_amount', 10, 2)->nullable();
            $table->decimal('max_amount', 10, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('user_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('photo_path')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        Schema::create('plan_features', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('duration')->default(30);
            $table->decimal('original_price', 10, 2)->default(0);
            $table->decimal('monthly_price', 10, 2)->default(0);
            $table->decimal('discount_percentage', 5, 2)->default(0);
            $table->json('features')->nullable();
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('subject')->nullable();
            $table->text('message')->nullable();
            $table->string('status')->default('open');
            $table->timestamps();
        });

        Schema::create('support_ticket_replies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('support_ticket_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->unsignedBigInteger('reply_id')->nullable();
            $table->text('reply');
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->text('description')->nullable();
            $table->json('variant_options')->nullable();
            $table->string('status')->default('published');
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->integer('stock_quantity')->default(10);
            $table->decimal('rating', 3, 2)->default(0);
            $table->integer('review_count')->default(0);
            $table->boolean('continue_selling')->default(false);
            $table->boolean('is_amazon_product')->default(false);
            $table->boolean('is_cj_product')->default(false);
            $table->boolean('is_aliexpress_product')->default(false);
            $table->boolean('is_walmart_product')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('image_path')->nullable();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('combination_label')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->integer('available_quantity')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->timestamps();
        });

        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('product_id');
            $table->integer('quantity')->default(1);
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
            $table->string('coupon_type')->nullable();
            $table->decimal('coupon_value', 10, 2)->nullable();
            $table->decimal('tax', 10, 2)->default(0);
            $table->decimal('tax_rate', 8, 4)->default(0);
            $table->json('tax_details')->nullable();
            $table->decimal('shipping_cost', 10, 2)->default(0);
            $table->decimal('payment_fee', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->string('status')->default('pending');
            $table->string('delivery_status')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('payment_method_name')->nullable();
            $table->string('payment_gateway')->nullable();
            $table->string('payment_status')->default('pending');
            $table->boolean('stock_deducted')->default(false);
            $table->timestamp('restocked_at')->nullable();
            $table->string('idempotency_key', 128)->nullable()->unique();
            $table->string('idempotency_payload_hash', 64)->nullable();
            $table->string('transaction_id')->nullable();
            $table->json('payment_details')->nullable();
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
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('product_id');
            $table->integer('rating')->default(5);
            $table->text('comment')->nullable();
            $table->json('images')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('order_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id');
            $table->unsignedBigInteger('user_id');
            $table->string('reason');
            $table->text('details')->nullable();
            $table->string('status')->default('pending');
            $table->text('admin_note')->nullable();
            $table->timestamps();
        });
    }

    public function test_unauthenticated_admin_routes_and_registration_are_blocked(): void
    {
        $this->postJson('/api/auth/admin/register', [
            'name' => 'Rogue Admin',
            'email' => 'rogue@example.com',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
        ])->assertStatus(401);

        $this->getJson('/api/admin/settings/site-settings/payments')->assertStatus(401);
        $this->getJson('/api/admin/settings/amazon-sync/status')->assertStatus(401);
        $this->getJson('/api/admin/pos/products')->assertStatus(401);
        $this->postJson('/api/admin/email-sender/send', [])->assertStatus(401);
        $this->postJson('/api/twilio/send-sms', ['to' => '+15550000000', 'message' => 'test'])->assertStatus(401);
    }

    public function test_zsipay_webhook_enforces_hmac_signature_when_secret_configured(): void
    {
        $secret = 'zsi_webhook_test_secret_123';
        SiteSetting::setValue('zsi_pay_webhook_secret', $secret, 'payments');

        $order = Order::create([
            'order_number' => 'ORD-ZSI-SEC-1',
            'total' => 99.00,
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $payload = [
            'type' => 'payment.succeeded',
            'data' => [
                'payment_status' => 'succeeded',
                'amount' => 99,
                'merchant_transaction_id' => 'ORD-ZSI-SEC-1',
                'metadata' => [
                    'order_number' => 'ORD-ZSI-SEC-1',
                    'tenant_domain' => 'ebsdeals.com',
                    'tenant_db' => 'mustgyyu_ebsdeals',
                ],
            ],
        ];
        $rawBody = json_encode($payload);
        $controller = new ZsiPayController();

        // Missing signature -> 401
        $unsignedReq = Request::create('/api/payment/zsipay/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $rawBody);
        $this->assertSame(401, $controller->webhook($unsignedReq)->getStatusCode());

        // Invalid signature -> 401
        $badSigReq = Request::create('/api/payment/zsipay/webhook', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ZSI_PAY_WEBHOOK_TIMESTAMP' => (string) now()->getTimestampMs(),
            'HTTP_ZSI_PAY_WEBHOOK_SIGNATURE' => 'deadbeef',
        ], $rawBody);
        $this->assertSame(401, $controller->webhook($badSigReq)->getStatusCode());

        $order->refresh();
        $this->assertSame('pending', $order->payment_status);

        // Valid signature -> 200 and order marked paid
        $timestamp = (string) now()->getTimestampMs();
        $validSig = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $goodReq = Request::create('/api/payment/zsipay/webhook', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ZSI_PAY_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_ZSI_PAY_WEBHOOK_SIGNATURE' => $validSig,
        ], $rawBody);
        $this->assertSame(200, $controller->webhook($goodReq)->getStatusCode());

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
    }

    public function test_cross_tenant_jwt_replay_is_rejected(): void
    {
        $user = User::create([
            'name' => 'Tenant A User',
            'email' => 'tenanta@example.com',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'is_blocked' => false,
        ]);

        $token = JWTAuth::customClaims([
            'guard' => 'user',
            'tenant_db' => 'mustgyyu_ebsdeals',
        ])->fromUser($user);

        // Same tenant works
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('X-Tenant-Domain', 'ebsdeals.com')
            ->getJson('/api/auth/user/me')
            ->assertStatus(200);

        // Different tenant with same token is rejected
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('X-Tenant-Domain', 'everythingpet.org')
            ->getJson('/api/auth/user/me')
            ->assertStatus(401);
    }

    public function test_admin_user_and_plan_update_return_404_when_missing(): void
    {
        $admin = Admin::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'super_admin',
        ]);
        $token = JWTAuth::customClaims([
            'guard' => 'admin',
            'tenant_db' => TenantDatabaseManager::currentDatabase(),
        ])->fromUser($admin);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->patchJson('/api/admin/user/999999', [
                'name' => 'Missing',
                'email' => 'missing@example.com',
            ])
            ->assertStatus(404);

        \Illuminate\Support\Facades\DB::table('plan_features')->insert([
            'key' => 'basic_support',
            'name' => 'Basic Support',
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/admin/plans/999999', [
                'name' => 'Missing Plan',
                'duration' => '30',
                'original_price' => 10,
                'monthly_price' => 10,
                'discount_percentage' => 0,
                'features' => [
                    ['key' => 'basic_support', 'value' => 'yes'],
                ],
            ])
            ->assertStatus(404);
    }

    public function test_coupon_is_valid_handles_nullable_dates(): void
    {
        $noExpiry = Coupon::create([
            'code' => 'FOREVER10',
            'type' => 'percentage',
            'value' => 10,
            'valid_from' => null,
            'valid_until' => null,
            'is_active' => true,
        ]);
        $this->assertTrue($noExpiry->isValid());

        $expired = Coupon::create([
            'code' => 'OLD10',
            'type' => 'percentage',
            'value' => 10,
            'valid_from' => now()->subDays(10),
            'valid_until' => now()->subDay(),
            'is_active' => true,
        ]);
        $this->assertFalse($expired->isValid());
    }

    public function test_user_cannot_reply_to_another_users_support_ticket(): void
    {
        $owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'is_blocked' => false,
        ]);
        $attacker = User::create([
            'name' => 'Attacker',
            'email' => 'attacker@example.com',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'is_blocked' => false,
        ]);

        $ticket = SupportTicket::create([
            'user_id' => $owner->id,
            'subject' => 'Private Ticket',
            'message' => 'Sensitive info',
            'status' => 'open',
        ]);

        $attackerToken = JWTAuth::customClaims([
            'guard' => 'user',
            'tenant_db' => TenantDatabaseManager::currentDatabase(),
        ])->fromUser($attacker);

        $this->withHeader('Authorization', 'Bearer ' . $attackerToken)
            ->postJson("/api/user/support/{$ticket->id}/reply", [
                'reply' => 'Hijacked reply',
                'status' => 'closed',
            ])
            ->assertStatus(403);
    }

    public function test_place_order_uses_server_price_and_rejects_unverified_paid_status(): void
    {
        \App\Models\ShippingMethod::create([
            'name' => 'Standard Shipping',
            'cost' => 0,
            'is_active' => true,
        ]);

        $product = Product::create([
            'name' => 'Test Widget',
            'slug' => 'test-widget',
            'price' => 100.00,
            'sale_price' => 80.00,
            'stock_quantity' => 5,
            'continue_selling' => false,
        ]);

        $response = $this->postJson('/api/user/orders/place-order', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'price' => 0.01, // Client price tampering attempt
                ],
            ],
            'address_data' => [
                'fullName' => 'Guest Buyer',
                'email' => 'guest@example.com',
                'phone' => '5551234567',
                'country' => 'US',
                'addressLine1' => '123 Main St',
                'city' => 'Austin',
                'state' => 'TX',
                'postalCode' => '78701',
            ],
            'payment_method' => 'zsi_pay',
            'payment_gateway' => 'zsipay',
            'payment_status' => 'paid', // Client payment_status tampering attempt
            'original_subtotal' => 0.02,
            'subtotal' => 0.02,
            'total' => 0.02,
        ]);

        $this->assertSame(200, $response->status(), 'placeOrder failed: ' . json_encode($response->json()));
        $orderId = $response->json('data.order_id') ?? $response->json('order_id');
        $this->assertNotNull($orderId, 'Missing order_id in response: ' . json_encode($response->json()));
        $order = Order::findOrFail($orderId);
        $item = OrderItem::where('order_id', $orderId)->firstOrFail();

        $this->assertSame('pending', $order->payment_status);
        $this->assertEquals(80.00, (float) $item->price);
    }

    public function test_performance_index_migration_runs_up_and_down_cleanly(): void
    {
        $migration = require database_path('migrations/2026_12_09_000001_add_performance_indexes.php');

        // Run up() twice to verify idempotency
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex('orders', 'orders_status_index'));
        $this->assertTrue(Schema::hasIndex('orders', 'orders_payment_status_index'));

        // Run down() to verify clean rollback
        $migration->down();
        $this->assertFalse(Schema::hasIndex('orders', 'orders_status_index'));
    }

    public function test_user_can_submit_return_request_and_prevents_duplicates(): void
    {
        $user = User::create([
            'name' => 'Return User',
            'email' => 'return@example.com',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'is_blocked' => false,
        ]);

        $product = Product::create([
            'name' => 'Returnable Item',
            'slug' => 'returnable-item',
            'price' => 50.00,
            'stock_quantity' => 5,
        ]);

        $order = Order::create([
            'order_number' => 'ORD-RET-001',
            'user_id' => $user->id,
            'total' => 50.00,
            'status' => 'delivered',
            'payment_status' => 'paid',
        ]);

        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 50.00,
        ]);

        $token = JWTAuth::customClaims([
            'guard' => 'user',
            'tenant_db' => TenantDatabaseManager::currentDatabase(),
        ])->fromUser($user);

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/user/returns', [
                'order_id' => $order->id,
                'order_item_id' => $orderItem->id,
                'reason' => 'Item arrived damaged',
                'details' => 'Box was crushed',
            ])
            ->assertStatus(201);

        $this->assertSame(1, OrderReturn::where('order_item_id', $orderItem->id)->count());

        // Duplicate return request for same item is rejected
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/user/returns', [
                'order_id' => $order->id,
                'order_item_id' => $orderItem->id,
                'reason' => 'Item arrived damaged',
            ])
            ->assertStatus(422);
    }

    public function test_product_reviews_endpoint_returns_active_reviews(): void
    {
        $user = User::create([
            'name' => 'Reviewer',
            'email' => 'reviewer@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $product = Product::create([
            'name' => 'Reviewed Widget',
            'slug' => 'reviewed-widget',
            'price' => 25.00,
            'stock_quantity' => 10,
        ]);

        Review::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'rating' => 5,
            'comment' => 'Great quality!',
            'status' => 'active',
        ]);

        $res = $this->getJson("/api/ecommerce/products/{$product->id}/reviews")
            ->assertStatus(200);
        $reviews = $res->json('data.data') ?? $res->json('data');
        $this->assertSame('Great quality!', $reviews[0]['comment'] ?? null);
    }

    public function test_unauthenticated_user_routes_return_401_not_500(): void
    {
        $this->getJson('/api/user/orders')->assertStatus(401);
        $this->getJson('/api/user/addresses')->assertStatus(401);
    }

    public function test_product_list_is_slim_and_options_endpoint_returns_variants(): void
    {
        $product = Product::create([
            'name' => 'Slim Card Test',
            'slug' => 'slim-card-test',
            'description' => '<p>Very long HTML description that should not be on cards</p>',
            'price' => 45.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $listRes = $this->getJson('/api/ecommerce/products?sort=newest&limit=1')->assertStatus(200);
        $firstItem = $listRes->json('data.data.0');
        $this->assertArrayNotHasKey('description', $firstItem ?? []);

        $optRes = $this->getJson('/api/ecommerce/products/slim-card-test/options')->assertStatus(200);
        $this->assertSame('slim-card-test', $optRes->json('data.slug'));
        $this->assertArrayNotHasKey('description', $optRes->json('data') ?? []);
    }

    public function test_cache_public_api_skips_public_header_for_cross_tenant_header_without_query(): void
    {
        $crossTenant = $this->withHeaders(['X-Tenant-Domain' => 'everythingpet.org'])
            ->getJson('/api/ecommerce/products?sort=newest&limit=1')
            ->assertStatus(200);
        $this->assertStringNotContainsString('s-maxage=60', (string) $crossTenant->headers->get('Cache-Control'));

        $explicitQuery = $this->withHeaders(['X-Tenant-Domain' => 'everythingpet.org'])
            ->getJson('/api/ecommerce/products?sort=newest&limit=1&tenant=everythingpet.org&ssr=1')
            ->assertStatus(200);
        $this->assertStringContainsString('s-maxage=60', (string) $explicitQuery->headers->get('Cache-Control'));
    }

    public function test_recommended_sort_shuffles_with_seed_without_skipping_pages(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            Product::create([
                'name' => "Shuffle Product {$i}",
                'slug' => "shuffle-product-{$i}",
                'price' => 10 + $i,
                'stock_quantity' => 5,
                'status' => 'published',
            ]);
        }

        $s1p1 = collect($this->getJson('/api/ecommerce/products?sort=recommended&seed=101&limit=3&page=1')->assertStatus(200)->json('data.data'))->pluck('id')->all();
        $s1p2 = collect($this->getJson('/api/ecommerce/products?sort=recommended&seed=101&limit=3&page=2')->assertStatus(200)->json('data.data'))->pluck('id')->all();
        $s2p1 = collect($this->getJson('/api/ecommerce/products?sort=recommended&seed=9999&limit=3&page=1')->assertStatus(200)->json('data.data'))->pluck('id')->all();

        $this->assertCount(3, $s1p1);
        $this->assertCount(3, $s1p2);
        $this->assertEmpty(array_intersect($s1p1, $s1p2));
        $this->assertNotSame($s1p1, $s2p1);
    }
}
