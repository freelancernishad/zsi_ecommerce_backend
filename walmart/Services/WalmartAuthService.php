<?php

namespace Walmart\Services;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use Walmart\Exceptions\WalmartAuthException;
use Walmart\Exceptions\WalmartConfigurationException;
use Walmart\Helpers\WalmartHelper;

class WalmartAuthService
{
    public const SECRET_KEYS = [
        'walmart_client_secret',
        'walmart_access_token',
        'walmart_private_key',
        'walmart_api_key',
    ];

    protected const ENCRYPTED_PREFIX = 'enc::';

    /**
     * Load raw tenant configuration merged with config/walmart.php defaults.
     * Decrypts sensitive credentials in-memory only; never expose this array directly to clients.
     */
    public function getConfiguration(): array
    {
        $rows = SiteSetting::where('group', 'walmart')->pluck('value', 'key')->toArray();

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

        $provider = (string) ($get('walmart_provider', config('walmart.provider', 'walmart_io')) ?: 'walmart_io');
        $environment = (string) ($get('walmart_environment', config('walmart.environment', 'production')) ?: 'production');
        $defaultBaseUrl = (string) config("walmart.api_base_urls.{$provider}.{$environment}", '');
        $configuredBaseUrl = trim((string) $get('walmart_api_base_url', ''));

        return [
            'provider' => $provider,
            'environment' => $environment,
            'api_enabled' => $this->toBool($get('walmart_api_enabled', config('walmart.api_enabled', false))),
            'api_base_url' => $configuredBaseUrl !== '' ? $configuredBaseUrl : $defaultBaseUrl,
            'client_id' => trim((string) $get('walmart_client_id', config('walmart.client_id', ''))),
            'client_secret' => $this->decryptSecret((string) $get('walmart_client_secret', config('walmart.client_secret', '')), 'walmart_client_secret'),
            'access_token' => $this->decryptSecret((string) $get('walmart_access_token', config('walmart.access_token', '')), 'walmart_access_token'),
            'private_key' => $this->decryptSecret((string) $get('walmart_private_key', config('walmart.private_key', '')), 'walmart_private_key'),
            'key_version' => trim((string) ($get('walmart_key_version', config('walmart.key_version', '1')) ?: '1')),
            'api_key' => $this->decryptSecret((string) $get('walmart_api_key', config('walmart.api_key', '')), 'walmart_api_key'),
            'service_name' => trim((string) ($get('walmart_service_name', config('walmart.service_name', 'Walmart Marketplace')) ?: 'Walmart Marketplace')),
            'publisher_id' => trim((string) $get('walmart_publisher_id', config('walmart.publisher_id', ''))),
            'zip_code' => trim((string) $get('walmart_zip_code', config('walmart.zip_code', ''))),
            'address' => trim((string) $get('walmart_address', config('walmart.address', ''))),
            'store_id' => trim((string) $get('walmart_store_id', config('walmart.store_id', ''))),
            'store_name' => trim((string) $get('walmart_store_name', config('walmart.store_name', ''))),
            'timeout' => max(5, min(120, (int) $get('walmart_timeout', config('walmart.timeout', 20)))),
            'rate_limit_delay_ms' => max(100, min(10000, (int) $get('walmart_rate_limit_delay_ms', config('walmart.rate_limit_delay_ms', 1200)))),
            'max_requests_per_minute' => max(1, min(300, (int) $get('walmart_max_requests_per_minute', config('walmart.max_requests_per_minute', 30)))),
            'retry_attempts' => max(0, min(5, (int) $get('walmart_retry_attempts', config('walmart.retry_attempts', 2)))),
            'default_markup_type' => (string) ($get('walmart_default_markup_type', config('walmart.default_markup_type', 'percentage')) ?: 'percentage'),
            'default_profit_margin' => (float) $get('walmart_default_profit_margin', config('walmart.default_profit_margin', 20.0)),
            'default_category_id' => $get('walmart_default_category_id', config('walmart.default_category_id')) ? (int) $get('walmart_default_category_id') : null,
            'default_stock' => max(0, (int) $get('walmart_default_stock', config('walmart.default_stock', 0))),
            'default_status' => in_array((string) $get('walmart_default_status', config('walmart.default_status', 'draft')), ['published', 'draft'], true)
                ? (string) $get('walmart_default_status', config('walmart.default_status', 'draft'))
                : 'draft',
            'currency' => (string) ($get('walmart_currency', config('walmart.currency', 'USD')) ?: 'USD'),
            'image_mode' => (string) ($get('walmart_image_mode', config('walmart.image_mode', 'reference_url')) ?: 'reference_url'),
            'allow_image_storage' => $this->toBool($get('walmart_allow_image_storage', false)),
            'auto_sync_enabled' => $this->toBool($get('walmart_auto_sync_enabled', config('walmart.auto_sync_enabled', false))),
            'sync_frequency_hours' => max(1, min(168, (int) $get('walmart_sync_frequency_hours', config('walmart.sync_frequency_hours', 6)))),
            'sync_batch_size' => max(1, min(200, (int) $get('walmart_sync_batch_size', config('walmart.sync_batch_size', 50)))),
            'sync_on_product_view' => $this->toBool($get('walmart_sync_on_product_view', config('walmart.sync_on_product_view', false))),
            'sync_on_add_to_cart' => $this->toBool($get('walmart_sync_on_add_to_cart', config('walmart.sync_on_add_to_cart', true))),
            'sync_on_checkout' => $this->toBool($get('walmart_sync_on_checkout', config('walmart.sync_on_checkout', true))),
            'last_sync_at' => (string) $get('walmart_last_sync_at', ''),
        ];
    }

