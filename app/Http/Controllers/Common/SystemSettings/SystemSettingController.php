<?php

namespace App\Http\Controllers\Common\SystemSettings;

use Illuminate\Http\Request;
use App\Models\SiteSetting;
use App\Models\SystemSetting;
use App\Jobs\RefreshConfigCache;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Common\SystemSettingStoreRequest;

class SystemSettingController extends Controller
{
    private const SECRET_KEY_PATTERN = '/(password|passwd|secret|credential|access_key|api_key|app_key|private|token|webhook|bearer|signature|auth_key|signing_key|encryption_key|license_key)/i';

    // F4: Identifiers / public keys that must stay visible in the admin UI.
    private const NON_SECRET_KEYS = [
        'stripe_publishable_key',
        'recaptcha_site_key',
        'aws_access_key_id',
        'apple_key_id',
        'apple_team_id',
        'google_client_id',
        'apple_client_id',
        'paypal_client_id',
    ];

    private static function isSecretKey(string $key): bool
    {
        $k = strtolower(trim($key));
        if (in_array($k, self::NON_SECRET_KEYS, true)) {
            return false;
        }
        // Non-secret suffixes (webhook_url, token_expiry, *_enabled, ...) stay
        // visible unless the name itself says secret/credential/private/etc.
        if (
            preg_match('/(_url|_uri|_expiry|_expires_at|_ttl|_enabled|_mode)$/', $k)
            && !preg_match('/(secret|password|passwd|credential|bearer|private|access_key)/', $k)
        ) {
            return false;
        }
        return preg_match(self::SECRET_KEY_PATTERN, $k) === 1;
    }

    public function index()
    {
        $rawSettings = SystemSetting::all()->pluck('value', 'key')->toArray();
        $settings = [];
        foreach ($rawSettings as $key => $value) {
            if (self::isSecretKey((string) $key)) {
                $settings['has_' . $key] = !empty($value);
                continue;
            }
            $settings[$key] = $value;
        }
        return response()->json($settings);
    }

    public function storeOrUpdate(SystemSettingStoreRequest $request)
    {
        $settingsData = $request->validated();

        foreach ($settingsData as $setting) {
            if (str_starts_with($setting['key'], 'has_')) {
                continue;
            }
            // F4: Never overwrite stored secrets with blank values
            if (self::isSecretKey((string) ($setting['key'] ?? '')) && trim((string) ($setting['value'] ?? '')) === '') {
                continue;
            }
            // Update the setting in the database and clear the cache automatically
            SystemSetting::setValue($setting['key'], $setting['value']);
        }

        // Return success response
        return response()->json([
            'message' => 'System settings saved successfully and applied immediately!',
        ], 200);
    }



    public function clearCache()
    {
        try {
            // Clear and cache config
            Artisan::call('config:clear');
            Artisan::call('cache:clear');
            Artisan::call('config:cache');

            return response()->json([
                'message' => 'Cache cleared and configuration refreshed successfully!',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to clear cache.',
                'error' => \App\Support\PublicError::text($e, 'The cache could not be cleared.'),
            ], 500);
        }
    }

    public function getPublicSettings()
    {
        $safeKeys = [
            'google_auth_enabled',
            'google_client_id',
            'google_login_flow',
            'apple_auth_enabled',
            'apple_client_id',
            'apple_login_flow',
            'apple_redirect_uri',
            'app_name',
            'store_name',
            'store_tagline',
            'site_name',
            'app_logo',
            'site_logo',
            'site_favicon',
            'primary_color',
            'support_email'
        ];

        $systemSettings = SystemSetting::whereIn('key', $safeKeys)->pluck('value', 'key')->toArray();

        $siteSettingsModels = SiteSetting::whereIn('key', $safeKeys)->get();
        $siteSettings = [];
        foreach ($siteSettingsModels as $s) {
            $siteSettings[$s->key] = is_array($s->value) ? json_encode($s->value) : (string) $s->value;
        }

        $settings = array_merge($systemSettings, $siteSettings);

        // #38: never leak placeholder example apple_redirect_uri to the storefront.
        $appleRedirectUri = strtolower(trim((string) ($settings['apple_redirect_uri'] ?? '')));
        if (
            $appleRedirectUri !== ''
            && (str_contains($appleRedirectUri, 'your-storefront-domain')
                || preg_match('#^https?://[^/]+\.example(/|$)#', $appleRedirectUri))
        ) {
            $settings['apple_redirect_uri'] = '';
        }

        return response()->json($settings);
    }
}
