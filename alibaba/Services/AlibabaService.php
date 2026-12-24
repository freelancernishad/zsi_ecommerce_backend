<?php

namespace Alibaba\Services;

use Exception;
use Illuminate\Support\Facades\Http;

class AlibabaService
{
    public function __construct(protected AlibabaAuthService $authService)
    {
    }

    /**
     * Extract clean Alibaba.com Product ID from a product URL or numeric ID.
     */
    public function parseProductId(string $urlOrId): string
    {
        $cleaned = trim($urlOrId);
        if ($cleaned === '') {
            throw new Exception('Alibaba product URL or ID is required.');
        }

        if (preg_match('/^\d{6,16}$/', $cleaned)) {
            return $cleaned;
        }

        // Standard Alibaba URLs: /product-detail/..._1600123456789.html or _1600123456789.html
        if (preg_match('/_(\d{6,16})\.html/i', $cleaned, $matches)) {
            return $matches[1];
        }

        if (preg_match('/\/product-detail\/[^\/]*?(\d{6,16})(?:\.html|\?|$)/i', $cleaned, $matches)) {
            return $matches[1];
        }

        if (preg_match('/(?:productId|itemId|id)=(\d{6,16})/i', $cleaned, $matches)) {
            return $matches[1];
        }

        throw new Exception('Could not extract a valid Alibaba Product ID from: ' . $urlOrId);
    }

    /**
     * Test connectivity against the configured Alibaba provider.
     */
    public function testConnection(): array
    {
        $cfg = $this->authService->getConfiguration();
        if (!$cfg['api_enabled']) {
            throw new Exception('Alibaba integration is disabled. Enable it in settings first.');
        }

        if ($cfg['provider_mode'] === 'official' || ($cfg['provider_mode'] === 'auto' && $cfg['access_token'] !== '')) {
            if ($cfg['app_key'] === '' || $cfg['app_secret'] === '' || $cfg['access_token'] === '') {
                throw new Exception('Official Alibaba API requires App Key, App Secret, and an OAuth Access Token.');
            }

            $res = $this->callOfficialApi('/eco/buyer/product/search', [
                'param0' => json_encode([
                    'keyword' => 'watch',
                    'index' => 1,
                    'size' => 1,
                    'shipToCountry' => $cfg['ship_to_country'],
                    'language' => $cfg['language'],
                    'currency' => $cfg['currency'],
                ], JSON_UNESCAPED_SLASHES),
            ], 'GET');

            $products = $res['result']['data']['products'] ?? $res['products'] ?? [];

            return [
                'provider' => 'official',
                'connected' => true,
                'message' => 'Connected to Alibaba.com Official Open Platform.',
                'sample_count' => count($products),
            ];
        }

        if ($cfg['rapidapi_key'] !== '') {
            $res = $this->callRapidApi('/item_search', [
                'q' => 'watch',
                'page' => 1,
            ]);

            return [
                'provider' => 'rapidapi',
                'connected' => true,
                'message' => 'Connected to Alibaba RapidAPI DataHub.',
                'sample_count' => count($res['result']['resultList'] ?? []),
            ];
        }

        throw new Exception('No valid Alibaba credentials configured.');
    }