    /**
     * Return safe settings payload for admin UI responses (never leaks plaintext secrets).
     */
    public function getSanitizedSettingsForAdmin(): array
    {
        $cfg = $this->getConfiguration();
        $tokenMeta = $this->getCachedTokenMetadata($cfg);

        return [
            'walmart_provider' => $cfg['provider'],
            'walmart_environment' => $cfg['environment'],
            'walmart_api_enabled' => $cfg['api_enabled'],
            'walmart_api_base_url' => $cfg['api_base_url'],
            'walmart_client_id' => $cfg['client_id'],
            'walmart_key_version' => $cfg['key_version'],
            'walmart_service_name' => $cfg['service_name'],
            'walmart_publisher_id' => $cfg['publisher_id'],
            'walmart_zip_code' => $cfg['zip_code'],
            'walmart_address' => $cfg['address'],
            'walmart_store_id' => $cfg['store_id'],
            'walmart_store_name' => $cfg['store_name'],
            'has_client_secret' => $cfg['client_secret'] !== '',
            'has_access_token' => $cfg['access_token'] !== '',
            'has_private_key' => $cfg['private_key'] !== '',
            'has_api_key' => $cfg['api_key'] !== '',
            'client_secret_masked' => WalmartHelper::maskSecret($cfg['client_secret']),
            'access_token_masked' => WalmartHelper::maskSecret($cfg['access_token']),
            'private_key_masked' => $cfg['private_key'] !== '' ? '•••••••• (RSA Private Key Saved)' : null,
            'api_key_masked' => WalmartHelper::maskSecret($cfg['api_key']),
            'is_configured' => $this->hasMinimumCredentials($cfg),
            'oauth_token_cached' => $tokenMeta['cached'],
            'oauth_token_expires_at' => $tokenMeta['expires_at'],
            'walmart_timeout' => $cfg['timeout'],
            'walmart_rate_limit_delay_ms' => $cfg['rate_limit_delay_ms'],
            'walmart_max_requests_per_minute' => $cfg['max_requests_per_minute'],
            'walmart_retry_attempts' => $cfg['retry_attempts'],
            'walmart_default_markup_type' => $cfg['default_markup_type'],
            'walmart_default_profit_margin' => $cfg['default_profit_margin'],
            'walmart_default_category_id' => $cfg['default_category_id'],
            'walmart_default_stock' => $cfg['default_stock'],
            'walmart_default_status' => $cfg['default_status'],
            'walmart_currency' => $cfg['currency'],
            'walmart_image_mode' => $cfg['image_mode'],
            'walmart_allow_image_storage' => $cfg['allow_image_storage'],
            'walmart_auto_sync_enabled' => $cfg['auto_sync_enabled'],
            'walmart_sync_frequency_hours' => $cfg['sync_frequency_hours'],
            'walmart_sync_batch_size' => $cfg['sync_batch_size'],
            'walmart_sync_on_product_view' => $cfg['sync_on_product_view'],
            'walmart_sync_on_add_to_cart' => $cfg['sync_on_add_to_cart'],
            'walmart_sync_on_checkout' => $cfg['sync_on_checkout'],
            'walmart_last_sync_at' => $cfg['last_sync_at'] ?: null,
            'tenant_database' => WalmartHelper::tenantKey(),
        ];
    }

