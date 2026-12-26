<?php
namespace Tests\Feature\Adversarial;

use App\Support\LoginToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Issue 11: a logout really ends the login, and shorter logins are renewed while they are used. */
class LoginEndTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Mail::fake();
    }

    /** Same as a browser: the login is only in the cookie. */
    private function withLogin(string $method, string $url, string $cookie, string $token)
    {
        return $this->call($method, $url, [], [$cookie => $token], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    private function cookieValue($response, string $name): ?string
    {
        $value = null;
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                $value = in_array($cookie->getValue(), [null, '', 'deleted'], true) ? null : $cookie->getValue();
            }
        }

        return $value;
    }

    private function login(string $guard, int $minutes): string
    {
        JWTAuth::factory()->setTTL($minutes);

        return $guard === 'admin' ? $this->adminToken($this->makeAdmin()) : $this->userToken($this->makeUser());
    }

    /** The next call starts like a real one: nothing is left over in memory from the call before. */
    private function newProcess(): void
    {
        foreach (['tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.manager', 'tymon.jwt.blacklist', 'tymon.jwt.parser', 'tymon.jwt.payload.factory', 'tymon.jwt.claim.factory'] as $name) {
            $this->app->forgetInstance($name);
            \Illuminate\Support\Facades\Facade::clearResolvedInstance($name);
        }
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->assertSame([], JWTAuth::getCustomClaims());
    }

    private function claims(string $token): array
    {
        return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    public function test_a_copied_token_is_dead_after_logout(): void
    {
        foreach (['user' => '/api/user/cart', 'admin' => '/api/admin/orders'] as $guard => $address) {
            $token = $this->login($guard, 60);
            $this->getJson($address, $this->bearer($token))->assertOk();
            $this->withLogin('POST', "/api/auth/{$guard}/logout", "{$guard}_token", $token)->assertOk();

            $this->getJson($address, $this->bearer($token))->assertStatus(401);
            $this->getJson("/api/auth/{$guard}/me", $this->bearer($token))->assertStatus(401);
            $this->postJson("/api/auth/{$guard}/refresh", [], $this->bearer($token))->assertStatus(401);
            // Emptying the cache (button in the admin panel) must not bring it back.
            Cache::flush();
            $this->getJson($address, $this->bearer($token))->assertStatus(401);
        }
    }

    public function test_a_renewed_login_keeps_its_claims_and_is_accepted(): void
    {
        foreach (['user' => '/api/user/cart', 'admin' => '/api/admin/orders'] as $guard => $address) {
            $who = $guard === 'admin' ? $this->makeAdmin() : $this->makeUser();
            foreach (['refresh', 'me'] as $way) {
                $this->newProcess();
                $login = $this->postJson("/api/auth/{$guard}/login", ['email' => $who->email, 'password' => 'password123']);
                $old = $this->cookieValue($login->assertOk(), "{$guard}_token");

                // At the refresh address after the end, or at "me" in the second half of its time.
                $this->travel((int) (LoginToken::minutes($guard) * ($way === 'refresh' ? 1.1 : 0.6)))->minutes();
                $this->newProcess();
                $answer = $this->withLogin($way === 'me' ? 'GET' : 'POST', "/api/auth/{$guard}/{$way}", "{$guard}_token", $old);
                $new = $this->cookieValue($answer->assertOk(), "{$guard}_token");

                $this->assertNotEmpty($new, "{$guard} {$way}");
                $this->assertNotSame($old, $new);
                foreach (['guard', 'tenant_db', 'sub', 'prv', 'iat'] as $claim) {
                    $this->assertSame($this->claims($old)[$claim], $this->claims($new)[$claim] ?? null, "{$guard} {$way} {$claim}");
                }
                foreach ([$address, "/api/auth/{$guard}/me"] as $page) {
                    $this->newProcess();
                    $this->withLogin('GET', $page, "{$guard}_token", $new)->assertOk();
                }
                $this->travelBack();
            }
        }
    }

    public function test_an_expired_login_is_renewed_but_not_after_logout(): void
    {
        foreach (['user', 'admin'] as $guard) {
            $token = $this->login($guard, 60);
            $this->travel(2)->hours();

            $me = $this->withLogin('GET', "/api/auth/{$guard}/me", "{$guard}_token", $token);
            $me->assertStatus(401);
            if ($guard === 'user') {
                // The shop now asks for a new token, so the cookie must still be there.
                $this->assertNull($this->cookieValue($me, 'user_token'));
                $this->assertSame([], $me->headers->getCookies());
            }

            $this->newProcess();
            $renewed = $this->withLogin('POST', "/api/auth/{$guard}/refresh", "{$guard}_token", $token);
            $renewed->assertOk();
            $new = $this->cookieValue($renewed, "{$guard}_token");
            $this->assertNotEmpty($new);
            $this->assertSame($guard, $this->claims($new)['guard']);
            $this->assertSame('testdb_goldenmark', $this->claims($new)['tenant_db']);
            $this->withLogin('GET', "/api/auth/{$guard}/me", "{$guard}_token", $new)->assertOk();

            // Logout with a token that is already over ends the renewal too.
            $this->travel(30)->days();
            $late = $this->login($guard, 60);
            $this->travel(2)->hours();
            $this->withLogin('POST', "/api/auth/{$guard}/logout", "{$guard}_token", $late)->assertOk();
            $this->withLogin('POST', "/api/auth/{$guard}/refresh", "{$guard}_token", $late)->assertStatus(401);
            $this->travelBack();
        }
    }

    public function test_a_login_in_use_is_renewed_but_ends_after_its_full_time(): void
    {
        foreach (['user' => [10080, 43200], 'admin' => [720, 10080]] as $guard => [$minutes, $session]) {
            $token = $this->login($guard, LoginToken::minutes($guard));
            $start = now();
            $this->assertSame($minutes * 60, $this->claims($token)['exp'] - $this->claims($token)['iat']);
            $this->assertNull($this->cookieValue($this->withLogin('GET', "/api/auth/{$guard}/me", "{$guard}_token", $token), "{$guard}_token"));

            // Used every few hours: always signed in, with the same start time.
            while (now()->diffInMinutes($start, true) + $minutes * 0.6 < $session) {
                $this->travel((int) ($minutes * 0.6))->minutes();
                $this->newProcess();
                $me = $this->withLogin('GET', "/api/auth/{$guard}/me", "{$guard}_token", $token);
                $me->assertOk();
                $token = $this->cookieValue($me, "{$guard}_token") ?: $token;
            }
            $this->assertSame($start->timestamp, $this->claims($token)['iat']);
            $this->travel($minutes + 1)->minutes();
            $this->withLogin('GET', "/api/auth/{$guard}/me", "{$guard}_token", $token)->assertStatus(401);
            $this->withLogin('POST', "/api/auth/{$guard}/refresh", "{$guard}_token", $token)->assertStatus(401);
            $this->travelBack();
        }
    }

    public function test_old_long_logins_are_shortened(): void
    {
        $token = $this->login('admin', 43200);
        $me = $this->withLogin('GET', '/api/auth/admin/me', 'admin_token', $token);
        $me->assertOk();
        $new = $this->cookieValue($me, 'admin_token');
        $this->assertEqualsWithDelta(720 * 60, $this->claims($new)['exp'] - time(), 5);
        // A page that is still loading with the old token works for some seconds, then no more.
        $this->getJson('/api/admin/orders', $this->bearer($token))->assertOk();
        $this->travel(1)->minutes();
        $this->getJson('/api/admin/orders', $this->bearer($token))->assertStatus(401);
        $this->getJson('/api/admin/orders', $this->bearer($new))->assertOk();
    }

    public function test_login_answers_use_the_short_times(): void
    {
        $admin = $this->makeAdmin();
        $user = $this->makeUser();
        foreach (['admin' => [$admin, 720], 'user' => [$user, 10080]] as $guard => [$who, $minutes]) {
            JWTAuth::factory()->setTTL((int) config('jwt.ttl')); // every real request starts like this
            $answer = $this->postJson("/api/auth/{$guard}/login", ['email' => $who->email, 'password' => 'password123']);
            $answer->assertOk();
            $claims = $this->claims($this->cookieValue($answer, "{$guard}_token"));
            $this->assertSame($minutes * 60, $claims['exp'] - $claims['iat'], $guard);
        }
    }

    public function test_the_blacklist_can_not_be_switched_off_by_a_store_setting(): void
    {
        DB::table('system_settings')->insert([
            ['key' => 'JWT_BLACKLIST_ENABLED', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'JWT_TTL', 'value' => '99999999', 'created_at' => now(), 'updated_at' => now()],
        ]);
        Cache::flush();
        app(\App\Services\TenantSettingsLoader::class)->applyForCurrentTenant();
        $this->assertTrue(config('jwt.blacklist_enabled'));
        $this->assertSame(10080, config('jwt.ttl'));
        $this->assertStringNotContainsString("env('JWT_BLACKLIST_ENABLED'", file_get_contents(config_path('jwt.php')));
    }

    public function test_each_store_has_its_own_list_even_before_the_table_exists(): void
    {
        Schema::drop('token_blacklists');
        $token = $this->login('user', 60);
        $this->withLogin('POST', '/api/auth/user/logout', 'user_token', $token)->assertOk();
        $this->getJson('/api/auth/user/me', $this->bearer($token))->assertStatus(401);

        $storage = new \App\Support\JwtBlacklistStorage();
        $jti = $this->claims($token)['jti'];
        $this->assertNotNull($storage->get($jti));
        Config::set('tenants.current_database', 'testdb_pet');
        Config::set('database.connections.mysql.database', 'testdb_pet');
        $this->assertNull($storage->get($jti));
    }

    public function test_logout_says_so_when_the_login_could_not_be_ended(): void
    {
        foreach (['user', 'admin'] as $guard) {
            $token = $this->login($guard, 60);
            $broken = \Mockery::mock(\App\Support\JwtBlacklistStorage::class)->makePartial();
            $broken->shouldReceive('add')->andThrow(new \RuntimeException('disk full'));
            $broken->shouldReceive('forever')->andThrow(new \RuntimeException('disk full'));
            $list = new \Tymon\JWTAuth\Blacklist($broken);
            $property = new \ReflectionProperty(\Tymon\JWTAuth\Manager::class, 'blacklist');
            $property->setValue(JWTAuth::manager(), $list);

            $answer = $this->withLogin('POST', "/api/auth/{$guard}/logout", "{$guard}_token", $token);
            $answer->assertStatus(500);
            $this->assertStringContainsString('could not be ended', $answer->json('message'));
            $this->assertNull($this->cookieValue($answer, "{$guard}_token"));
            $this->assertNotEmpty($answer->headers->getCookies()); // removed in the browser anyway
        }
    }
}
