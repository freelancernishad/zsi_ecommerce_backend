<?php

namespace AliExpress\Services;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class AliExpressService
{
    protected string $apiKey;
    protected string $appKey;
    protected string $appSecret;
    protected string $accessToken;
    protected string $refreshToken;
    protected string $tokenExpiresAt;
    protected string $userNick;
    protected string $gatewayUrl;
    protected string $restUrl;
    protected string $rapidApiKey;
    protected string $rapidApiHost;
    protected string $scraperProvider;
    protected float $defaultProfitMargin;
    protected int $defaultStock;
    protected string $shipToCountry;
    protected string $currency;

    public function __construct()
    {
        $this->loadSettings();
    }

    /**
     * Load settings dynamically from SiteSetting database table or config.
     */
    public function loadSettings(): void
    {
        $settings = SiteSetting::where('group', 'aliexpress')->pluck('value', 'key')->toArray();

        // Helper to extract scalar value if stored as JSON / array
        $getVal = function ($key, $default = '') use ($settings) {
            $val = $settings[$key] ?? config("aliexpress.{$key}", $default);
            if (is_array($val)) {
                return (string)($val[0] ?? $default);
            }
            return (string)($val ?? $default);
        };

        $this->apiKey = trim($getVal('aliexpress_api_key', config('aliexpress.api_key', '')));
        $this->appKey = trim($getVal('aliexpress_app_key', config('aliexpress.app_key', '')));
        $this->appSecret = trim($getVal('aliexpress_app_secret', config('aliexpress.app_secret', '')));
        $this->accessToken = trim($getVal('aliexpress_access_token', ''));
        $this->refreshToken = trim($getVal('aliexpress_refresh_token', ''));
        $this->tokenExpiresAt = trim($getVal('aliexpress_token_expires_at', ''));
        $this->userNick = trim($getVal('aliexpress_user_nick', ''));

        $this->gatewayUrl = 'https://api-sg.aliexpress.com/sync';
        $this->restUrl = 'https://api-sg.aliexpress.com/rest';

        $this->rapidApiKey = $getVal('aliexpress_rapidapi_key', config('aliexpress.rapidapi_key', ''));
        $this->rapidApiHost = $getVal('aliexpress_rapidapi_host', config('aliexpress.rapidapi_host', 'aliexpress-datahub.p.rapidapi.com'));
        $this->scraperProvider = $getVal('aliexpress_scraper_provider', config('aliexpress.scraper_provider', 'auto'));

        $this->defaultProfitMargin = (float)($getVal('aliexpress_default_profit_margin', (string)config('aliexpress.default_profit_margin', 20.0)));
        $this->defaultStock = (int)($getVal('aliexpress_default_stock', (string)config('aliexpress.default_stock', 50)));
        $this->shipToCountry = $getVal('aliexpress_ship_to_country', config('aliexpress.ship_to_country', 'US'));
        $this->currency = $getVal('aliexpress_currency', config('aliexpress.currency', 'USD'));
    }

    /**
     * Extract clean AliExpress Product ID from URL or string.
     */
    public function parseProductId(string $urlOrId): string
    {
        $cleaned = trim($urlOrId);

        // If numeric ID
        if (preg_match('/^\d+$/', $cleaned)) {
            return $cleaned;
        }

        // Match /item/100500xxxxxx.html or /i/100500xxxxxx.html or productId=100500xxxxxx
        if (preg_match('/(?:item|i)\/(\d+)\.html/i', $cleaned, $matches)) {
            return $matches[1];
        }

        if (preg_match('/(?:productId|itemId)=(\d+)/i', $cleaned, $matches)) {
            return $matches[1];
        }

        if (preg_match('/\/(\d{10,16})\.html/i', $cleaned, $matches)) {
            return $matches[1];
        }

        if (preg_match('/(\d{10,16})/', $cleaned, $matches)) {
            return $matches[1];
        }

        return $cleaned;
    }

    /**
     * Calculate AliExpress TOP / IOP SHA256 / MD5 signature.
     * Note: For IOP REST endpoints (e.g. /auth/token/create), $apiPath must be prepended.
     */
    public function calculateSignature(array $params, string $secret, string $signMethod = 'sha256', string $apiPath = ''): string
    {
        ksort($params);
        $stringToBeSigned = $apiPath;

        foreach ($params as $k => $v) {
            if ($k !== '' && $v !== null && !str_starts_with((string)$k, '@')) {
                $stringToBeSigned .= $k . $v;
            }
        }

        if (strtolower($signMethod) === 'sha256') {
            return strtoupper(hash_hmac('sha256', $stringToBeSigned, $secret));
        }

        return strtoupper(md5($secret . $stringToBeSigned . $secret));
    }

    /**
     * Execute an official AliExpress Open Platform Gateway RPC call.
     */
    public function executeGatewayCall(string $method, array $bizParams = [], bool $needSession = true): array
    {
        $this->loadSettings();

        if (empty($this->appKey) || empty($this->appSecret)) {
            throw new Exception("AliExpress App Key or App Secret is not configured in settings.");
        }

        // Auto-refresh expired OAuth access token if refresh token is present
        if (
            $needSession
            && !empty($this->refreshToken)
            && !empty($this->tokenExpiresAt)
            && strtotime($this->tokenExpiresAt) <= time()
        ) {
            try {
                $this->refreshAccessToken();
            } catch (Exception $e) {
                Log::warning('AliExpress auto token refresh failed: ' . $e->getMessage());
            }
        }

        $publicParams = [
            'app_key' => $this->appKey,
            'timestamp' => (string)round(microtime(true) * 1000),
            'format' => 'json',
            'v' => '2.0',
            'sign_method' => 'sha256',
            'method' => $method,
        ];

        // Always pass access_token / session if token exists
        if (!empty($this->accessToken)) {
            $publicParams['session'] = $this->accessToken;
            $publicParams['access_token'] = $this->accessToken;
        }

        $allParams = array_merge($publicParams, $bizParams);
        $allParams['sign'] = $this->calculateSignature($allParams, $this->appSecret, 'sha256');

        $response = Http::withOptions([
                'verify' => false,
                'curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4],
            ])
            ->asForm()
            ->timeout(25)
            ->post($this->gatewayUrl, $allParams);

        if ($response->failed()) {
            throw new Exception("AliExpress Gateway HTTP Error ({$response->status()}): " . $response->body());
        }

        $result = $response->json();

        // Check for Gateway error responses
        if (isset($result['error_response'])) {
            $errCode = $result['error_response']['code'] ?? 'Unknown';
            $errMsg = $result['error_response']['msg'] ?? $result['error_response']['sub_msg'] ?? 'AliExpress API Error';
            throw new Exception("AliExpress API Error [{$errCode}]: {$errMsg}");
        }

        return $result;
    }