    /**
     * Save Walmart tenant settings, encrypting sensitive credentials and invalidating stale tenant tokens.
     */
    public function saveSettings(array $input): array
    {
        $prevCfg = $this->getConfiguration();

        if (!empty($input['walmart_api_base_url'])) {
            $input['walmart_api_base_url'] = WalmartHelper::validateExternalApiBaseUrl((string) $input['walmart_api_base_url']);
        }

        if (array_key_exists('walmart_address', $input) && trim((string) ($input['walmart_zip_code'] ?? '')) === '') {
            if (preg_match_all('/\b(\d{5})(?:-\d{4})?\b/', (string) $input['walmart_address'], $matches) && !empty($matches[1])) {
                $input['walmart_zip_code'] = end($matches[1]);
            }
        }
        if (array_key_exists('walmart_zip_code', $input)) {
            $rawZip = trim((string) ($input['walmart_zip_code'] ?? ''));
            $input['walmart_zip_code'] = preg_match('/\b(\d{5})\b/', $rawZip, $m) ? $m[1] : '';
        }
        if (array_key_exists('walmart_store_id', $input)) {
            $rawStore = trim((string) ($input['walmart_store_id'] ?? ''));
            $input['walmart_store_id'] = preg_match('/^\d+$/', $rawStore) ? $rawStore : '';
        }

        $plainKeys = [
            'walmart_provider',
            'walmart_environment',
            'walmart_api_base_url',
            'walmart_client_id',
            'walmart_key_version',
            'walmart_service_name',
            'walmart_publisher_id',
            'walmart_zip_code',
            'walmart_address',
            'walmart_store_id',
            'walmart_store_name',
            'walmart_timeout',
            'walmart_rate_limit_delay_ms',
            'walmart_max_requests_per_minute',
            'walmart_retry_attempts',
            'walmart_default_markup_type',
            'walmart_default_profit_margin',
            'walmart_default_category_id',
            'walmart_default_stock',
            'walmart_default_status',
            'walmart_currency',
            'walmart_image_mode',
            'walmart_sync_frequency_hours',
            'walmart_sync_batch_size',
        ];

        $boolKeys = [
            'walmart_api_enabled',
            'walmart_allow_image_storage',
            'walmart_auto_sync_enabled',
            'walmart_sync_on_product_view',
            'walmart_sync_on_add_to_cart',
            'walmart_sync_on_checkout',
        ];

        foreach ($plainKeys as $key) {
            if (array_key_exists($key, $input)) {
                SiteSetting::setValue($key, $input[$key] === null ? '' : (string) $input[$key], 'walmart');
            }
        }

        foreach ($boolKeys as $key) {
            if (array_key_exists($key, $input)) {
                SiteSetting::setValue($key, $this->toBool($input[$key]) ? '1' : '0', 'walmart');
            }
        }

        foreach (self::SECRET_KEYS as $secretKey) {
            $clearKey = 'clear_' . str_replace('walmart_', '', $secretKey);
            if (!empty($input[$clearKey])) {
                SiteSetting::setValue($secretKey, '', 'walmart', 'encrypted');
                continue;
            }

            if (!array_key_exists($secretKey, $input)) {
                continue;
            }

            $raw = trim((string) ($input[$secretKey] ?? ''));
            if ($raw === '' || str_starts_with($raw, '••••')) {
                continue;
            }

            if ($secretKey === 'walmart_private_key') {
                $this->assertValidRsaPrivateKey($raw);
            }

            SiteSetting::setValue($secretKey, $this->encryptSecret($raw), 'walmart', 'encrypted');
        }

        // Invalidate cached tenant token & ZIP-to-store mapping whenever auth/location settings change
        $this->forgetMarketplaceAccessToken($prevCfg);
        $newCfg = $this->getConfiguration();
        $this->forgetMarketplaceAccessToken($newCfg);

        $tenant = WalmartHelper::tenantKey();
        foreach (array_unique(array_filter([$prevCfg['zip_code'] ?? '', $newCfg['zip_code'] ?? ''])) as $zip) {
            Cache::forget("walmart_io_zip_store:{$tenant}:{$zip}");
        }

        return $this->getSanitizedSettingsForAdmin();
    }

