<?php

namespace Walmart\Services\Providers;

use Illuminate\Support\Facades\Cache;
use Throwable;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartSearchResultDTO;
use Walmart\DTOs\WalmartVariantDTO;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Helpers\WalmartHelper;

class WalmartIoProvider extends AbstractWalmartProvider
{
    public function getName(): string
    {
        return 'walmart_io';
    }

    public function supportsUrlParsing(): bool
    {
        return true;
    }

    public function allowsImageStorage(): bool
    {
        // Walmart I/O terms restrict unauthorized mirroring/storage of Walmart image assets.
        return false;
    }

    public function allowsImageHotlinking(): bool
    {
        return true;
    }

    public function testConnection(): array
    {
        $config = $this->authService->getConfiguration();
        $start = microtime(true);

        try {
            $baseUrl = $this->resolveValidatedBaseUrl($config);
            $payload = $this->requestJson(
                "{$baseUrl}/search",
                ['query' => 'electronics', 'numItems' => 1, 'format' => 'json'],
                fn () => $this->authService->buildWalmartIoHeaders($config),
                $config
            );

            $latencyMs = (int) round((microtime(true) - $start) * 1000);

            return [
                'connected' => true,
                'message' => 'Connected to Walmart I/O Affiliate API v2 successfully.',
                'provider' => $this->getName(),
                'latency_ms' => $latencyMs,
                'details' => [
                    'environment' => $config['environment'] ?? 'production',
                    'total_results_sample' => $payload['totalResults'] ?? count($payload['items'] ?? []),
                ],
            ];
        } catch (Throwable $e) {
            return [
                'connected' => false,
                'message' => $e->getMessage(),
                'provider' => $this->getName(),
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
                'details' => [
                    'environment' => $config['environment'] ?? 'production',
                ],
            ];
        }
    }