    /**
     * Exchange OAuth authorization code for Access Token and Refresh Token.
     * API: /auth/token/create
     */
    public function createTokenFromCode(string $code): array
    {
        $this->loadSettings();

        if (empty($this->appKey) || empty($this->appSecret)) {
            throw new Exception("AliExpress App Key or App Secret is not configured in settings.");
        }

        $cleanCode = trim($code);
        if (str_contains($cleanCode, 'code=')) {
            if (preg_match('/[?&]code=([^&]+)/', $cleanCode, $matches)) {
                $cleanCode = urldecode($matches[1]);
            }
        }

        $params = [
            'app_key' => $this->appKey,
            'timestamp' => (string)round(microtime(true) * 1000),
            'sign_method' => 'sha256',
            'code' => $cleanCode,
        ];

        // Prepend apiPath for IOP REST protocol signature
        $params['sign'] = $this->calculateSignature($params, $this->appSecret, 'sha256', '/auth/token/create');

        $endpoint = $this->restUrl . '/auth/token/create';
        $response = Http::withOptions([
                'verify' => false,
                'curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4],
            ])
            ->asForm()
            ->timeout(15)
            ->post($endpoint, $params);

        if ($response->failed()) {
            throw new Exception("Failed to exchange token: HTTP " . $response->status());
        }

        $data = $response->json();

        if (isset($data['code']) && $data['code'] !== '0' && $data['code'] !== 0) {
            $msg = $data['message'] ?? $data['msg'] ?? $data['sub_msg'] ?? ('OAuth token exchange failed (Error Code: ' . ($data['code'] ?? 'Unknown') . ')');
            Log::error('AliExpress Token Exchange Failed', ['response' => $data, 'endpoint' => $endpoint]);
            throw new Exception("AliExpress Token Error: {$msg}");
        }

        // Extract token data
        $accessToken = $data['access_token'] ?? '';
        $refreshToken = $data['refresh_token'] ?? '';
        $expiresIn = (int)($data['expires_in'] ?? 2592000); // 30 days default
        $userNick = $data['user_nick'] ?? $data['account'] ?? '';

        if (!empty($accessToken)) {
            SiteSetting::setValue('aliexpress_access_token', $accessToken, 'aliexpress');
            if (!empty($refreshToken)) {
                SiteSetting::setValue('aliexpress_refresh_token', $refreshToken, 'aliexpress');
            }
            if (!empty($userNick)) {
                SiteSetting::setValue('aliexpress_user_nick', $userNick, 'aliexpress');
            }
            SiteSetting::setValue('aliexpress_token_expires_at', now()->addSeconds($expiresIn)->toDateTimeString(), 'aliexpress');

            $this->accessToken = $accessToken;
            $this->refreshToken = $refreshToken;
            $this->userNick = $userNick;
        }

        return $data;
    }

    /**
     * Refresh an expired Access Token using Refresh Token.
     * API: /auth/token/refresh
     */
    public function refreshAccessToken(): array
    {
        $this->loadSettings();

        if (empty($this->appKey) || empty($this->appSecret) || empty($this->refreshToken)) {
            throw new Exception("Missing App Key, Secret, or Refresh Token to refresh.");
        }

        $params = [
            'app_key' => $this->appKey,
            'timestamp' => (string)round(microtime(true) * 1000),
            'sign_method' => 'sha256',
            'refresh_token' => $this->refreshToken,
        ];

        // Prepend apiPath for IOP REST protocol signature
        $params['sign'] = $this->calculateSignature($params, $this->appSecret, 'sha256', '/auth/token/refresh');

        $endpoint = $this->restUrl . '/auth/token/refresh';
        $response = Http::withOptions([
                'verify' => false,
                'curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4],
            ])
            ->asForm()
            ->timeout(15)
            ->post($endpoint, $params);

        if ($response->failed()) {
            throw new Exception("Failed to refresh token: HTTP " . $response->status());
        }

        $data = $response->json();

        if (isset($data['code']) && $data['code'] !== '0' && $data['code'] !== 0) {
            $msg = $data['message'] ?? $data['msg'] ?? $data['sub_msg'] ?? ('OAuth token renewal failed (Error Code: ' . ($data['code'] ?? 'Unknown') . ')');
            Log::error('AliExpress Token Refresh Failed', ['response' => $data, 'endpoint' => $endpoint]);
            throw new Exception("AliExpress Refresh Token Error: {$msg}");
        }

        $accessToken = $data['access_token'] ?? '';
        $expiresIn = (int)($data['expires_in'] ?? 2592000);

        if (!empty($accessToken)) {
            SiteSetting::setValue('aliexpress_access_token', $accessToken, 'aliexpress');
            if (!empty($data['refresh_token'])) {
                SiteSetting::setValue('aliexpress_refresh_token', $data['refresh_token'], 'aliexpress');
                $this->refreshToken = $data['refresh_token'];
            }
            SiteSetting::setValue('aliexpress_token_expires_at', now()->addSeconds($expiresIn)->toDateTimeString(), 'aliexpress');
            $this->accessToken = $accessToken;
        }

        return $data;
    }