    /**
     * Build signed headers for Walmart I/O Affiliate API v2 (RSA-SHA256 per-request signature).
     *
     * @throws WalmartAuthException
     */
    public function buildWalmartIoHeaders(array $config, ?int $timestampMs = null): array
    {
        $consumerId = trim((string) ($config['client_id'] ?? ''));
        $privateKeyPem = trim((string) ($config['private_key'] ?? ''));
        $keyVersion = trim((string) ($config['key_version'] ?? '1')) ?: '1';

        if ($consumerId === '' || $privateKeyPem === '') {
            throw new WalmartAuthException(
                'Walmart I/O Consumer ID and RSA Private Key are required.',
                401,
                'walmart_io'
            );
        }

        $timestamp = (string) ($timestampMs ?? (int) floor(microtime(true) * 1000));
        $stringToSign = "{$consumerId}\n{$timestamp}\n{$keyVersion}\n";

        $pkey = @openssl_pkey_get_private($privateKeyPem);
        if ($pkey === false) {
            Log::warning('Walmart I/O RSA private key parsing failed', WalmartHelper::redactForLogs([
                'tenant' => WalmartHelper::tenantKey(),
                'provider' => 'walmart_io',
            ]));
            throw new WalmartAuthException('Invalid Walmart I/O RSA Private Key PEM format.', 401, 'walmart_io');
        }

        $signature = '';
        $signed = @openssl_sign($stringToSign, $signature, $pkey, OPENSSL_ALGO_SHA256);
        if (!$signed || $signature === '') {
            throw new WalmartAuthException('Failed to sign Walmart I/O request with RSA-SHA256.', 500, 'walmart_io');
        }

        return [
            'WM_CONSUMER.ID' => $consumerId,
            'WM_CONSUMER.INTIMESTAMP' => $timestamp,
            'WM_SEC.KEY_VERSION' => $keyVersion,
            'WM_SEC.AUTH_SIGNATURE' => base64_encode($signature),
            'Accept' => 'application/json',
        ];
    }

