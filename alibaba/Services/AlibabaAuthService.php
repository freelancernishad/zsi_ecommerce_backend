<?php

namespace Alibaba\Services;

use App\Models\SiteSetting;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AlibabaAuthService
{
    public const SECRET_KEYS = [
        'alibaba_app_secret',
        'alibaba_access_token',
        'alibaba_refresh_token',
        'alibaba_rapidapi_key',
    ];

    protected const ENCRYPTED_PREFIX = 'enc::';

    /**
     * Load tenant configuration merged with config/alibaba.php defaults.
     * Decrypts sensitive credentials in-memory only.
     */
    public function getConfiguration(): array
    {
        $rows = SiteSetting::where('group', 'alibaba')->pluck('value', 'key')->toArray();

        $get = function (string $key, mixed $default = null) use ($rows) {
            if (!array_key_exists($key, $rows)) {
                return $default;
            }
            $val = $rows[$key];
            if (is_array($val)) {
                return $val[0] ?? $default;
            }
            return $val ?? $default;
        };

        return [
            'provider_mode' => (string) ($get('alibaba_provider_mode', config('alibaba.provider_mode', 'official')) ?: 'official'),
            'environment' => (string) ($get('alibaba_environment', config('alibaba.environment', 'production')) ?: 'production'),
            'api_enabled' => $this->toBool($get('alibaba_api_enabled', config('alibaba.api_enabled', false))),
            'app_key' => trim((string) $get('alibaba_app_key', config('alibaba.app_key', ''))),
            'app_secret' => $this->decryptSecret((string) $get('alibaba_app_secret', config('alibaba.app_secret', '')), 'alibaba_app_secret'),
            'access_token' => $this->decryptSecret((string) $get('alibaba_access_token', config('alibaba.access_token', '')), 'alibaba_access_token'),
            'refresh_token' => $this->decryptSecret((string) $get('alibaba_refresh_token', config('alibaba.refresh_token', '')), 'alibaba_refresh_token'),
            'token_expires_at' => trim((string) $get('alibaba_token_expires_at', '')),
            'user_nick' => trim((string) $get('alibaba_user_nick', '')),
            'callback_url' => trim((string) $get('alibaba_callback_url', config('alibaba.callback_url', ''))),
            'rapidapi_key' => $this->decryptSecret((string) $get('alibaba_rapidapi_key', config('alibaba.rapidapi_key', '')), 'alibaba_rapidapi_key'),
            'rapidapi_host' => trim((string) ($get('alibaba_rapidapi_host', config('alibaba.rapidapi_host', 'alibaba-datahub.p.rapidapi.com')) ?: 'alibaba-datahub.p.rapidapi.com')),
            'timeout' => max(5, min(120, (int) $get('alibaba_timeout', config('alibaba.timeout', 25)))),
            'rate_limit_delay_ms' => max(100, min(10000, (int) $get('alibaba_rate_limit_delay_ms', config('alibaba.rate_limit_delay_ms', 1000)))),
            'default_profit_margin' => (float) $get('alibaba_default_profit_margin', config('alibaba.default_profit_margin', 25.0)),
            'default_stock' => max(0, (int) $get('alibaba_default_stock', config('alibaba.default_stock', 50))),
            'default_status' => in_array((string) $get('alibaba_default_status', config('alibaba.default_status', 'draft')), ['published', 'draft'], true)
                ? (string) $get('alibaba_default_status', config('alibaba.default_status', 'draft'))
                : 'draft',
            'max_moq' => max(1, (int) $get('alibaba_max_moq', config('alibaba.max_moq', 5))),
            'currency' => (string) ($get('alibaba_currency', config('alibaba.currency', 'USD')) ?: 'USD'),
            'ship_to_country' => (string) ($get('alibaba_ship_to_country', config('alibaba.ship_to_country', 'US')) ?: 'US'),
            'ship_to_address' => trim((string) ($get('alibaba_ship_to_address', config('alibaba.ship_to_address', '74-09 37TH Avenue, Suite 203B, Jackson Heights, NY 11372')) ?: '')),
            'ship_to_city' => trim((string) ($get('alibaba_ship_to_city', config('alibaba.ship_to_city', 'Jackson Heights')) ?: '')),
            'ship_to_state' => trim((string) ($get('alibaba_ship_to_state', config('alibaba.ship_to_state', 'NY')) ?: '')),
            'ship_to_zip' => trim((string) ($get('alibaba_ship_to_zip', config('alibaba.ship_to_zip', '11372')) ?: '')),
            'language' => (string) ($get('alibaba_language', config('alibaba.language', 'en')) ?: 'en'),
            'auto_sync' => $this->toBool($get('alibaba_auto_sync', config('alibaba.auto_sync', true))),
            'sync_on_product_view' => $this->toBool($get('alibaba_sync_on_product_view', false)),
            'sync_on_add_to_cart' => $this->toBool($get('alibaba_sync_on_add_to_cart', true)),
            'sync_on_checkout' => $this->toBool($get('alibaba_sync_on_checkout', true)),
        ];
    }

    /**
     * Return safe settings payload for admin UI (never exposes plaintext secrets).
     */
    public function getSanitizedSettingsForAdmin(): array
    {
        $cfg = $this->getConfiguration();
        $isTokenExpired = false;
        if ($cfg['token_expires_at'] !== '') {
            try {
                $isTokenExpired = now()->greaterThan(Carbon::parse($cfg['token_expires_at']));
            } catch (Throwable) {
                $isTokenExpired = false;
            }
        }

        $hasOfficial = $cfg['app_key'] !== '' && $cfg['app_secret'] !== '' && $cfg['access_token'] !== '';
        $hasRapid = $cfg['rapidapi_key'] !== '';
        $isConfigured = match ($cfg['provider_mode']) {
            'rapidapi' => $hasRapid,
            'auto' => $hasOfficial || $hasRapid,
            default => $hasOfficial,
        };

        return [
            'alibaba_provider_mode' => $cfg['provider_mode'],
            'alibaba_environment' => $cfg['environment'],
            'alibaba_api_enabled' => $cfg['api_enabled'],
            'alibaba_app_key' => $cfg['app_key'],
            'has_app_key' => $cfg['app_key'] !== '',
            'has_app_secret' => $cfg['app_secret'] !== '',
            'has_access_token' => $cfg['access_token'] !== '',
            'has_refresh_token' => $cfg['refresh_token'] !== '',
            'has_rapidapi_key' => $cfg['rapidapi_key'] !== '',
            'alibaba_app_secret_masked' => $this->maskSecret($cfg['app_secret']),
            'alibaba_access_token_masked' => $this->maskSecret($cfg['access_token']),
            'alibaba_refresh_token_masked' => $this->maskSecret($cfg['refresh_token']),
            'alibaba_rapidapi_key_masked' => $this->maskSecret($cfg['rapidapi_key']),
            'alibaba_rapidapi_host' => $cfg['rapidapi_host'],
            'alibaba_callback_url' => $cfg['callback_url'],
            'alibaba_user_nick' => $cfg['user_nick'],
            'alibaba_token_expires_at' => $cfg['token_expires_at'],
            'is_token_expired' => $isTokenExpired,
            'is_configured' => $isConfigured,
            'is_connected' => $cfg['api_enabled'] && $isConfigured,
            'alibaba_timeout' => $cfg['timeout'],
            'alibaba_rate_limit_delay_ms' => $cfg['rate_limit_delay_ms'],
            'alibaba_default_profit_margin' => $cfg['default_profit_margin'],
            'alibaba_default_stock' => $cfg['default_stock'],
            'alibaba_default_status' => $cfg['default_status'],
            'alibaba_max_moq' => $cfg['max_moq'],
            'alibaba_currency' => $cfg['currency'],
            'alibaba_ship_to_country' => $cfg['ship_to_country'],
            'alibaba_ship_to_address' => $cfg['ship_to_address'],
            'alibaba_ship_to_city' => $cfg['ship_to_city'],
            'alibaba_ship_to_state' => $cfg['ship_to_state'],
            'alibaba_ship_to_zip' => $cfg['ship_to_zip'],
            'alibaba_language' => $cfg['language'],
            'alibaba_auto_sync' => $cfg['auto_sync'],
            'alibaba_sync_on_product_view' => $cfg['sync_on_product_view'],
            'alibaba_sync_on_add_to_cart' => $cfg['sync_on_add_to_cart'],
            'alibaba_sync_on_checkout' => $cfg['sync_on_checkout'],
        ];
    }

    /**
     * Save settings securely to site_settings (encrypting secret fields).
     */
    public function saveSettings(array $input): array
    {
        $clearFlags = [
            'clear_app_secret' => 'alibaba_app_secret',
            'clear_access_token' => 'alibaba_access_token',
            'clear_refresh_token' => 'alibaba_refresh_token',
            'clear_rapidapi_key' => 'alibaba_rapidapi_key',
        ];

        foreach ($clearFlags as $flag => $settingKey) {
            if (!empty($input[$flag])) {
                SiteSetting::setValue($settingKey, '', 'alibaba');
            }
            unset($input[$flag]);
        }

        $boolKeys = [
            'alibaba_api_enabled',
            'alibaba_auto_sync',
            'alibaba_sync_on_product_view',
            'alibaba_sync_on_add_to_cart',
            'alibaba_sync_on_checkout',
        ];

        foreach ($input as $key => $value) {
            if (!str_starts_with((string) $key, 'alibaba_')) {
                continue;
            }

            if (in_array($key, self::SECRET_KEYS, true)) {
                $trimmed = trim((string) ($value ?? ''));
                if ($trimmed === '' || str_contains($trimmed, '****')) {
                    continue;
                }
                SiteSetting::setValue($key, $this->encryptSecret($trimmed), 'alibaba');
                continue;
            }

            if (in_array($key, $boolKeys, true)) {
                SiteSetting::setValue($key, $this->toBool($value) ? '1' : '0', 'alibaba');
                continue;
            }

            SiteSetting::setValue($key, is_scalar($value) ? (string) $value : json_encode($value), 'alibaba');
        }

        return $this->getSanitizedSettingsForAdmin();
    }

    /**
     * Build Alibaba.com OAuth 2.0 Authorization URL.
     */
    public function getOAuthAuthorizationUrl(string $redirectUri): string
    {
        $cfg = $this->getConfiguration();
        if ($cfg['app_key'] === '') {
            throw new Exception('Alibaba App Key is required before generating OAuth authorization URL.');
        }

        $baseUrl = (string) config('alibaba.oauth_authorize_url', 'https://openapi-auth.alibaba.com/oauth/authorize');

        return $baseUrl . '?' . http_build_query([
            'response_type' => 'code',
            'force_auth' => 'true',
            'redirect_uri' => $redirectUri,
            'client_id' => $cfg['app_key'],
        ]);
    }

    /**
     * Exchange OAuth authorization code for Access Token & Refresh Token.
     */
    public function createTokenFromCode(string $code, ?string $redirectUri = null): array
    {
        $cfg = $this->getConfiguration();
        if ($cfg['app_key'] === '' || $cfg['app_secret'] === '') {
            throw new Exception('Alibaba App Key and App Secret must be configured first.');
        }

        $endpoint = (string) config('alibaba.oauth_token_url', 'https://openapi-api.alibaba.com/rest/auth/token/create');
        $params = [
            'app_key' => $cfg['app_key'],
            'timestamp' => (string) (int) (microtime(true) * 1000),
            'sign_method' => 'sha256',
            'code' => trim($code),
        ];

        if ($redirectUri) {
            $params['redirect_uri'] = $redirectUri;
        }

        $params['sign'] = $this->generateSignature('/auth/token/create', $params, $cfg['app_secret']);

        $response = Http::timeout($cfg['timeout'])->asForm()->post($endpoint, $params);
        $data = $response->json() ?? [];

        if (!$response->successful() || empty($data['access_token'])) {
            $err = $data['message'] ?? $data['error_description'] ?? $response->body();
            throw new Exception('Alibaba OAuth token exchange failed: ' . $err);
        }

        return $this->persistTokenPayload($data);
    }

    /**
     * Refresh an existing Alibaba Access Token using the stored Refresh Token.
     */
    public function refreshAccessToken(): array
    {
        $cfg = $this->getConfiguration();
        if ($cfg['app_key'] === '' || $cfg['app_secret'] === '') {
            throw new Exception('Alibaba App Key and App Secret must be configured.');
        }
        if ($cfg['refresh_token'] === '') {
            throw new Exception('No Alibaba Refresh Token stored. Please reconnect via OAuth.');
        }

        $endpoint = (string) config('alibaba.oauth_refresh_url', 'https://openapi-api.alibaba.com/rest/auth/token/refresh');
        $params = [
            'app_key' => $cfg['app_key'],
            'timestamp' => (string) (int) (microtime(true) * 1000),
            'sign_method' => 'sha256',
            'refresh_token' => $cfg['refresh_token'],
        ];
        $params['sign'] = $this->generateSignature('/auth/token/refresh', $params, $cfg['app_secret']);

        $response = Http::timeout($cfg['timeout'])->asForm()->post($endpoint, $params);
        $data = $response->json() ?? [];

        if (!$response->successful() || empty($data['access_token'])) {
            $err = $data['message'] ?? $data['error_description'] ?? $response->body();
            throw new Exception('Alibaba OAuth token refresh failed: ' . $err);
        }

        return $this->persistTokenPayload($data);
    }

    /**
     * Generate TOP / Alibaba Open Platform HMAC-SHA256 request signature.
     */
    public function generateSignature(string $apiPath, array $params, string $appSecret): string
    {
        ksort($params);
        $baseString = $apiPath;
        foreach ($params as $key => $value) {
            if ($key === 'sign' || $value === null || $value === '') {
                continue;
            }
            $baseString .= $key . $value;
        }

        return strtoupper(hash_hmac('sha256', $baseString, $appSecret));
    }

    protected function persistTokenPayload(array $data): array
    {
        $accessToken = (string) ($data['access_token'] ?? '');
        $refreshToken = (string) ($data['refresh_token'] ?? '');
        $expiresIn = (int) ($data['expires_in'] ?? 86400);
        $expiresAt = now()->addSeconds(max(60, $expiresIn))->toDateTimeString();
        $userNick = (string) ($data['user_nick'] ?? $data['account'] ?? '');

        SiteSetting::setValue('alibaba_access_token', $this->encryptSecret($accessToken), 'alibaba');
        if ($refreshToken !== '') {
            SiteSetting::setValue('alibaba_refresh_token', $this->encryptSecret($refreshToken), 'alibaba');
        }
        SiteSetting::setValue('alibaba_token_expires_at', $expiresAt, 'alibaba');
        if ($userNick !== '') {
            SiteSetting::setValue('alibaba_user_nick', $userNick, 'alibaba');
        }
        SiteSetting::setValue('alibaba_api_enabled', '1', 'alibaba');

        return [
            'access_token_masked' => $this->maskSecret($accessToken),
            'token_expires_at' => $expiresAt,
            'user_nick' => $userNick,
        ];
    }

    protected function encryptSecret(string $plaintext): string
    {
        return self::ENCRYPTED_PREFIX . Crypt::encryptString($plaintext);
    }

    protected function decryptSecret(string $value, string $fieldName): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        if (!str_starts_with($trimmed, self::ENCRYPTED_PREFIX)) {
            return $trimmed;
        }
        try {
            return Crypt::decryptString(substr($trimmed, strlen(self::ENCRYPTED_PREFIX)));
        } catch (Throwable $e) {
            Log::warning("Failed to decrypt Alibaba setting {$fieldName}: " . $e->getMessage());
            return '';
        }
    }

    protected function maskSecret(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        $len = strlen($secret);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($secret, 0, 4) . '****' . substr($secret, -4);
    }

    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