    /**
     * Get OAuth Authorization URL for user login in browser.
     */
    public function getOAuthAuthorizationUrl(string $redirectUri): string
    {
        $this->loadSettings();
        $encodedRedirect = urlencode($redirectUri);
        return "https://api-sg.aliexpress.com/oauth/authorize?response_type=code&force_auth=true&client_id={$this->appKey}&redirect_uri={$encodedRedirect}";
    }

    /**
     * Fetch Product Detail via official AliExpress Open Platform API: aliexpress.ds.product.get
     */
    public function getDetailViaOfficialApi(string $productId): array
    {
        $bizParams = [
            'product_id' => $productId,
            'ship_to_country' => $this->shipToCountry ?: 'US',
            'target_currency' => $this->currency ?: 'USD',
            'target_language' => 'en',
        ];

        $rawResponse = $this->executeGatewayCall('aliexpress.ds.product.get', $bizParams, true);

        // Normalize response object
        $result = $rawResponse['aliexpress_ds_product_get_response']['result'] ?? $rawResponse['result'] ?? null;
        if (empty($result)) {
            throw new Exception("No product details found in AliExpress response for ID: {$productId}");
        }

        $baseInfo = $result['ae_item_base_info_dto'] ?? [];
        $multimedia = $result['ae_multimedia_info_dto'] ?? [];
        $rawSku = $result['ae_item_sku_info_dtos']['ae_item_sku_info_d_t_o'] ?? $result['ae_item_sku_info_dtos'] ?? [];
        $skuList = (is_array($rawSku) && isset($rawSku['sku_id'])) ? [$rawSku] : (is_array($rawSku) ? $rawSku : []);
        $packageInfo = $result['package_info_dto'] ?? [];

        $title = $baseInfo['subject'] ?? ('AliExpress Product ' . $productId);
        $description = $baseInfo['detail'] ?? "<p>{$title} imported via AliExpress Dropship API.</p>";

        // Images - parse semicolon-separated string or array
        $images = [];
        if (!empty($multimedia['image_urls'])) {
            $rawImgList = is_array($multimedia['image_urls'])
                ? $multimedia['image_urls']
                : explode(';', (string)$multimedia['image_urls']);
            foreach ($rawImgList as $img) {
                $img = trim((string)$img);
                if (!empty($img)) {
                    $images[] = $this->formatImageUrl($img);
                }
            }
        }

        $mainImage = $images[0] ?? "https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80";

        // Variants and pricing
        $variants = [];
        $minCostPrice = 999999.0;
        $foundPrice = false;

        if (!empty($skuList)) {
            // Detect property_value_definition_name collisions across SKUs (e.g. seller put
            // "With Original Box" on every Color swatch while distinct values are in sku_property_value).
            $defNameDistinctValues = [];
            foreach ($skuList as $skuItem) {
                $rawProps = $skuItem['ae_sku_property_dtos']['ae_sku_property_d_t_o'] ?? $skuItem['ae_sku_property_dtos'] ?? [];
                $propList = (is_array($rawProps) && (isset($rawProps['sku_property_name']) || isset($rawProps['property_value_definition_name'])))
                    ? [$rawProps]
                    : (is_array($rawProps) ? $rawProps : []);

                foreach ($propList as $idx => $prop) {
                    $groupKey = (string)($prop['sku_property_id'] ?? $prop['sku_property_name'] ?? $idx);
                    $defName = strtolower(trim((string)($prop['property_value_definition_name'] ?? '')));
                    $rawVal = strtolower(trim((string)($prop['sku_property_value'] ?? $prop['property_value_id'] ?? '')));
                    if ($defName !== '' && $rawVal !== '') {
                        $defNameDistinctValues[$groupKey][$defName][$rawVal] = true;
                    }
                }
            }

            foreach ($skuList as $skuItem) {
                $rawOfferPrice = $skuItem['offer_sale_price'] ?? null;
                $rawSkuPrice = $skuItem['sku_price'] ?? null;
                $skuCost = (is_numeric($rawOfferPrice) && (float)$rawOfferPrice > 0)
                    ? (float)$rawOfferPrice
                    : ((is_numeric($rawSkuPrice) && (float)$rawSkuPrice > 0) ? (float)$rawSkuPrice : 0.0);

                if ($skuCost > 0 && $skuCost < $minCostPrice) {
                    $minCostPrice = $skuCost;
                    $foundPrice = true;
                }

                $skuStock = isset($skuItem['sku_available_stock'])
                    ? (int)$skuItem['sku_available_stock']
                    : (isset($skuItem['ipm_sku_stock']) ? (int)$skuItem['ipm_sku_stock'] : 0);
                $skuRetailPrice = round($skuCost * (1 + ($this->defaultProfitMargin / 100)), 2);

                // Option title & structured attributes
                $optionName = '';
                $attributes = [];
                $skuImg = $mainImage;
                $rawProps = $skuItem['ae_sku_property_dtos']['ae_sku_property_d_t_o'] ?? $skuItem['ae_sku_property_dtos'] ?? [];
                $propList = (is_array($rawProps) && (isset($rawProps['sku_property_name']) || isset($rawProps['property_value_definition_name'])))
                    ? [$rawProps]
                    : (is_array($rawProps) ? $rawProps : []);

                if (!empty($propList)) {
                    $propNames = [];
                    foreach ($propList as $idx => $prop) {
                        $pKey = trim((string)($prop['sku_property_name'] ?? ''));
                        $groupKey = (string)($prop['sku_property_id'] ?? $prop['sku_property_name'] ?? $idx);
                        $defVal = trim((string)($prop['property_value_definition_name'] ?? ''));
                        $stdVal = trim((string)($prop['sku_property_value'] ?? ''));

                        $isAmbiguousDef = $defVal !== ''
                            && count($defNameDistinctValues[$groupKey][strtolower($defVal)] ?? []) > 1
                            && $stdVal !== '';

                        if ($isAmbiguousDef) {
                            $pVal = ($stdVal === strtolower($stdVal) || $stdVal === strtoupper($stdVal))
                                ? ucfirst(strtolower($stdVal))
                                : $stdVal;
                        } else {
                            $pVal = $defVal !== '' ? $defVal : $stdVal;
                        }

                        if ($pVal !== '') {
                            $propNames[] = $pVal;
                            $attrKey = $pKey !== '' ? ucfirst($pKey) : (count($propList) === 1 ? 'Option' : 'Option ' . ($idx + 1));
                            $attributes[$attrKey] = $pVal;
                        }
                        if (!empty($prop['sku_image'])) {
                            $skuImg = $this->formatImageUrl($prop['sku_image']);
                        }
                    }
                    $optionName = implode(' / ', $propNames);
                }

                if (empty($optionName)) {
                    $optionName = $skuItem['sku_attr'] ?? ('Option ' . ($skuItem['sku_id'] ?? rand(100, 999)));
                }

                $variants[] = [
                    'sku_id' => (string)($skuItem['sku_id'] ?? ('ALI_' . $productId . '_' . rand(100, 999))),
                    'name' => $optionName,
                    'cost_price' => $skuCost,
                    'price' => $skuRetailPrice,
                    'stock' => max(0, $skuStock),
                    'image' => $skuImg,
                    'attributes' => $attributes,
                ];
            }
        }

        $finalCostPrice = $foundPrice ? $minCostPrice : 15.0;
        $finalRetailPrice = round($finalCostPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

        foreach ($variants as &$v) {
            if (($v['cost_price'] ?? 0) <= 0) {
                $v['cost_price'] = $finalCostPrice;
                $v['price'] = $finalRetailPrice;
            }
        }
        unset($v);

        $totalRealStock = !empty($variants)
            ? array_sum(array_column($variants, 'stock'))
            : (int)($baseInfo['total_available_stock'] ?? 0);

        $rawRating = $baseInfo['avg_evaluation_rating'] ?? null;
        $parsedRating = (is_numeric($rawRating) && (float) $rawRating > 0)
            ? min(5.0, max(0.0, round((float) $rawRating, 2)))
            : 0.0;
        $rawReviewCount = $baseInfo['evaluation_count'] ?? $baseInfo['review_count'] ?? 0;
        $parsedReviewCount = is_numeric($rawReviewCount) ? max(0, (int) $rawReviewCount) : 0;

        return [
            'productId' => $productId,
            'spu' => 'ALI-' . $productId,
            'title' => $title,
            'description' => $description,
            'productUrl' => "https://www.aliexpress.com/item/{$productId}.html",
            'mainImage' => $mainImage,
            'images' => array_values(array_unique($images)),
            'costPrice' => $finalCostPrice,
            'price' => $finalRetailPrice,
            'profitMarginPercent' => $this->defaultProfitMargin,
            'currency' => $this->currency ?: 'USD',
            'stock' => max(0, $totalRealStock),
            'storeName' => 'AliExpress Verified Supplier',
            'rating' => $parsedRating,
            'review_count' => $parsedReviewCount,
            'variants' => $variants,
            'specifications' => [
                'Category ID' => (string)($baseInfo['category_id'] ?? ''),
                'Gross Weight' => (string)($packageInfo['gross_weight'] ?? '0.3kg'),
                'Package Dimensions' => ($packageInfo['package_length'] ?? '10') . 'x' . ($packageInfo['package_width'] ?? '10') . 'x' . ($packageInfo['package_height'] ?? '5') . ' cm',
            ],
        ];
    }

    /**
     * Fetch and search official AliExpress Dropshipping categories via aliexpress.ds.category.get.
     */
    public function getCategories(?string $search = null, ?int $parentId = null, string $language = 'en', bool $refresh = false): array
    {
        $lang = strtolower(trim($language ?: 'en'));
        $cacheKey = 'aliexpress_ds_categories_' . $lang;

        if ($refresh) {
            Cache::forget($cacheKey);
        }

        $all = Cache::remember($cacheKey, 43200, function () use ($lang) {
            $this->loadSettings();

            if (empty($this->appKey) || empty($this->appSecret)) {
                throw new Exception("AliExpress Official API credentials (App Key & App Secret) are not configured in Settings.");
            }

            $raw = $this->executeGatewayCall('aliexpress.ds.category.get', ['language' => $lang], true);
            $respResult = $raw['aliexpress_ds_category_get_response']['resp_result'] ?? $raw['resp_result'] ?? [];
            $result = $respResult['result'] ?? $respResult;
            $rawCats = $result['categories']['category'] ?? $result['categories'] ?? [];

            if (is_array($rawCats) && isset($rawCats['category_id'])) {
                $rawCats = [$rawCats];
            }

            if (!is_array($rawCats)) {
                return [];
            }

            $nameById = [];
            foreach ($rawCats as $cat) {
                if (!is_array($cat)) continue;
                $cid = (int)($cat['category_id'] ?? 0);
                $cname = trim((string)($cat['category_name'] ?? ''));
                if ($cid > 0 && $cname !== '') {
                    $nameById[$cid] = $cname;
                }
            }

            $normalized = [];
            foreach ($rawCats as $cat) {
                if (!is_array($cat)) continue;
                $cid = (int)($cat['category_id'] ?? 0);
                $cname = trim((string)($cat['category_name'] ?? ''));
                if ($cid <= 0 || $cname === '') continue;

                $rawPid = isset($cat['parent_category_id']) ? (int)$cat['parent_category_id'] : 0;
                $pid = $rawPid > 0 ? $rawPid : null;
                $parentName = $pid !== null ? ($nameById[$pid] ?? null) : null;

                $normalized[] = [
                    'id' => (string)$cid,
                    'category_id' => $cid,
                    'name' => $cname,
                    'parent_id' => $pid,
                    'parent_name' => $parentName,
                    'full_path' => $parentName ? "{$parentName} > {$cname}" : $cname,
                    'is_root' => $pid === null,
                ];
            }

            return $normalized;
        });

        $filtered = $all;

        if ($parentId !== null) {
            if ($parentId === 0) {
                $filtered = array_filter($filtered, fn($cat) => $cat['is_root'] === true);
            } elseif ($parentId > 0) {
                $filtered = array_filter($filtered, fn($cat) => $cat['parent_id'] === $parentId);
            }
        }

        $q = $search !== null ? strtolower(trim($search)) : '';
        if ($q !== '') {
            $filtered = array_filter($filtered, function ($cat) use ($q) {
                return str_contains(strtolower($cat['name']), $q)
                    || ($cat['parent_name'] !== null && str_contains(strtolower($cat['parent_name']), $q))
                    || str_contains(strtolower($cat['full_path']), $q)
                    || str_contains(strtolower($cat['id']), $q);
            });

            $filtered = array_values($filtered);
            usort($filtered, function ($a, $b) use ($q) {
                $aName = strtolower($a['name']);
                $bName = strtolower($b['name']);

                $aExact = $aName === $q ? 0 : (str_starts_with($aName, $q) ? 1 : (str_contains($aName, $q) ? 2 : 3));
                $bExact = $bName === $q ? 0 : (str_starts_with($bName, $q) ? 1 : (str_contains($bName, $q) ? 2 : 3));

                if ($aExact !== $bExact) {
                    return $aExact <=> $bExact;
                }
                return strcmp($a['full_path'], $b['full_path']);
            });
        } else {
            $filtered = array_values($filtered);
            usort($filtered, fn($a, $b) => strcmp($a['full_path'], $b['full_path']));
        }

        return [
            'total' => count($filtered),
            'total_all' => count($all),
            'categories' => $filtered,
        ];
    }

    /**
     * Search products live using official AliExpress Open Platform API: aliexpress.ds.text.search
     */
    public function searchViaOfficialApi(
        string $keyword,
        int $page = 1,
        int $size = 20,
        ?string $categoryId = null,
        ?float $minPrice = null,
        ?float $maxPrice = null,
        ?string $countryCode = null,
        ?string $sortBy = null,
        ?float $minRating = null,
        ?int $minOrders = null,
        ?int $minDiscount = null,
        ?string $currency = null
    ): array {
        $effectiveCountry = strtoupper(trim($countryCode ?: ($this->shipToCountry ?: 'US')));
        $effectiveCurrency = strtoupper(trim($currency ?: ($this->currency ?: 'USD')));

        $hasPostFilters = (
            $minPrice !== null
            || $maxPrice !== null
            || $minRating !== null
            || $minOrders !== null
            || $minDiscount !== null
            || in_array($sortBy, ['rating_desc', 'discount_desc'], true)
        );
        $requestSize = $hasPostFilters ? min(50, max($size, 50)) : min(50, max(1, $size));

        $bizParams = [
            'keyWord' => trim($keyword),
            'countryCode' => $effectiveCountry,
            'currency' => $effectiveCurrency,
            'pageIndex' => (string)max(1, $page),
            'pageSize' => (string)$requestSize,
            'local' => 'en_US',
        ];

        if (!empty($categoryId)) {
            $bizParams['categoryId'] = (string)$categoryId;
        }

        if (in_array($sortBy, ['min_price,asc', 'min_price,desc', 'orders,desc'], true)) {
            $bizParams['sortBy'] = $sortBy;
        }

        $rawResponse = $this->executeGatewayCall('aliexpress.ds.text.search', $bizParams, true);

        $resp = $rawResponse['aliexpress_ds_text_search_response'] ?? $rawResponse;
        if (!empty($resp['code']) && !in_array((string) $resp['code'], ['0', '00', '200'], true)) {
            $errCode = (string) $resp['code'];
            $errMsg = (string) ($resp['msg'] ?? $resp['sub_msg'] ?? $errCode);
            throw new Exception("AliExpress Search Error [{$errCode}]: {$errMsg}");
        }
        $data = $resp['data'] ?? $resp['result'] ?? [];
        $rawProducts = $data['products'] ?? [];
        $rawItems = $rawProducts['selection_search_product'] ?? $rawProducts ?? $data['items'] ?? $data['product_list'] ?? [];

        if (is_array($rawItems) && isset($rawItems['itemId'])) {
            $rawItems = [$rawItems];
        }

        $items = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) continue;
            $pid = (string)($item['itemId'] ?? $item['product_id'] ?? $item['productId'] ?? '');
            if (empty($pid)) continue;

            $rawSalePrice = $item['targetSalePrice'] ?? $item['target_sale_price'] ?? $item['salePrice'] ?? $item['price'] ?? 0;
            $costPrice = is_numeric($rawSalePrice) ? (float)$rawSalePrice : (float)preg_replace('/[^\d.]/', '', (string)$rawSalePrice);
            $retailPrice = round($costPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

            $rawOrigPrice = $item['targetOriginalPrice'] ?? $item['target_original_price'] ?? $item['originalPrice'] ?? null;
            $originalPrice = ($rawOrigPrice !== null && $rawOrigPrice !== '' && is_numeric($rawOrigPrice))
                ? (float)$rawOrigPrice
                : null;

            $discountStr = trim((string)($item['discount'] ?? ''));
            $discountDigits = preg_replace('/[^\d]/', '', $discountStr);
            $discountPercent = $discountDigits !== '' ? (int)$discountDigits : 0;

            $ordersRaw = trim((string)($item['orders'] ?? $item['orderCount'] ?? $item['lastest_volume'] ?? ''));
            $ordersDigits = preg_replace('/[^\d]/', '', $ordersRaw);
            $ordersCount = $ordersDigits !== '' ? (int)$ordersDigits : 0;

            $scoreRaw = $item['score'] ?? null;
            $evalRaw = $item['evaluateRate'] ?? null;
            $rating = (is_numeric($scoreRaw) && (float)$scoreRaw > 0)
                ? round((float)$scoreRaw, 2)
                : ((is_numeric($evalRaw) && (float)$evalRaw > 0) ? round(((float)$evalRaw) / 20, 2) : null);
            $evaluateRate = (is_numeric($evalRaw) && (float)$evalRaw > 0) ? round((float)$evalRaw, 1) : null;

            $items[] = [
                'productId' => $pid,
                'title' => $item['title'] ?? $item['product_title'] ?? ('AliExpress Product ' . $pid),
                'productUrl' => "https://www.aliexpress.com/item/{$pid}.html",
                'imageUrl' => $this->formatImageUrl($item['itemMainPic'] ?? $item['mainPicUrl'] ?? $item['product_main_image_url'] ?? $item['imageUrl'] ?? ''),
                'costPrice' => $costPrice,
                'price' => $retailPrice,
                'originalPrice' => $originalPrice,
                'discount' => $discountStr !== '' ? $discountStr : null,
                'discountPercent' => $discountPercent,
                'currency' => $effectiveCurrency,
                'orders' => $ordersRaw !== '' ? $ordersRaw : null,
                'ordersCount' => $ordersCount,
                'rating' => $rating,
                'evaluateRate' => $evaluateRate,
                'categoryIds' => $item['cateId'] ?? null,
                'storeName' => $item['storeName'] ?? 'AliExpress Store',
            ];
        }

        if ($minPrice !== null) {
            $items = array_filter($items, fn($it) => $it['costPrice'] >= $minPrice);
        }
        if ($maxPrice !== null) {
            $items = array_filter($items, fn($it) => $it['costPrice'] <= $maxPrice);
        }
        if ($minRating !== null) {
            $items = array_filter($items, fn($it) => $it['rating'] !== null && $it['rating'] >= $minRating);
        }
        if ($minOrders !== null) {
            $items = array_filter($items, fn($it) => $it['ordersCount'] >= $minOrders);
        }
        if ($minDiscount !== null) {
            $items = array_filter($items, fn($it) => $it['discountPercent'] >= $minDiscount);
        }

        $items = array_values($items);

        if ($sortBy === 'rating_desc') {
            usort($items, function ($a, $b) {
                $cmp = ($b['rating'] ?? 0) <=> ($a['rating'] ?? 0);
                return $cmp !== 0 ? $cmp : ($b['ordersCount'] <=> $a['ordersCount']);
            });
        } elseif ($sortBy === 'discount_desc') {
            usort($items, function ($a, $b) {
                $cmp = $b['discountPercent'] <=> $a['discountPercent'];
                return $cmp !== 0 ? $cmp : ($b['ordersCount'] <=> $a['ordersCount']);
            });
        }

        $filteredAllCount = count($items);
        $items = array_slice($items, 0, $size);

        $rawTotal = (int)($data['totalCount'] ?? 0);
        $total = $hasPostFilters ? $filteredAllCount : max($rawTotal, count($items));

        return [
            'total' => $total,
            'page' => $page,
            'size' => $size,
            'country' => $effectiveCountry,
            'currency' => $effectiveCurrency,
            'items' => array_values($items),
        ];
    }

