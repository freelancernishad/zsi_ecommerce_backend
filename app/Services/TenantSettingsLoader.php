<?php

namespace App\Services;

use App\Models\AllowedOrigin;
use App\Models\SiteSetting;
use App\Models\SystemSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

class TenantSettingsLoader
{
    /**
     * Cache key for the current or specified tenant's system_settings.
     */
    public static function settingsCacheKey(?string $database = null): string
    {
        $db = $database ?: TenantDatabaseManager::currentDatabase();
        return 'system_settings:' . ($db !== '' ? $db : 'default');
    }

    /**
     * Cache key for the current or specified tenant's allowed_origins.
     */
    public static function originsCacheKey(?string $database = null): string
    {
        $db = $database ?: TenantDatabaseManager::currentDatabase();
        return 'allowed_origins:' . ($db !== '' ? $db : 'default');
    }

    /**
     * Cache key for the current or specified tenant's site_settings (email group).
     */
    public static function siteEmailCacheKey(?string $database = null): string
    {
        $db = $database ?: TenantDatabaseManager::currentDatabase();
        return 'site_email_settings:' . ($db !== '' ? $db : 'default');
    }

    /**
     * Clear the cached system settings for the current or specified tenant.
     */
    public static function clearSettingsCache(?string $database = null): void
    {
        Cache::forget(self::settingsCacheKey($database));
        Cache::forget(self::siteEmailCacheKey($database));
        Cache::forget('system_settings');
    }

    /**
     * Clear the cached allowed origins for the current or specified tenant.
     */
    public static function clearOriginsCache(?string $database = null): void
    {
        Cache::forget(self::originsCacheKey($database));
        Cache::forget('allowed_origins');
    }

