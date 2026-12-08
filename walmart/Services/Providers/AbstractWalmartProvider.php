<?php

namespace Walmart\Services\Providers;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Exceptions\WalmartAuthException;
use Walmart\Exceptions\WalmartConfigurationException;
use Walmart\Exceptions\WalmartRateLimitException;
use Walmart\Helpers\WalmartHelper;
use Walmart\Interfaces\WalmartProviderInterface;
use Walmart\Services\WalmartAuthService;

abstract class AbstractWalmartProvider implements WalmartProviderInterface
{
    public function __construct(
        protected WalmartAuthService $authService
    ) {
    }

    /**
     * Execute an authenticated GET request with configured timeout, retry on transient 5xx/connection errors,
     * and structured exceptions on 401/403/429.
     *
     * @param callable(bool $forceRefresh): array<string, string> $headerFactory
     * @return array<string, mixed>
     */
    protected function requestJson(
        string $url,
        array $query,
        callable $headerFactory,
        array $config
    ): array {
        $timeout = max(5, min(120, (int) ($config['timeout'] ?? 20)));
        $maxRetries = max(0, min(5, (int) ($config['retry_attempts'] ?? 2)));
        $attempts = $maxRetries + 1;
        $forceAuthRefresh = false;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $headers = $headerFactory($forceAuthRefresh);
            $forceAuthRefresh = false;

            try {
                /** @var Response $response */
                $response = Http::withHeaders($headers)
                    ->timeout($timeout)
                    ->get($url, $query);
            } catch (Throwable $e) {
                Log::warning('Walmart API connection failure', WalmartHelper::redactForLogs([
                    'tenant' => WalmartHelper::tenantKey(),
                    'provider' => $this->getName(),
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]));

                if ($attempt < $attempts) {
                    usleep(min(2000000, 300000 * $attempt));
                    continue;
                }

                throw new WalmartApiException(
                    'Walmart API connection error: ' . $e->getMessage(),
                    502,
                    $this->getName(),
                    [],
                    $e
                );
            }

            $status = $response->status();

            if ($response->successful()) {
                $decoded = $response->json();
                return is_array($decoded) ? $decoded : [];
            }

            if ($status === 429) {
                $retryAfter = $response->header('Retry-After');
                $retrySeconds = is_numeric($retryAfter) ? (int) $retryAfter : null;

                Log::warning('Walmart API rate limit exceeded', WalmartHelper::redactForLogs([
                    'tenant' => WalmartHelper::tenantKey(),
                    'provider' => $this->getName(),
                    'retry_after' => $retrySeconds,
                ]));

                throw new WalmartRateLimitException(
                    'Walmart API rate limit exceeded (HTTP 429). Please reduce request frequency.',
                    $retrySeconds,
                    $this->getName()
                );
            }

            if ($status === 401 || $status === 403) {
                if ($attempt === 1 && $this->supportsTokenRefresh()) {
                    $forceAuthRefresh = true;
                    continue;
                }

                $errDetail = $this->extractUpstreamErrorMessage($response);
                Log::warning('Walmart API authentication/authorization failure', WalmartHelper::redactForLogs([
                    'tenant' => WalmartHelper::tenantKey(),
                    'provider' => $this->getName(),
                    'status' => $status,
                    'message' => $errDetail,
                ]));

                throw new WalmartAuthException(
                    "Walmart API authentication rejected ({$status}): {$errDetail}",
                    $status,
                    $this->getName()
                );
            }

            if ($status >= 500 && $attempt < $attempts) {
                usleep(min(2000000, 400000 * $attempt));
                continue;
            }

            $errDetail = $this->extractUpstreamErrorMessage($response);
            throw new WalmartApiException(
                "Walmart API returned HTTP {$status}: {$errDetail}",
                $status,
                $this->getName()
            );
        }

        throw new WalmartApiException('Walmart API request exhausted retries.', 502, $this->getName());
    }

    protected function supportsTokenRefresh(): bool
    {
        return false;
    }

    protected function resolveValidatedBaseUrl(array $config): string
    {
        $baseUrl = rtrim(trim((string) ($config['api_base_url'] ?? '')), '/');
        if ($baseUrl === '') {
            throw new WalmartConfigurationException(
                'Walmart API base URL is not configured for provider: ' . $this->getName(),
                422,
                $this->getName()
            );
        }
        return WalmartHelper::validateExternalApiBaseUrl($baseUrl);
    }

    protected function extractUpstreamErrorMessage(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            if (!empty($json['errors'][0]['message'])) {
                return (string) $json['errors'][0]['message'];
            }
            if (!empty($json['error'][0]['description'])) {
                return (string) $json['error'][0]['description'];
            }
            if (!empty($json['message']) && is_string($json['message'])) {
                return $json['message'];
            }
            if (!empty($json['error_description']) && is_string($json['error_description'])) {
                return $json['error_description'];
            }
        }
        return 'Upstream HTTP ' . $response->status();
    }
}