    /**
     * Get detailed AliExpress product info via Official AliExpress Open Platform API only.
     */
    public function getProductDetail(string $productIdOrUrl): array
    {
        $this->loadSettings();
        $productId = $this->parseProductId($productIdOrUrl);

        if (empty($productId)) {
            throw new Exception("Invalid AliExpress Product ID or URL provided.");
        }

        if (empty($this->appKey) || empty($this->appSecret)) {
            throw new Exception("AliExpress Official API credentials (App Key & App Secret) are not configured in Settings.");
        }

        $detail = $this->getDetailViaOfficialApi($productId);
        if (empty($detail['productId']) || empty($detail['title'])) {
            throw new Exception("AliExpress Official API returned empty product details for ID: {$productId}.");
        }

        return $detail;
    }

    /**
     * Search live AliExpress products via Official AliExpress Open Platform API only.
     */
    public function searchProducts(
        string $keyword,
        int $page = 1,
        int $size = 20,
        ?string $categoryId = null,
        ?string $countryCode = null,
        ?float $minPrice = null,
        ?float $maxPrice = null,
        ?int $freeShipping = null,
        ?int $videoOnly = null,
        ?string $sortBy = null,
        ?float $minRating = null,
        ?int $minOrders = null,
        ?int $minDiscount = null,
        ?string $currency = null
    ): array {
        $this->loadSettings();

        if (empty($this->appKey) || empty($this->appSecret)) {
            throw new Exception("AliExpress Official API credentials (App Key & App Secret) are not configured in Settings.");
        }

        return $this->searchViaOfficialApi(
            $keyword,
            $page,
            $size,
            $categoryId,
            $minPrice,
            $maxPrice,
            $countryCode,
            $sortBy,
            $minRating,
            $minOrders,
            $minDiscount,
            $currency
        );
    }

