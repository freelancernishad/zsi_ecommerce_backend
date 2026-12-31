<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use App\Models\SystemSetting;
use App\Services\TenantSettingsLoader;
use App\Support\SettingKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AdminSiteSettingController extends Controller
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

    private static function isBlank(mixed $value): bool
    {
        return is_array($value) ? $value === [] : trim((string) ($value ?? '')) === '';
    }

    private const EMAIL_SETTING_MAP = [
        'mail_mailer' => 'MAIL_MAILER',
        'mail_host' => 'MAIL_HOST',
        'mail_port' => 'MAIL_PORT',
        'mail_username' => 'MAIL_USERNAME',
        'mail_password' => 'MAIL_PASSWORD',
        'mail_encryption' => 'MAIL_ENCRYPTION',
        'mail_from_address' => 'MAIL_FROM_ADDRESS',
        'mail_from_name' => 'MAIL_FROM_NAME',
    ];
    /**
     * Display a listing of site settings by group.
     *
     * @param string $group
     * @return \Illuminate\Http\JsonResponse
     */
    public function index($group = 'general')
    {
        $settings = SiteSetting::where('group', $group)->get();
        
        // Transform to key-value object for easier frontend consumption, masking secrets (F4)
        $formattedSettings = [];
        foreach ($settings as $setting) {
            // Flags an older admin panel sent back and stored by mistake (issue 146).
            if (str_starts_with((string) $setting->key, 'has_')) {
                continue;
            }
            if ($group === 'walmart' && in_array($setting->key, [
                'walmart_client_secret',
                'walmart_access_token',
                'walmart_private_key',
                'walmart_api_key',
            ], true)) {
                $formattedSettings['has_' . str_replace('walmart_', '', $setting->key)] = !empty($setting->value);
                continue;
            }
            if (self::isSecretKey((string) $setting->key)) {
                $formattedSettings['has_' . $setting->key] = !empty($setting->value);
                continue;
            }
            $formattedSettings[$setting->key] = $setting->value;
        }

        if ($group === 'amazon' && !array_key_exists('amazon_sync_on_product_view', $formattedSettings)) {
            $jitSetting = SiteSetting::where('group', 'amazon_sync')
                ->where('key', 'jit_on_product_view')
                ->first();
            $jitRaw = $jitSetting ? $jitSetting->value : '0';
            $formattedSettings['amazon_sync_on_product_view'] = in_array((string) $jitRaw, ['1', 'true'], true) ? '1' : '0';
        }

        if ($group === 'email') {
            $systemEmailSettings = SystemSetting::whereIn('key', array_values(self::EMAIL_SETTING_MAP))
                ->pluck('value', 'key');

            foreach (self::EMAIL_SETTING_MAP as $siteKey => $sysKey) {
                if (self::isSecretKey($siteKey)) {
                    if (!array_key_exists('has_' . $siteKey, $formattedSettings)) {
                        $fallback = $systemEmailSettings->get($sysKey);
                        $formattedSettings['has_' . $siteKey] = $fallback !== null && (string) $fallback !== '';
                    }
                    continue;
                }
                $current = $formattedSettings[$siteKey] ?? null;
                if ($current === null || trim((string) $current) === '') {
                    $fallback = $systemEmailSettings->get($sysKey);
                    if ($fallback !== null && (string) $fallback !== '') {
                        $formattedSettings[$siteKey] = (string) $fallback;
                    }
                }
            }
        }

        return response()->json([
            'success' => true,
            'group' => $group,
            'data' => $formattedSettings,
        ]);
    }

    /**
     * Update site settings in bulk.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request)
    {
        $clearSecrets = $request->input('clear_secrets', []);
        $settingsData = $request->input('settings', $request->has('clear_secrets') ? [] : null);
        $group = $request->input('group', 'general');

        if (!is_array($settingsData) || !is_array($clearSecrets) || !is_string($group) || trim($group) === '' || strlen($group) > 100) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid settings payload or group.',
            ], 422);
        }

        // Only known settings are stored. has_* are our own "a secret is saved" flags.
        $knownKeys = array_flip(SettingKeys::forSiteGroup($group));
        $ignoredKeys = array_values(array_filter(
            array_keys(array_diff_key($settingsData, $knownKeys)),
            fn ($key) => !str_starts_with((string) $key, 'has_')
        ));
        if ($ignoredKeys) {
            Log::warning('Unknown site settings were not saved.', ['group' => $group, 'keys' => $ignoredKeys]);
        }
        $settingsData = array_intersect_key($settingsData, $knownKeys);
        $clearSecrets = array_values(array_filter(
            $clearSecrets,
            fn ($key) => is_string($key) && isset($knownKeys[$key]) && self::isSecretKey($key)
        ));

        // #38: never persist placeholder example or malformed Apple redirect URI.
        if (is_array($settingsData) && array_key_exists('apple_redirect_uri', $settingsData)) {
            $redirectUri = trim((string) ($settingsData['apple_redirect_uri'] ?? ''));
            $settingsData['apple_redirect_uri'] = $redirectUri;

            if ($redirectUri !== '') {
                $parts = parse_url($redirectUri);
                $host = strtolower((string) ($parts['host'] ?? ''));
                $isPlaceholder = $host === 'your-storefront-domain.example'
                    || str_ends_with($host, '.example')
                    || str_contains($host, 'your-storefront-domain');
                $isValid = filter_var($redirectUri, FILTER_VALIDATE_URL) !== false
                    && ($parts['scheme'] ?? '') === 'https'
                    && $host !== ''
                    && $host !== 'localhost'
                    && !$isPlaceholder
                    && ($parts['path'] ?? '') === '/callback'
                    && empty($parts['query'])
                    && empty($parts['fragment'])
                    && empty($parts['user'])
                    && empty($parts['pass']);

                if (!$isValid) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Apple redirect URL is invalid. Leave it empty or enter https://<store-domain>/callback.',
                        'errors' => [
                            'apple_redirect_uri' => ['Redirect URL must be empty or exactly https://<store-domain>/callback (no example/placeholder domain, no query or hash).'],
                        ],
                    ], 422);
                }
            }
        }

        foreach ($clearSecrets as $key) {
            SiteSetting::where('key', $key)->first()?->update(['value' => '']);
        }

        foreach ($settingsData as $key => $value) {
            // F4: Never overwrite stored secrets with blank values when masking is active
            if (self::isSecretKey((string) $key) && self::isBlank($value)) {
                continue;
            }
            SiteSetting::updateOrCreate(
                ['key' => $key],
                ['value' => $value, 'group' => $group]
            );
        }

        if ($group === 'email') {
            foreach (self::EMAIL_SETTING_MAP as $siteKey => $sysKey) {
                if (in_array($siteKey, $clearSecrets, true)) {
                    SystemSetting::where('key', $sysKey)->update(['value' => '']);
                }
                if (array_key_exists($siteKey, $settingsData)) {
                    if (self::isSecretKey($siteKey) && self::isBlank($settingsData[$siteKey])) {
                        continue;
                    }
                    SystemSetting::updateOrCreate(
                        ['key' => $sysKey],
                        ['value' => (string) ($settingsData[$siteKey] ?? '')]
                    );
                }
            }

            TenantSettingsLoader::clearSettingsCache();
            TenantSettingsLoader::applyForCurrentTenant();
        }

        if ($group === 'amazon' && array_key_exists('amazon_sync_on_product_view', $settingsData)) {
            $normalized = in_array((string) $settingsData['amazon_sync_on_product_view'], ['1', 'true'], true) ? '1' : '0';
            SiteSetting::updateOrCreate(
                ['key' => 'amazon_sync_on_product_view'],
                ['value' => $normalized, 'group' => 'amazon']
            );
            SiteSetting::updateOrCreate(
                ['key' => 'jit_on_product_view'],
                ['value' => $normalized, 'group' => 'amazon_sync']
            );
        }

        $applePayDomainSync = null;
        if ($group === 'payments') {
            $stripeEnabled = in_array((string) ($settingsData['stripe_enabled'] ?? '0'), ['1', 'true'], true);
            $applePayEnabled = in_array((string) ($settingsData['stripe_apple_pay_enabled'] ?? '0'), ['1', 'true'], true);
            if ($stripeEnabled && $applePayEnabled) {
                try {
                    $applePayDomainSync = app(AdminStripePaymentDomainController::class)->syncDomainsForCurrentTenant($request);
                } catch (\Throwable $e) {
                    $applePayDomainSync = ['error' => $e->getMessage()];
                }
            }
        }

        if ($group === 'homepage') {
            \Illuminate\Support\Facades\Cache::store('file')->forget(\App\Http\Controllers\Api\HomeController::cacheKey());
        }

        if (in_array($group, ['sitemap', 'robots'], true)) {
            app(\App\Services\TenantSitemapService::class)->clearCache();
        }

        app(\App\Services\FrontendRevalidateService::class)->revalidate('settings');

        return response()->json([
            'success' => true,
            'message' => 'Settings updated successfully.',
            ...($applePayDomainSync !== null ? ['apple_pay_domain_sync' => $applePayDomainSync] : []),
        ]);
    }

    /**
     * Upload a custom font file (.ttf, .otf, .woff, .woff2).
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function uploadFont(Request $request)
    {
        if (!$request->hasFile('file')) {
            return response()->json([
                'success' => false,
                'message' => 'No font file uploaded.',
            ], 422);
        }

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        $allowedExtensions = ['ttf', 'otf', 'woff', 'woff2'];

        if (!in_array($ext, $allowedExtensions, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid font format. Allowed formats: .ttf, .otf, .woff, .woff2',
            ], 422);
        }

        if ($file->getSize() > 10 * 1024 * 1024) {
            return response()->json([
                'success' => false,
                'message' => 'Font file size must be 10MB or less.',
            ], 422);
        }

        // Reject polyglot/executable text payloads disguised as font files
        $headerSample = strtolower((string) @file_get_contents($file->getRealPath(), false, null, 0, 512));
        if (str_contains($headerSample, '<?php') || str_contains($headerSample, '<script') || str_contains($headerSample, '<html')) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or unsafe font file content.',
            ], 422);
        }

        $originalBase = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $slug = Str::slug($originalBase) ?: 'custom-font';
        $filename = $slug . '-' . time() . '.' . $ext;

        $destinationDir = public_path('uploads/fonts');
        if (!is_dir($destinationDir)) {
            mkdir($destinationDir, 0755, true);
        }

        $file->move($destinationDir, $filename);
        $relativePath = '/uploads/fonts/' . $filename;

        return response()->json([
            'success' => true,
            'message' => 'Font file uploaded successfully.',
            'data' => [
                'path' => $relativePath,
                'url' => url($relativePath),
                'format' => $ext,
                'name' => $originalBase,
            ],
        ]);
    }
}
