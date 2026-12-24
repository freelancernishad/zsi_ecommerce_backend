<?php
namespace Tests\Feature\Adversarial;

use App\Support\SafeUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Auth / tenant / role adversarial angles: cross-tenant replay, guard
 * confusion, IDOR, OTP purpose/replay/enumeration, verify-link replay,
 * open redirect, cashier/role gates, address IDOR.
 */
class AuthTenantAdversarialTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Mail::fake();
    }

    public function test_issue14_cross_tenant_token_rejected_everywhere(): void
    {
        $user = $this->makeUser();
        $foreign = $this->bearer($this->userToken($user, 'testdb_pet'));
        $noTenant = $this->bearer(\Tymon\JWTAuth\Facades\JWTAuth::customClaims(['guard' => 'user'])->fromUser($user));
        $garbage = $this->bearer('not-a-jwt');
        $p = $this->makeProduct();
        foreach ([$foreign, $noTenant, $garbage] as $headers) {
            $this->getJson('/api/user/cart', $headers)->assertStatus(401);
            $this->getJson('/api/user/addresses', $headers)->assertStatus(401);
            $this->getJson('/api/user/orders', $headers)->assertStatus(401);
            $this->getJson('/api/auth/user/me', $headers)->assertStatus(401);
            // Optional-auth checkout: presented foreign token must not place as this user.
            $r = $this->postJson('/api/user/orders/place-order', array_merge([
                'items' => [['product_id' => $p->id, 'quantity' => 1]], 'payment_method' => 'cod',
                'shipping_method' => 'Free Shipping',
            ], $this->guestAddress()), $headers);
            $this->assertSame(401, $r->status());
            $this->postJson('/api/user/cart/coupons/validate', ['coupon_code' => 'X', 'product_amount' => 10], $headers)
                ->assertStatus(401);
            $this->postJson('/api/ecommerce/track', ['activity_type' => 'view_product', 'entity_id' => $p->id], $headers)
                ->assertStatus(401);
        }
        $this->assertSame(0, DB::table('orders')->count());
        // Correct tenant works; guest (no token) still works on optional routes.
        $this->getJson('/api/user/cart', $this->bearer($this->userToken($user)))->assertOk();
        $this->postJson('/api/ecommerce/track', ['activity_type' => 'view_product', 'entity_id' => $p->id])->assertOk();
        // Admin cross-tenant + customer token on admin routes + admin token on user routes.
        $admin = $this->makeAdmin();
        $this->getJson('/api/admin/orders', $this->bearer($this->adminToken($admin, 'testdb_pet')))->assertStatus(401);
        $this->assertContains($this->getJson('/api/admin/orders', $this->bearer($this->userToken($user)))->status(), [401, 403]);
        $this->getJson('/api/user/cart', $this->bearer($this->adminToken($admin)))->assertStatus(401);
        $this->getJson('/api/admin/orders', $this->bearer($this->adminToken($admin)))->assertOk();
    }

    public function test_C6_R15_role_gates_cashier_admin_super(): void
    {
        $cashier = $this->makeAdmin(['role' => 'cashier']);
        $admin = $this->makeAdmin(['role' => 'admin']);
        $super = $this->makeAdmin(['role' => 'super_admin']);
        $legacy = $this->makeAdmin(['role' => null]);
        $ch = $this->bearer($this->adminToken($cashier));
        $ah = $this->bearer($this->adminToken($admin));
        $sh = $this->bearer($this->adminToken($super));
        // Cashier: no orders/returns/settings/supplier modules.
        foreach (['/api/admin/orders', '/api/admin/returns', '/api/admin/customer-segments',
                  '/api/admin/alibaba/settings', '/api/admin/amazon/scraper-api/status'] as $url) {
            $this->assertContains($this->getJson($url, $ch)->status(), [401, 403, 404], $url);
            $this->assertNotSame(200, $this->getJson($url, $ch)->status(), $url);
        }
        // Plain admin cannot do super-only writes (Alibaba settings/token/order, scraper bulk).
        foreach ([
            ['POST', '/api/admin/alibaba/settings', ['alibaba_default_profit_margin' => 10]],
            ['POST', '/api/admin/alibaba/exchange-token', []],
            ['POST', '/api/admin/alibaba/orders/create', []],
            ['POST', '/api/admin/amazon/scraper-api/bulk-sync', []],
            ['POST', '/api/auth/admin/register', ['name' => 'X', 'email' => 'x2@example.com', 'password' => 'password123', 'password_confirmation' => 'password123']],
        ] as [$method, $url, $payload]) {
            $r = $this->json($method, $url, $payload, $ah);
            $this->assertSame(403, $r->status(), "{$method} {$url} as admin");
        }
        // Super admin passes the role gate (may 422 on payload, never 403).
        $r = $this->postJson('/api/admin/alibaba/settings', ['alibaba_default_profit_margin' => -5], $sh);
        $this->assertNotSame(403, $r->status());
        $this->assertSame(422, $r->status(), 'C9 negative margin refused even for super');
        // Guest on admin routes.
        $this->getJson('/api/admin/orders')->assertStatus(401);
        $this->postJson('/api/auth/admin/register', ['name' => 'X', 'email' => 'x3@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'super_admin'])->assertStatus(401);
        $this->assertSame(0, DB::table('admins')->where('email', 'x3@example.com')->count());
    }

    public function test_issue40_verify_link_one_time_expiry_and_hashed_storage(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        // Resend issues a link; DB must not store the usable token in plaintext.
        $this->postJson('/api/resend/verification-link', ['email' => $user->email, 'verify_url' => 'https://goldenmarkstore.com/verify-email'])->assertOk();
        $stored = DB::table('users')->where('id', $user->id)->value('email_verification_hash');
        $this->assertNotEmpty($stored);
        // The stored value itself must not work as the link token.
        $this->getJson('/api/email/verify/' . $stored)->assertStatus(400);
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('email_verified_at'));
        // Unknown / junk / oversized hashes.
        foreach (['nope', str_repeat('a', 500), "' OR 1=1 --"] as $h) {
            $this->getJson('/api/email/verify/' . urlencode($h))->assertStatus(400);
        }
        // Expired link (sent >48h ago) refused and cleared.
        DB::table('users')->where('id', $user->id)->update([
            'email_verification_hash' => hash('sha256', 'expired-token'),
            'email_verification_sent_at' => now()->subHours(49),
        ]);
        $this->getJson('/api/email/verify/expired-token')->assertStatus(400);
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('email_verification_hash'));
        // Valid link works once; replay does not log in again.
        DB::table('users')->where('id', $user->id)->update([
            'email_verification_hash' => hash('sha256', 'good-token'),
            'email_verification_sent_at' => now(),
        ]);
        $this->getJson('/api/email/verify/good-token')->assertOk();
        $this->assertNotNull(DB::table('users')->where('id', $user->id)->value('email_verified_at'));
        $this->getJson('/api/email/verify/good-token')->assertStatus(400);
        // Admin verify link same rules.
        $admin = $this->makeAdmin(['email_verified_at' => null,
            'email_verification_hash' => hash('sha256', 'admin-token'), 'email_verification_sent_at' => now()]);
        $this->getJson('/api/admin/email/verify/admin-token')->assertOk();
        $this->getJson('/api/admin/email/verify/admin-token')->assertStatus(400);
    }

    public function test_otp_purpose_replay_attempts_and_enumeration_issue63(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        $setOtp = function (string $purpose) use ($user) {
            DB::table('users')->where('id', $user->id)->update([
                'otp' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(5), 'otp_purpose' => $purpose,
            ]);
        };
        // Password-reset OTP must not verify email / log in.
        $setOtp('password_reset');
        $this->postJson('/api/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertStatus(400);
        $this->assertNull(DB::table('users')->where('id', $user->id)->value('email_verified_at'));
        // Registration OTP must not reset the password.
        $setOtp('email_verification');
        $this->postJson('/api/user/password/otp/reset', ['email' => $user->email, 'otp' => '123456',
            'password' => 'newpassword123', 'password_confirmation' => 'newpassword123'])->assertStatus(400);
        $this->assertTrue(Hash::check('password123', DB::table('users')->where('id', $user->id)->value('password')));
        // Correct purpose works once; replay refused (even after verified).
        $setOtp('email_verification');
        $this->postJson('/api/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertOk();
        $this->postJson('/api/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertStatus(400);
        // Password reset OTP works once; replay refused.
        $setOtp('password_reset');
        $this->postJson('/api/user/password/otp/reset', ['email' => $user->email, 'otp' => '123456',
            'password' => 'newpassword123', 'password_confirmation' => 'newpassword123'])->assertOk();
        $this->postJson('/api/user/password/otp/reset', ['email' => $user->email, 'otp' => '123456',
            'password' => 'another12345', 'password_confirmation' => 'another12345'])->assertStatus(400);
        // Attempt limit: 5 wrong guesses burn the OTP.
        $setOtp('password_reset');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/user/password/otp/verify', ['email' => $user->email, 'otp' => '000000']);
        }
        $this->assertContains($this->postJson('/api/user/password/otp/verify', ['email' => $user->email, 'otp' => '123456'])->status(), [400, 429]);
        // Enumeration: unknown vs known-no-OTP vs wrong OTP share status+message shape.
        $unknown = $this->postJson('/api/user/password/otp/verify', ['email' => 'ghost@example.com', 'otp' => '000000']);
        $known = $this->postJson('/api/user/password/otp/verify', ['email' => $user->email, 'otp' => '000000']);
        $this->assertSame($unknown->status(), $known->status());
        $this->assertSame($unknown->json('error') ?? $unknown->json('message'), $known->json('error') ?? $known->json('message'));
        $sendUnknown = $this->postJson('/api/user/password/otp/send', ['email' => 'ghost@example.com']);
        $sendKnown = $this->postJson('/api/user/password/otp/send', ['email' => $user->email]);
        // Route throttle (15/min) may legitimately 429 both in this burst;
        // when not throttled the responses must be indistinguishable.
        $this->assertContains($sendUnknown->status(), [200, 429]);
        if ($sendUnknown->status() === 200 && $sendKnown->status() === 200) {
            $this->assertSame($sendUnknown->json('message'), $sendKnown->json('message'));
        }
        // Resend OTP enumeration: same message known-unverified vs unknown.
        $unverified = $this->makeUser(['email_verified_at' => null]);
        $a = $this->postJson('/api/resend/otp', ['email' => $unverified->email]);
        $b = $this->postJson('/api/resend/otp', ['email' => 'ghost@example.com']);
        $this->assertSame($a->json('message'), $b->json('message'));
        // Blocked user cannot OTP-login.
        $blocked = $this->makeUser(['is_blocked' => 1, 'email_verified_at' => null,
            'otp' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(5), 'otp_purpose' => 'email_verification']);
        $this->assertContains($this->postJson('/api/verify-otp', ['email' => $blocked->email, 'otp' => '123456'])->status(), [400, 403, 429]);
    }

    public function test_password_change_and_reset_invalidate_old_tokens(): void
    {
        $user = $this->makeUser();
        $oldToken = $this->userToken($user);
        $this->getJson('/api/user/cart', $this->bearer($oldToken))->assertOk();
        // Change password (needs a fresh token issued after a second boundary is
        // simulated by backdating password_changed_at check via iat comparison).
        sleep(1);
        $this->postJson('/api/auth/user/change-password', [
            'current_password' => 'password123', 'new_password' => 'newpassword123',
            'new_password_confirmation' => 'newpassword123',
        ], $this->bearer($oldToken))->assertOk();
        $this->getJson('/api/user/cart', $this->bearer($oldToken))->assertStatus(401);
        // New login token works.
        $login = $this->postJson('/api/auth/user/login', ['email' => $user->email, 'password' => 'newpassword123']);
        $login->assertOk();
        // Wrong current password refused; weak/huge new password refused.
        $fresh = $this->userToken($user->fresh());
        $this->postJson('/api/auth/user/change-password', ['current_password' => 'wrong',
            'new_password' => 'whatever123', 'new_password_confirmation' => 'whatever123'], $this->bearer($fresh));
        $this->assertContains($this->postJson('/api/auth/user/change-password', ['current_password' => 'wrong2',
            'new_password' => 'whatever123', 'new_password_confirmation' => 'whatever123'], $this->bearer($fresh))->status(), [400, 422]);
        $this->postJson('/api/auth/user/change-password', ['current_password' => 'newpassword123',
            'new_password' => 'short', 'new_password_confirmation' => 'short'], $this->bearer($fresh))->assertStatus(422);
    }

    public function test_issue44_61_safe_url_open_redirect_angles(): void
    {
        $req = Request::create('https://api.goldenmarkstore.com/api/x', 'GET', [], [], [], [
            'HTTP_X_TENANT_DOMAIN' => 'evil.example', 'HTTP_ORIGIN' => 'https://evil.example',
        ]);
        $evil = [
            'https://evil.example/phish', '//evil.example/phish', 'https://goldenmarkstore.com@evil.example/',
            '/\\evil.example', "/\t/evil.example", "/\n/evil.example", 'javascript:alert(1)', 'data:text/html,x',
            'https://goldenmarkstore.com.evil.example/', 'https://evilgoldenmarkstore.com/',
            'http://goldenmarkstore.com@evil.example/', '\\\\evil.example', '/%09/evil.example',
            'https://user:pass@goldenmarkstore.com/', '',
        ];
        foreach ($evil as $url) {
            $this->assertFalse(SafeUrl::isAllowed($url, $req), $url);
        }
        foreach (['https://goldenmarkstore.com/checkout/success', 'https://www.goldenmarkstore.com/x',
                  '/checkout/success', '/verify-email?hash=abc'] as $url) {
            $this->assertTrue(SafeUrl::isAllowed($url, $req), $url);
        }
        foreach (['.evil.com/x', '@evil.com/x', '//evil.com/x', 'https://evil.com/verify-email',
                  '/verify-email/../admin', "/verify-email\t", 'verify-email'] as $v) {
            $path = SafeUrl::safePath($v);
            $this->assertStringStartsWith('/', $path);
            $this->assertStringNotContainsString('evil', $path);
            $this->assertStringNotContainsString('..', $path);
        }
        $this->assertSame('/verify-email', SafeUrl::safePath('/verify-email'));
    }

    public function test_issue71_address_one_word_idor_and_default_race(): void
    {
        $user = $this->makeUser(); $other = $this->makeUser();
        $h = $this->bearer($this->userToken($user));
        $payload = ['first_name' => 'Madonna', 'last_name' => '', 'email' => 'm@example.com', 'phone' => '1',
            'street_address' => '1 St', 'city' => 'NYC', 'state' => 'NY', 'zip_code' => '10001', 'country' => 'US'];
        $r = $this->postJson('/api/user/addresses', $payload, $h);
        $r->assertOk();
        $id = $r->json('data.id');
        $this->assertSame('', (string) DB::table('addresses')->where('id', $id)->value('last_name'));
        // Null last_name, missing last_name also save.
        $this->postJson('/api/user/addresses', array_merge($payload, ['last_name' => null]), $h)->assertOk();
        $noLast = $payload; unset($noLast['last_name']);
        $this->postJson('/api/user/addresses', $noLast, $h)->assertOk();
        // IDOR update/delete/list.
        $oh = $this->bearer($this->userToken($other));
        $this->putJson("/api/user/addresses/{$id}", ['city' => 'Hacked'], $oh)->assertStatus(404);
        $this->deleteJson("/api/user/addresses/{$id}", [], $oh)->assertStatus(404);
        $list = $this->getJson('/api/user/addresses', $oh);
        $this->assertStringNotContainsString('Madonna', $list->getContent());
        $this->getJson('/api/user/addresses')->assertStatus(401);
        // Default flag: exactly one default after sequential sets.
        $a = $this->postJson('/api/user/addresses', array_merge($payload, ['is_default' => true]), $h)->json('data.id');
        $b = $this->postJson('/api/user/addresses', array_merge($payload, ['is_default' => true]), $h)->json('data.id');
        $this->assertSame(1, DB::table('addresses')->where('user_id', $user->id)->where('is_default', 1)->count());
        $this->assertSame($b, (int) DB::table('addresses')->where('user_id', $user->id)->where('is_default', 1)->value('id'));
        // Boundary: oversized / junk types refused, mass-assignment user_id ignored.
        $this->postJson('/api/user/addresses', array_merge($payload, ['first_name' => str_repeat('A', 300)]), $h)->assertStatus(422);
        $r2 = $this->postJson('/api/user/addresses', array_merge($payload, ['user_id' => $other->id, 'is_admin' => true]), $h);
        $r2->assertOk();
        $this->assertSame($user->id, (int) DB::table('addresses')->where('id', $r2->json('data.id'))->value('user_id'));
    }

    public function test_issue41_reviews_verified_purchase_once_moderation(): void
    {
        $user = $this->makeUser(); $other = $this->makeUser();
        $p = $this->makeProduct();
        $h = $this->bearer($this->userToken($user));
        // No purchase / guest / boundary ratings.
        $this->postJson('/api/ecommerce/reviews', ['product_id' => $p->id, 'rating' => 5])->assertStatus(401);
        $this->postJson('/api/ecommerce/reviews', ['product_id' => $p->id, 'rating' => 5], $h)->assertStatus(422);
        $order = $this->makeOrder(['user_id' => $user->id, 'status' => 'delivered', 'delivery_status' => 'delivered'],
            [['product_id' => $p->id]]);
        foreach ([0, 6, -1, 3.5, 'five', null] as $rating) {
            $this->postJson('/api/ecommerce/reviews', ['product_id' => $p->id, 'rating' => $rating], $h)->assertStatus(422);
        }
        $r = $this->postJson('/api/ecommerce/reviews',
            ['product_id' => $p->id, 'rating' => 5, 'comment' => '<script>alert(1)</script>Great'], $h);
        $r->assertStatus(201);
        $this->assertSame('pending', DB::table('reviews')->value('status'), 'moderation first');
        $this->assertStringNotContainsString('<script', (string) DB::table('reviews')->value('comment'));
        // Duplicate (double-submit) refused; pending review not public.
        $this->postJson('/api/ecommerce/reviews', ['product_id' => $p->id, 'rating' => 1], $h)->assertStatus(422);
        $pub = $this->getJson("/api/ecommerce/products/{$p->id}/reviews");
        $pub->assertOk();
        $this->assertStringNotContainsString('Great', $pub->getContent());
        // Other user without purchase cannot review; completed order can.
        $this->postJson('/api/ecommerce/reviews', ['product_id' => $p->id, 'rating' => 5],
            $this->bearer($this->userToken($other)))->assertStatus(422);
        $p2 = $this->makeProduct();
        $this->makeOrder(['user_id' => $other->id, 'status' => 'completed', 'delivery_status' => 'completed'],
            [['product_id' => $p2->id]]);
        $this->postJson('/api/ecommerce/reviews', ['product_id' => $p2->id, 'rating' => 4],
            $this->bearer($this->userToken($other)))->assertStatus(201);
    }

    public function test_login_register_enumeration_and_case(): void
    {
        $user = $this->makeUser(['email' => 'case@example.com']);
        // Wrong password vs unknown email: same status/message.
        $a = $this->postJson('/api/auth/user/login', ['email' => 'case@example.com', 'password' => 'wrongpass']);
        $b = $this->postJson('/api/auth/user/login', ['email' => 'ghost@example.com', 'password' => 'wrongpass']);
        $this->assertSame($a->status(), $b->status());
        $this->assertSame($a->json('message'), $b->json('message'));
        // Case-variant login works for the same account; case-variant register cannot duplicate.
        $this->postJson('/api/auth/user/login', ['email' => 'CASE@example.com', 'password' => 'password123'])->assertOk();
        $this->postJson('/api/auth/user/register', ['name' => 'Dup', 'email' => 'Case@Example.com',
            'password' => 'password123', 'password_confirmation' => 'password123'])->assertStatus(422);
        $this->assertSame(1, DB::table('users')->whereRaw('LOWER(email) = ?', ['case@example.com'])->count());
        // Blocked/inactive only revealed after correct password.
        $blocked = $this->makeUser(['is_blocked' => 1]);
        $this->postJson('/api/auth/user/login', ['email' => $blocked->email, 'password' => 'wrongpass'])->assertStatus(401);
        $this->postJson('/api/auth/user/login', ['email' => $blocked->email, 'password' => 'password123'])->assertStatus(403);
        // Register boundary: weak/huge password, junk email, mass assignment role.
        foreach ([
            ['name' => 'X', 'email' => 'bad', 'password' => 'password123', 'password_confirmation' => 'password123'],
            ['name' => 'X', 'email' => 'x9@example.com', 'password' => 'short', 'password_confirmation' => 'short'],
            ['name' => 'X', 'email' => 'x9@example.com', 'password' => str_repeat('a', 500), 'password_confirmation' => str_repeat('a', 500)],
        ] as $bad) {
            $this->postJson('/api/auth/user/register', $bad)->assertStatus(422);
        }
        $r = $this->postJson('/api/auth/user/register', ['name' => 'New', 'email' => 'new@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'admin', 'is_blocked' => false]);
        $r->assertStatus(201);
        $this->assertSame('user', DB::table('users')->where('email', 'new@example.com')->value('role'));
    }
}