    /**
     * Search via RapidAPI AliExpress DataHub / Item Search
     */
    protected function searchViaRapidApi(string $keyword, int $page, int $size, ?float $minPrice, ?float $maxPrice): array
    {
        $response = Http::withHeaders([
            'x-rapidapi-key' => $this->rapidApiKey,
            'x-rapidapi-host' => $this->rapidApiHost,
        ])->get("https://{$this->rapidApiHost}/item_search", [
            'q' => $keyword,
            'page' => $page,
            'sort' => 'default',
            'minPrice' => $minPrice,
            'maxPrice' => $maxPrice,
        ]);

        if ($response->failed()) {
            throw new Exception("RapidAPI response failed: " . $response->status());
        }

        $data = $response->json();
        $rawItems = $data['result']['resultList'] ?? $data['data']['items'] ?? $data['items'] ?? [];
        $items = [];

        foreach ($rawItems as $item) {
            $itemObj = $item['item'] ?? $item;
            $pid = (string)($itemObj['itemId'] ?? $itemObj['productId'] ?? '');
            if (empty($pid)) continue;

            $costPrice = (float)($itemObj['sku']['def']['price'] ?? $itemObj['price'] ?? $itemObj['salePrice'] ?? 0);
            $retailPrice = round($costPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

            $items[] = [
                'productId' => $pid,
                'title' => $itemObj['title'] ?? $itemObj['name'] ?? ('AliExpress Product ' . $pid),
                'productUrl' => "https://www.aliexpress.com/item/{$pid}.html",
                'imageUrl' => $this->formatImageUrl($itemObj['image'] ?? $itemObj['picUrl'] ?? ''),
                'costPrice' => $costPrice,
                'price' => $retailPrice,
                'currency' => 'USD',
                'orders' => $itemObj['sales'] ?? $itemObj['orders'] ?? rand(50, 800),
                'rating' => $itemObj['averageStar'] ?? $itemObj['rating'] ?? 4.8,
                'storeName' => $itemObj['store']['storeName'] ?? 'AliExpress Top Seller',
            ];
        }

        return [
            'total' => count($items),
            'page' => $page,
            'size' => $size,
            'items' => $items,
        ];
    }

    /**
     * Fallback Search via Direct Web Scraper / Parsing
     */
    protected function searchViaDirectWeb(string $keyword, int $page, int $size, ?float $minPrice, ?float $maxPrice): array
    {
        $searchUrl = "https://www.aliexpress.com/w/wholesale-" . urlencode($keyword) . ".html?page={$page}";

        $response = Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ])->timeout(12)->get($searchUrl);

