<?php
namespace Tests\Feature\Adversarial;

use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Shared in-memory SQLite schema + factories for the adversarial suite.
 * Fake data only; no real payments, no live DB, no secrets.
 */
trait AdversarialHarness
{
    protected function setUpAdversarial(): void
    {
        Config::set('jwt.secret', 'test-only-jwt-secret-for-local-pest-suite-0123456789');
        Config::set('app.key', 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=');
        Config::set('app.frontend_url', 'https://goldenmarkstore.com');
        Config::set('tenants.domains', [
            'goldenmarkstore.com' => 'testdb_goldenmark',
            'www.goldenmarkstore.com' => 'testdb_goldenmark',
            'admin.goldenmarkstore.com' => 'testdb_goldenmark',
            'everythingpet.org' => 'testdb_pet',
            'localhost' => 'testdb_goldenmark',
        ]);
        Config::set('tenants.fallback', 'testdb_goldenmark');
        Config::set('tenants.original_default_database', 'testdb_goldenmark');
        Config::set('tenants.current_database', 'testdb_goldenmark');
        Config::set('tenants.current_domain', 'goldenmarkstore.com');
        Config::set('database.connections.mysql.database', 'testdb_goldenmark');
        Config::set('cors.allowed_origins', ['https://goldenmarkstore.com', 'https://admin.goldenmarkstore.com']);
        Config::set('services.stripe.secret', null);
        Config::set('services.stripe.webhook', null);

        $tables = ['order_returns','reviews','order_status_histories','order_items','orders','carts','cart_sync_tokens',
            'addresses','coupon_usages','coupon_associations','coupons','product_images','product_variants','products',
            'categories','brands','taxes','shipping_methods','site_settings','system_settings','allowed_origins',
            'inventory_sync_logs','user_activities','quick_payments','notifications','token_blacklists','user_payment_methods','user_photos',
            'pages','password_reset_tokens','admins','users','category_product','wishlists','support_tickets','user_logs','plans','plan_subscriptions','plan_features'];
        foreach ($tables as $t) Schema::dropIfExists($t);

        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
            $t->string('phone')->nullable(); $t->string('role')->default('user');
            $t->boolean('is_active')->default(true); $t->boolean('is_blocked')->default(false);
            $t->timestamp('email_verified_at')->nullable(); $t->timestamp('last_login_at')->nullable();
            $t->string('otp')->nullable(); $t->timestamp('otp_expires_at')->nullable(); $t->string('otp_purpose')->nullable();
            $t->string('email_verification_hash')->nullable(); $t->timestamp('email_verification_sent_at')->nullable();
            $t->timestamp('password_changed_at')->nullable();
            $t->string('stripe_id')->nullable(); $t->string('username')->nullable(); $t->string('step')->nullable();
            $t->string('remember_token')->nullable(); $t->text('notes')->nullable(); $t->timestamps();
        });
        Schema::create('admins', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->unique(); $t->string('password');
            $t->string('username')->nullable(); $t->string('role')->nullable();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('otp')->nullable(); $t->timestamp('otp_expires_at')->nullable(); $t->string('otp_purpose')->nullable();
            $t->string('email_verification_hash')->nullable(); $t->timestamp('email_verification_sent_at')->nullable();
            $t->timestamp('password_changed_at')->nullable(); $t->string('remember_token')->nullable(); $t->timestamps();
        });
        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary(); $t->string('token'); $t->timestamp('created_at')->nullable();
        });
        Schema::create('categories', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('slug')->nullable(); $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('image')->nullable(); $t->timestamps();
        });
        Schema::create('brands', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->string('slug')->nullable(); $t->timestamps(); });
        Schema::create('products', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('slug')->nullable(); $t->unsignedBigInteger('category_id')->nullable();
            $t->unsignedBigInteger('sub_category_id')->nullable(); $t->unsignedBigInteger('sub_sub_category_id')->nullable();
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->text('description')->nullable(); $t->text('short_description')->nullable(); $t->text('specifications')->nullable();
            $t->string('status')->default('published');
            $t->decimal('price',12,2)->default(0); $t->decimal('sale_price',12,2)->nullable(); $t->decimal('original_price',12,2)->nullable();
            $t->decimal('cost_per_item',12,2)->nullable(); $t->string('sync_markup_type')->nullable(); $t->decimal('sync_markup_value',12,4)->nullable();
            $t->integer('stock_quantity')->default(10); $t->decimal('rating',3,2)->default(0); $t->integer('review_count')->default(0);
            $t->boolean('continue_selling')->default(false); $t->boolean('is_campaign')->default(false); $t->boolean('charge_tax')->default(true);
            $t->boolean('is_physical')->default(true);
            $t->string('sku')->nullable(); $t->string('barcode')->nullable(); $t->json('tags')->nullable(); $t->json('variant_options')->nullable();
            $t->string('import_source')->nullable();
            foreach (['amazon','cj','aliexpress','walmart','alibaba'] as $s) { $t->boolean("is_{$s}_product")->default(false); }
            $t->string('amazon_asin')->nullable(); $t->string('cj_product_id')->nullable(); $t->string('aliexpress_product_id')->nullable();
            $t->string('walmart_item_id')->nullable(); $t->string('alibaba_product_id')->nullable();
            $t->string('amazon_url')->nullable(); $t->string('aliexpress_url')->nullable(); $t->string('walmart_url')->nullable();
            $t->string('meta_title')->nullable(); $t->text('meta_description')->nullable(); $t->text('meta_keywords')->nullable();
            $t->string('seo_title')->nullable(); $t->text('seo_description')->nullable(); $t->string('url_handle')->nullable();
            $t->decimal('weight',10,3)->nullable(); $t->string('weight_unit')->nullable();
            $t->decimal('height',10,3)->nullable(); $t->string('height_unit')->nullable();
            $t->decimal('width',10,3)->nullable(); $t->string('width_unit')->nullable();
            $t->text('size_guide')->nullable(); $t->text('shipping_policy')->nullable(); $t->text('return_policy')->nullable();
            $t->timestamp('supplier_unavailable_at')->nullable();
            $t->timestamp('supplier_sync_attempted_at')->nullable();
            $t->timestamp('sync_hidden_at')->nullable();
            $t->string('supplier_unavailable_supplier',32)->nullable();
            $t->string('supplier_unavailable_reason')->nullable();
            foreach (['amazon','cj','aliexpress','walmart','alibaba'] as $s) { $t->timestamp("{$s}_synced_at")->nullable(); }
            $t->decimal('supplier_shipping_cost',12,2)->nullable();
            $t->string('amazon_markup_type')->nullable(); $t->decimal('amazon_markup_value',12,4)->nullable();
            $t->integer('views')->default(0);
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('category_product', function (Blueprint $t) { $t->unsignedBigInteger('category_id'); $t->unsignedBigInteger('product_id'); });
        Schema::create('product_images', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('product_id'); $t->string('image_path')->nullable(); $t->boolean('is_primary')->default(false); $t->timestamps();
        });
        Schema::create('product_variants', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('product_id'); $t->string('title')->nullable(); $t->string('combination_label')->nullable();
            $t->string('color')->nullable(); $t->string('size')->nullable(); $t->string('sku')->nullable();
            $t->decimal('price',12,2)->default(0); $t->decimal('discount_price',12,2)->nullable();
            $t->integer('available_quantity')->default(0); $t->integer('stock')->nullable();
            $t->string('amazon_asin')->nullable();
            $t->string('walmart_variant_id')->nullable(); $t->string('alibaba_sku_id')->nullable();
            $t->string('cj_variant_id')->nullable(); $t->string('aliexpress_sku_id')->nullable();
            $t->string('image')->nullable(); $t->decimal('supplier_shipping_cost',12,2)->nullable();
            $t->string('availability_text')->nullable(); $t->timestamp('last_synced_at')->nullable();
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('carts', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('variant_id')->nullable(); $t->json('selected_options')->nullable();
            $t->integer('quantity')->default(1); $t->timestamps();
        });
        Schema::create('cart_sync_tokens', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('token'); $t->timestamps();
            $t->unique(['user_id','token']);
        });
        Schema::create('addresses', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable();
            $t->string('phone')->nullable(); $t->string('street_address')->nullable(); $t->string('city')->nullable();
            $t->string('state')->nullable(); $t->string('zip_code')->nullable(); $t->string('postal_code')->nullable();
            $t->string('country')->nullable(); $t->string('type')->nullable(); $t->boolean('is_default')->default(false); $t->timestamps();
        });
        Schema::create('coupons', function (Blueprint $t) {
            $t->id(); $t->string('code')->unique(); $t->string('type')->default('percentage'); $t->decimal('value',12,2)->default(10);
            $t->timestamp('valid_from')->nullable(); $t->timestamp('valid_until')->nullable(); $t->boolean('is_active')->default(true);
            $t->integer('usage_limit')->nullable(); $t->integer('per_user_limit')->nullable();
            $t->decimal('min_amount',12,2)->nullable(); $t->decimal('max_amount',12,2)->nullable(); $t->timestamps();
        });
        Schema::create('coupon_usages', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('coupon_id'); $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable(); $t->timestamp('used_at')->nullable(); $t->timestamps();
        });
        Schema::create('coupon_associations', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('coupon_id'); $t->string('item_type'); $t->unsignedBigInteger('item_id'); $t->timestamps();
        });
        Schema::create('shipping_methods', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->decimal('cost',12,2)->default(0); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        Schema::create('taxes', function (Blueprint $t) {
            $t->id(); $t->string('country')->nullable(); $t->string('state')->nullable(); $t->decimal('tax_rate',8,4)->default(0); $t->timestamps();
        });
        Schema::create('site_settings', function (Blueprint $t) {
            $t->id(); $t->string('key')->unique(); $t->text('value')->nullable(); $t->string('group')->default('general'); $t->string('type')->default('text'); $t->timestamps();
        });
        Schema::create('system_settings', function (Blueprint $t) { $t->id(); $t->string('key')->unique(); $t->text('value')->nullable(); $t->timestamps(); });
        Schema::create('allowed_origins', function (Blueprint $t) { $t->id(); $t->string('origin')->nullable(); $t->timestamps(); });
        Schema::create('orders', function (Blueprint $t) {
            $t->id(); $t->string('order_number')->unique(); $t->string('order_type')->nullable(); $t->string('pos_receipt_number')->nullable();
            $t->unsignedBigInteger('pos_cashier_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
            $t->decimal('original_subtotal',12,2)->default(0); $t->decimal('subtotal',12,2)->default(0); $t->decimal('discount',12,2)->default(0);
            $t->string('coupon_code')->nullable(); $t->string('coupon_type')->nullable(); $t->decimal('coupon_value',12,2)->nullable();
            $t->decimal('tax',12,2)->default(0); $t->decimal('tax_rate',8,4)->default(0); $t->json('tax_details')->nullable();
            $t->decimal('shipping_cost',12,2)->default(0); $t->decimal('payment_fee',10,2)->default(0); $t->decimal('total',12,2)->default(0);
            $t->decimal('tendered_amount',12,2)->nullable(); $t->decimal('change_amount',12,2)->nullable();
            $t->string('status')->default('pending'); $t->string('delivery_status')->nullable(); $t->string('fulfillment_status')->nullable();
            $t->string('payment_method')->nullable(); $t->string('payment_method_name')->nullable(); $t->string('payment_gateway')->nullable();
            $t->string('payment_status')->default('pending'); $t->string('transaction_id')->nullable(); $t->json('payment_details')->nullable();
            $t->string('shipping_method')->nullable(); $t->unsignedBigInteger('shipping_address_id')->nullable();
            $t->string('shipping_first_name')->nullable(); $t->string('shipping_last_name')->nullable(); $t->string('shipping_email')->nullable();
            $t->string('shipping_phone')->nullable(); $t->string('shipping_country')->nullable(); $t->string('shipping_street_address')->nullable();
            $t->string('shipping_city')->nullable(); $t->string('shipping_state')->nullable(); $t->string('shipping_zip_code')->nullable();
            $t->string('courier_name')->nullable(); $t->string('tracking_number')->nullable(); $t->string('tracking_url')->nullable();
            $t->timestamp('shipped_at')->nullable(); $t->text('notes')->nullable();
            $t->boolean('stock_deducted')->default(false); $t->timestamp('restocked_at')->nullable();
            $t->string('idempotency_key',128)->nullable()->unique(); $t->string('idempotency_payload_hash',64)->nullable();
            $t->string('cj_order_id')->nullable(); $t->string('cj_order_status')->nullable(); $t->string('cj_tracking_number')->nullable();
            $t->string('alibaba_order_id')->nullable(); $t->string('alibaba_order_status')->nullable(); $t->string('alibaba_tracking_number')->nullable();
            $t->string('supplier_order_status')->nullable(); $t->string('supplier_order_ref')->nullable(); $t->timestamp('shipped_email_sent_at')->nullable();
            $t->timestamps();
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('order_id'); $t->unsignedBigInteger('product_id'); $t->unsignedBigInteger('variant_id')->nullable();
            $t->integer('quantity')->default(1); $t->decimal('price',12,2)->default(0);
            $t->decimal('regular_price',12,2)->nullable(); $t->decimal('discount_price',12,2)->nullable();
            $t->unsignedInteger('restocked_qty')->default(0); $t->timestamps();
        });
        Schema::create('order_status_histories', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('order_id'); $t->string('status'); $t->string('location')->nullable(); $t->text('description')->nullable(); $t->timestamps();
        });
        Schema::create('order_returns', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('order_id'); $t->unsignedBigInteger('order_item_id'); $t->unsignedBigInteger('user_id');
            $t->string('reason'); $t->text('details')->nullable(); $t->string('status')->default('pending'); $t->text('admin_note')->nullable(); $t->timestamps();
        });
        Schema::create('reviews', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('product_id'); $t->integer('rating')->default(5);
            $t->text('comment')->nullable(); $t->json('images')->nullable(); $t->string('status')->default('pending'); $t->timestamps();
            $t->unique(['user_id','product_id']);
        });
        Schema::create('user_activities', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('session_id')->nullable();
            $t->string('activity_type'); $t->unsignedBigInteger('entity_id')->nullable(); $t->string('entity_type')->nullable();
            $t->json('metadata')->nullable(); $t->timestamps();
        });
        Schema::create('quick_payments', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('email')->nullable(); $t->text('reason')->nullable();
            $t->decimal('amount',12,2)->default(0); $t->string('currency')->default('USD'); $t->string('status')->default('pending');
            $t->string('payment_method')->nullable(); $t->string('transaction_id')->nullable(); $t->timestamps();
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('admin_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type')->nullable(); $t->text('message')->nullable(); $t->string('related_model')->nullable();
            $t->unsignedBigInteger('related_model_id')->nullable(); $t->boolean('is_read')->default(false); $t->timestamps();
        });
        (require database_path('migrations/2026_12_31_000010_create_token_blacklists_table.php'))->up();
        Schema::create('user_payment_methods', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('stripe_payment_method_id');
            $t->string('brand')->nullable(); $t->string('last4')->nullable(); $t->boolean('is_default')->default(false);
            $t->string('status')->nullable(); $t->timestamps();
        });
        Schema::create('user_photos', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('photo_path')->nullable(); $t->boolean('is_primary')->default(false); $t->timestamps();
        });
        Schema::create('pages', function (Blueprint $t) {
            $t->id(); $t->string('title')->nullable(); $t->string('slug')->nullable(); $t->text('content')->nullable();
            $t->string('status')->default('published'); $t->timestamps();
        });
        Schema::create('wishlists', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('product_id'); $t->timestamps();
        });
        Schema::create('support_tickets', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('subject')->nullable(); $t->text('message')->nullable(); $t->string('status')->default('open'); $t->timestamps();
        });

        Schema::create('user_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('causer_id')->nullable();
            $t->string('causer_name')->nullable(); $t->string('category')->nullable(); $t->string('action')->nullable();
            $t->text('description')->nullable(); $t->json('metadata')->nullable(); $t->string('device')->nullable();
            $t->string('platform')->nullable(); $t->string('browser')->nullable(); $t->boolean('is_success')->default(true);
            $t->string('ip_address')->nullable(); $t->text('user_agent')->nullable(); $t->timestamps();
        });
        Schema::create('plans', function (Blueprint $t) { $t->id(); $t->string('name'); $t->integer('duration')->default(30); $t->timestamps(); });
        Schema::create('plan_features', function (Blueprint $t) { $t->id(); $t->string('key')->nullable(); $t->string('name')->nullable(); $t->timestamps(); });
        Schema::create('plan_subscriptions', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('plan_id')->nullable();
            $t->string('status')->default('active'); $t->timestamp('start_date')->nullable(); $t->timestamp('end_date')->nullable(); $t->timestamps();
        });
        Schema::create('inventory_sync_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('product_id')->nullable(); $t->string('product_name')->nullable();
            $t->string('supplier'); $t->string('supplier_id')->nullable(); $t->string('status')->default('success');
            $t->boolean('changes_detected')->default(false); $t->integer('old_stock')->nullable(); $t->integer('new_stock')->nullable();
            $t->decimal('old_price',10,2)->nullable(); $t->decimal('new_price',10,2)->nullable();
            $t->json('details')->nullable(); $t->text('error_message')->nullable(); $t->timestamps();
        });
        DB::table('shipping_methods')->insert([
            ['name' => 'Standard', 'cost' => 6.90, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Free Shipping', 'cost' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('site_settings')->insert([
            ['key' => 'cod_enabled', 'value' => '1', 'group' => 'payments', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (isset($this->app)) {
            try { $this->app['auth']->forgetGuards(); } catch (\Throwable $e) {}
            try {
                // Tymon's parser singleton captures the first request; refresh it
                // so each test HTTP call authenticates as its own actor.
                $fresh = \Illuminate\Http\Request::create($uri, $method, $parameters, $cookies, $files, $server, $content);
                if ($this->app->bound('tymon.jwt.parser')) $this->app->make('tymon.jwt.parser')->setRequest($fresh);
                \Tymon\JWTAuth\Facades\JWTAuth::setRequest($fresh);
                $authHeader = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
                $rawToken = (is_string($authHeader) && str_starts_with($authHeader, 'Bearer ')) ? substr($authHeader, 7) : null;
                foreach (['tymon.jwt', 'tymon.jwt.auth'] as $binding) {
                    if (!$this->app->bound($binding)) continue;
                    $jwt = $this->app->make($binding);
                    if (method_exists($jwt, 'setRequest')) $jwt->setRequest($fresh);
                    if ($rawToken) $jwt->setToken($rawToken); else $jwt->unsetToken();
                }
            } catch (\Throwable $e) {}
        }
        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function makeUser(array $attrs = []): User
    {
        static $n = 0; $n++;
        $id = DB::table('users')->insertGetId(array_merge([
            'name' => 'User ' . $n, 'email' => "user{$n}@example.com",
            'password' => Hash::make('password123'), 'role' => 'user',
            'is_active' => 1, 'is_blocked' => 0, 'email_verified_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
        return User::findOrFail($id);
    }

    protected function makeAdmin(array $attrs = []): Admin
    {
        static $n = 0; $n++;
        $id = DB::table('admins')->insertGetId(array_merge([
            'name' => 'Admin ' . $n, 'email' => "admin{$n}@example.com",
            'password' => Hash::make('password123'), 'role' => 'super_admin',
            'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
        return Admin::findOrFail($id);
    }

    protected function makeProduct(array $attrs = []): Product
    {
        static $n = 0; $n++;
        $id = DB::table('products')->insertGetId(array_merge([
            'name' => 'Product ' . $n, 'slug' => 'product-' . $n, 'status' => 'published',
            'price' => 50, 'stock_quantity' => 100, 'description' => 'A useful product description for testing.',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
        return Product::findOrFail($id);
    }

    protected function makeOrder(array $attrs = [], array $items = []): Order
    {
        static $n = 0; $n++;
        $id = DB::table('orders')->insertGetId(array_merge([
            'order_number' => 'ORD-TEST' . str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'subtotal' => 100, 'discount' => 0, 'tax' => 0, 'shipping_cost' => 0, 'total' => 100,
            'status' => 'pending', 'delivery_status' => 'pending', 'fulfillment_status' => 'unfulfilled',
            'payment_method' => 'card', 'payment_gateway' => 'stripe', 'payment_status' => 'pending',
            'shipping_email' => 'buyer@example.com', 'shipping_first_name' => 'Buy', 'shipping_last_name' => 'Er',
            'shipping_country' => 'US', 'shipping_state' => 'NY', 'shipping_city' => 'NYC',
            'created_at' => now(), 'updated_at' => now(),
        ], $attrs));
        foreach ($items as $item) {
            DB::table('order_items')->insert(array_merge([
                'order_id' => $id, 'quantity' => 1, 'price' => 50,
                'created_at' => now(), 'updated_at' => now(),
            ], $item));
        }
        return Order::findOrFail($id);
    }

    protected function userToken(User $user, string $tenantDb = 'testdb_goldenmark', array $extra = []): string
    {
        return JWTAuth::customClaims(array_merge(['guard' => 'user', 'tenant_db' => $tenantDb], $extra))->fromUser($user);
    }

    protected function adminToken(Admin $admin, string $tenantDb = 'testdb_goldenmark'): string
    {
        return JWTAuth::customClaims(['guard' => 'admin', 'tenant_db' => $tenantDb])->fromUser($admin);
    }

    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    protected function guestAddress(array $over = []): array
    {
        return ['address_data' => array_merge([
            'fullName' => 'Guest Buyer', 'email' => 'guest@example.com', 'phone' => '5550100',
            'country' => 'US', 'addressLine1' => '1 Main St', 'city' => 'NYC', 'state' => 'NY', 'postalCode' => '10001',
        ], $over)];
    }
}