    /**
     * Obtain and tenant-cache an OAuth 2.0 access token for Walmart Marketplace API v3.
     *
     * @throws WalmartAuthException
     * @throws WalmartConfigurationException
     */
    public function getMarketplaceAccessToken(array $config, bool $forceRefresh = false): string
    {
        $clientId = trim((string) ($config['client_id'] ?? ''));
        $clientSecret = trim((string) ($config['client_secret'] ?? ''));
        $baseUrl = rtrim(trim((string) ($config['api_base_url'] ?? '')), '/');

        if ($clientId === '' || $clientSecret === '') {
            throw new WalmartAuthException(
                'Walmart Marketplace Client ID and Client Secret are required.',
                401,
                'walmart_marketplace'
            );
        }

        if ($baseUrl === '') {
            throw new WalmartConfigurationException(
                'Walmart Marketplace API base URL is not configured.',
                422,
                'walmart_marketplace'
            );
        }

        $baseUrl = WalmartHelper::validateExternalApiBaseUrl($baseUrl);
        $cacheKey = $this->marketplaceTokenCacheKey($config);

        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['access_token']) && !empty($cached['expires_at'])) {
                if ((int) $cached['expires_at'] > time()) {
                    return (string) $cached['access_token'];
                }
            }
        }

        $timeout = (int) ($config['timeout'] ?? 20);
        $serviceName = (string) ($config['service_name'] ?? 'Walmart Marketplace');
        $correlationId = (string) Str::uuid();

        try {
            $response = Http::withBasicAuth($clientId, $clientSecret)
                ->asForm()
                ->withHeaders([
                    'WM_SVC.NAME' => $serviceName,
                    'WM_QOS.CORRELATION_ID' => $correlationId,
                    'Accept' => 'application/json',
                ])
                ->timeout($timeout)
                ->post("{$baseUrl}/v3/token", [
                    'grant_type' => 'client_credentials',
                ]);
        } catch (Throwable $e) {
            Log::error('Walmart Marketplace OAuth connection error', WalmartHelper::redactForLogs([
                'tenant' => WalmartHelper::tenantKey(),
                'environment' => $config['environment'] ?? 'production',
                'error' => $e->getMessage(),
            ]));
            throw new WalmartAuthException(
                'Unable to reach Walmart Marketplace OAuth endpoint: ' . $e->getMessage(),
                502,
                'walmart_marketplace',
                [],
                $e
            );
        }

        if (!$response->successful()) {
            $status = $response->status();
            $body = $response->json();
            $errMsg = $body['error_description'] ?? $body['error'][0]['description'] ?? $body['message'] ?? ('HTTP ' . $status);

            Log::warning('Walmart Marketplace OAuth authentication rejected', WalmartHelper::redactForLogs([
                'tenant' => WalmartHelper::tenantKey(),
                'status' => $status,
                'message' => $errMsg,
            ]));

            throw new WalmartAuthException(
                "Walmart Marketplace OAuth failed ({$status}): {$errMsg}",
                $status,
                'walmart_marketplace'
            );
        }

        $json = $response->json();
        $token = trim((string) ($json['access_token'] ?? ''));
        if ($token === '') {
            throw new WalmartAuthException('Walmart Marketplace OAuth response omitted access_token.', 502, 'walmart_marketplace');
        }

        $expiresIn = max(60, (int) ($json['expires_in'] ?? 900));
        // Subtract 60s safety buffer so cached token never expires mid-request
        $ttlSeconds = max(30, $expiresIn - 60);
        $expiresAt = time() + $ttlSeconds;

        Cache::put($cacheKey, [
            'access_token' => $token,
            'expires_at' => $expiresAt,
            'issued_at' => time(),
        ], $ttlSeconds);

        return $token;
    }

    /**
     * Build headers for Walmart Marketplace API v3 using tenant-cached OAuth token.
     */
    public function buildMarketplaceHeaders(array $config, bool $forceRefresh = false): array
    {
        $token = $this->getMarketplaceAccessToken($config, $forceRefresh);

        return [
            'WM_SEC.ACCESS_TOKEN' => $token,
            'WM_QOS.CORRELATION_ID' => (string) Str::uuid(),
            'WM_SVC.NAME' => (string) ($config['service_name'] ?? 'Walmart Marketplace'),
            'WM_MARKET' => 'US',
            'Accept' => 'application/json',
        ];
    }

    /**
     * Build headers for an authorized commercial partner API.
     */
    public function buildPartnerHeaders(array $config): array
    {
        $headers = ['Accept' => 'application/json'];
        $accessToken = trim((string) ($config['access_token'] ?? ''));
        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $clientId = trim((string) ($config['client_id'] ?? ''));

        if ($accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $accessToken;
        }
        if ($apiKey !== '') {
            $headers['X-API-Key'] = $apiKey;
        }
        if ($clientId !== '') {
            $headers['X-Client-Id'] = $clientId;
        }

        if ($accessToken === '' && $apiKey === '') {
            throw new WalmartAuthException(
                'Authorized Partner Access Token or API Key is required.',
                401,
                'authorized_partner'
            );
        }

        return $headers;
    }

    public function forgetMarketplaceAccessToken(array $config): void
    {
        Cache::forget($this->marketplaceTokenCacheKey($config));
    }

    public function hasMinimumCredentials(array $config): bool
    {
        return match ($config['provider'] ?? 'walmart_io') {
            'walmart_io' => ($config['client_id'] ?? '') !== '' && ($config['private_key'] ?? '') !== '',
            'walmart_marketplace' => ($config['client_id'] ?? '') !== '' && ($config['client_secret'] ?? '') !== '',
            'authorized_partner' => ($config['api_base_url'] ?? '') !== '' && (($config['access_token'] ?? '') !== '' || ($config['api_key'] ?? '') !== ''),
            default => false,
        };
    }

    protected function marketplaceTokenCacheKey(array $config): string
    {
        $tenant = WalmartHelper::tenantKey();
        $env = (string) ($config['environment'] ?? 'production');
        $clientId = (string) ($config['client_id'] ?? '');
        return 'walmart_oauth_token:' . $tenant . ':' . $env . ':' . sha1($clientId);
    }

    protected function getCachedTokenMetadata(array $config): array
    {
        $cached = Cache::get($this->marketplaceTokenCacheKey($config));
        if (is_array($cached) && !empty($cached['access_token']) && !empty($cached['expires_at']) && (int) $cached['expires_at'] > time()) {
            return [
                'cached' => true,
                'expires_at' => date('c', (int) $cached['expires_at']),
            ];
        }
        return ['cached' => false, 'expires_at' => null];
    }

    protected function encryptSecret(string $plain): string
    {
        return self::ENCRYPTED_PREFIX . Crypt::encryptString($plain);
    }

    protected function decryptSecret(string $stored, string $keyName): string
    {
        $trimmed = trim($stored);
        if ($trimmed === '') {
            return '';
        }

        if (!str_starts_with($trimmed, self::ENCRYPTED_PREFIX)) {
            return $trimmed;
        }

        try {
            return Crypt::decryptString(substr($trimmed, strlen(self::ENCRYPTED_PREFIX)));
        } catch (Throwable $e) {
            Log::warning("Failed to decrypt {$keyName} for tenant", [
                'tenant' => WalmartHelper::tenantKey(),
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }

    protected function assertValidRsaPrivateKey(string $pem): void
    {
        $pkey = @openssl_pkey_get_private($pem);
        if ($pkey === false) {
            throw new WalmartAuthException('Provided Walmart I/O Private Key is not a valid PEM RSA private key.', 422, 'walmart_io');
        }
    }

    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