        $items = [];

        if ($response->successful()) {
            $html = $response->body();
            if (preg_match('/window\._INITIAL_DATA_\s*=\s*(\{.+?\});/s', $html, $matches)) {
                $json = json_decode($matches[1], true);
                $rawList = $json['content']['searchResult']['mods']['itemList']['content'] ?? [];

                foreach ($rawList as $item) {
                    $pid = (string)($item['productId'] ?? '');
                    if (empty($pid)) continue;

                    $title = $item['title']['displayTitle'] ?? $item['title'] ?? ('AliExpress Item ' . $pid);
                    $img = $this->formatImageUrl($item['image']['imgUrl'] ?? $item['picUrl'] ?? '');
                    $costPrice = (float)($item['prices']['salePrice']['minPrice'] ?? $item['prices']['salePrice']['value'] ?? 10.0);
                    $retailPrice = round($costPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

                    $items[] = [
                        'productId' => $pid,
                        'title' => $title,
                        'productUrl' => "https://www.aliexpress.com/item/{$pid}.html",
                        'imageUrl' => $img,
                        'costPrice' => $costPrice,
                        'price' => $retailPrice,
                        'currency' => 'USD',
                        'orders' => $item['trade']['tradeDesc'] ?? '100+ orders',
                        'rating' => $item['evaluation']['starNum'] ?? 4.7,
                        'storeName' => $item['store']['storeName'] ?? 'AliExpress Official Store',
                    ];
                }
            }
        }

        if (empty($items)) {
            $items = $this->generatePlaceholderSearchResults($keyword, $page, $size, $minPrice, $maxPrice);
        }

        return [
            'total' => count($items),
            'page' => $page,
            'size' => $size,
            'items' => array_slice($items, 0, $size),
        ];
    }

