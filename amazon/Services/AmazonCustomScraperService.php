<?php

namespace Amazon\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SyncClock;
use App\Support\SyncPriceRule;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class AmazonCustomScraperService
{
    public const SUPPORTED_COUNTRIES = [
        'US', 'CA', 'MX', 'BR', 'GB', 'IE', 'DE', 'FR', 'IT', 'ES',
        'NL', 'BE', 'SE', 'PL', 'TR', 'AE', 'SA', 'EG', 'IN', 'JP',
        'SG', 'AU', 'ZA',
    ];

    public const BULK_CHUNK_SIZE = 10;
    public const PRICE_STOCK_CHUNK_SIZE = 30;
    public const DETAILS_BATCH_SIZE = 15;
    public const MAX_CONCURRENT_BATCHES = 2;
    public const PRICE_STOCK_TIMEOUT_SECONDS = 45;
    public const MAX_VARIATIONS_LIMIT = 30;

    protected AmazonImportService $importService;
    protected ?Client $httpClient = null;
    protected ?string $httpClientBaseUrl = null;

    public function __construct(AmazonImportService $importService)
    {
        $this->importService = $importService;
    }

    /**
     * Reuse a single persistent Keep-Alive Guzzle client across all outbound requests
     * so DNS, TCP, and TLS connections are shared via persistent cURL handles.
     */
    protected function getHttpClient(): Client
    {
        $baseUrl = $this->getBaseUrl();
        if ($this->httpClient !== null && $this->httpClientBaseUrl === $baseUrl) {
            return $this->httpClient;
        }

        $curlOptions = [
            CURLOPT_FORBID_REUSE => false,
            CURLOPT_FRESH_CONNECT => false,
        ];
        if (defined('CURLOPT_TCP_KEEPALIVE')) {
            $curlOptions[CURLOPT_TCP_KEEPALIVE] = 1;
        }
        if (defined('CURLOPT_TCP_KEEPIDLE')) {
            $curlOptions[CURLOPT_TCP_KEEPIDLE] = 30;
        }
        if (defined('CURLOPT_TCP_KEEPINTVL')) {
            $curlOptions[CURLOPT_TCP_KEEPINTVL] = 15;
        }

        $this->httpClient = new Client([
            'base_uri' => $baseUrl . '/',
            'http_errors' => false,
            'headers' => [
                'Accept' => 'application/json',
                'Connection' => 'keep-alive',
            ],
            'curl' => $curlOptions,
        ]);
        $this->httpClientBaseUrl = $baseUrl;

        return $this->httpClient;
    }

    /**
     * Log X-Cache and X-Served-By response headers in debug logs when present.
     */
    protected function logScraperResponseHeaders(string $path, ResponseInterface $response, float $startedAt): void
    {
        $xCache = trim($response->getHeaderLine('X-Cache'));
        $xServedBy = trim($response->getHeaderLine('X-Served-By'));
        if ($xCache === '' && $xServedBy === '') {
            return;
        }

        Log::debug("AmazonCustomScraperService {$path}", [
            'status' => $response->getStatusCode(),
            'x_cache' => $xCache !== '' ? $xCache : null,
            'x_served_by' => $xServedBy !== '' ? $xServedBy : null,
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 1),
        ]);
    }

    public function getBaseUrl(): string
    {
        try {
            $saved = \App\Models\SiteSetting::where('group', 'amazon_sync')
                ->where('key', 'custom_scraper_api_url')
                ->value('value');
            if (is_string($saved) && trim($saved) !== '') {
                $url = rtrim(trim($saved), '/');
                if (str_starts_with(strtolower($url), 'http://amazon-scraper-api.goldenmarkstore.com')) {
                    $url = 'https://' . substr($url, 7);
                }
                return $url;
            }
        } catch (Throwable $e) {
            // Fall back to config when DB is unavailable (e.g. unit tests)
        }
        $fallback = rtrim((string) config('amazon.custom_scraper_api_url', 'https://amazon-scraper-api.goldenmarkstore.com'), '/');
        if (str_starts_with(strtolower($fallback), 'http://amazon-scraper-api.goldenmarkstore.com')) {
            $fallback = 'https://' . substr($fallback, 7);
        }
        return $fallback;
    }

    public function getTimeout(): int
    {
        return max(45, (int) config('amazon.custom_scraper_timeout', 60));
    }

    public function sanitizeCountry(?string $country): string
    {
        $code = strtoupper(trim((string) $country));
        if ($code === 'UK') {
            $code = 'GB';
        }
        return in_array($code, self::SUPPORTED_COUNTRIES, true) ? $code : 'US';
    }

    /**
     * Check self-hosted Amazon Scraper API health (GET /health).
     */
    public function health(): array
    {
        $baseUrl = $this->getBaseUrl();
        try {
            $startedAt = microtime(true);
            $response = $this->getHttpClient()->get('health', ['timeout' => 10]);
            $this->logScraperResponseHeaders('/health', $response, $startedAt);
            $status = $response->getStatusCode();
            $payload = json_decode((string) $response->getBody(), true);
            return [
                'healthy' => $status >= 200 && $status < 300,
                'status_code' => $status,
                'base_url' => $baseUrl,
                'supported_countries' => self::SUPPORTED_COUNTRIES,
                'payload' => is_array($payload) ? $payload : null,
            ];
        } catch (Throwable $e) {
            return [
                'healthy' => false,
                'status_code' => 0,
                'base_url' => $baseUrl,
                'supported_countries' => self::SUPPORTED_COUNTRIES,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Execute a GET request against the self-hosted Amazon Scraper API with Keep-Alive reuse & 502 retry/backoff.
     */
    protected function requestGet(string $path, array $query = [], int $timeoutSeconds = 60, int $maxRetries = 2): array
    {
        $relativePath = ltrim($path, '/');
        $filteredQuery = array_filter($query, fn ($v) => $v !== null && $v !== '');
        $client = $this->getHttpClient();

        $attempt = 0;
        $lastException = null;

        while ($attempt <= $maxRetries) {
            if ($attempt > 0) {
                // Exponential backoff on 502 / transient connection errors: 2s, 4s
                $delaySeconds = 2 * $attempt;
                Log::warning("AmazonCustomScraperService retrying {$path} (attempt {$attempt}/{$maxRetries}) after {$delaySeconds}s backoff.");
                sleep($delaySeconds);
            }

            try {
                $startedAt = microtime(true);
                $response = $client->get($relativePath, [
                    'query' => $filteredQuery,
                    'timeout' => $timeoutSeconds,
                ]);
                $this->logScraperResponseHeaders($path, $response, $startedAt);

                $status = $response->getStatusCode();
                $bodyStr = (string) $response->getBody();

                if ($status === 200) {
                    $json = json_decode($bodyStr, true);
                    if (!is_array($json)) {
                        throw new Exception("Invalid JSON response received from Amazon Scraper API ({$path}).", 502);
                    }
                    return $json;
                }

                $errorMsg = $this->extractApiError($status, $bodyStr);

                // Retry on 502 (Amazon temporary block / CAPTCHA / upstream error)
                if ($status === 502 && $attempt < $maxRetries) {
                    $attempt++;
                    continue;
                }

                if ($status === 400) {
                    throw new Exception("Invalid parameters for Amazon Scraper API: {$errorMsg}", 400);
                }
                if ($status === 404) {
                    throw new Exception("Amazon resource not found: {$errorMsg}", 404);
                }
                if ($status === 502) {
                    throw new Exception("Amazon temporarily blocked the scraper request (502): {$errorMsg}. Please retry shortly.", 502);
                }

                throw new Exception("Amazon Scraper API error (HTTP {$status}): {$errorMsg}", $status >= 400 ? $status : 500);
            } catch (ConnectException $e) {
                $lastException = $e;
                if ($attempt < $maxRetries) {
                    $attempt++;
                    continue;
                }
                throw new Exception("Could not reach Amazon Scraper API at {$this->getBaseUrl()}: {$e->getMessage()}", 502);
            }
        }

        throw new Exception(
            $lastException ? $lastException->getMessage() : "Amazon Scraper API request failed after retries.",
            502
        );
    }

    protected function extractApiError(int $status, string $bodyStr): string
    {
        $json = json_decode($bodyStr, true);
        if (is_array($json)) {
            if (!empty($json['error']) && is_string($json['error'])) {
                return $json['error'];
            }
            if (!empty($json['message']) && is_string($json['message'])) {
                return $json['message'];
            }
            if (!empty($json['detail']) && is_string($json['detail'])) {
                return $json['detail'];
            }
        }
        $body = trim($bodyStr);
        return $body !== '' ? substr($body, 0, 250) : "HTTP {$status}";
    }

    /**
     * Fetch fast single product details via GET /products/details
     * (returns full description, specs, gallery images, buybox, and variations.products ASIN list).
     */
    public function fetchProductDetails(
        string $product,
        ?string $country = 'US',
        array $options = []
    ): array {
        $product = trim($product);
        if ($product === '') {
            throw new Exception('Product ASIN or Amazon URL is required.', 400);
        }

        $postalCode = isset($options['postal_code']) ? trim((string) $options['postal_code']) : '';
        $language = isset($options['language']) ? trim((string) $options['language']) : '';

        $query = [
            'product' => $product,
        ];

        if (!preg_match('/^https?:\/\//i', $product) || !empty($country)) {
            $query['country'] = $this->sanitizeCountry($country);
        }
        if ($postalCode !== '') {
            $query['postal_code'] = $postalCode;
        }
        if ($language !== '') {
            $query['language'] = $language;
        }
        if (!empty($options['fresh'])) {
            $query['fresh'] = 'true';
        }

        $raw = $this->requestGet('/products/details', $query, 35, 2);
        $raw['country'] ??= $query['country'] ?? null;

        return $raw;
    }

    /**
     * Fetch full product details via GET /products/full.
     */
    public function fetchFullProduct(
        string $product,
        ?string $country = 'US',
        array $options = []
    ): array {
        $product = trim($product);
        if ($product === '') {
            throw new Exception('Product ASIN or Amazon URL is required.', 400);
        }

        $includeOffers = array_key_exists('include_offers', $options)
            ? (bool) $options['include_offers']
            : true;
        $includeVariationPrices = array_key_exists('include_variation_prices', $options)
            ? (bool) $options['include_variation_prices']
            : true;
        $maxVariations = isset($options['max_variations'])
            ? max(1, min(self::MAX_VARIATIONS_LIMIT, (int) $options['max_variations']))
            : 10;
        $postalCode = isset($options['postal_code']) ? trim((string) $options['postal_code']) : '';
        $language = isset($options['language']) ? trim((string) $options['language']) : '';
        $useCache = array_key_exists('use_cache', $options) ? (bool) $options['use_cache'] : false;

        $query = [
            'product' => $product,
            'include_offers' => $includeOffers ? 'true' : 'false',
            'include_variation_prices' => $includeVariationPrices ? 'true' : 'false',
            'max_variations' => $maxVariations,
        ];

        // Only pass country when product isn't already a full Amazon URL (API auto-detects from URL)
        if (!preg_match('/^https?:\/\//i', $product) || !empty($country)) {
            $query['country'] = $this->sanitizeCountry($country);
        }
        if ($postalCode !== '') {
            $query['postal_code'] = $postalCode;
        }
        if ($language !== '') {
            $query['language'] = $language;
        }

        $cacheKey = 'amz_custom_scraper_full_' . md5(json_encode($query));
        if ($useCache && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $timeout = $includeVariationPrices ? $this->getTimeout() : max(30, min(45, $this->getTimeout()));
        $raw = $this->requestGet('/products/full', $query, $timeout, 2);
        $raw['country'] ??= $query['country'] ?? null;

        if ($useCache) {
            Cache::put($cacheKey, $raw, now()->addHours(6));
        }

        return $raw;
    }

    /**
     * Ultra-fast lightweight price, stock & Buy Box lookup via GET /products/price-stock
     * in parallel chunks of up to 10 ASINs over the shared Keep-Alive HTTP client (45s timeout).
     */
    public function fetchPriceStock(
        array $products,
        ?string $country = 'US',
        array $options = []
    ): array {
        $cleaned = array_values(array_unique(array_filter(array_map(
            fn ($item) => trim((string) $item),
            $products
        ))));

        if (empty($cleaned)) {
            throw new Exception('At least one Amazon ASIN or URL is required.', 400);
        }

        $countryCode = $this->sanitizeCountry($country);
        $postalCode = isset($options['postal_code']) ? trim((string) $options['postal_code']) : '';
        $language = isset($options['language']) ? trim((string) $options['language']) : '';
        $chunks = array_chunk($cleaned, self::PRICE_STOCK_CHUNK_SIZE);
        $timeoutSeconds = self::PRICE_STOCK_TIMEOUT_SECONDS;

        $buildQuery = function (array $chunk) use ($countryCode, $postalCode, $language, $options): array {
            $query = [
                'products' => implode(',', $chunk),
                'country' => $countryCode,
            ];
            if ($postalCode !== '') {
                $query['postal_code'] = $postalCode;
            }
            if ($language !== '') {
                $query['language'] = $language;
            }
            if (!empty($options['fresh'])) {
                $query['fresh'] = 'true';
            }
            return $query;
        };

        $allResults = [];
        $chunkErrors = [];

        // Fast path: single chunk (<= 10 ASINs)
        if (count($chunks) === 1) {
            try {
                $response = $this->requestGet('/products/price-stock', $buildQuery($chunks[0]), $timeoutSeconds, 2);
                foreach ($this->extractBulkItems($response) as $item) {
                    $allResults[] = $item;
                }
            } catch (Throwable $e) {
                Log::warning("AmazonCustomScraperService price-stock chunk #0 failed: {$e->getMessage()}", [
                    'chunk' => $chunks[0],
                ]);
                $chunkErrors[] = [
                    'chunk_index' => 0,
                    'products' => $chunks[0],
                    'error' => $e->getMessage(),
                ];
            }

            return [
                'requested' => count($cleaned),
                'chunks' => 1,
                'results' => $allResults,
                'chunk_errors' => $chunkErrors,
            ];
        }

        // Process 30-ASIN chunks in bounded waves (max 2 concurrent requests) to avoid overloading shared hosting / proxy
        $client = $this->getHttpClient();
        $chunkWaves = array_chunk($chunks, self::MAX_CONCURRENT_BATCHES, true);

        foreach ($chunkWaves as $wave) {
            $promises = [];
            $chunkQueries = [];
            $startedAt = microtime(true);

            foreach ($wave as $chunkIndex => $chunk) {
                $query = $buildQuery($chunk);
                $chunkQueries[$chunkIndex] = $query;
                $promises[$chunkIndex] = $client->getAsync('products/price-stock', [
                    'query' => $query,
                    'timeout' => $timeoutSeconds,
                ]);
            }

            $settled = Utils::settle($promises)->wait();

            foreach ($settled as $chunkIndex => $outcome) {
                $chunk = $chunks[$chunkIndex];
                $needsRetry = false;
                $errMessage = null;

                if (($outcome['state'] ?? '') === 'fulfilled' && ($outcome['value'] ?? null) instanceof ResponseInterface) {
                    /** @var ResponseInterface $resp */
                    $resp = $outcome['value'];
                    $this->logScraperResponseHeaders('/products/price-stock', $resp, $startedAt);
                    $status = $resp->getStatusCode();
                    $bodyStr = (string) $resp->getBody();

                    if ($status === 200) {
                        $json = json_decode($bodyStr, true);
                        if (is_array($json)) {
                            foreach ($this->extractBulkItems($json) as $item) {
                                $allResults[] = $item;
                            }
                            continue;
                        }
                        $needsRetry = true;
                        $errMessage = 'Invalid JSON response received from Amazon Scraper API (/products/price-stock).';
                    } elseif ($status === 502) {
                        $needsRetry = true;
                        $errMessage = $this->extractApiError($status, $bodyStr);
                    } else {
                        $errMessage = "HTTP {$status}: " . $this->extractApiError($status, $bodyStr);
                    }
                } else {
                    $reason = $outcome['reason'] ?? null;
                    $errMessage = $reason instanceof Throwable ? $reason->getMessage() : 'Request failed';
                    $needsRetry = true;
                }

                if ($needsRetry) {
                    try {
                        $retryJson = $this->requestGet('/products/price-stock', $chunkQueries[$chunkIndex], $timeoutSeconds, 1);
                        foreach ($this->extractBulkItems($retryJson) as $item) {
                            $allResults[] = $item;
                        }
                        continue;
                    } catch (Throwable $retryErr) {
                        $errMessage = $retryErr->getMessage();
                    }
                }

                Log::warning("AmazonCustomScraperService price-stock chunk #{$chunkIndex} failed: {$errMessage}", [
                    'chunk' => $chunk,
                ]);
                $chunkErrors[] = [
                    'chunk_index' => $chunkIndex,
                    'products' => $chunk,
                    'error' => $errMessage ?? 'Unknown error',
                ];
            }
        }

        return [
            'requested' => count($cleaned),
            'chunks' => count($chunks),
            'results' => $allResults,
            'chunk_errors' => $chunkErrors,
        ];
    }

    /**
     * Extract up to $limit unique valid HTTP(S) image URLs from a raw scraper payload.
     *
     * @return array<int, string>
     */
    public function extractImageUrls(array $raw, int $limit = 8): array
    {
        $urls = [];
        if (!empty($raw['images']) && is_array($raw['images'])) {
            foreach ($raw['images'] as $img) {
                $url = '';
                if (is_string($img)) {
                    $url = trim($img);
                } elseif (is_array($img)) {
                    $url = trim((string) ($img['large'] ?? $img['hiRes'] ?? $img['link'] ?? $img['thumbnail'] ?? ''));
                }
                if ($url !== '' && str_starts_with($url, 'http')) {
                    $urls[] = $url;
                }
            }
        }
        $mainImage = is_string($raw['image'] ?? null) ? trim($raw['image']) : '';
        if ($mainImage !== '' && str_starts_with($mainImage, 'http')) {
            array_unshift($urls, $mainImage);
        }

        return array_slice(array_values(array_unique($urls)), 0, max(1, $limit));
    }

    /**
     * Fetch gallery image URLs for a single child variant ASIN via cached GET /products/details
     * over the shared Keep-Alive HTTP client.
     *
     * @return array<int, string>
     */
    public function fetchVariantGalleryImages(string $asin, ?string $country = 'US', array $options = []): array
    {
        $cleanAsin = strtoupper(trim($asin));
        if ($cleanAsin === '') {
            return [];
        }

        try {
            $raw = $this->fetchProductDetails($cleanAsin, $country, array_merge($options, [
                'timeout' => (int) ($options['timeout'] ?? 20),
            ]));
            return $this->extractImageUrls($raw, (int) ($options['limit'] ?? 8));
        } catch (Throwable $e) {
            Log::debug("AmazonCustomScraperService gallery fetch skipped for {$cleanAsin}: {$e->getMessage()}");
            return [];
        }
    }

    /**
     * Fetch gallery images, real availability text (catching delayed shipping like
     * "Usually ships within 1 to 2 months"), and quantity_left for multiple child variant
     * ASINs using comma-separated batched GET /products/details?product=ASIN1,ASIN2,...
     * (15 ASINs per batch, processed sequentially — NEVER 1 request per ASIN in parallel).
     *
     * Handles both response shapes from /products/details:
     * - 1 ASIN  -> single product object { "asin": "...", ... }
     * - 2+ ASINs -> { "products": [ { "asin": "...", ... }, ... ], "count": N, ... }
     *
     * @param  array<int, string>  $asins
     * @return array<string, array<string, mixed>>
     */
    public function fetchVariantDetailsBatch(array $asins, ?string $country = 'US', array $options = []): array
    {
        $cleaned = array_values(array_unique(array_filter(array_map(
            fn ($a) => strtoupper(trim((string) $a)),
            $asins
        ))));
        if (empty($cleaned)) {
            return [];
        }

        $countryCode = $this->sanitizeCountry($country);
        $postalCode = isset($options['postal_code']) ? trim((string) $options['postal_code']) : '';
        $limit = max(1, (int) ($options['limit'] ?? 8));
        $timeout = (int) ($options['timeout'] ?? 45);
        $batchSize = max(1, min(20, (int) ($options['batch_size'] ?? self::DETAILS_BATCH_SIZE)));

        $result = [];
        foreach (array_chunk($cleaned, $batchSize) as $chunkIndex => $chunk) {
            $query = [
                'product' => implode(',', $chunk),
                'country' => $countryCode,
            ];
            if ($postalCode !== '') {
                $query['postal_code'] = $postalCode;
            }
            if (!empty($options['fresh'])) {
                $query['fresh'] = 'true';
            }

            try {
                $json = $this->requestGet('/products/details', $query, $timeout, 1);
            } catch (Throwable $e) {
                Log::warning("AmazonCustomScraperService batched /products/details chunk #{$chunkIndex} failed: {$e->getMessage()}", [
                    'count' => count($chunk),
                ]);
                continue;
            }

            // Normalize both single-ASIN object and multi-ASIN { products: [...] } response shapes
            $items = [];
            if (isset($json['products']) && is_array($json['products'])) {
                $items = $json['products'];
            } elseif (!empty($json['asin'])) {
                $items = [$json];
            }

            foreach ($items as $item) {
                if (!is_array($item) || !empty($item['error'])) {
                    continue;
                }
                $asin = strtoupper(trim((string) ($item['asin'] ?? '')));
                if ($asin === '') {
                    continue;
                }

                $asinMismatch = !empty($item['asin_mismatch']);
                $avail = is_array($item['availability'] ?? null) ? $item['availability'] : [];
                $stockSummary = is_array($item['stock_summary'] ?? null) ? $item['stock_summary'] : [];
                $availText = trim((string) ($avail['text'] ?? $stockSummary['status_text'] ?? ''));
                $isInStock = array_key_exists('available', $item) && $item['available'] === false
                    ? false
                    : (array_key_exists('is_in_stock', $item)
                        ? (bool) $item['is_in_stock']
                        : (array_key_exists('is_in_stock', $avail)
                            ? (bool) $avail['is_in_stock']
                            : (array_key_exists('is_in_stock', $stockSummary) ? (bool) $stockSummary['is_in_stock'] : null)));
                if ($asinMismatch || $this->isDelayedOrUnavailableAvailability($availText)) {
                    $isInStock = false;
                }
                $qtyLeft = $avail['quantity_left'] ?? $stockSummary['quantity_left'] ?? null;

                $vDescHtml = $asinMismatch ? '' : $this->buildDescriptionHtml($item);
                $vAplus = (!$asinMismatch && !empty($item['aplus_description']) && is_string($item['aplus_description']))
                    ? trim($item['aplus_description'])
                    : null;
                $vRatingRaw = is_array($item['rating'] ?? null) ? ($item['rating']['average'] ?? null) : ($item['rating'] ?? null);
                $vReviewCountRaw = $item['review_count'] ?? (is_array($item['rating'] ?? null) ? ($item['rating']['count'] ?? null) : null);
                $vRatingScope = is_string($item['rating_scope'] ?? null) && in_array($item['rating_scope'], ['variant', 'parent'], true)
                    ? $item['rating_scope']
                    : null;

                $result[$asin] = [
                    'asin_mismatch' => $asinMismatch,
                    'images' => $asinMismatch ? [] : $this->extractImageUrls($item, $limit),
                    'description' => $vDescHtml !== '' ? $vDescHtml : null,
                    'aplus_description' => $vAplus !== '' ? $vAplus : null,
                    'title' => (!$asinMismatch && !empty($item['title']) && is_string($item['title'])) ? trim($item['title']) : null,
                    'weight' => (!$asinMismatch && is_scalar($item['weight'] ?? null)) ? trim((string) $item['weight']) : null,
                    'dimensions' => (!$asinMismatch && is_scalar($item['dimensions'] ?? null)) ? trim((string) $item['dimensions']) : null,
                    'rating' => is_numeric($vRatingRaw) && (float) $vRatingRaw > 0 ? round((float) $vRatingRaw, 2) : null,
                    'review_count' => is_numeric($vReviewCountRaw) && (int) $vReviewCountRaw >= 0 ? (int) $vReviewCountRaw : null,
                    'rating_scope' => $vRatingScope,
                    'availability_text' => $availText !== '' ? $availText : null,
                    'is_in_stock' => $isInStock,
                    'quantity_left' => is_numeric($qtyLeft) && (int) $qtyLeft > 0 ? (int) $qtyLeft : null,
                    'is_delayed' => $this->isDelayedOrUnavailableAvailability($availText),
                ];
            }
        }

        return $result;
    }

    /**
     * Fetch gallery image URLs for multiple child variant ASINs concurrently (10-ASIN batches)
     * via cached GET /products/details over the shared Keep-Alive HTTP client.
     *
     * @param  array<int, string>  $asins
     * @return array<string, array<int, string>>
     */
    public function fetchVariantGalleryImagesBatch(array $asins, ?string $country = 'US', array $options = []): array
    {
        $details = $this->fetchVariantDetailsBatch($asins, $country, $options);
        $result = [];
        foreach ($details as $asin => $info) {
            if (!empty($info['images'])) {
                $result[$asin] = $info['images'];
            }
        }
        return $result;
    }

    /**
     * Fetch multiple products in bulk via GET /products/bulk (chunks of up to 10 ASINs/URLs).
     */
    public function fetchBulkProducts(
        array $products,
        ?string $country = 'US',
        array $options = []
    ): array {
        $cleaned = array_values(array_unique(array_filter(array_map(
            fn ($item) => trim((string) $item),
            $products
        ))));

        if (empty($cleaned)) {
            throw new Exception('At least one Amazon ASIN or URL is required.', 400);
        }

        $countryCode = $this->sanitizeCountry($country);
        $postalCode = isset($options['postal_code']) ? trim((string) $options['postal_code']) : '';
        $language = isset($options['language']) ? trim((string) $options['language']) : '';
        $chunks = array_chunk($cleaned, self::BULK_CHUNK_SIZE);

        $allResults = [];
        $chunkErrors = [];

        foreach ($chunks as $chunkIndex => $chunk) {
            if ($chunkIndex > 0) {
                // 2s delay between bulk chunks to respect Amazon rate limits
                sleep(2);
            }

            $query = [
                'products' => implode(',', $chunk),
                'country' => $countryCode,
            ];
            if ($postalCode !== '') {
                $query['postal_code'] = $postalCode;
            }
            if ($language !== '') {
                $query['language'] = $language;
            }
            if (!empty($options['fresh'])) {
                $query['fresh'] = 'true';
            }

            try {
                $response = $this->requestGet('/products/bulk', $query, $this->getTimeout(), 2);
                $items = $this->extractBulkItems($response);
                foreach ($items as $item) {
                    $allResults[] = $item;
                }
            } catch (Throwable $e) {
                Log::warning("AmazonCustomScraperService bulk chunk #{$chunkIndex} failed: {$e->getMessage()}", [
                    'chunk' => $chunk,
                ]);
                $chunkErrors[] = [
                    'chunk_index' => $chunkIndex,
                    'products' => $chunk,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return [
            'requested' => count($cleaned),
            'chunks' => count($chunks),
            'results' => $allResults,
            'chunk_errors' => $chunkErrors,
        ];
    }

    /**
     * Enrich a batch of up to 10 variant ASINs via ultra-fast GET /products/price-stock
     * returning normalized price, availability, stock, Buy Box, title, and image for each ASIN.
     * Omits `fresh` by default so repeat previews hit the 30-minute API cache (~10ms).
     */
    public function enrichVariantsBatch(
        array $asins,
        ?string $country = 'US',
        array $options = []
    ): array {
        $cleaned = array_values(array_unique(array_filter(array_map(
            fn ($a) => strtoupper(trim((string) $a)),
            $asins
        ))));

        if (empty($cleaned)) {
            return [];
        }

        // Enforce chunk of at most 30 ASINs per call (single batched /products/price-stock request)
        $batch = array_slice($cleaned, 0, self::PRICE_STOCK_CHUNK_SIZE);
        $defaultStock = max(1, (int) ($options['default_stock'] ?? 20));
        $ps = $this->fetchPriceStock($batch, $country, [
            'postal_code' => $options['postal_code'] ?? null,
            'language' => $options['language'] ?? null,
            'fresh' => !empty($options['fresh']),
        ]);

        $byAsin = [];
        foreach (($ps['results'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $asin = strtoupper(trim((string) ($raw['asin'] ?? '')));
            if ($asin === '') {
                continue;
            }

            // Safely handle per-item error payloads without failing the batch
            if (!empty($raw['error'])) {
                $byAsin[$asin] = [
                    'asin' => $asin,
                    'price' => 0.0,
                    'available' => false,
                    'stock' => 0,
                    'availability_text' => is_string($raw['error']) ? $raw['error'] : 'Unavailable',
                    'has_buybox' => false,
                    'price_source' => null,
                    'product_title' => null,
                    'image' => null,
                    'price_fetched' => true,
                ];
                continue;
            }

            $price = $this->extractCurrentPrice($raw);
            $hasBuybox = $this->detectHasBuybox($raw, $price);
            $priceSource = $hasBuybox ? 'buybox' : ($price !== null ? 'lowest_new' : null);

            $isInStock = array_key_exists('is_in_stock', $raw)
                ? (bool) $raw['is_in_stock']
                : ($price !== null);
            $qtyLeft = $raw['max_quantity'] ?? null;
            $statusText = (string) ($raw['stock_status'] ?? ($isInStock ? 'In Stock' : 'Out of Stock'));
            $isDelayed = $this->isDelayedOrUnavailableAvailability($statusText);
            $effectiveAvailable = $isInStock && !$isDelayed && $price !== null;
            $stockQty = !$effectiveAvailable
                ? 0
                : (is_numeric($qtyLeft) && (int) $qtyLeft > 0 ? (int) $qtyLeft : $defaultStock);

            $image = (!empty($raw['image']) && is_string($raw['image']))
                ? trim($raw['image'])
                : null;

            $byAsin[$asin] = [
                'asin' => $asin,
                'price' => $price ?? 0.0,
                'available' => $effectiveAvailable,
                'stock' => $stockQty,
                'availability_text' => $statusText,
                'is_delayed' => $isDelayed,
                'has_buybox' => $hasBuybox,
                'price_source' => $priceSource,
                'product_title' => !empty($raw['title']) ? trim((string) $raw['title']) : null,
                'image' => $image,
                'price_fetched' => true,
            ];
        }

        // Ensure every requested ASIN in the batch is accounted for so UI doesn't stay stuck loading
        $results = [];
        foreach ($batch as $asin) {
            if (isset($byAsin[$asin])) {
                $results[] = $byAsin[$asin];
            } else {
                $results[] = [
                    'asin' => $asin,
                    'price' => 0.0,
                    'available' => false,
                    'stock' => 0,
                    'availability_text' => 'Unavailable',
                    'has_buybox' => false,
                    'price_source' => null,
                    'product_title' => null,
                    'image' => null,
                    'price_fetched' => true,
                ];
            }
        }

        return $results;
    }

    /**
     * Search Amazon products via GET /search.
     */
    public function searchProducts(string $queryText, array $options = []): array
    {
        $queryText = trim($queryText);
        if ($queryText === '') {
            throw new Exception('Search query is required.', 400);
        }

        $params = [
            'query' => $queryText,
            'country' => $this->sanitizeCountry($options['country'] ?? 'US'),
            'page' => max(1, (int) ($options['page'] ?? 1)),
        ];

        $optionalKeys = [
            'sort', 'min_price', 'max_price', 'brand', 'condition',
            'is_prime', 'four_stars_and_up', 'deals', 'category', 'node', 'seller', 'language',
        ];

        foreach ($optionalKeys as $key) {
            if (isset($options[$key]) && $options[$key] !== '' && $options[$key] !== null) {
                $val = $options[$key];
                if (is_bool($val)) {
                    $params[$key] = $val ? 'true' : 'false';
                } else {
                    $params[$key] = $val;
                }
            }
        }

        return $this->requestGet('/search', $params, 35, 2);
    }

    /**
     * Extract list of product payloads from /products/bulk response regardless of wrapper key.
     */
    protected function extractBulkItems(array $response): array
    {
        if (isset($response['products']) && is_array($response['products'])) {
            return $response['products'];
        }
        if (isset($response['results']) && is_array($response['results'])) {
            return $response['results'];
        }
        if (isset($response['items']) && is_array($response['items'])) {
            return $response['items'];
        }
        if (array_is_list($response)) {
            return $response;
        }
        return [];
    }

    /**
     * Detect whether Amazon availability text indicates delayed shipping, backorder,
     * pre-order, or unavailability (e.g. "Usually ships within 1 to 2 months")
     * even when Amazon still shows a Buy Box / is_in_stock=true.
     */
    public function isDelayedOrUnavailableAvailability(?string $availabilityText): bool
    {
        $text = strtolower(trim((string) $availabilityText));
        if ($text === '') {
            return false;
        }

        // Explicitly allow normal "In Stock" and "Only X left in stock - order soon"
        if (preg_match('/^(?:in\s+stock\.?$|only\s+\d+\s+left\s+in\s+stock)/i', $text)) {
            return false;
        }

        return (bool) preg_match(
            '/usually\s+ships\s+within|available\s+to\s+ship\s+in|temporarily\s+out\s+of\s+stock|currently\s+unavailable|out\s+of\s+stock|in\s+stock\s+soon|back-?order|pre-?order|not\s+yet\s+released|see\s+all\s+buying\s+options|no\s+featured\s+offers/i',
            $text
        );
    }

    /**
     * Detect whether a product/variant payload has a direct Amazon Buy Box
     * (vs "See All Buying Options" / 3rd-party offers only).
     */
    public function detectHasBuybox(array $raw, ?float $resolvedPrice = null): bool
    {
        $availText = strtolower(trim((string) (
            $raw['availability']['text']
            ?? $raw['stock_summary']['status_text']
            ?? $raw['stock_status']
            ?? ''
        )));
        if (
            $availText !== '' && (
                str_contains($availText, 'see all buying options')
                || str_contains($availText, 'no featured offers')
                || str_contains($availText, 'currently unavailable')
            )
        ) {
            return false;
        }

        // /products/price-stock returns top-level boolean has_buybox
        if (array_key_exists('has_buybox', $raw) && is_bool($raw['has_buybox'])) {
            return $raw['has_buybox'];
        }

        $pricingSummary = is_array($raw['pricing_summary'] ?? null) ? $raw['pricing_summary'] : [];
        if (array_key_exists('has_buybox', $pricingSummary) && is_bool($pricingSummary['has_buybox'])) {
            return $pricingSummary['has_buybox'];
        }

        if (!empty($pricingSummary['price_source']) && is_string($pricingSummary['price_source'])) {
            return strtolower(trim($pricingSummary['price_source'])) === 'buybox';
        }

        // /products/bulk and /products/details return a top-level "buybox" object (or null when suppressed)
        if (array_key_exists('buybox', $raw)) {
            return is_array($raw['buybox']) && !empty($raw['buybox']);
        }

        $directAmount = $raw['price']['amount'] ?? null;
        if (is_numeric($directAmount) && (float) $directAmount > 0) {
            return true;
        }

        return false;
    }

    /**
     * Null-safe price extraction following API best practices:
     * Always read from pricing_summary.current_price first (Buy Box -> lowest New offer fallback).
     */
    public function extractCurrentPrice(array $raw): ?float
    {
        $candidates = [
            $raw['pricing_summary']['current_price'] ?? null,
            $raw['price']['amount'] ?? null,
            $raw['lowest_new_price'] ?? null,
            $raw['pricing_summary']['lowest_new_price'] ?? null,
            $raw['pricing_summary']['lowest_offer_price'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (float) $candidate > 0) {
                return round((float) $candidate, 2);
            }
        }

        return null;
    }

    /**
     * Extract a clean brand name from a raw Amazon scraper payload, falling back to
     * details/overview/specifications/byline/manufacturer when top-level `brand` is blank.
     */
    public static function extractBrandName(array $raw, bool $includeManufacturer = true): string
    {
        $candidates = [];

        if (is_array($raw['brand'] ?? null)) {
            $candidates[] = (string) ($raw['brand']['name'] ?? '');
        } elseif (is_scalar($raw['brand'] ?? null)) {
            $candidates[] = (string) $raw['brand'];
        }

        foreach (['details', 'overview', 'product_overview'] as $section) {
            if (!empty($raw[$section]) && is_array($raw[$section])) {
                foreach (['brand', 'Brand', 'brand_name', 'Brand Name'] as $k) {
                    if (is_scalar($raw[$section][$k] ?? null)) {
                        $candidates[] = (string) $raw[$section][$k];
                    }
                }
            }
        }

        if (!empty($raw['specifications']) && is_array($raw['specifications'])) {
            foreach ($raw['specifications'] as $k => $v) {
                if (is_string($k) && strcasecmp(trim($k), 'brand') === 0 && is_scalar($v)) {
                    $candidates[] = (string) $v;
                } elseif (is_array($v)) {
                    $specName = trim((string) ($v['name'] ?? $v['key'] ?? ''));
                    if (strcasecmp($specName, 'brand') === 0 && is_scalar($v['value'] ?? null)) {
                        $candidates[] = (string) $v['value'];
                    }
                }
            }
        }

        foreach (['byline', 'byline_info'] as $bk) {
            if (is_array($raw[$bk] ?? null)) {
                $candidates[] = (string) ($raw[$bk]['text'] ?? $raw[$bk]['name'] ?? '');
            } elseif (is_scalar($raw[$bk] ?? null)) {
                $candidates[] = (string) $raw[$bk];
            }
        }

        foreach ($candidates as $cand) {
            $clean = self::cleanBrandString($cand);
            if ($clean !== '') {
                return $clean;
            }
        }

        if ($includeManufacturer) {
            return self::extractManufacturerName($raw);
        }

        return '';
    }

    /**
     * Extract manufacturer name separately so callers can prefer known title-prefix
     * product brands (e.g. "Neutrogena") over corporate parent companies (e.g. "Johnson & Johnson").
     */
    public static function extractManufacturerName(array $raw): string
    {
        $candidates = [];
        if (is_scalar($raw['manufacturer'] ?? null)) {
            $candidates[] = (string) $raw['manufacturer'];
        }
        foreach (['details', 'overview', 'product_overview'] as $section) {
            if (!empty($raw[$section]) && is_array($raw[$section])) {
                foreach (['manufacturer', 'Manufacturer'] as $k) {
                    if (is_scalar($raw[$section][$k] ?? null)) {
                        $candidates[] = (string) $raw[$section][$k];
                    }
                }
            }
        }
        foreach ($candidates as $cand) {
            $clean = self::cleanBrandString($cand);
            if ($clean !== '') {
                return $clean;
            }
        }

        return '';
    }

    /**
     * Strip Amazon storefront wrappers ("Visit the X Store", "Brand: X") and reject placeholders.
     */
    public static function cleanBrandString(?string $raw): string
    {
        $val = trim((string) $raw);
        if ($val === '') {
            return '';
        }

        $val = (string) preg_replace('/^\s*Visit\s+the\s+(.+?)\s+Store\s*$/i', '$1', $val);
        $val = (string) preg_replace('/^\s*(?:Brand|By)\s*:\s*/i', '', $val);
        $val = trim((string) preg_replace('/\s+/', ' ', $val));

        if ($val === '' || mb_strlen($val) > 120) {
            return '';
        }

        $lower = strtolower($val);
        if (in_array($lower, ['generic', 'unknown', 'n/a', 'na', 'none', 'unbranded', 'other'], true)) {
            return '';
        }

        return $val;
    }

    /**
     * Normalize a GET /products/full payload into both preview & AmazonImportService-compatible structure.
     */
    public function normalizeFullProduct(array $raw, int $defaultStock = 20): array
    {
        $asin = strtoupper(trim((string) ($raw['asin'] ?? '')));
        $title = trim((string) ($raw['title'] ?? ''));
        $brandName = self::extractBrandName($raw, false);
        $manufacturerName = self::extractManufacturerName($raw);

        $currentPrice = $this->extractCurrentPrice($raw);
        $hasBuybox = $this->detectHasBuybox($raw, $currentPrice);
        $priceSource = isset($raw['pricing_summary']['price_source']) && is_string($raw['pricing_summary']['price_source'])
            ? trim($raw['pricing_summary']['price_source'])
            : null;
        $listPriceRaw = $raw['pricing_summary']['list_price'] ?? $raw['price']['list_price'] ?? null;
        $listPrice = (is_numeric($listPriceRaw) && (float) $listPriceRaw > 0) ? round((float) $listPriceRaw, 2) : 0.0;
        $currency = $this->rowCurrency($raw) ?? 'USD';

        $stockSummary = is_array($raw['stock_summary'] ?? null) ? $raw['stock_summary'] : [];
        $availability = is_array($raw['availability'] ?? null) ? $raw['availability'] : [];

        $isInStock = array_key_exists('is_in_stock', $stockSummary)
            ? (bool) $stockSummary['is_in_stock']
            : (array_key_exists('is_in_stock', $availability) ? (bool) $availability['is_in_stock'] : ($currentPrice !== null));

        $statusText = (string) ($stockSummary['status_text'] ?? $availability['text'] ?? ($isInStock ? 'In Stock' : 'Out of Stock'));
        if ($this->isDelayedOrUnavailableAvailability($statusText)) {
            $isInStock = false;
        }

        $quantityLeft = $stockSummary['quantity_left'] ?? $availability['quantity_left'] ?? null;
        $stockQty = !$isInStock
            ? 0
            : (is_numeric($quantityLeft) && (int) $quantityLeft > 0 ? (int) $quantityLeft : $defaultStock);

        // Images (prefer large -> link -> thumbnail)
        $images = [];
        if (!empty($raw['images']) && is_array($raw['images'])) {
            foreach ($raw['images'] as $img) {
                if (is_string($img) && trim($img) !== '') {
                    $images[] = trim($img);
                } elseif (is_array($img)) {
                    $url = trim((string) ($img['large'] ?? $img['link'] ?? $img['thumbnail'] ?? ''));
                    if ($url !== '') {
                        $images[] = $url;
                    }
                }
            }
        }
        $images = array_values(array_unique($images));

        // Description HTML (bullets + description + A+ + specs table)
        $descriptionHtml = $this->buildDescriptionHtml($raw);

        // Specifications (merge overview + details)
        $specifications = [];
        foreach (['overview', 'details'] as $specKey) {
            if (!empty($raw[$specKey]) && is_array($raw[$specKey])) {
                foreach ($raw[$specKey] as $k => $v) {
                    if (is_scalar($v) && trim((string) $v) !== '') {
                        $label = ucwords(str_replace('_', ' ', (string) $k));
                        $specifications[$label] = trim((string) $v);
                    }
                }
            }
        }

        // Variations (preserve nested dimension ordering from variations.dimensions)
        $variants = [];
        $variationsRaw = is_array($raw['variations'] ?? null) ? $raw['variations'] : [];
        $variationProducts = is_array($variationsRaw['products'] ?? null) ? $variationsRaw['products'] : [];
        $dimensionOrder = [];
        if (!empty($variationsRaw['dimensions']) && is_array($variationsRaw['dimensions'])) {
            foreach ($variationsRaw['dimensions'] as $dim) {
                $dimName = is_array($dim) ? trim((string) ($dim['name'] ?? $dim['key'] ?? '')) : trim((string) $dim);
                if ($dimName !== '') {
                    $dimensionOrder[] = $dimName;
                }
            }
        }

        foreach ($variationProducts as $idx => $vp) {
            if (!is_array($vp)) {
                continue;
            }
            $vAsin = strtoupper(trim((string) ($vp['asin'] ?? '')));
            if ($vAsin === '') {
                continue;
            }

            $isCurrent = (bool) ($vp['is_current'] ?? false) || ($asin !== '' && $vAsin === $asin);

            // Normalize nested variant attributes in consistent dimension order
            $rawAttrs = is_array($vp['attributes'] ?? null) ? $vp['attributes'] : [];
            $vAttrs = [];
            if (!empty($dimensionOrder)) {
                foreach ($dimensionOrder as $dimName) {
                    foreach ($rawAttrs as $k => $val) {
                        if (strcasecmp(trim((string) $k), $dimName) === 0 && trim((string) $val) !== '') {
                            $vAttrs[$dimName] = trim((string) $val);
                            break;
                        }
                    }
                }
            }
            foreach ($rawAttrs as $k => $val) {
                $cleanK = trim((string) $k);
                $cleanV = trim((string) $val);
                if ($cleanK !== '' && $cleanV !== '') {
                    $alreadyExists = false;
                    foreach (array_keys($vAttrs) as $existingK) {
                        if (strcasecmp($existingK, $cleanK) === 0) {
                            $alreadyExists = true;
                            break;
                        }
                    }
                    if (!$alreadyExists) {
                        $vAttrs[$cleanK] = $cleanV;
                    }
                }
            }

            $vLabelParts = array_values(array_filter(array_map(fn ($val) => trim((string) $val), $vAttrs)));
            $vLabel = !empty($vLabelParts)
                ? implode(' / ', $vLabelParts)
                : (trim((string) ($vp['title'] ?? '')) ?: ('Variant ' . ($idx + 1)));

            if (empty($vAttrs) && $vLabel !== '') {
                $vAttrs['Option'] = $vLabel;
            }

            $vAsinMismatch = !empty($vp['asin_mismatch']);

            $vPriceRaw = is_array($vp['price'] ?? null)
                ? ($vp['price']['amount'] ?? null)
                : ($vp['price'] ?? null);
            $vPrice = (!$vAsinMismatch && is_numeric($vPriceRaw) && (float) $vPriceRaw > 0)
                ? round((float) $vPriceRaw, 2)
                : (!$vAsinMismatch && $isCurrent && $currentPrice !== null ? $currentPrice : 0.0);

            $vListPriceRaw = is_array($vp['list_price'] ?? null)
                ? ($vp['list_price']['amount'] ?? null)
                : ($vp['list_price'] ?? null);
            $vListPrice = (!$vAsinMismatch && is_numeric($vListPriceRaw) && (float) $vListPriceRaw > 0)
                ? round((float) $vListPriceRaw, 2)
                : null;

            $vAvail = is_array($vp['availability'] ?? null) ? $vp['availability'] : [];
            $vAvailText = trim((string) ($vAvail['text'] ?? ''));
            $vInStock = array_key_exists('available', $vp) && $vp['available'] === false
                ? false
                : (array_key_exists('is_in_stock', $vp)
                    ? (bool) $vp['is_in_stock']
                    : (array_key_exists('is_in_stock', $vAvail) ? (bool) $vAvail['is_in_stock'] : ($isCurrent ? $isInStock : ($vPrice > 0))));
            if ($vAsinMismatch || $this->isDelayedOrUnavailableAvailability($vAvailText)) {
                $vInStock = false;
            }

            $vQtyLeft = $vAvail['quantity_left'] ?? ($isCurrent ? $quantityLeft : null);
            $vStock = !$vInStock
                ? 0
                : (is_numeric($vQtyLeft) && (int) $vQtyLeft > 0 ? (int) $vQtyLeft : $defaultStock);

            $vImage = $vAsinMismatch ? '' : trim((string) ($vp['image'] ?? ''));
            if ($vImage === '' && !$vAsinMismatch && $isCurrent && !empty($images[0])) {
                $vImage = $images[0];
            }

            // Variant-specific product title (uses variant's own title, or parent title for current ASIN)
            $vProductTitle = (!$vAsinMismatch && !empty($vp['title']))
                ? trim((string) $vp['title'])
                : (!$vAsinMismatch && $isCurrent && $title !== '' ? $title : null);

            $vPriceFetched = !$vAsinMismatch && ((bool) ($vp['price_fetched'] ?? false) || ($isCurrent && $currentPrice !== null) || $vPrice > 0);
            $vHasBuybox = $vAsinMismatch
                ? false
                : ($isCurrent
                    ? $hasBuybox
                    : (array_key_exists('has_buybox', $vp) && is_bool($vp['has_buybox'])
                        ? $vp['has_buybox']
                        : ($vPriceFetched ? ($vPrice > 0) : null)));
            $vPriceSource = $isCurrent
                ? $priceSource
                : (isset($vp['price_source']) && is_string($vp['price_source']) ? trim($vp['price_source']) : null);

            $vImages = $vAsinMismatch ? [] : $this->extractImageUrls(is_array($vp) ? $vp : [], 8);
            if (empty($vImages) && !$vAsinMismatch && $isCurrent && !empty($images)) {
                $vImages = array_slice($images, 0, 8);
            } elseif (!$vAsinMismatch && $vImage !== '' && !in_array($vImage, $vImages, true)) {
                array_unshift($vImages, $vImage);
                $vImages = array_slice($vImages, 0, 8);
            }

            $vDescHtml = $vAsinMismatch ? '' : $this->buildDescriptionHtml($vp);
            $vAplusDesc = (!$vAsinMismatch && !empty($vp['aplus_description']) && is_string($vp['aplus_description']))
                ? trim($vp['aplus_description'])
                : null;
            $vRatingRaw = is_array($vp['rating'] ?? null) ? ($vp['rating']['average'] ?? null) : ($vp['rating'] ?? null);
            $vReviewCountRaw = $vp['review_count'] ?? (is_array($vp['rating'] ?? null) ? ($vp['rating']['count'] ?? null) : null);
            $vRatingScope = is_string($vp['rating_scope'] ?? null) && in_array($vp['rating_scope'], ['variant', 'parent'], true)
                ? $vp['rating_scope']
                : null;
            $vWeight = (!$vAsinMismatch && is_scalar($vp['weight'] ?? null) && trim((string) $vp['weight']) !== '')
                ? trim((string) $vp['weight'])
                : null;
            $vDimensions = (!$vAsinMismatch && is_scalar($vp['dimensions'] ?? null) && trim((string) $vp['dimensions']) !== '')
                ? trim((string) $vp['dimensions'])
                : null;

            $variants[] = [
                'id' => $vAsin,
                'asin' => $vAsin,
                'asin_mismatch' => $vAsinMismatch,
                'sku' => 'AMZ-' . $vAsin,
                'title' => $vLabel,
                'product_title' => $vProductTitle,
                'description' => $vDescHtml !== '' ? $vDescHtml : null,
                'aplus_description' => $vAplusDesc !== '' ? $vAplusDesc : null,
                'attributes' => $vAttrs,
                'price' => $vPrice,
                'list_price' => $vListPrice,
                'available' => $vInStock,
                'stock' => $vStock,
                'availability_text' => $vAvailText !== '' ? $vAvailText : ($vInStock ? 'In Stock' : 'Out of Stock'),
                'has_buybox' => $vHasBuybox,
                'price_source' => $vPriceSource,
                'rating' => (!$vAsinMismatch && is_numeric($vRatingRaw) && (float) $vRatingRaw > 0) ? round((float) $vRatingRaw, 2) : null,
                'review_count' => (!$vAsinMismatch && is_numeric($vReviewCountRaw) && (int) $vReviewCountRaw >= 0) ? (int) $vReviewCountRaw : null,
                'rating_scope' => $vAsinMismatch ? null : $vRatingScope,
                'weight' => $vWeight,
                'dimensions' => $vDimensions,
                'image' => $vImage !== '' ? $vImage : null,
                'images' => !empty($vImages) ? $vImages : null,
                'link' => $vp['link'] ?? null,
                'is_current' => $isCurrent,
                'price_fetched' => $vPriceFetched,
            ];
        }

        // Single-variant fallback (matches AmazonDatasetImportService)
        if (empty($variants) && $asin !== '') {
            $variants[] = [
                'id' => $asin,
                'asin' => $asin,
                'sku' => 'AMZ-' . $asin,
                'title' => $title !== '' ? 'Default Title' : $asin,
                'product_title' => $title !== '' ? $title : null,
                'attributes' => [],
                'price' => $currentPrice ?? 0.0,
                'available' => $isInStock,
                'stock' => $stockQty,
                'availability_text' => $statusText,
                'has_buybox' => $hasBuybox,
                'price_source' => $priceSource,
                'image' => $images[0] ?? null,
                'images' => !empty($images) ? array_slice($images, 0, 8) : null,
                'link' => (string) ($raw['link'] ?? "https://www.amazon.com/dp/{$asin}"),
                'is_current' => true,
                'price_fetched' => true,
            ];
        }

        // Rating
        $ratingAvg = (float) ($raw['rating']['average'] ?? 0.0);
        $ratingCount = (int) ($raw['rating']['count'] ?? 0);

        // Weight, dimensions & barcode extraction (prioritize package/shipping weight over single-unit item weight,
        // skipping bogus tiny placeholder weights like "0.01 ounces" and checking dimension strings as fallback)
        $weight = null;
        $weightUnit = 'kg';
        $weightCandidates = [
            $raw['details']['package_weight'] ?? null,
            $raw['details']['item_package_weight'] ?? null,
            $raw['details']['shipping_weight'] ?? null,
            is_scalar($raw['weight'] ?? null) ? $raw['weight'] : null,
            $raw['details']['item_weight'] ?? null,
            $raw['overview']['item_weight'] ?? null,
            $raw['details']['package_dimensions'] ?? null,
            $raw['details']['product_dimensions'] ?? null,
        ];
        foreach ($weightCandidates as $wCand) {
            $wStr = trim((string) $wCand);
            if ($wStr === '') {
                continue;
            }
            if (preg_match('/(?<!fl\s)(?<!fl\.\s)(?<!fluid\s)(?<![a-zA-Z0-9])([\d.]+)\s*(pounds?|lbs?|ounces?|oz|kilograms?|kg|grams?|g)\b/i', $wStr, $wm)) {
                $val = (float) $wm[1];
                if ($val <= 0) {
                    continue;
                }
                $u = strtolower($wm[2]);
                if (str_starts_with($u, 'lb') || str_starts_with($u, 'pound')) {
                    $unit = 'lb';
                    $ozEquiv = $val * 16.0;
                } elseif (str_starts_with($u, 'oz') || str_starts_with($u, 'ounce')) {
                    $unit = 'oz';
                    $ozEquiv = $val;
                } elseif ($u === 'g' || str_starts_with($u, 'gram')) {
                    $unit = 'g';
                    $ozEquiv = $val / 28.3495;
                } else {
                    $unit = 'kg';
                    $ozEquiv = $val * 35.274;
                }
                // Skip bogus Amazon placeholder weights (< 0.1 oz, e.g. "0.01 oz" on #4611 / #412)
                if ($ozEquiv < 0.1) {
                    continue;
                }
                $weight = $val;
                $weightUnit = $unit;
                break;
            }
        }

        $width = null;
        $height = null;
        $dimUnit = 'in';
        $rawDims = (string) ($raw['details']['product_dimensions'] ?? $raw['details']['package_dimensions'] ?? $raw['details']['item_package_dimensions_l_x_w_x_h'] ?? '');
        if ($rawDims !== '' && preg_match('/([\d.]+)\s*[x×]\s*([\d.]+)\s*[x×]\s*([\d.]+)\s*(inches?|in|cm|centimeters?|mm)/i', $rawDims, $dm)) {
            $width = (float) $dm[2];
            $height = (float) $dm[3];
            $du = strtolower($dm[4]);
            $dimUnit = str_starts_with($du, 'cm') || str_starts_with($du, 'cent') ? 'cm' : (str_starts_with($du, 'mm') ? 'mm' : 'in');
        }

        $barcode = null;
        $rawIds = is_array($raw['identifiers'] ?? null) ? $raw['identifiers'] : [];
        foreach (['upc', 'ean', 'gtin'] as $idKey) {
            $cand = $rawIds[$idKey] ?? ($raw['details'][$idKey] ?? null);
            if (is_array($cand)) {
                $cand = $cand[0] ?? null;
            }
            if (is_scalar($cand) && trim((string) $cand) !== '') {
                $barcode = trim((string) $cand);
                break;
            }
        }

        return [
            'asin' => $asin,
            'parent_asin' => $variationsRaw['parent_asin'] ?? null,
            'sku' => $asin !== '' ? 'AMZ-' . $asin : null,
            'title' => $title,
            'url' => (string) ($raw['link'] ?? ($asin !== '' ? "https://www.amazon.com/dp/{$asin}" : '')),
            'brand' => $brandName,
            'manufacturer' => $manufacturerName,
            'price' => $currentPrice ?? 0.0,
            'current_price' => $currentPrice,
            'has_buybox' => $hasBuybox,
            'price_source' => $priceSource,
            'list_price' => $listPrice,
            'currency' => $currency,
            'pricing_summary' => $raw['pricing_summary'] ?? null,
            'stock_summary' => [
                'is_in_stock' => $isInStock,
                'status_text' => $statusText,
                'quantity_left' => is_numeric($quantityLeft) ? (int) $quantityLeft : null,
                'is_fulfilled_by_amazon' => (bool) ($stockSummary['is_fulfilled_by_amazon'] ?? false),
                'is_sold_by_amazon' => (bool) ($stockSummary['is_sold_by_amazon'] ?? false),
                'ships_from' => $stockSummary['ships_from'] ?? null,
                'seller_name' => $stockSummary['seller_name'] ?? null,
            ],
            'available' => $isInStock,
            'stock' => $stockQty,
            'availability' => $statusText,
            'is_prime' => (bool) ($raw['is_prime'] ?? false),
            'delivery' => $raw['delivery'] ?? null,
            'deal_badge' => $raw['deal_badge'] ?? null,
            'coupon' => $raw['coupon'] ?? null,
            'badges' => $raw['badges'] ?? null,
            'bought_past_month' => $raw['bought_past_month'] ?? null,
            'rating' => $ratingAvg,
            'review_count' => $ratingCount,
            'images' => $images,
            'videos' => $raw['videos'] ?? [],
            'bullets' => is_array($raw['bullets'] ?? null) ? $raw['bullets'] : [],
            'description' => $descriptionHtml,
            'specifications' => $specifications,
            'identifiers' => $raw['identifiers'] ?? null,
            'categories' => $raw['categories'] ?? [],
            'weight' => $weight,
            'weight_unit' => $weightUnit,
            'width' => $width,
            'width_unit' => $dimUnit,
            'height' => $height,
            'height_unit' => $dimUnit,
            'barcode' => $barcode,
            'variations_meta' => [
                'parent_asin' => $variationsRaw['parent_asin'] ?? null,
                'count' => (int) ($variationsRaw['count'] ?? count($variants)),
                'prices_fetched_count' => (int) ($variationsRaw['prices_fetched_count'] ?? 0),
                'dimensions' => $variationsRaw['dimensions'] ?? [],
            ],
            'variants' => $variants,
            'offers_count' => (int) ($raw['offers_count'] ?? count($raw['offers'] ?? [])),
            'offers' => is_array($raw['offers'] ?? null) ? array_slice($raw['offers'], 0, 10) : [],
            'country' => $raw['country'] ?? 'US',
            'domain' => $raw['domain'] ?? 'www.amazon.com',
            'raw_payload' => $raw,
        ];
    }

    /**
     * Build clean product or per-variant HTML description from bullets[] + description only.
     * Never merges aplus_description (which contains Amazon storefront nav like "From the brand / Visit the Store")
     * and omits redundant "About this item" heading (rendered by the storefront UI).
     */
    protected function buildDescriptionHtml(array $raw): string
    {
        $parts = [];
        $escapeText = static function (string $text): string {
            $decoded = html_entity_decode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Escape <, >, & safely without turning apostrophes/quotes into &#039; / &quot;
            return htmlspecialchars($decoded, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        if (!empty($raw['bullets']) && is_array($raw['bullets'])) {
            $liItems = [];
            foreach ($raw['bullets'] as $bullet) {
                $b = trim((string) $bullet);
                if ($b !== '' && !preg_match('/^the\s+information\s+below\s+is\s+per-?pack\s+only$/i', $b)) {
                    $liItems[] = '<li>' . $escapeText($b) . '</li>';
                }
            }
            if (!empty($liItems)) {
                $parts[] = '<ul>' . implode('', $liItems) . '</ul>';
            }
        }

        $desc = trim((string) ($raw['description'] ?? ''));
        $desc = trim((string) preg_replace('/^(?:Product\s+)?Description\s*:?\s*/i', '', $desc));
        if ($desc !== '') {
            $parts[] = '<p>' . nl2br($escapeText($desc)) . '</p>';
        }

        return implode("\n", $parts);
    }

    /** Currency the API names; else that of the site or country, where one other than the store's own counts first. */
    private function rowCurrency(array $raw, ?string $country = null): ?string
    {
        return AmazonMarketplace::currencyCode($raw['pricing_summary']['currency'] ?? null)
            ?? AmazonMarketplace::currencyCode($raw['price']['currency'] ?? null)
            ?? AmazonMarketplace::currencyCode($raw['currency'] ?? null)
            ?? collect([
                AmazonMarketplace::currencyForUrl($raw['link'] ?? null),
                AmazonMarketplace::currencyForCountry($raw['country'] ?? null) ?? AmazonMarketplace::currencyForCountry($country),
            ])->filter()->sortBy(fn (string $c) => $c === AmazonMarketplace::storeCurrency())->first();
    }

    /**
     * Import a single product into the local database using GET /products/full
     * (or an already-normalized preview payload).
     */
    public function importProduct(
        string $productOrAsin,
        array $options = [],
        ?array $prefetchedNormalized = null
    ): Product {
        $defaultStock = max(1, (int) ($options['default_stock'] ?? 20));
        $profitMargin = (float) ($options['profit_margin_percent'] ?? 0.0);
        $markupType = ($options['markup_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage';
        $fixedMarkup = (float) ($options['fixed_markup_amount'] ?? 0.0);
        $categoryId = !empty($options['category_id']) ? (int) $options['category_id'] : null;
        $status = in_array(($options['status'] ?? 'published'), ['published', 'draft'], true)
            ? $options['status']
            : 'published';

        $markNoBuyboxUnavailable = !empty($options['mark_no_buybox_unavailable']);

        if ($prefetchedNormalized !== null && !empty($prefetchedNormalized['title'])) {
            $normalized = $prefetchedNormalized;
            $normalized['currency'] ??= AmazonMarketplace::currencyForCountry($normalized['country'] ?? $options['country'] ?? null);
        } else {
            $raw = $this->fetchFullProduct($productOrAsin, $options['country'] ?? 'US', [
                'postal_code' => $options['postal_code'] ?? null,
                'language' => $options['language'] ?? null,
                'include_offers' => $options['include_offers'] ?? true,
                'include_variation_prices' => $options['include_variation_prices'] ?? true,
                'max_variations' => $options['max_variations'] ?? 10,
            ]);
            $normalized = $this->normalizeFullProduct($raw, $defaultStock);
        }

        AmazonMarketplace::assertStoreCurrency(AmazonMarketplace::currencyCode($normalized['currency'] ?? null));

        // Apply "No Direct Buy Box" unavailability rules & per-variant overrides
        if (!empty($normalized['variants']) && is_array($normalized['variants'])) {
            foreach ($normalized['variants'] as &$v) {
                $forceUnavailable = !empty($v['force_unavailable']);
                $forceAvailable = !empty($v['force_available']);
                $vHasBuybox = array_key_exists('has_buybox', $v) ? $v['has_buybox'] : null;

                if ($forceUnavailable) {
                    $v['available'] = false;
                    $v['stock'] = 0;
                } elseif ($forceAvailable) {
                    $v['available'] = true;
                    $v['stock'] = max(1, (int) ($v['stock'] ?? 0) ?: $defaultStock);
                } elseif ($markNoBuyboxUnavailable && $vHasBuybox === false) {
                    $v['available'] = false;
                    $v['stock'] = 0;
                }
            }
            unset($v);
        } elseif ($markNoBuyboxUnavailable && array_key_exists('has_buybox', $normalized) && $normalized['has_buybox'] === false) {
            $normalized['available'] = false;
            $normalized['stock'] = 0;
        }

        // Populate per-variant gallery images for child variants missing a full gallery (up to 20 ASINs, cached)
        if (!empty($normalized['variants']) && is_array($normalized['variants'])) {
            $needGalleryAsins = [];
            foreach ($normalized['variants'] as $v) {
                $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                $existingGallery = is_array($v['images'] ?? null) ? $v['images'] : [];
                if ($vAsin !== '' && count($existingGallery) < 2) {
                    $needGalleryAsins[] = $vAsin;
                }
            }
            $needGalleryAsins = array_slice(array_values(array_unique($needGalleryAsins)), 0, 20);
            if (!empty($needGalleryAsins)) {
                $galleryMap = $this->fetchVariantGalleryImagesBatch($needGalleryAsins, $options['country'] ?? 'US', [
                    'postal_code' => $options['postal_code'] ?? null,
                    'limit' => 8,
                    'timeout' => 20,
                ]);
                foreach ($normalized['variants'] as &$v) {
                    $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                    if ($vAsin !== '' && !empty($galleryMap[$vAsin])) {
                        $v['images'] = $galleryMap[$vAsin];
                        if (empty($v['image'])) {
                            $v['image'] = $galleryMap[$vAsin][0];
                        }
                    }
                }
                unset($v);
            }
        }

        $product = $this->importService->persistNormalizedProduct(
            $normalized,
            $productOrAsin,
            $profitMargin,
            $categoryId,
            $defaultStock,
            $status,
            $markupType,
            $fixedMarkup
        );

        // Stamp amazon_synced_at = now so viewing the newly imported product does not trigger an immediate re-sync
        $product->forceFill(['amazon_synced_at' => SyncClock::nowForDb()])->save();

        return $product;
    }

    /**
     * Full product re-sync via Self-Hosted Amazon Scraper API:
     * 1. Calls GET /products/full (include_variation_prices=false) to detect updated details,
     *    images, specs, newly added variants, and removed/missing variants.
     * 2. Enriches all variant ASINs in batches of 30 via GET /products/price-stock (~1.3s/batch)
     *    for live prices, stock, max_quantity, Buy Box status, and variant-specific titles.
     * 3. Persists via AmazonImportService::persistNormalizedProduct() so added/soft-disabled
     *    variant telemetry, markup preservation, and amazon_synced_at = now are all updated.
     */
    public function fullResyncProduct(
        string $asinOrUrl,
        float $profitMarginPercent = 0.0,
        ?int $categoryId = null,
        int $defaultStock = 20,
        string $status = 'published',
        string $markupType = 'percentage',
        float $fixedMarkupAmount = 0.0,
        array $options = []
    ): Product {
        $country = $options['country'] ?? 'US';
        $postalCode = trim((string) ($options['postal_code'] ?? '11372')) ?: '11372';
        $markNoBuyboxUnavailable = array_key_exists('mark_no_buybox_unavailable', $options)
            ? (bool) $options['mark_no_buybox_unavailable']
            : true;

        // Step 1: Fast full product details + complete variant list (fresh=true so live rating, review_count,
        // specs, and newly added/removed variants are never served from stale Scraper API cache)
        $raw = $this->fetchProductDetails($asinOrUrl, $country, [
            'postal_code' => $postalCode,
            'fresh' => true,
        ]);

        $normalized = $this->normalizeFullProduct($raw, $defaultStock);

        // Step 2: Enrich all variant ASINs in batches of 30 via ultra-fast GET /products/price-stock?fresh=true
        $variantAsins = [];
        if (!empty($normalized['variants']) && is_array($normalized['variants'])) {
            foreach ($normalized['variants'] as $v) {
                $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                if ($vAsin !== '') {
                    $variantAsins[] = $vAsin;
                }
            }
        }
        $variantAsins = array_values(array_unique($variantAsins));

        if (!empty($variantAsins)) {
            $psResult = $this->fetchPriceStock($variantAsins, $country, [
                'postal_code' => $postalCode,
                'fresh' => true,
            ]);

            $psByAsin = [];
            $psErrorsByAsin = [];
            foreach (($psResult['results'] ?? []) as $psRow) {
                if (!is_array($psRow)) {
                    continue;
                }
                $rAsin = strtoupper(trim((string) ($psRow['asin'] ?? '')));
                if (!empty($psRow['error'])) {
                    if ($rAsin !== '') {
                        $psErrorsByAsin[$rAsin] = (string) $psRow['error'];
                    }
                    continue;
                }
                if ($rAsin !== '') {
                    $psByAsin[$rAsin] = $psRow;
                }
            }
            foreach (($psResult['chunk_errors'] ?? []) as $chunkErr) {
                foreach (($chunkErr['products'] ?? []) as $errAsin) {
                    $rAsin = strtoupper(trim((string) $errAsin));
                    if ($rAsin !== '') {
                        $psErrorsByAsin[$rAsin] = (string) ($chunkErr['error'] ?? 'price_stock_chunk_error');
                    }
                }
            }

            foreach ($normalized['variants'] as &$v) {
                $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                if ($vAsin !== '' && isset($psByAsin[$vAsin])) {
                    $ps = $psByAsin[$vAsin];
                    $vPrice = $this->extractCurrentPrice($ps) ?? 0.0;
                    $psRawInStock = array_key_exists('is_in_stock', $ps) ? $ps['is_in_stock'] : null;
                    $psRawBuybox = array_key_exists('has_buybox', $ps) ? $ps['has_buybox'] : null;
                    $psAvailText = trim((string) (
                        $ps['availability']['text']
                        ?? $ps['stock_summary']['status_text']
                        ?? $ps['stock_status']
                        ?? ''
                    ));

                    // Silent/soft-blocked empty response (all null/empty without explicit Amazon OOS):
                    // preserve existing DB price & stock instead of wiping to 0.
                    if ($vPrice <= 0 && $psRawInStock === null && $psRawBuybox === null && $psAvailText === '') {
                        $v['preserve_stock_on_error'] = true;
                        $v['scrape_error'] = 'empty_price_stock_payload';
                        continue;
                    }

                    $vHasBuybox = $this->detectHasBuybox($ps, $vPrice > 0 ? $vPrice : null);
                    $vIsDelayed = $this->isDelayedOrUnavailableAvailability($psAvailText);
                    $vIsInStock = is_bool($psRawInStock)
                        ? $psRawInStock
                        : ($vPrice > 0);
                    $vQtyLeft = $ps['max_quantity'] ?? null;

                    $v['price'] = $vPrice;
                    $v['has_buybox'] = $vHasBuybox;
                    $v['price_fetched'] = true;
                    $v['preserve_stock_on_error'] = false;

                    if (!empty($ps['title']) && is_string($ps['title'])) {
                        $v['product_title'] = trim($ps['title']);
                    }
                    if (!empty($ps['image']) && is_string($ps['image'])) {
                        $v['image'] = trim($ps['image']);
                    }
                    if ($psAvailText !== '') {
                        $v['availability_text'] = $psAvailText;
                    }

                    $vAvailable = $vIsInStock && !$vIsDelayed && $vPrice > 0 && (!$markNoBuyboxUnavailable || $vHasBuybox);
                    $v['available'] = $vAvailable;
                    $v['stock'] = $vAvailable
                        ? (is_numeric($vQtyLeft) && (int) $vQtyLeft > 0 ? (int) $vQtyLeft : $defaultStock)
                        : 0;
                } elseif (isset($psErrorsByAsin[$vAsin]) || ($vAsin !== '' && in_array($vAsin, $variantAsins, true))) {
                    // Any variant that was requested in /products/price-stock but returned an error
                    // (503 dogs page / captcha / timeout) OR was silently omitted from the response:
                    // NEVER wipe existing variant stock or price to 0.
                    $v['preserve_stock_on_error'] = true;
                    $v['scrape_error'] = $psErrorsByAsin[$vAsin] ?? 'missing_from_price_stock_response';
                } elseif ($markNoBuyboxUnavailable && array_key_exists('has_buybox', $v) && $v['has_buybox'] === false) {
                    $v['available'] = false;
                    $v['stock'] = 0;
                }
            }
            unset($v);
        }

        // Step 2b: Fetch per-variant details ONLY for variants still missing description or gallery images
        // (avoids redundant Amazon hits & CAPTCHAs when Step 1 /products/details already returned per-variant data).
        if (!empty($normalized['variants']) && is_array($normalized['variants'])) {
            $needDetailAsins = [];
            foreach ($normalized['variants'] as $vCheck) {
                $vAsinCheck = strtoupper(trim((string) ($vCheck['asin'] ?? '')));
                if ($vAsinCheck === '') {
                    continue;
                }
                $hasDesc = !empty($vCheck['description']) && is_string($vCheck['description']);
                $hasGallery = !empty($vCheck['images']) && is_array($vCheck['images']) && count($vCheck['images']) > 1;
                if (!$hasDesc || !$hasGallery) {
                    $needDetailAsins[] = $vAsinCheck;
                }
            }
            $detailTargetAsins = array_slice(array_values(array_unique($needDetailAsins)), 0, 60);
            if (!empty($detailTargetAsins)) {
                $detailsMap = $this->fetchVariantDetailsBatch($detailTargetAsins, $country, [
                    'postal_code' => $postalCode,
                    'limit' => 8,
                    'timeout' => 30,
                    'fresh' => true,
                ]);
                foreach ($normalized['variants'] as &$v) {
                    $vAsin = strtoupper(trim((string) ($v['asin'] ?? '')));
                    if ($vAsin === '' || empty($detailsMap[$vAsin])) {
                        continue;
                    }
                    $det = $detailsMap[$vAsin];
                    if (!empty($det['asin_mismatch'])) {
                        $v['asin_mismatch'] = true;
                        $v['description'] = null;
                        $v['aplus_description'] = null;
                        $v['images'] = [];
                        $v['available'] = false;
                        $v['stock'] = 0;
                        continue;
                    }
                    if (!empty($det['images'])) {
                        $v['images'] = $det['images'];
                        $v['image'] = $det['images'][0];
                    }
                    if (!empty($det['description'])) {
                        $v['description'] = $det['description'];
                    }
                    if (!empty($det['aplus_description'])) {
                        $v['aplus_description'] = $det['aplus_description'];
                    }
                    if (!empty($det['title'])) {
                        $v['product_title'] = $det['title'];
                    }
                    if (!empty($det['rating'])) {
                        $v['rating'] = $det['rating'];
                    }
                    if (isset($det['review_count']) && $det['review_count'] !== null) {
                        $v['review_count'] = $det['review_count'];
                    }
                    if (!empty($det['rating_scope'])) {
                        $v['rating_scope'] = $det['rating_scope'];
                    }
                    if (!empty($det['weight'])) {
                        $v['weight'] = $det['weight'];
                    }
                    if (!empty($det['dimensions'])) {
                        $v['dimensions'] = $det['dimensions'];
                    }
                    if (!empty($det['availability_text'])) {
                        $v['availability_text'] = $det['availability_text'];
                    }
                    if (!empty($det['is_delayed']) || $det['is_in_stock'] === false) {
                        $v['available'] = false;
                        $v['stock'] = 0;
                        $v['is_delayed'] = !empty($det['is_delayed']);
                    } elseif (!empty($v['available']) && !empty($det['quantity_left'])) {
                        $v['stock'] = (int) $det['quantity_left'];
                    }
                }
                unset($v);
            }
        }

        // Step 3: Persist into DB (updates details, adds new variants, soft-disables removed variants)
        $product = $this->importService->persistNormalizedProduct(
            $normalized,
            $asinOrUrl,
            $profitMarginPercent,
            $categoryId,
            $defaultStock,
            $status,
            $markupType,
            $fixedMarkupAmount
        );

        $product->forceFill(['amazon_synced_at' => SyncClock::nowForDb()])->save();

        return $product;
    }

    /**
     * Bulk sync prices & stock for existing Amazon products in chunks of up to 10 ASINs
     * via GET /products/bulk with retry on 502.
     */
    public function bulkSyncPricesAndStock(
        array $asins = [],
        ?string $country = 'US',
        array $options = []
    ): array {
        $targetAsins = array_values(array_unique(array_filter(array_map(
            fn ($a) => strtoupper(trim((string) $a)),
            $asins
        ))));

        // If no ASINs passed, sync existing Amazon products from DB (default up to 30)
        if (empty($targetAsins)) {
            $limit = max(1, min(100, (int) ($options['limit'] ?? 30)));
            $targetAsins = Product::where('is_amazon_product', true)
                ->whereNotNull('amazon_asin')
                ->where('amazon_asin', '!=', '')
                ->orderByRaw('amazon_synced_at IS NULL DESC, amazon_synced_at ASC')
                ->limit($limit)
                ->pluck('amazon_asin')
                ->map(fn ($a) => strtoupper(trim((string) $a)))
                ->unique()
                ->values()
                ->all();
        }

        if (empty($targetAsins)) {
            return [
                'requested' => 0,
                'updated_products' => 0,
                'updated_variants' => 0,
                'not_found_in_db' => 0,
                'skipped_no_price' => 0,
                'chunk_errors' => [],
                'items' => [],
            ];
        }

        AmazonMarketplace::assertStoreCurrency(AmazonMarketplace::currencyForCountry($country ?: 'US'));

        $bulk = $this->fetchPriceStock($targetAsins, $country, array_merge($options, [
            'fresh' => true,
        ]));
        // Before the first save, so a refusal leaves every product as it was.
        foreach ($bulk['results'] as $raw) {
            if (is_array($raw) && empty($raw['error'])) {
                AmazonMarketplace::assertStoreCurrency($this->rowCurrency($raw, $country));
            }
        }
        $now = SyncClock::nowForDb();

        $updatedProducts = 0;
        $updatedVariants = 0;
        $notFoundInDb = 0;
        $skippedNoPrice = 0;
        $syncedItems = [];

        foreach ($bulk['results'] as $raw) {
            if (!is_array($raw) || !empty($raw['error'])) {
                continue;
            }
            $asin = strtoupper(trim((string) ($raw['asin'] ?? '')));
            if ($asin === '') {
                continue;
            }

            $costPrice = $this->extractCurrentPrice($raw);
            $hasBuybox = $this->detectHasBuybox($raw, $costPrice);
            $isInStock = array_key_exists('is_in_stock', $raw)
                ? (bool) $raw['is_in_stock']
                : ($costPrice !== null);
            $isInStock = $isInStock && $hasBuybox && $costPrice !== null;
            $qtyLeft = $raw['max_quantity'] ?? null;

            $product = Product::where('amazon_asin', $asin)->first();
            $variant = ProductVariant::where('amazon_asin', $asin)->first();

            if (!$product && !$variant) {
                $notFoundInDb++;
                $syncedItems[] = [
                    'asin' => $asin,
                    'status' => 'not_in_db',
                    'cost_price' => $costPrice,
                    'is_in_stock' => $isInStock,
                ];
                continue;
            }

            if ($product) {
                $priceRule = SyncPriceRule::startForAmazon($product, [$asin => (float) $costPrice], (float) $costPrice);
                $markupType = $product->sync_markup_type ?: 'percentage';
                $markupValue = (float) ($product->sync_markup_value ?? 0);
                $newStock = !$isInStock
                    ? 0
                    : (is_numeric($qtyLeft) && (int) $qtyLeft > 0 ? (int) $qtyLeft : max(1, (int) ($product->stock_quantity ?: 20)));

                $updateData = [
                    'stock_quantity' => $newStock,
                    'amazon_synced_at' => $now,
                ];

                if ($costPrice !== null && $costPrice > 0) {
                    $salePrice = $markupType === 'fixed'
                        ? round(max(0.01, $costPrice + $markupValue), 2)
                        : round(max(0.01, $costPrice * (1 + ($markupValue / 100))), 2);

                    $salePrice = $priceRule->check((float) $product->price, $salePrice, $costPrice, $asin);
                    $listCost = (float) ($raw['pricing_summary']['list_price'] ?? $raw['price']['list_price'] ?? 0);
                    $originalPrice = ($listCost > $costPrice)
                        ? ($markupType === 'fixed'
                            ? round(max(0, $listCost + $markupValue), 2)
                            : round(max(0, $listCost * (1 + ($markupValue / 100))), 2))
                        : $salePrice;

                    $updateData['cost_per_item'] = $costPrice;
                    $updateData['price'] = $salePrice;
                    $updateData['original_price'] = $originalPrice;
                } else {
                    $skippedNoPrice++;
                }

                $product->fill($updateData);
                $priceRule->dropSaleBelowCost($product, 'sale_price', (float) $costPrice, $asin);
                $priceRule->finish();
                $product->save();
                $updatedProducts++;

                $syncedItems[] = [
                    'asin' => $asin,
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'status' => 'updated',
                    'cost_price' => $costPrice,
                    'sale_price' => $updateData['price'] ?? $product->price,
                    'stock_quantity' => $newStock,
                    'is_in_stock' => $isInStock,
                ];
            }

            if ($variant) {
                $parent = $variant->product()->first();
                $priceRule = $parent ? SyncPriceRule::startForAmazon($parent, [$asin => (float) $costPrice], 0.0) : null;
                $markupType = $parent?->sync_markup_type ?: 'percentage';
                $markupValue = (float) ($parent?->sync_markup_value ?? 0);
                $vStock = !$isInStock
                    ? 0
                    : (is_numeric($qtyLeft) && (int) $qtyLeft > 0 ? (int) $qtyLeft : max(1, (int) ($variant->stock ?: 20)));

                $vUpdate = [
                    'stock' => $vStock,
                    'available_quantity' => $vStock,
                ];

                if ($costPrice !== null && $costPrice > 0) {
                    $vUpdate['price'] = $markupType === 'fixed'
                        ? round(max(0.01, $costPrice + $markupValue), 2)
                        : round(max(0.01, $costPrice * (1 + ($markupValue / 100))), 2);
                    if ($priceRule) {
                        $vUpdate['price'] = $priceRule->check((float) $variant->price, $vUpdate['price'], $costPrice, $asin);
                    }
                }

                $variant->fill($vUpdate);
                $priceRule?->dropSaleBelowCost($variant, 'discount_price', (float) $costPrice, $asin);
                $variant->save();
                if ($parent) {
                    $priceRule->finish();
                    $parent->update(['amazon_synced_at' => $now]);
                    $parent->syncLowestVariantPrice();
                }
                $updatedVariants++;
            }
        }

        return [
            'requested' => $bulk['requested'],
            'chunks' => $bulk['chunks'],
            'updated_products' => $updatedProducts,
            'updated_variants' => $updatedVariants,
            'not_found_in_db' => $notFoundInDb,
            'skipped_no_price' => $skippedNoPrice,
            'chunk_errors' => $bulk['chunk_errors'],
            'items' => $syncedItems,
        ];
    }
}