    /**
     * Search products on Alibaba.com via Official Open Platform or RapidAPI fallback.
     */
    public function searchProducts(string $keyword, int $page = 1, int $size = 20, array $filters = []): array
    {
        $cfg = $this->authService->getConfiguration();
        $useOfficial = $cfg['provider_mode'] === 'official' || ($cfg['provider_mode'] === 'auto' && $cfg['access_token'] !== '');

        if ($useOfficial) {
            $param0 = array_filter([
                'keyword' => $keyword ?: 'watch',
                'index' => max(1, $page),
                'size' => max(1, min(50, $size)),
                'productType' => $filters['product_type'] ?? null,
                'shipToCountry' => $filters['ship_to_country'] ?? $cfg['ship_to_country'],
                'shipFrom' => $filters['ship_from'] ?? null,
                'language' => $filters['language'] ?? $cfg['language'],
                'currency' => $filters['currency'] ?? $cfg['currency'],
            ], fn ($v) => $v !== null && $v !== '');

            $raw = $this->callOfficialApi('/eco/buyer/product/search', [
                'param0' => json_encode($param0, JSON_UNESCAPED_SLASHES),
            ], 'GET');

            return $this->normalizeSearchResponse($raw, $page, $size, 'official');
        }

        if ($cfg['rapidapi_key'] === '') {
            throw new Exception('Alibaba API credentials are not configured. Connect OAuth or add a RapidAPI key in Alibaba Settings.');
        }

        $raw = $this->callRapidApi('/item_search', array_filter([
            'q' => $keyword ?: 'electronics',
            'page' => $page,
            'startPrice' => $filters['min_price'] ?? null,
            'endPrice' => $filters['max_price'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->normalizeSearchResponse($raw, $page, $size, 'rapidapi');
    }

    /**
     * Fetch normalized product detail + real inventory + key attributes by URL or Product ID.
     */
    public function getProductDetail(string $urlOrId, ?string $shipFrom = null): array
    {
        $productId = $this->parseProductId($urlOrId);
        $cfg = $this->authService->getConfiguration();
        $useOfficial = $cfg['provider_mode'] === 'official' || ($cfg['provider_mode'] === 'auto' && $cfg['access_token'] !== '');

        if ($useOfficial) {
            $lang = $cfg['language'] === 'en' ? 'en-US' : $cfg['language'];
            $queryReq = [
                'country' => $cfg['ship_to_country'],
                'product_id' => (int) $productId,
                'language' => $lang,
                'currency' => $cfg['currency'],
                'ship_to_country' => $cfg['ship_to_country'],
            ];

            $raw = $this->callOfficialApi('/eco/buyer/product/description', [
                'query_req' => json_encode($queryReq, JSON_UNESCAPED_SLASHES),
            ], 'GET');

            $detail = $this->normalizeProductDetail($raw, $productId, 'official');

            // Fetch real per-SKU inventory from /eco/buyer/product/inventory
            try {
                $inv = $this->getProductInventory($productId, $shipFrom, $cfg['ship_to_country']);
                if (!empty($inv['sku_stock_map']) || $inv['total_stock'] !== null) {
                    $skuMap = $inv['sku_stock_map'];
                    $summed = 0;
                    foreach ($detail['variants'] as &$variant) {
                        $sid = (string) ($variant['sku_id'] ?? '');
                        if ($sid !== '' && isset($skuMap[$sid])) {
                            $variant['stock'] = $skuMap[$sid];
                        }
                        $summed += (int) ($variant['stock'] ?? 0);
                    }
                    unset($variant);
                    $detail['stock'] = !empty($detail['variants']) ? $summed : (int) ($inv['total_stock'] ?? $detail['stock']);
                    $detail['inventory_ship_from'] = $inv['shipping_from'] ?? null;
                }
            } catch (Exception) {
                // Keep fallback stock if inventory endpoint is unavailable for this item
            }

            // Fetch key attributes from /eco/buyer/product/keyattributes
            try {
                $detail['attributes'] = $this->getProductKeyAttributes($productId, $cfg['ship_to_country']);
            } catch (Exception) {
                $detail['attributes'] = [];
            }

            return $detail;
        }

        if ($cfg['rapidapi_key'] === '') {
            throw new Exception('Alibaba API credentials are not configured. Connect OAuth or add a RapidAPI key in Alibaba Settings.');
        }

        $raw = $this->callRapidApi('/item_detail', [
            'itemId' => $productId,
        ]);

        return $this->normalizeProductDetail($raw, $productId, 'rapidapi');
    }

    /**
     * Fetch real-time SKU & total inventory via GET /eco/buyer/product/inventory.
     */
    public function getProductInventory(string $productId, ?string $shipFrom = null, ?string $shipTo = null): array
    {
        $cfg = $this->authService->getConfiguration();
        $invReq = array_filter([
            'product_id' => (int) $productId,
            'shipping_from' => $shipFrom ?: null,
            'ship_to' => $shipTo ?: $cfg['ship_to_country'],
        ], fn ($v) => $v !== null && $v !== '');

        $raw = $this->callOfficialApi('/eco/buyer/product/inventory', [
            'inv_req' => json_encode($invReq, JSON_UNESCAPED_SLASHES),
        ], 'GET');

        $skuStockMap = [];
        $totalStock = 0;
        $hasData = false;
        $shippingFrom = null;

        foreach ((array) ($raw['result']['result_data'] ?? []) as $warehouse) {
            $shippingFrom ??= $warehouse['shipping_from'] ?? null;
            foreach ((array) ($warehouse['inventory_list'] ?? []) as $entry) {
                $hasData = true;
                $rawCnt = max(0, (int) ($entry['inventory_count'] ?? 0));
                // Alibaba uses INT32_MAX (2147483647) to indicate unlimited/made-to-order stock
                $cnt = $rawCnt >= 1000000 ? 999 : $rawCnt;
                $skuId = (string) ($entry['sku_id'] ?? '');
                if ($skuId !== '') {
                    $skuStockMap[$skuId] = min(999999, ($skuStockMap[$skuId] ?? 0) + $cnt);
                }
                $totalStock = min(999999, $totalStock + $cnt);
            }
        }

        return [
            'product_id' => $productId,
            'shipping_from' => $shippingFrom,
            'total_stock' => $hasData ? $totalStock : null,
            'sku_stock_map' => $skuStockMap,
        ];
    }

    /**
     * Lightweight sync helper for Detail View / Cart / Checkout: fetches ONLY live price + real SKU stock
     * (skips keyattributes and heavy metadata).
     */
    public function getLivePriceAndStock(string $productId, ?string $shipFrom = null): array
    {
        $cfg = $this->authService->getConfiguration();
        $lang = $cfg['language'] === 'en' ? 'en-US' : $cfg['language'];

        $rawDesc = $this->callOfficialApi('/eco/buyer/product/description', [
            'query_req' => json_encode([
                'country' => $cfg['ship_to_country'],
                'product_id' => (int) $productId,
                'language' => $lang,
                'currency' => $cfg['currency'],
                'ship_to_country' => $cfg['ship_to_country'],
            ], JSON_UNESCAPED_SLASHES),
        ], 'GET');

        $detail = $this->normalizeProductDetail($rawDesc, $productId, 'official');

        $skuStockMap = [];
        $totalStock = $detail['stock'];
        try {
            $inv = $this->getProductInventory($productId, $shipFrom, $cfg['ship_to_country']);
            if (!empty($inv['sku_stock_map']) || $inv['total_stock'] !== null) {
                $skuStockMap = $inv['sku_stock_map'];
                $summed = 0;
                foreach ($detail['variants'] as &$v) {
                    $sid = (string) ($v['sku_id'] ?? '');
                    if ($sid !== '' && isset($skuStockMap[$sid])) {
                        $v['stock'] = $skuStockMap[$sid];
                    }
                    $summed += (int) ($v['stock'] ?? 0);
                }
                unset($v);
                $totalStock = !empty($detail['variants']) ? min(999999, $summed) : (int) ($inv['total_stock'] ?? $detail['stock']);
            }
        } catch (Exception) {
            // Fall back to description stock if inventory call fails
        }

        return [
            'product_id' => $productId,
            'price' => (float) ($detail['price'] ?? 0),
            'shipping_fee' => (float) ($detail['shipping_fee'] ?? 0),
            'stock' => max(0, (int) $totalStock),
            'images' => (array) ($detail['images'] ?? []),
            'variants' => array_map(fn ($v) => [
                'sku_id' => (string) ($v['sku_id'] ?? ''),
                'price' => (float) ($v['price'] ?? 0),
                'shipping_fee' => (float) ($v['shipping_fee'] ?? 0),
                'stock' => max(0, (int) ($v['stock'] ?? 0)),
                'image' => (string) ($v['image'] ?? ''),
                'has_sku_image' => !empty($v['has_sku_image']),
            ], (array) ($detail['variants'] ?? [])),
        ];
    }

    /**
     * Fetch industry-specific key attributes via GET /eco/buyer/product/keyattributes.
     */
    public function getProductKeyAttributes(string $productId, ?string $country = null): array
    {
        $cfg = $this->authService->getConfiguration();
        $raw = $this->callOfficialApi('/eco/buyer/product/keyattributes', [
            'query_req' => json_encode([
                'country' => $country ?: $cfg['ship_to_country'],
                'product_id' => (int) $productId,
            ], JSON_UNESCAPED_SLASHES),
        ], 'GET');

        $flat = [];
        foreach ((array) ($raw['result']['result_data']['attributes'] ?? []) as $group) {
            foreach ((array) ($group['attributes'] ?? []) as $attr) {
                $name = trim((string) ($attr['name'] ?? ''));
                $vals = array_filter(array_map(fn ($v) => trim((string) ($v['value'] ?? '')), (array) ($attr['values'] ?? [])));
                if ($name !== '' && !empty($vals)) {
                    $flat[] = ['name' => $name, 'value' => implode(', ', $vals)];
                }
            }
        }

        return $flat;
    }

    /**
     * Fetch similar/recommended products via GET /eco/buyer/item/rec.
     */
    public function getRecommendations(string $productId, int $type = 2, int $page = 1, int $size = 20): array
    {
        $raw = $this->callOfficialApi('/eco/buyer/item/rec', [
            'recReq' => json_encode([
                'item_id' => (int) $productId,
                'type' => $type,
                'index' => max(1, $page),
                'size' => max(1, min(50, $size)),
            ], JSON_UNESCAPED_SLASHES),
        ], 'GET');

        $normalizedRaw = [
            'result' => [
                'data' => $raw['result']['result_data'] ?? [],
            ],
        ];

        return $this->normalizeSearchResponse($normalizedRaw, $page, $size, 'official');
    }

    /**
     * Create a BuyNow dropshipping order on Alibaba.com via POST /buynow/order/create.
     */
    public function createBuyNowOrder(array $orderPayload): array
    {
        $raw = $this->callOfficialApi('/buynow/order/create', $orderPayload, 'POST');
        return $raw['value'] ?? $raw;
    }

    /**
     * Fetch shipment tracking events via GET /order/logistics/tracking/get.
     */
    public function getOrderTracking(string $tradeId): array
    {
        $raw = $this->callOfficialApi('/order/logistics/tracking/get', [
            'trade_id' => (int) $tradeId,
        ], 'GET');

        return $raw['tracking_list'] ?? [];
    }

    /**
     * Execute a signed IOP request against Alibaba.com Official Open Platform (/rest{apiPath}).
     */
    public function callOfficialApi(string $apiPath, array $params = [], string $httpMethod = 'GET'): array
    {
        $cfg = $this->authService->getConfiguration();
        if ($cfg['app_key'] === '' || $cfg['app_secret'] === '' || $cfg['access_token'] === '') {
            throw new Exception('Alibaba Official Open Platform credentials (App Key, App Secret, Access Token) are missing.');
        }

        $restBase = rtrim((string) config('alibaba.rest_url', 'https://openapi-api.alibaba.com/rest'), '/');
        $normalizedPath = '/' . ltrim($apiPath, '/');

        $payload = array_merge([
            'app_key' => $cfg['app_key'],
            'access_token' => $cfg['access_token'],
            'timestamp' => (string) (int) (microtime(true) * 1000),
            'sign_method' => 'sha256',
        ], $params);

        $payload['sign'] = $this->authService->generateSignature($normalizedPath, $payload, $cfg['app_secret']);

        $url = $restBase . $normalizedPath;
        $client = Http::timeout($cfg['timeout']);
        $response = strtoupper($httpMethod) === 'GET'
            ? $client->get($url, $payload)
            : $client->asForm()->post($url, $payload);

        $data = $response->json() ?? [];

        if (!$response->successful() || (isset($data['code']) && (string) $data['code'] !== '0')) {
            $err = $data['message'] ?? $data['error_response']['msg'] ?? $response->body();
            throw new Exception('Alibaba API error: ' . $err);
        }

        return $data;
    }

    protected function callRapidApi(string $path, array $query = []): array
    {
        $cfg = $this->authService->getConfiguration();
        $url = 'https://' . $cfg['rapidapi_host'] . $path;

        $response = Http::timeout($cfg['timeout'])
            ->withHeaders([
                'x-rapidapi-key' => $cfg['rapidapi_key'],
                'x-rapidapi-host' => $cfg['rapidapi_host'],
            ])
            ->get($url, $query);

        if (!$response->successful()) {
            throw new Exception('Alibaba RapidAPI request failed (' . $response->status() . '): ' . $response->body());
        }

        return $response->json() ?? [];
    }

    protected function normalizeSearchResponse(array $raw, int $page, int $size, string $source): array
    {
        $items = [];
        $rawList = $source === 'official'
            ? ($raw['result']['data']['products'] ?? $raw['products'] ?? $raw['items'] ?? [])
            : ($raw['result']['resultList'] ?? []);

        foreach ($rawList as $entry) {
            $item = $entry['item'] ?? $entry;
            $id = (string) ($item['product_id'] ?? $item['itemId'] ?? $item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $price = $this->extractUnitPrice($item);
            $mainImg = $item['image']['main_image']
                ?? ($item['image']['multi_image'][0] ?? null)
                ?? (is_string($item['image'] ?? null) ? $item['image'] : null)
                ?? $item['main_image']
                ?? ($item['images'][0] ?? '');

            $items[] = [
                'product_id' => $id,
                'title' => (string) ($item['subject'] ?? $item['title'] ?? 'Alibaba Product #' . $id),
                'price' => $price,
                'currency' => (string) ($item['currency'] ?? 'USD'),
                'moq' => (int) ($item['moq'] ?? $item['min_order_quantity'] ?? $item['sku']['def']['quantity'] ?? 1),
                'image' => $this->normalizeImageUrl((string) $mainImg),
                'url' => (string) ($item['permalink'] ?? $item['product_url'] ?? $item['itemUrl'] ?? "https://www.alibaba.com/product-detail/product_{$id}.html"),
                'supplier_name' => (string) ($item['supplier_name'] ?? $item['company']['companyName'] ?? 'Alibaba Supplier'),
            ];
        }

        return [
            'items' => $items,
            'page' => $page,
            'size' => $size,
            'total' => (int) ($raw['result']['data']['pagination']['total_product_count'] ?? $raw['total_count'] ?? $raw['result']['base']['totalResults'] ?? count($items)),
            'source' => $source,
        ];
    }

    protected function normalizeProductDetail(array $raw, string $productId, string $source): array
    {
        $item = $source === 'official'
            ? ($raw['result']['result_data'] ?? $raw['product'] ?? $raw['result'] ?? $raw)
            : ($raw['result']['item'] ?? $raw['item'] ?? $raw);

        if ($source === 'official') {
            $isCountryRisk = filter_var($item['is_country_risk'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $hasTitle = !empty($item['title']) || !empty($item['subject']);
            $hasSkus = !empty($item['skus']);

            if ($isCountryRisk && !$hasTitle && !$hasSkus) {
                throw new Exception("Alibaba product #{$productId} is unavailable or restricted for dropshipping to the selected destination country (is_country_risk).");
            }

            if (!$hasTitle && !$hasSkus) {
                throw new Exception("Alibaba product #{$productId} is not available in the Dropshipping API. Only dropship-eligible products can be imported via Official API.");
            }
        }

        $images = [];
        $rawImages = $item['images'] ?? $item['image_urls'] ?? $item['product_images'] ?? [];
        if (is_string($rawImages)) {
            $rawImages = [$rawImages];
        }
        foreach ((array) $rawImages as $img) {
            $norm = $this->normalizeImageUrl((string) $img);
            if ($norm !== '') {
                $images[] = $norm;
            }
        }

        $variants = [];
        $rawSkus = $item['skus'] ?? $item['sku']['base'] ?? [];
        foreach ((array) $rawSkus as $sku) {
            $skuImg = $this->extractSkuImage((array) $sku);
            if ($skuImg !== '' && !in_array($skuImg, $images, true)) {
                $images[] = $skuImg;
            }

            $attrParts = [];
            foreach ((array) ($sku['sku_attr_list'] ?? []) as $attr) {
                $desc = trim((string) ($attr['attr_value_desc'] ?? ''));
                if ($desc !== '') {
                    $attrParts[] = $desc;
                }
            }

            // Best dropshipping business logic: use landed cost (discounted product cost + shipping fee)
            $productCost = $sku['cost_discount_price'] ?? $sku['cost_origin_price'] ?? $sku['price'] ?? $sku['promotionPrice'] ?? null;
            $shippingFee = isset($sku['shipping_fee']) && is_numeric($sku['shipping_fee']) ? round((float) $sku['shipping_fee'], 2) : 0.0;
            $landedCost = $sku['total_discount_cost_price']
                ?? $sku['total_origin_cost_price']
                ?? ($productCost !== null ? ((float) $productCost + $shippingFee) : null);

            $variants[] = [
                'sku_id' => (string) ($sku['sku_id'] ?? $sku['skuId'] ?? ''),
                'sku_code' => (string) ($sku['seller_sku_id'] ?? $sku['sku_code'] ?? $sku['propMap'] ?? ''),
                'title' => !empty($attrParts) ? implode(' / ', $attrParts) : (string) ($sku['title'] ?? $sku['name'] ?? 'Default'),
                'price' => round((float) ($landedCost ?? $this->extractUnitPrice($item)), 2),
                'product_cost' => round((float) ($productCost ?? $this->extractUnitPrice($item)), 2),
                'shipping_fee' => $shippingFee,
                'stock' => (int) ($sku['quantity'] ?? $sku['stock'] ?? 50),
                'image' => $skuImg !== '' ? $skuImg : ($images[0] ?? ''),
                'has_sku_image' => $skuImg !== '',
            ];
        }

        $images = array_values(array_unique($images));
        $basePrice = !empty($variants)
            ? (float) ($variants[0]['price'] ?? 0)
            : $this->extractUnitPrice($item);
        $baseProductCost = !empty($variants)
            ? (float) ($variants[0]['product_cost'] ?? $basePrice)
            : $basePrice;
        $baseShippingFee = !empty($variants)
            ? (float) ($variants[0]['shipping_fee'] ?? 0)
            : 0.0;

        return [
            'product_id' => $productId,
            'title' => (string) ($item['subject'] ?? $item['title'] ?? 'Alibaba Product #' . $productId),
            'description' => (string) ($item['description'] ?? $item['detail'] ?? ''),
            'price' => round($basePrice, 2),
            'product_cost' => round($baseProductCost, 2),
            'shipping_fee' => round($baseShippingFee, 2),
            'currency' => (string) ($item['currency'] ?? 'USD'),
            'moq' => max(1, (int) ($item['moq'] ?? $item['min_order_quantity'] ?? 1)),
            'stock' => max(0, (int) ($item['stock'] ?? $item['available_quantity'] ?? 50)),
            'images' => $images,
            'variants' => $variants,
            'supplier_name' => (string) ($item['supplier_name'] ?? $item['company']['companyName'] ?? 'Alibaba Supplier'),
            'url' => (string) ($item['detail_url'] ?? $item['permalink'] ?? $item['product_url'] ?? $item['itemUrl'] ?? "https://www.alibaba.com/product-detail/product_{$productId}.html"),
            'source' => $source,
        ];
    }

    protected function extractUnitPrice(array $item): float
    {
        $candidates = [
            $item['price'] ?? null,
            $item['unit_price'] ?? null,
            $item['sku']['def']['price'] ?? null,
            $item['sku']['def']['promotionPrice'] ?? null,
            $item['price_range']['min'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (float) $candidate > 0) {
                return round((float) $candidate, 2);
            }
            if (is_string($candidate) && preg_match('/(\d+(?:\.\d+)?)/', $candidate, $m)) {
                return round((float) $m[1], 2);
            }
        }

        return 0.0;
    }

    protected function extractSkuImage(array $sku): string
    {
        $directKeys = ['image', 'sku_image', 'image_url', 'sku_pic', 'pic_url', 'main_image', 'thumb'];
        foreach ($directKeys as $key) {
            $val = $sku[$key] ?? null;
            if (is_string($val)) {
                $norm = $this->normalizeImageUrl($val);
                if ($norm !== '') {
                    return $norm;
                }
            } elseif (is_array($val)) {
                $first = $val['url'] ?? $val['image'] ?? ($val[0] ?? null);
                if (is_string($first)) {
                    $norm = $this->normalizeImageUrl($first);
                    if ($norm !== '') {
                        return $norm;
                    }
                }
            }
        }

        $attrKeys = ['attr_value_image', 'sku_image', 'image', 'image_url', 'pic_url', 'attr_image', 'value_image'];
        foreach ((array) ($sku['sku_attr_list'] ?? []) as $attr) {
            if (!is_array($attr)) {
                continue;
            }
            foreach ($attrKeys as $key) {
                $val = $attr[$key] ?? null;
                if (is_string($val)) {
                    $norm = $this->normalizeImageUrl($val);
                    if ($norm !== '') {
                        return $norm;
                    }
                }
            }
        }

        return '';
    }

    protected function normalizeImageUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, '//')) {
            $trimmed = 'https:' . $trimmed;
        }
        // Strip Alibaba/AliCDN resized thumbnail suffixes (e.g. .jpg_50x50.jpg, .png_100x100q90.png, .jpg_sum.jpg)
        if (str_contains($trimmed, 'alicdn.com')) {
            $trimmed = preg_replace(
                '/\.(jpe?g|png|webp|gif)_(?:\d+x\d+[^\/]*|q\d+[^\/]*|sum[^\/]*)\.(jpe?g|png|webp|gif)$/i',
                '.$1',
                $trimmed
            ) ?? $trimmed;
        }
        return $trimmed;
    }
}