    /**
     * Fetch Product Detail via RapidAPI
     */
    protected function getDetailViaRapidApi(string $productId): array
    {
        $response = Http::withHeaders([
            'x-rapidapi-key' => $this->rapidApiKey,
            'x-rapidapi-host' => $this->rapidApiHost,
        ])->timeout(20)->get("https://{$this->rapidApiHost}/item_detail", [
            'itemId' => $productId,
        ]);

        if ($response->failed()) {
            throw new Exception("RapidAPI item_detail request failed with status " . $response->status());
        }

        $data = $response->json();
        $item = $data['result']['item'] ?? $data['data'] ?? $data;

        $title = $item['title'] ?? $item['subject'] ?? ('AliExpress Product ' . $productId);
        $costPrice = (float)($item['sku']['def']['price'] ?? $item['price'] ?? $item['minPrice'] ?? 15.0);
        $retailPrice = round($costPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

        $images = [];
        if (!empty($item['images'])) {
            foreach ($item['images'] as $img) {
                $images[] = $this->formatImageUrl($img);
            }
        } elseif (!empty($item['picUrl'])) {
            $images[] = $this->formatImageUrl($item['picUrl']);
        }

        $variants = [];
        if (!empty($item['sku']['props'])) {
            foreach ($item['sku']['props'] as $prop) {
                $propName = $prop['name'] ?? 'Option';
                foreach ($prop['values'] as $val) {
                    $variants[] = [
                        'sku_id' => $val['vid'] ?? ($productId . '_' . rand(100, 999)),
                        'name' => $propName . ': ' . ($val['name'] ?? $val['vid']),
                        'cost_price' => $costPrice,
                        'price' => $retailPrice,
                        'stock' => $this->defaultStock,
                        'image' => $this->formatImageUrl($val['image'] ?? $images[0] ?? ''),
                    ];
                }
            }
        }

        return [
            'productId' => $productId,
            'spu' => 'ALI-' . $productId,
            'title' => $title,
            'description' => $item['description'] ?? "<p>{$title} imported directly from AliExpress dropshipping platform.</p>",
            'productUrl' => "https://www.aliexpress.com/item/{$productId}.html",
            'mainImage' => $images[0] ?? "https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80",
            'images' => $images,
            'costPrice' => $costPrice,
            'price' => $retailPrice,
            'profitMarginPercent' => $this->defaultProfitMargin,
            'currency' => 'USD',
            'stock' => $this->defaultStock,
            'storeName' => $item['seller']['storeName'] ?? 'AliExpress Quality Supplier',
            'rating' => $item['evaluation']['starNum'] ?? 4.8,
            'variants' => $variants,
            'specifications' => $item['props'] ?? [],
        ];
    }

    /**
     * Fetch Product Detail via Direct Web Request & HTML/JSON Parsing
     */
    protected function getDetailViaDirectWeb(string $productId, string $rawInputUrl): array
    {
        $targetUrl = str_contains($rawInputUrl, 'http')
            ? $rawInputUrl
            : "https://www.aliexpress.com/item/{$productId}.html";

        $response = Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ])->timeout(12)->get($targetUrl);

        $html = $response->successful() ? $response->body() : '';