    /**
     * Load and apply system settings and allowed CORS origins for the active tenant database.
     */
    public static function applyForCurrentTenant(): void
    {
        $dbKey = TenantDatabaseManager::currentDatabase() ?: 'default';

        // Load CORS origins BEFORE system_settings so a settings failure cannot
        // prevent the origin whitelist from being configured.
        self::configureCorsSettings($dbKey);

        try {
            $settings = Cache::rememberForever(self::settingsCacheKey($dbKey), function () {
                return SystemSetting::all()->pluck('value', 'key');
            });

            foreach ($settings as $key => $value) {
                // Never let a DB settings row overwrite CORS configuration.
                if (is_string($key) && str_starts_with($key, 'cors.')) {
                    continue;
                }
                Config::set($key, $value);
            }

            $siteEmailSettings = collect();
            try {
                $siteEmailSettings = Cache::rememberForever(self::siteEmailCacheKey($dbKey), function () {
                    return SiteSetting::where('group', 'email')->get()->pluck('value', 'key');
                });
            } catch (\Throwable $e) {
                // Ignore when site_settings table is not available yet.
            }

            self::configureMailSettings($settings, $siteEmailSettings);

            if ($settings->isNotEmpty()) {
                self::configureStripeSettings($settings);
                self::configureAwsSettings($settings);
                self::configureJwtSettings($settings);
                self::configureTwilioSettings($settings);
            }
        } catch (QueryException $e) {
            Log::error('Error loading system settings: ' . $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Unexpected error loading system settings: ' . $e->getMessage());
        }
    }

    /**
     * Configure mail settings dynamically (preferring tenant site_settings email config over system_settings).
     */
    protected static function configureMailSettings(Collection $settings, ?Collection $siteEmailSettings = null): void
    {
        $pick = static function (string $siteKey, string $sysKey, $default = null, bool $trimValue = true) use ($settings, $siteEmailSettings) {
            $siteVal = $siteEmailSettings?->get($siteKey);
            if (is_scalar($siteVal)) {
                $str = (string) $siteVal;
                if (($trimValue ? trim($str) : $str) !== '') {
                    return $trimValue ? trim($str) : $str;
                }
            }

            $sysVal = $settings->get($sysKey);
            if (is_scalar($sysVal)) {
                $str = (string) $sysVal;
                if (($trimValue ? trim($str) : $str) !== '') {
                    return $trimValue ? trim($str) : $str;
                }
            }

            return $default;
        };

        $fallback = config('mail.fallback', []);
        $envMailer = config('mail.env_mailer');
        $envMailer = is_string($envMailer) && trim($envMailer) !== '' ? strtolower(trim($envMailer)) : null;

        $mailer = $pick('mail_mailer', 'MAIL_MAILER', null);
        $host = $pick('mail_host', 'MAIL_HOST');
        $port = $pick('mail_port', 'MAIL_PORT');
        $username = $pick('mail_username', 'MAIL_USERNAME');
        $password = $pick('mail_password', 'MAIL_PASSWORD', null, false);
        $rawEncryption = $pick('mail_encryption', 'MAIL_ENCRYPTION');
        $fromAddress = $pick('mail_from_address', 'MAIL_FROM_ADDRESS');
        $fromName = $pick('mail_from_name', 'MAIL_FROM_NAME');

        // Kill-switch: an explicit non-delivering env mailer (staging/test)
        // always wins. DB settings and the SMTP fallback must never turn a
        // log/array environment into real outgoing mail.
        if (in_array($envMailer, ['log', 'array'], true)) {
            Config::set('mail.default', $envMailer);
            if ($fromAddress !== null) {
                Config::set('mail.from.address', $fromAddress);
            }
            if ($fromName !== null) {
                Config::set('mail.from.name', $fromName);
            }
            if (app()->resolved('mail.manager')) {
                try {
                    $mailManager = app('mail.manager');
                    if (method_exists($mailManager, 'forgetMailers')) {
                        $mailManager->forgetMailers();
                    }
                    $mailManager->purge($envMailer);
                    $mailManager->purge();
                } catch (\Throwable $e) {
                    Log::warning('Failed to purge mail manager after tenant switch: ' . $e->getMessage());
                }
            }
            return;
        }

        // DB setting wins when present; otherwise the env mailer; the
        // hardcoded fallback is only the last resort (previous behaviour
        // for tenants with no mail settings at all).
        $mailer = $mailer ?? $envMailer ?? ($fallback['mailer'] ?? 'smtp');

        if ($host === null) {
            // Respect env-provided SMTP settings before falling back to
            // the hardcoded fallback host. env_host (not
            // mailers.smtp.host) tells us whether MAIL_HOST was really
            // set, since the smtp array defaults the host to 127.0.0.1.
            $envHost = config('mail.env_host');
            if (is_string($envHost) && trim($envHost) !== '' && $envMailer !== null) {
                $host = $envHost;
                $port = $port ?? config('mail.mailers.smtp.port');
                $username = $username ?? config('mail.mailers.smtp.username');
                $password = $password ?? config('mail.mailers.smtp.password');
            } else {
                $host = $fallback['host'] ?? null;
                $port = $port ?? ($fallback['port'] ?? 465);
                $rawEncryption = $rawEncryption ?? ($fallback['encryption'] ?? 'ssl');
                $username = $username ?? ($fallback['username'] ?? null);

                $fallbackPassword = $fallback['password'] ?? null;
                if ($password === null && is_scalar($fallbackPassword) && (string) $fallbackPassword !== '') {
                    $password = (string) $fallbackPassword;
                }
            }
        }

        if ($fromAddress === null && !empty($fallback['from_address'])) {
            $fromAddress = (string) $fallback['from_address'];
        }
        if ($fromName === null && !empty($fallback['from_name'])) {
            $fromName = (string) $fallback['from_name'];
        }

        Config::set('mail.default', $mailer);

        if ($mailer === 'smtp') {
            if ($host !== null) {
                Config::set('mail.mailers.smtp.host', $host);
            }
            if ($port !== null) {
                Config::set('mail.mailers.smtp.port', is_numeric($port) ? (int) $port : $port);
            }
            if ($username !== null) {
                Config::set('mail.mailers.smtp.username', $username);
            }
            if ($password !== null) {
                Config::set('mail.mailers.smtp.password', $password);
            }

            $encryption = is_string($rawEncryption) ? strtolower($rawEncryption) : null;
            if ($encryption === '' || $encryption === 'null' || $encryption === 'none') {
                $encryption = null;
            }

            if ($encryption === 'ssl' || $encryption === 'smtps') {
                $scheme = 'smtps';
            } elseif ($encryption === 'tls') {
                $scheme = 'smtp';
            } else {
                $scheme = ((int) $port === 465) ? 'smtps' : 'smtp';
            }

            Config::set('mail.mailers.smtp.scheme', $scheme);
            Config::set('mail.mailers.smtp.encryption', $encryption);
        }

        if ($fromAddress !== null) {
            Config::set('mail.from.address', $fromAddress);
        }
        if ($fromName !== null) {
            Config::set('mail.from.name', $fromName);
        }

        if (app()->resolved('mail.manager')) {
            try {
                $mailManager = app('mail.manager');
                if (method_exists($mailManager, 'forgetMailers')) {
                    $mailManager->forgetMailers();
                }
                $mailManager->purge($mailer);
                $mailManager->purge();
            } catch (\Throwable $e) {
                Log::warning('Failed to purge mail manager after tenant switch: ' . $e->getMessage());
            }
        }
    }

    /**
     * Configure Stripe settings dynamically.
     */
    protected static function configureStripeSettings(Collection $settings): void
    {
        Config::set('services.stripe.key', $settings->get('STRIPE_KEY'));
        Config::set('services.stripe.secret', $settings->get('STRIPE_SECRET'));
        Config::set('services.stripe.webhook', $settings->get('STRIPE_WEBHOOK_SECRET'));
    }

    /**
     * Configure AWS settings dynamically.
     */
    protected static function configureAwsSettings(Collection $settings): void
    {
        Config::set('filesystems.disks.s3.key', $settings->get('AWS_ACCESS_KEY_ID'));
        Config::set('filesystems.disks.s3.secret', $settings->get('AWS_SECRET_ACCESS_KEY'));
        Config::set('filesystems.disks.s3.region', $settings->get('AWS_DEFAULT_REGION'));
        Config::set('filesystems.disks.s3.bucket', $settings->get('AWS_BUCKET'));
        Config::set('filesystems.disks.s3.use_path_style_endpoint', filter_var($settings->get('AWS_USE_PATH_STYLE_ENDPOINT', false), FILTER_VALIDATE_BOOLEAN));

        if ($settings->has('AWS_FILE_LOAD_BASE')) {
            Config::set('filesystems.disks.s3.url', $settings->get('AWS_FILE_LOAD_BASE'));
        }
    }

    /**
     * Configure JWT settings dynamically.
     */
    protected static function configureJwtSettings(Collection $settings): void
    {
        if ($settings->has('JWT_TTL')) {
            Config::set('jwt.ttl', (int) $settings->get('JWT_TTL'));
        }
        if ($settings->has('JWT_REFRESH_TTL')) {
            Config::set('jwt.refresh_ttl', (int) $settings->get('JWT_REFRESH_TTL'));
        }
        if ($settings->has('JWT_BLACKLIST_ENABLED')) {
            Config::set('jwt.blacklist_enabled', filter_var($settings->get('JWT_BLACKLIST_ENABLED'), FILTER_VALIDATE_BOOLEAN));
        }
    }

    /**
     * Configure Twilio settings dynamically.
     */
    protected static function configureTwilioSettings(Collection $settings): void
    {
        Config::set('services.twilio.sid', $settings->get('TWILIO_SID'));
        Config::set('services.twilio.token', $settings->get('TWILIO_AUTH_TOKEN'));
        Config::set('services.twilio.from', $settings->get('TWILIO_PHONE_NUMBER'));
    }

    /**
     * Configure CORS settings from the active tenant database without leaking origins across tenants.
     */
    protected static function configureCorsSettings(string $dbKey): void
    {
        try {
            // Query live allowed_origins on each request and merge with CORS_ALLOWED_ORIGINS env base.
            $origins = collect((array) config('cors.allowed_origins_base', []))
                ->merge(AllowedOrigin::pluck('origin_url'))
                ->map(function ($origin) {
                    if (!is_string($origin)) {
                        return '';
                    }
                    $origin = trim($origin);
                    if ($origin === '' || $origin === '*') {
                        return '';
                    }
                    return \App\Http\Middleware\VerifyCookieAuthOrigin::normaliseOrigin($origin) ?? '';
                })
                ->filter()
                ->unique()
                ->values()
                ->all();

            Cache::put(self::originsCacheKey($dbKey), $origins, now()->addSeconds(5));
            Config::set('cors.allowed_origins', $origins);
        } catch (\Throwable $e) {
            Log::error('Error loading allowed origins: ' . $e->getMessage());
        }
    }
}
