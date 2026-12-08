<?php

namespace Walmart\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartSearchResultDTO;
use Walmart\Exceptions\WalmartConfigurationException;
use Walmart\Exceptions\WalmartRateLimitException;
use Walmart\Helpers\WalmartHelper;
use Walmart\Interfaces\WalmartProviderInterface;
use Walmart\Services\Providers\AuthorizedPartnerProvider;
use Walmart\Services\Providers\WalmartIoProvider;
use Walmart\Services\Providers\WalmartMarketplaceProvider;

class WalmartApiService
{
    protected ?WalmartProviderInterface $overrideProvider = null;

    public function __construct(
        protected WalmartAuthService $authService
    ) {
    }

    /**
     * Allow injecting a mock/custom provider (primarily for automated testing).
     */
    public function setProvider(?WalmartProviderInterface $provider): void
    {
        $this->overrideProvider = $provider;
    }

    public function resolveProvider(): WalmartProviderInterface
    {
        if ($this->overrideProvider !== null) {
            return $this->overrideProvider;
        }

        $config = $this->authService->getConfiguration();

        return match ($config['provider'] ?? 'walmart_io') {
            'walmart_marketplace' => new WalmartMarketplaceProvider($this->authService),
            'authorized_partner' => new AuthorizedPartnerProvider($this->authService),
            default => new WalmartIoProvider($this->authService),
        };
    }

    public function isEnabled(): bool
    {
        $config = $this->authService->getConfiguration();
        return (bool) ($config['api_enabled'] ?? false);
    }

    public function testConnection(): array
    {
        $provider = $this->resolveProvider();
        $result = $provider->testConnection();

        if (!($result['connected'] ?? false)) {
            Log::warning('Walmart connection test failed', WalmartHelper::redactForLogs([
                'tenant' => WalmartHelper::tenantKey(),
                'provider' => $provider->getName(),
                'message' => $result['message'] ?? 'Unknown error',
            ]));
        }

        return $result;
    }

    public function search(array $criteria): WalmartSearchResultDTO
    {
        $this->assertApiEnabled();
        $this->enforceTenantRateLimit();

        return $this->resolveProvider()->search($criteria);
    }

    public function getProductDetail(string $identifier, string $identifierType = 'item_id'): WalmartProductDTO
    {
        $this->assertApiEnabled();
        $this->enforceTenantRateLimit();

        return $this->resolveProvider()->getProductDetail($identifier, $identifierType);
    }

    protected function assertApiEnabled(): void
    {
        if ($this->overrideProvider !== null) {
            return;
        }

        $config = $this->authService->getConfiguration();
        if (empty($config['api_enabled'])) {
            throw new WalmartConfigurationException(
                'Walmart integration is currently disabled for this store. Enable it in Settings > Walmart Retail API.',
                422,
                (string) ($config['provider'] ?? 'walmart_io')
            );
        }

        if (!$this->authService->hasMinimumCredentials($config)) {
            throw new WalmartConfigurationException(
                'Walmart API credentials are not configured. Please add credentials in Settings > Walmart Retail API.',
                422,
                (string) ($config['provider'] ?? 'walmart_io')
            );
        }
    }

    /**
     * Enforce per-tenant per-minute request quota before hitting upstream APIs.
     */
    protected function enforceTenantRateLimit(): void
    {
        $config = $this->authService->getConfiguration();
        $limit = max(1, (int) ($config['max_requests_per_minute'] ?? 30));
        $tenant = WalmartHelper::tenantKey();
        $bucketKey = 'walmart_rate_limit:' . $tenant . ':' . date('YmdHi');

        $count = (int) Cache::get($bucketKey, 0);
        if ($count >= $limit) {
            Log::warning('Walmart local tenant rate limit reached', [
                'tenant' => $tenant,
                'limit_per_min' => $limit,
            ]);
            throw new WalmartRateLimitException(
                "Walmart API request limit ({$limit}/min) reached for this store. Please retry shortly.",
                60,
                (string) ($config['provider'] ?? 'walmart_io')
            );
        }

        Cache::put($bucketKey, $count + 1, 65);
    }
}
