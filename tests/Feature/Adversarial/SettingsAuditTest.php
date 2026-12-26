<?php

namespace Tests\Feature\Adversarial;

use App\Models\SiteSetting;
use App\Models\SystemSetting;
use App\Services\TenantSettingsLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Audit of 25 Dec 2026: issues 12, 146 and 147. */
class SettingsAuditTest extends TestCase
{
    use AdversarialHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdversarial();
        Cache::flush();
    }

    private function auth(): array
    {
        return $this->bearer($this->adminToken($this->makeAdmin()));
    }

    private function save(string $group, array $settings, array $extra = [])
    {
        return $this->postJson('/api/admin/settings/site-settings/update', ['group' => $group, 'settings' => $settings] + $extra, $this->auth());
    }

    public static function internalKeys(): array
    {
        return array_map(fn ($key) => [$key], [
            'app.name', 'app.debug', 'tenants.current_database', 'tenants', 'database.default', 'auth.guards', 'jwt.secret',
            'jwt.blacklist_enabled', 'JWT_BLACKLIST_ENABLED', 'JWT_TTL', 'queue.default', 'session.domain', 'filesystems.default', 'cors.allowed_origins', 'invented',
        ]);
    }

    #[DataProvider('internalKeys')]
    public function test_internal_configuration_cannot_be_saved_or_loaded_as_a_setting(string $key): void
    {
        $this->postJson('/api/admin/system-setting', [['key' => $key, 'value' => 'Test']], $this->auth())->assertStatus(422);
        $this->assertSame(0, SystemSetting::count());

        // A row that is already in the table (saved before the fix) has no effect.
        $before = config()->all();
        SystemSetting::setValue($key, 'Test');
        TenantSettingsLoader::applyForCurrentTenant();
        $this->assertSame(data_get($before, $key), config($key));
        $this->assertSame($before['tenants'], config('tenants'));
        $this->assertSame($before['jwt'], config('jwt'));
    }

    public function test_known_system_settings_still_work(): void
    {
        $this->postJson('/api/admin/system-setting', [
            ['key' => 'TWILIO_SID', 'value' => 'sid_1'], ['key' => 'has_STRIPE_SECRET', 'value' => 'true'], ['key' => 'site_name', 'value' => 'Shop'],
        ], $this->auth())->assertOk();

        TenantSettingsLoader::applyForCurrentTenant();
        $this->assertSame('sid_1', config('services.twilio.sid'));
        $this->assertSame(['TWILIO_SID', 'site_name'], SystemSetting::orderBy('id')->pluck('key')->all());
    }

    public function test_only_known_site_settings_are_stored(): void
    {
        DB::table('site_settings')->insert(['key' => 'has_has_stripe_secret_key', 'value' => '1', 'group' => 'payments']);

        $this->save('payments', ['cod_enabled' => '0', 'stripe_secret_key' => 'sk_test_1', 'has_stripe_secret_key' => 'true', 'invented' => 'x', 'mail_host' => 'x'])
            ->assertOk();
        $this->save('payments', ['stripe_secret_key' => '', 'has_stripe_secret_key' => 'true'])->assertOk();

        $this->assertSame(['cod_enabled', 'has_has_stripe_secret_key', 'stripe_secret_key'], SiteSetting::orderBy('key')->pluck('key')->all());
        $this->assertSame('sk_test_1', SiteSetting::getValue('stripe_secret_key'));

        $data = $this->getJson('/api/admin/settings/site-settings/payments', $this->auth())->assertOk()->json('data');
        $this->assertTrue($data['has_stripe_secret_key']);
        $this->assertArrayNotHasKey('stripe_secret_key', $data);
        $this->assertSame([], array_filter(array_keys($data), fn ($k) => str_starts_with($k, 'has_has_')));
    }

    public function test_a_saved_secret_can_be_removed_on_purpose(): void
    {
        $this->save('email', ['mail_password' => 'secret-1', 'mail_host' => 'smtp.example.com'])->assertOk();
        $this->assertSame('secret-1', SystemSetting::getValue('MAIL_PASSWORD'));

        // mail_host is no secret and unknown names are ignored.
        $this->save('email', [], ['clear_secrets' => ['mail_password', 'mail_host', 'stripe_secret_key']])->assertOk();

        $this->assertSame('', SiteSetting::getValue('mail_password'));
        $this->assertSame('', SystemSetting::getValue('MAIL_PASSWORD'));
        $this->assertSame('smtp.example.com', SiteSetting::getValue('mail_host'));
    }

    public function test_a_list_of_keys_can_be_saved(): void
    {
        $this->save('ai', ['gemini_api_key' => 'k1', 'gemini_api_keys_list' => [['name' => 'a', 'api_key' => 'k1']]])->assertOk();
        $this->assertSame('k1', SiteSetting::getValue('gemini_api_keys_list')[0]['api_key']);
    }

    public function test_env_is_only_read_in_config_files(): void
    {
        config(['mail.admin_address' => 'owner@example.com', 'app.frontend_url' => 'https://shop.example.com', 'tenants.current_domain' => null, 'tenants.domains' => []]);

        $this->assertSame('https://shop.example.com', app(\App\Services\TenantSitemapService::class)->resolveStorefrontBaseUrl());

        foreach (['ContactMessageController' => 'Http/Controllers/Common/SupportAndConnect', 'TenantSitemapService' => 'Services',
            'GoogleAuthService' => 'Services/Login', 'OrderRefundService' => 'Services', 'QuickPaymentController' => 'Http/Controllers'] as $class => $dir) {
            $this->assertDoesNotMatchRegularExpression('/\benv\(/', file_get_contents(app_path("{$dir}/{$class}.php")), $class);
        }
    }
}