    public function search(array $criteria): WalmartSearchResultDTO
    {
        $config = $this->authService->getConfiguration();
        $baseUrl = $this->resolveValidatedBaseUrl($config);
        $storeId = $this->resolveStoreId($config, $baseUrl);
        $page = max(1, (int) ($criteria['page'] ?? 1));
        $size = max(1, min(25, (int) ($criteria['size'] ?? 20)));
        $warnings = [];

        // Direct item/identifier lookup paths supported by Walmart I/O
        if (!empty($criteria['item_id'])) {
            $dto = $this->getProductDetail((string) $criteria['item_id'], 'item_id');
            return new WalmartSearchResultDTO(
                items: [$dto],
                total: 1,
                page: 1,
                size: 1,
                hasMore: false,
                provider: $this->getName(),
                warnings: $dto->warnings
            );
        }

        if (!empty($criteria['upc']) || !empty($criteria['gtin'])) {
            $upc = (string) ($criteria['upc'] ?? $criteria['gtin']);
            $queryParams = ['upc' => $upc, 'responseGroup' => 'full', 'format' => 'json'];
            if (!empty($config['publisher_id'])) {
                $queryParams['publisherId'] = $config['publisher_id'];
            }
            if ($storeId !== null) {
                $queryParams['storeId'] = $storeId;
            }

            $payload = $this->requestJson(
                "{$baseUrl}/items",
                $queryParams,
                fn () => $this->authService->buildWalmartIoHeaders($config),
                $config
            );

            $rawItems = $payload['items'] ?? (isset($payload['itemId']) ? [$payload] : []);
            $dtos = array_values(array_filter(array_map(
                fn ($row) => is_array($row) ? $this->mapItemToDto($row, $config) : null,
                is_array($rawItems) ? $rawItems : []
            )));

            return new WalmartSearchResultDTO(
                items: $dtos,
                total: count($dtos),
                page: 1,
                size: count($dtos),
                hasMore: false,
                provider: $this->getName(),
                warnings: $warnings
            );
        }

        $keyword = trim((string) ($criteria['query'] ?? ''));
        if ($keyword === '') {
            throw new WalmartApiException('Search keyword, Item ID, or UPC is required for Walmart I/O search.', 422, $this->getName());
        }

        $startOffset = (($page - 1) * $size) + 1;
        $queryParams = [
            'query' => $keyword,
            'start' => $startOffset,
            'numItems' => $size,
            'responseGroup' => 'full',
            'format' => 'json',
        ];

        $requestedSort = strtolower(trim((string) ($criteria['sort'] ?? '')));
        // Only send Walmart I/O gateway-allowed server sorts (price/order triggers 403 on v2 gateway)
        if (in_array($requestedSort, ['relevance', 'bestseller', 'new'], true) && $requestedSort !== 'relevance') {
            $queryParams['sort'] = $requestedSort;
        }

        $categoryId = trim((string) ($criteria['category_id'] ?? ''));
        if ($categoryId !== '') {
            $queryParams['categoryId'] = $categoryId;
        }

        $brandFilter = trim((string) ($criteria['brand'] ?? ''));
        if ($brandFilter !== '') {
            $queryParams['facet'] = 'on';
            $queryParams['facet.filter'] = 'brand:' . $brandFilter;
        }

        $minPrice = isset($criteria['min_price']) && $criteria['min_price'] !== '' && is_numeric($criteria['min_price'])
            ? max(0.0, (float) $criteria['min_price'])
            : null;
        $maxPrice = isset($criteria['max_price']) && $criteria['max_price'] !== '' && is_numeric($criteria['max_price'])
            ? max(0.0, (float) $criteria['max_price'])
            : null;
        if ($minPrice !== null || $maxPrice !== null) {
            $minToken = $minPrice !== null ? (string) $minPrice : '*';
            $maxToken = $maxPrice !== null ? (string) $maxPrice : '*';
            $queryParams['facet'] = 'on';
            $queryParams['facet.range'] = "price:[{$minToken} TO {$maxToken}]";
        }

        if (!empty($config['publisher_id'])) {
            $queryParams['publisherId'] = $config['publisher_id'];
        }
        if ($storeId !== null) {
            $queryParams['storeId'] = $storeId;
        }

        $payload = $this->requestJson(
            "{$baseUrl}/search",
            $queryParams,
            fn () => $this->authService->buildWalmartIoHeaders($config),
            $config
        );

        $rawItems = $payload['items'] ?? [];
        if ($storeId !== null && is_array($rawItems) && !empty($rawItems)) {
            $rawItems = $this->enrichRowsWithStoreLookup($rawItems, $baseUrl, $storeId, $config);
        }
        $dtos = [];
        foreach (is_array($rawItems) ? $rawItems : [] as $row) {
            if (is_array($row) && !empty($row['itemId'])) {
                $dtos[] = $this->mapItemToDto($row, $config);
            }
        }

        // Exact post-filtering for price range & localized in-stock status
        $inStockOnly = filter_var($criteria['in_stock_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($minPrice !== null || $maxPrice !== null || $inStockOnly) {
            $dtos = array_values(array_filter($dtos, function (WalmartProductDTO $dto) use ($minPrice, $maxPrice, $inStockOnly) {
                if ($inStockOnly && ($dto->availability !== true || ($dto->stock !== null && $dto->stock <= 0))) {
                    return false;
                }
                if ($minPrice !== null && ($dto->price === null || $dto->price < $minPrice)) {
                    return false;
                }
                if ($maxPrice !== null && ($dto->price === null || $dto->price > $maxPrice)) {
                    return false;
                }
                return true;
            }));
        }

        if ($requestedSort === 'price_asc') {
            usort($dtos, fn (WalmartProductDTO $a, WalmartProductDTO $b) => ($a->price ?? PHP_FLOAT_MAX) <=> ($b->price ?? PHP_FLOAT_MAX));
        } elseif ($requestedSort === 'price_desc') {
            usort($dtos, fn (WalmartProductDTO $a, WalmartProductDTO $b) => ($b->price ?? -1.0) <=> ($a->price ?? -1.0));
        }

        $total = (int) ($payload['totalResults'] ?? count($dtos));
        $hasMore = ($startOffset + count($rawItems) - 1) < $total;

        return new WalmartSearchResultDTO(
            items: $dtos,
            total: $total,
            page: $page,
            size: $size,
            hasMore: $hasMore,
            provider: $this->getName(),
            warnings: $warnings
        );
    }

    public function getProductDetail(string $identifier, string $identifierType = 'item_id'): WalmartProductDTO
    {
        $config = $this->authService->getConfiguration();
        $baseUrl = $this->resolveValidatedBaseUrl($config);
        $storeId = $this->resolveStoreId($config, $baseUrl);

        $queryParams = ['responseGroup' => 'full', 'format' => 'json'];
        if (!empty($config['publisher_id'])) {
            $queryParams['publisherId'] = $config['publisher_id'];
        }
        if ($storeId !== null) {
            $queryParams['storeId'] = $storeId;
        }

        if (in_array($identifierType, ['upc', 'gtin'], true)) {
            $queryParams['upc'] = $identifier;
            $endpoint = "{$baseUrl}/items";
        } else {
            $endpoint = "{$baseUrl}/items/" . urlencode($identifier);
        }

        $payload = $this->requestJson(
            $endpoint,
            $queryParams,
            fn () => $this->authService->buildWalmartIoHeaders($config),
            $config
        );

        $item = $payload['items'][0] ?? $payload;
        if (!is_array($item) || empty($item['itemId'])) {
            throw new WalmartApiException("Walmart I/O item not found for identifier: {$identifier}", 404, $this->getName());
        }

        $dto = $this->mapItemToDto($item, $config);

        // If Walmart I/O returned related variant item IDs without full variant objects, resolve up to 20 (including self if listed)
        $allVariantIds = array_values(array_unique(array_filter(array_map(
            fn ($v) => (is_int($v) || is_string($v)) ? trim((string) $v) : '',
            is_array($item['variants'] ?? null) ? $item['variants'] : []
        ), fn (string $id) => $id !== '')));

        if (!empty($allVariantIds) && empty($dto->variants)) {
            $allVariantIds = array_slice($allVariantIds, 0, 20);
            $includesSelf = in_array($dto->productId, $allVariantIds, true);
            $otherVariantIds = array_values(array_filter($allVariantIds, fn (string $id) => $id !== $dto->productId));

            $variantsById = [];
            if (!empty($otherVariantIds)) {
                foreach ($this->fetchVariantItems($baseUrl, $otherVariantIds, $config, $storeId) as $vDto) {
                    if ($vDto->variantId !== null && $vDto->variantId !== '') {
                        $variantsById[$vDto->variantId] = $vDto;
                    }
                }
            }

            if ($includesSelf && $dto->productId !== '') {
                $variantsById[$dto->productId] = $this->mapRowToVariantDto($item, $config);
            }

            $orderedVariants = [];
            foreach ($allVariantIds as $vid) {
                if (isset($variantsById[$vid])) {
                    $orderedVariants[] = $variantsById[$vid];
                }
            }
            $dto->variants = $orderedVariants;
        }

        return $dto;
    }

    /**
     * Fetch official Walmart departments/categories via /taxonomy (cached 24h per tenant).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTaxonomyCategories(): array
    {
        $cacheKey = 'walmart_io_taxonomy:' . WalmartHelper::tenantKey();
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        $config = $this->authService->getConfiguration();
        $baseUrl = $this->resolveValidatedBaseUrl($config);

        $payload = $this->requestJson(
            "{$baseUrl}/taxonomy",
            ['format' => 'json'],
            fn () => $this->authService->buildWalmartIoHeaders($config),
            $config
        );

        $categories = [];
        foreach (is_array($payload['categories'] ?? null) ? $payload['categories'] : [] as $cat) {
            if (!is_array($cat) || empty($cat['id']) || empty($cat['name'])) {
                continue;
            }
            $children = [];
            foreach (is_array($cat['children'] ?? null) ? $cat['children'] : [] as $child) {
                if (is_array($child) && !empty($child['id']) && !empty($child['name'])) {
                    $children[] = [
                        'id' => (string) $child['id'],
                        'name' => (string) $child['name'],
                        'path' => (string) ($child['path'] ?? $child['name']),
                    ];
                }
            }
            $categories[] = [
                'id' => (string) $cat['id'],
                'name' => (string) $cat['name'],
                'path' => (string) ($cat['path'] ?? $cat['name']),
                'children' => $children,
            ];
        }

        usort($categories, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        if (!empty($categories)) {
            Cache::put($cacheKey, $categories, now()->addHours(24));
        }

        return $categories;
    }

    /**
     * Find nearby Walmart retail stores for a 5-digit US ZIP code.
     *
     * @return array<int, array<string, string>>
     */
    public function findNearbyStores(string $zip): array
    {
        if (!preg_match('/\b(\d{5})\b/', $zip, $m)) {
            throw new WalmartApiException('Please enter a valid 5-digit US ZIP code.', 422, $this->getName());
        }
        $cleanZip = $m[1];

        $config = $this->authService->getConfiguration();
        $baseUrl = $this->resolveValidatedBaseUrl($config);

        $payload = $this->requestJson(
            "{$baseUrl}/stores",
            ['zip' => $cleanZip, 'format' => 'json'],
            fn () => $this->authService->buildWalmartIoHeaders($config),
            $config
        );

        $stores = [];
        foreach (is_array($payload) ? $payload : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $storeNo = trim((string) ($row['no'] ?? ''));
            if ($storeNo === '') {
                continue;
            }
            $name = trim((string) ($row['name'] ?? "Walmart Store #{$storeNo}"));
            $street = trim((string) ($row['streetAddress'] ?? ''));
            $city = trim((string) ($row['city'] ?? ''));
            $state = trim((string) ($row['stateProvCode'] ?? ''));
            $storeZip = trim((string) ($row['zip'] ?? ''));

            $stores[] = [
                'store_id' => $storeNo,
                'name' => $name,
                'street_address' => $street,
                'city' => $city,
                'state' => $state,
                'zip' => $storeZip,
                'phone' => trim((string) ($row['phoneNumber'] ?? '')),
                'label' => trim("{$name} — {$street}, {$city}, {$state} {$storeZip}", " ,—"),
            ];

            if (count($stores) >= 10) {
                break;
            }
        }

        return $stores;
    }

    protected function resolveStoreId(array $config, string $baseUrl): ?string
    {
        $configuredStoreId = trim((string) ($config['store_id'] ?? ''));
        if ($configuredStoreId !== '' && preg_match('/^\d+$/', $configuredStoreId)) {
            return $configuredStoreId;
        }

        $zip = '';
        $rawZip = trim((string) ($config['zip_code'] ?? ''));
        if (preg_match('/\b(\d{5})\b/', $rawZip, $m)) {
            $zip = $m[1];
        } elseif (!empty($config['address']) && preg_match_all('/\b(\d{5})(?:-\d{4})?\b/', (string) $config['address'], $matches) && !empty($matches[1])) {
            $zip = (string) end($matches[1]);
        }

        if ($zip === '') {
            return null;
        }

        $cacheKey = 'walmart_io_zip_store:' . WalmartHelper::tenantKey() . ':' . $zip;
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $stores = $this->findNearbyStores($zip);
            $resolved = $stores[0]['store_id'] ?? null;
            if ($resolved) {
                Cache::put($cacheKey, $resolved, now()->addHours(24));
                return $resolved;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Enrich /search rows via /items?ids=...&storeId=... so both price and online availability
     * reflect the configured store rather than stale national search flags.
     */
    protected function enrichRowsWithStoreLookup(array $rawItems, string $baseUrl, string $storeId, array $config): array
    {
        $ids = [];
        foreach ($rawItems as $row) {
            if (is_array($row) && !empty($row['itemId'])) {
                $id = (string) $row['itemId'];
                if (!in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        if (empty($ids)) {
            return $rawItems;
        }

        $localizedById = [];
        try {
            foreach (array_chunk($ids, 20) as $chunk) {
                $queryParams = [
                    'ids' => implode(',', $chunk),
                    'responseGroup' => 'full',
                    'format' => 'json',
                    'storeId' => $storeId,
                ];
                if (!empty($config['publisher_id'])) {
                    $queryParams['publisherId'] = $config['publisher_id'];
                }

                $payload = $this->requestJson(
                    "{$baseUrl}/items",
                    $queryParams,
                    fn () => $this->authService->buildWalmartIoHeaders($config),
                    $config
                );

                foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $itemRow) {
                    if (is_array($itemRow) && !empty($itemRow['itemId'])) {
                        $localizedById[(string) $itemRow['itemId']] = $itemRow;
                    }
                }
            }
        } catch (Throwable) {
            return $rawItems;
        }

        if (empty($localizedById)) {
            return $rawItems;
        }

        return array_map(function ($row) use ($localizedById) {
            if (is_array($row) && !empty($row['itemId'])) {
                $id = (string) $row['itemId'];
                if (isset($localizedById[$id])) {
                    return $localizedById[$id];
                }
            }
            return $row;
        }, $rawItems);
    }

    /**
     * @param array<int, int|string> $variantIds
     * @return WalmartVariantDTO[]
     */
    protected function fetchVariantItems(string $baseUrl, array $variantIds, array $config, ?string $storeId = null): array
    {
        try {
            $queryParams = [
                'ids' => implode(',', array_map('strval', $variantIds)),
                'responseGroup' => 'full',
                'format' => 'json',
            ];
            if (!empty($config['publisher_id'])) {
                $queryParams['publisherId'] = $config['publisher_id'];
            }
            if ($storeId !== null) {
                $queryParams['storeId'] = $storeId;
            }

            $payload = $this->requestJson(
                "{$baseUrl}/items",
                $queryParams,
                fn () => $this->authService->buildWalmartIoHeaders($config),
                $config
            );

            $rows = $payload['items'] ?? [];
            $variants = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!is_array($row) || empty($row['itemId'])) {
                    continue;
                }
                $variants[] = $this->mapRowToVariantDto($row, $config);
            }
            return $variants;
        } catch (Throwable) {
            return [];
        }
    }

    protected function mapItemToDto(array $item, array $config): WalmartProductDTO
    {
        $itemId = (string) ($item['itemId'] ?? '');
        $title = WalmartHelper::sanitizeText((string) ($item['name'] ?? ''), 500);
        $rawDesc = (string) ($item['longDescription'] ?? $item['shortDescription'] ?? '');
        $description = WalmartHelper::sanitizeHtml($rawDesc);
        $shortDesc = WalmartHelper::sanitizeText((string) ($item['shortDescription'] ?? $rawDesc), 250);

        $gallery = [];
        $pushImage = function (?string $url) use (&$gallery): void {
            $clean = trim((string) $url);
            if ($clean !== '' && str_starts_with($clean, 'https://') && !in_array($clean, $gallery, true)) {
                $gallery[] = $clean;
            }
        };

        $pushImage($item['largeImage'] ?? null);
        $pushImage($item['mediumImage'] ?? null);
        $pushImage($item['thumbnailImage'] ?? null);

        if (!empty($item['imageEntities']) && is_array($item['imageEntities'])) {
            foreach ($item['imageEntities'] as $entity) {
                if (!is_array($entity)) {
                    continue;
                }
                $pushImage($entity['largeImage'] ?? $entity['mediumImage'] ?? $entity['thumbnailImage'] ?? null);
            }
        }

        $mainImage = $gallery[0] ?? null;
        $price = WalmartHelper::parsePositiveFloat($item['salePrice'] ?? null);
        $msrp = WalmartHelper::parsePositiveFloat($item['msrp'] ?? null);

        $stockText = isset($item['stock']) ? trim((string) $item['stock']) : null;
        $availability = null;
        if (array_key_exists('availableOnline', $item) && $item['availableOnline'] !== null) {
            $availability = (bool) $item['availableOnline'];
        } elseif ($stockText !== null && $stockText !== '') {
            $lower = strtolower($stockText);
            if (str_contains($lower, 'not available') || str_contains($lower, 'out of stock')) {
                $availability = false;
            } elseif (str_contains($lower, 'available') || str_contains($lower, 'limited')) {
                $availability = true;
            }
        }

        // Resolve real stock from Walmart response: Out of Stock = 0, explicit availableQuantity, or orderable maxItemsInOrder when online
        if ($availability === false) {
            $stockQty = 0;
        } elseif (isset($item['availableQuantity']) && is_numeric($item['availableQuantity'])) {
            $stockQty = max(0, (int) $item['availableQuantity']);
        } elseif ($availability === true && isset($item['maxItemsInOrder']) && is_numeric($item['maxItemsInOrder']) && (int) $item['maxItemsInOrder'] > 0) {
            $stockQty = (int) $item['maxItemsInOrder'];
        } else {
            $stockQty = null;
        }

        $variants = [];
        if (!empty($item['variants']) && is_array($item['variants'])) {
            foreach ($item['variants'] as $v) {
                if (is_array($v) && !empty($v['itemId'])) {
                    $variants[] = $this->mapRowToVariantDto($v, $config);
                }
            }
        }

        $specs = [];
        foreach ([
            'Model' => $item['modelNumber'] ?? null,
            'Color' => $item['color'] ?? null,
            'Size' => $item['size'] ?? null,
            'Gender' => $item['gender'] ?? null,
            'Age' => $item['age'] ?? null,
            'Category Path' => $item['categoryPath'] ?? null,
            'Seller' => $item['sellerInfo'] ?? null,
        ] as $label => $val) {
            if ($val !== null && trim((string) $val) !== '') {
                $specs[] = ['name' => $label, 'value' => WalmartHelper::sanitizeText((string) $val, 200)];
            }
        }

        $warnings = [];
        if ($price === null) {
            $warnings[] = 'Retail price was not returned by Walmart I/O for this item.';
        }
        if ($stockQty === null && $availability !== false) {
            $warnings[] = 'Walmart I/O provides online availability status only (no exact warehouse unit counts).';
        }

        return new WalmartProductDTO(
            productId: $itemId,
            title: $title !== '' ? $title : "Walmart Item {$itemId}",
            brand: !empty($item['brandName']) ? WalmartHelper::sanitizeText((string) $item['brandName'], 150) : null,
            description: $description !== '' ? $description : null,
            shortDescription: $shortDesc !== '' ? $shortDesc : null,
            mainImage: $mainImage,
            galleryImages: $gallery,
            productUrl: !empty($item['productUrl']) ? (string) $item['productUrl'] : "https://www.walmart.com/ip/{$itemId}",
            price: $price,
            msrp: $msrp,
            currency: (string) ($config['currency'] ?? 'USD'),
            availability: $availability,
            stock: $stockQty,
            availabilityText: $stockText,
            sku: !empty($item['modelNumber']) ? (string) $item['modelNumber'] : "WMT-{$itemId}",
            upc: !empty($item['upc']) ? (string) $item['upc'] : null,
            gtin: !empty($item['gtin']) ? (string) $item['gtin'] : (!empty($item['upc']) ? (string) $item['upc'] : null),
            ean: !empty($item['ean']) ? (string) $item['ean'] : null,
            isbn: !empty($item['isbn']) ? (string) $item['isbn'] : null,
            variants: $variants,
            specifications: $specs,
            rating: isset($item['customerRating']) && is_numeric($item['customerRating']) ? (float) $item['customerRating'] : null,
            reviewCount: isset($item['numReviews']) && is_numeric($item['numReviews']) ? (int) $item['numReviews'] : null,
            dataSource: $this->getName(),
            warnings: $warnings,
            rawMetadata: [
                'category_path' => $item['categoryPath'] ?? null,
                'category_node' => $item['categoryNode'] ?? null,
                'marketplace' => $item['marketplace'] ?? null,
                'seller_info' => $item['sellerInfo'] ?? null,
            ]
        );
    }

    protected function mapRowToVariantDto(array $row, array $config): WalmartVariantDTO
    {
        $vid = (string) ($row['itemId'] ?? '');
        $color = !empty($row['color']) ? WalmartHelper::sanitizeText((string) $row['color'], 80) : null;
        $size = !empty($row['size']) ? WalmartHelper::sanitizeText((string) $row['size'], 80) : null;
        $style = !empty($row['style']) ? WalmartHelper::sanitizeText((string) $row['style'], 80) : null;

        $attrs = array_filter([
            'Color' => $color,
            'Size' => $size,
            'Style' => $style,
        ], fn ($v) => $v !== null && $v !== '');

        $labelParts = array_values($attrs);
        $title = !empty($labelParts)
            ? implode(' / ', $labelParts)
            : WalmartHelper::sanitizeText((string) ($row['name'] ?? "Variant {$vid}"), 120);

        $available = array_key_exists('availableOnline', $row) && $row['availableOnline'] !== null
            ? (bool) $row['availableOnline']
            : null;

        if ($available === false) {
            $variantStock = 0;
        } elseif (isset($row['availableQuantity']) && is_numeric($row['availableQuantity'])) {
            $variantStock = max(0, (int) $row['availableQuantity']);
        } elseif ($available === true && isset($row['maxItemsInOrder']) && is_numeric($row['maxItemsInOrder']) && (int) $row['maxItemsInOrder'] > 0) {
            $variantStock = (int) $row['maxItemsInOrder'];
        } else {
            $variantStock = null;
        }

        return new WalmartVariantDTO(
            variantId: $vid !== '' ? $vid : null,
            sku: $vid !== '' ? "WMT-{$vid}" : null,
            title: $title,
            color: $color,
            size: $size,
            style: $style,
            price: WalmartHelper::parsePositiveFloat($row['salePrice'] ?? null),
            currency: (string) ($config['currency'] ?? 'USD'),
            availability: $available,
            stock: $variantStock,
            image: $row['largeImage'] ?? $row['mediumImage'] ?? $row['thumbnailImage'] ?? null,
            attributes: $attrs
        );
    }
}