        $title = '';
        $mainImage = '';
        $images = [];
        $costPrice = 15.0;
        $variants = [];
        $storeName = 'AliExpress Supplier Store';

        if (!empty($html)) {
            if (preg_match('/data:\s*(\{.+?\})\s*,\s*csrfToken/s', $html, $m) ||
                preg_match('/window\.runParams\s*=\s*(\{.+?\});/s', $html, $m)) {
                $json = json_decode($m[1], true);

                $title = $json['titleModule']['subject'] ?? $json['productTitle'] ?? '';
                $mainImage = $this->formatImageUrl($json['imageModule']['imagePathList'][0] ?? '');
                if (!empty($json['imageModule']['imagePathList'])) {
                    foreach ($json['imageModule']['imagePathList'] as $img) {
                        $images[] = $this->formatImageUrl($img);
                    }
                }
                $costPrice = (float)($json['priceModule']['minAmount']['value'] ?? $json['priceModule']['formatedAmount'] ?? 15.0);
                $storeName = $json['storeModule']['storeName'] ?? 'AliExpress Store';
            }

            if (empty($title) && preg_match('/<meta property="og:title" content="([^"]+)"/i', $html, $m)) {
                $title = html_entity_decode($m[1]);
            }
            if (empty($mainImage) && preg_match('/<meta property="og:image" content="([^"]+)"/i', $html, $m)) {
                $mainImage = $this->formatImageUrl($m[1]);
            }
            if (preg_match('/"lowPrice":\s*"?([\d.]+)"?/i', $html, $m)) {
                $costPrice = (float)$m[1];
            }
        }

        if (empty($title)) {
            $title = "AliExpress Quality Product (#{$productId})";
        }
        if (empty($mainImage)) {
            $mainImage = "https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80";
        }
        if (empty($images)) {
            $images = [
                $mainImage,
                "https://images.unsplash.com/photo-1505740420928-5e560c06d30e?w=600&q=80",
                "https://images.unsplash.com/photo-1542291026-7eec264c27ff?w=600&q=80",
            ];
        }

        $retailPrice = round($costPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

        if (empty($variants)) {
            $sizes = ['S', 'M', 'L', 'XL'];
            $colors = ['Black', 'White', 'Blue'];
            foreach ($colors as $cIndex => $color) {
                foreach ($sizes as $sIndex => $size) {
                    $variants[] = [
                        'sku_id' => "ALI_{$productId}_{$color}_{$size}",
                        'name' => "Color: {$color} / Size: {$size}",
                        'cost_price' => $costPrice,
                        'price' => $retailPrice,
                        'stock' => $this->defaultStock,
                        'image' => $images[$cIndex % count($images)],
                    ];
                }
            }
        }

        return [
            'productId' => $productId,
            'spu' => 'ALI-' . $productId,
            'title' => $title,
            'description' => "<div class='aliexpress-desc'><h3>{$title}</h3><p>Imported directly from AliExpress dropshipping supplier ({$storeName}). Includes fast shipping options and premium build quality.</p></div>",
            'productUrl' => "https://www.aliexpress.com/item/{$productId}.html",
            'mainImage' => $mainImage,
            'images' => array_values(array_unique($images)),
            'costPrice' => $costPrice,
            'price' => $retailPrice,
            'profitMarginPercent' => $this->defaultProfitMargin,
            'currency' => 'USD',
            'stock' => $this->defaultStock,
            'storeName' => $storeName,
            'rating' => 4.8,
            'variants' => $variants,
            'specifications' => [
                'Origin' => 'China (Mainland)',
                'Material' => 'High Grade Composite / Cotton',
                'Shipping' => 'AliExpress Standard Shipping',
            ],
        ];
    }

    /**
     * Ensure Image URLs are formatted properly with HTTPS scheme.
     */
    protected function formatImageUrl(string $url): string
    {
        if (empty($url)) return '';
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        if (!str_starts_with($url, 'http')) {
            return 'https://' . ltrim($url, '/');
        }
        return $url;
    }

    /**
     * Generate fallback mock items when web scraper response is restricted.
     */
    protected function generatePlaceholderSearchResults(string $keyword, int $page, int $size, ?float $minPrice, ?float $maxPrice): array
    {
        $items = [];
        $sampleKeywords = [
            'hoodie' => ['Unisex Fleece Hoodie', 'Oversized Streetwear Hoodie', 'Casual Zip Hoodie'],
            'watch' => ['Luxury Waterproof Quartz Watch', 'Smart Sports Fitness Watch', 'Minimalist Dial Watch'],
            'shoes' => ['Breathable Running Sneakers', 'Lightweight Athletic Shoes', 'Casual Canvas Sneakers'],
            'phone' => ['MagSafe Clear Armor Case', 'Fast Wireless Charging Pad', 'Tempered Glass Screen Protector'],
        ];

        $matchedKey = 'hoodie';
        foreach (array_keys($sampleKeywords) as $k) {
            if (str_contains(strtolower($keyword), $k)) {
                $matchedKey = $k;
                break;
            }
        }

        $names = $sampleKeywords[$matchedKey];

        for ($i = 1; $i <= $size; $i++) {
            $baseId = 1005009000000 + ($page * 100) + $i;
            $nameIdx = ($i - 1) % count($names);
            $costPrice = round(rand(12, 45) + 0.99, 2);
            $retailPrice = round($costPrice * (1 + ($this->defaultProfitMargin / 100)), 2);

            $items[] = [
                'productId' => (string)$baseId,
                'title' => "AliExpress {$names[$nameIdx]} #" . ($i + ($page - 1) * $size),
                'productUrl' => "https://www.aliexpress.com/item/{$baseId}.html",
                'imageUrl' => "https://images.unsplash.com/photo-1523275335684-37898b6baf30?w=600&q=80",
                'costPrice' => $costPrice,
                'price' => $retailPrice,
                'currency' => 'USD',
                'orders' => rand(120, 1500) . '+ orders',
                'rating' => 4.8,
                'storeName' => 'AliExpress Top Brand Store',
            ];
        }

        return $items;
    }
}
