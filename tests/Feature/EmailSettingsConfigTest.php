<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\Settings\AdminSiteSettingController;
use App\Mail\PasswordResetMail;
use App\Models\SiteSetting;
use App\Models\SystemSetting;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\TenantSettingsLoader;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmailSettingsConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        // Clear phpunit.xml's MAIL_MAILER=array kill-switch so these tests
        // exercise DB and fallback SMTP configuration (L7).
        Config::set('mail.env_mailer', null);
        Config::set('mail.env_host', null);

        Config::set('tenants.domains', [
            'goldenmarkstore.com' => 'mustgyyu_zsi_ecommerce_db',
            'localhost' => 'goldenmarkstore_db',
        ]);
        Config::set('tenants.fallback', 'goldenmarkstore_db');
        Config::set('tenants.original_default_database', 'goldenmarkstore_db');
        Config::set('tenants.current_database', 'mustgyyu_zsi_ecommerce_db');
        Config::set('tenants.current_domain', 'goldenmarkstore.com');

        Schema::dropIfExists('site_settings');
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('allowed_origins');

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
    }

    public function test_site_settings_email_config_overrides_stale_system_settings_and_sets_tls_scheme(): void
    {
        // Stale defaults in system_settings (old PrivateEmail config)
        SystemSetting::setValue('MAIL_MAILER', 'smtp');
        SystemSetting::setValue('MAIL_HOST', 'mail.privateemail.com');
        SystemSetting::setValue('MAIL_PORT', '465');
        SystemSetting::setValue('MAIL_ENCRYPTION', 'ssl');
        SystemSetting::setValue('MAIL_USERNAME', 'developer@zsi.ai');
        SystemSetting::setValue('MAIL_PASSWORD', 'old-secret');
        SystemSetting::setValue('MAIL_FROM_ADDRESS', 'developer@zsi.ai');
        SystemSetting::setValue('MAIL_FROM_NAME', 'Ecommerce');

        // Admin Panel Email (SMTP) settings saved to site_settings (Brevo config)
        SiteSetting::setValue('mail_mailer', 'smtp', 'email');
        SiteSetting::setValue('mail_host', 'smtp-relay.brevo.com', 'email');
        SiteSetting::setValue('mail_port', '587', 'email');
        SiteSetting::setValue('mail_encryption', 'tls', 'email');
        SiteSetting::setValue('mail_username', 'c70de9001@smtp-brevo.com', 'email');
        SiteSetting::setValue('mail_password', 'brevo-secret', 'email');
        SiteSetting::setValue('mail_from_address', 'no-reply@goldenmarkstore.com', 'email');
        SiteSetting::setValue('mail_from_name', 'GoldenmartStore', 'email');

        TenantSettingsLoader::applyForCurrentTenant();

        $this->assertSame('smtp', Config::get('mail.default'));
        $this->assertSame('smtp-relay.brevo.com', Config::get('mail.mailers.smtp.host'));
        $this->assertSame(587, Config::get('mail.mailers.smtp.port'));
        $this->assertSame('smtp', Config::get('mail.mailers.smtp.scheme'));
        $this->assertSame('tls', Config::get('mail.mailers.smtp.encryption'));
        $this->assertSame('c70de9001@smtp-brevo.com', Config::get('mail.mailers.smtp.username'));
        $this->assertSame('brevo-secret', Config::get('mail.mailers.smtp.password'));
        $this->assertSame('no-reply@goldenmarkstore.com', Config::get('mail.from.address'));
        $this->assertSame('GoldenmartStore', Config::get('mail.from.name'));
    }

    public function test_ssl_encryption_with_port_465_sets_smtps_scheme(): void
    {
        SiteSetting::setValue('mail_mailer', 'smtp', 'email');
        SiteSetting::setValue('mail_host', 'mail.privateemail.com', 'email');
        SiteSetting::setValue('mail_port', '465', 'email');
        SiteSetting::setValue('mail_encryption', 'ssl', 'email');
        SiteSetting::setValue('mail_username', 'support@goldenmarkstore.com', 'email');
        SiteSetting::setValue('mail_password', 'secret', 'email');
        SiteSetting::setValue('mail_from_address', 'support@goldenmarkstore.com', 'email');
        SiteSetting::setValue('mail_from_name', 'GoldenMark', 'email');

        TenantSettingsLoader::applyForCurrentTenant();

        $this->assertSame('smtps', Config::get('mail.mailers.smtp.scheme'));
        $this->assertSame(465, Config::get('mail.mailers.smtp.port'));
        $this->assertSame('ssl', Config::get('mail.mailers.smtp.encryption'));
    }

    public function test_updating_site_setting_clears_email_cache_for_subsequent_apply(): void
    {
        SiteSetting::setValue('mail_mailer', 'smtp', 'email');
        SiteSetting::setValue('mail_host', 'smtp-relay.brevo.com', 'email');
        SiteSetting::setValue('mail_port', '587', 'email');
        SiteSetting::setValue('mail_from_address', 'first@goldenmarkstore.com', 'email');
        SiteSetting::setValue('mail_from_name', 'First Name', 'email');

        TenantSettingsLoader::applyForCurrentTenant();
        $this->assertSame('first@goldenmarkstore.com', Config::get('mail.from.address'));

        SiteSetting::setValue('mail_from_address', 'second@goldenmarkstore.com', 'email');
        SiteSetting::setValue('mail_from_name', 'Second Name', 'email');

        TenantSettingsLoader::applyForCurrentTenant();
        $this->assertSame('second@goldenmarkstore.com', Config::get('mail.from.address'));
        $this->assertSame('Second Name', Config::get('mail.from.name'));
    }

    public function test_admin_site_setting_controller_syncs_and_falls_back_for_email_group(): void
    {
        SystemSetting::setValue('MAIL_HOST', 'mail.privateemail.com');
        SystemSetting::setValue('MAIL_FROM_ADDRESS', 'fallback@zsi.ai');

        $controller = app(AdminSiteSettingController::class);

        // Index falls back to system_settings when site_settings email rows do not exist
        $indexResponse = $controller->index('email');
        $indexData = $indexResponse->getData(true);
        $this->assertTrue($indexData['success']);
        $this->assertSame('mail.privateemail.com', $indexData['data']['mail_host']);
        $this->assertSame('fallback@zsi.ai', $indexData['data']['mail_from_address']);

        // Update mirrors into system_settings and applies immediately
        $request = Request::create('/api/admin/settings/site-settings/update', 'POST', [
            'group' => 'email',
            'settings' => [
                'mail_mailer' => 'smtp',
                'mail_host' => 'smtp-relay.brevo.com',
                'mail_port' => '587',
                'mail_encryption' => 'tls',
                'mail_username' => 'c70de9001@smtp-brevo.com',
                'mail_password' => 'brevo-pass',
                'mail_from_address' => 'no-reply@goldenmarkstore.com',
                'mail_from_name' => 'GoldenmartStore',
            ],
        ]);

        $updateResponse = $controller->update($request);
        $this->assertTrue($updateResponse->getData(true)['success']);

        $this->assertSame('smtp-relay.brevo.com', SystemSetting::getValue('MAIL_HOST'));
        $this->assertSame('no-reply@goldenmarkstore.com', SystemSetting::getValue('MAIL_FROM_ADDRESS'));
        $this->assertSame('GoldenmartStore', SystemSetting::getValue('MAIL_FROM_NAME'));

        $this->assertSame('smtp-relay.brevo.com', Config::get('mail.mailers.smtp.host'));
        $this->assertSame('no-reply@goldenmarkstore.com', Config::get('mail.from.address'));
        $this->assertSame('GoldenmartStore', Config::get('mail.from.name'));
        $this->assertSame('smtp', Config::get('mail.mailers.smtp.scheme'));
    }

    public function test_falls_back_to_default_zsi_smtp_when_no_email_settings_exist(): void
    {
        Config::set('mail.fallback.password', 'env-secret');

        TenantSettingsLoader::applyForCurrentTenant();

        $this->assertSame('smtp', Config::get('mail.default'));
        $this->assertSame('mail.privateemail.com', Config::get('mail.mailers.smtp.host'));
        $this->assertSame(465, Config::get('mail.mailers.smtp.port'));
        $this->assertSame('ssl', Config::get('mail.mailers.smtp.encryption'));
        $this->assertSame('smtps', Config::get('mail.mailers.smtp.scheme'));
        $this->assertSame('developer@zsi.ai', Config::get('mail.mailers.smtp.username'));
        $this->assertSame('env-secret', Config::get('mail.mailers.smtp.password'));
        $this->assertSame('developer@zsi.ai', Config::get('mail.from.address'));
        $this->assertSame('Ecommerce', Config::get('mail.from.name'));
    }

    public function test_webp_email_logo_is_converted_to_png_and_embedded_inline_in_sent_email(): void
    {
        $img = imagecreatetruecolor(10, 10);
        ob_start();
        imagewebp($img);
        $webpBytes = (string) ob_get_clean();
        imagedestroy($img);

        Http::fake([
            'https://cdn.example.com/logo.webp' => Http::response($webpBytes, 200, ['Content-Type' => 'image/webp']),
        ]);

        $inline = AppServiceProvider::resolveInlineEmailLogo('https://cdn.example.com/logo.webp');
        $this->assertNotNull($inline);
        $this->assertSame('image/png', $inline['mime']);
        $this->assertSame('logo.png', $inline['name']);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $inline['data']);

        SiteSetting::setValue('store_name', 'GoldenMark');
        SiteSetting::setValue('store_url', 'https://goldenmarkstore.com');
        SiteSetting::setValue('site_logo', 'https://cdn.example.com/logo.webp');

        $user = new User(['name' => 'Nishad', 'email' => 'nishad@example.com']);
        $mailer = Mail::mailer('array');
        $mailer->getSymfonyTransport()->flush();
        $mailer->to('nishad@example.com')->send(new PasswordResetMail($user, 'https://goldenmarkstore.com/reset', '289096'));

        $messages = $mailer->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $rawMessage = $messages[0]->toString();
        $htmlBody = (string) $messages[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('src="cid:', $htmlBody);
        $this->assertStringContainsString('Content-Type: image/png', $rawMessage);
        $this->assertStringContainsString('Content-Disposition: inline', $rawMessage);
        $this->assertStringNotContainsString('https://cdn.example.com/logo.webp', $htmlBody);
    }
}
