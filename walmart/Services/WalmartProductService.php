<?php

namespace Walmart\Services;

use Illuminate\Support\Facades\Log;
use Throwable;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartSearchResultDTO;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Helpers\WalmartHelper;

class WalmartProductService
{
    public function __construct(
        protected WalmartApiService $apiService
    ) {
    }

    /**
     * Search Walmart products by keyword, UPC, GTIN, EAN, ISBN, Item ID, or authorized URL.
     */
    public function search(array $criteria): WalmartSearchResultDTO
    {
        $provider = $this->apiService->resolveProvider();

        $normalized = [
            'page' => max(1, (int) ($criteria['page'] ?? 1)),
            'size' => max(1, min(50, (int) ($criteria['size'] ?? 20))),
            'sort' => isset($criteria['sort']) && trim((string) $criteria['sort']) !== '' ? trim((string) $criteria['sort']) : null,
            'category_id' => isset($criteria['category_id']) && trim((string) $criteria['category_id']) !== '' ? trim((string) $criteria['category_id']) : null,
            'brand' => isset($criteria['brand']) && trim((string) $criteria['brand']) !== '' ? WalmartHelper::sanitizeText((string) $criteria['brand'], 120) : null,
            'min_price' => isset($criteria['min_price']) && $criteria['min_price'] !== '' && is_numeric($criteria['min_price']) ? (float) $criteria['min_price'] : null,
            'max_price' => isset($criteria['max_price']) && $criteria['max_price'] !== '' && is_numeric($criteria['max_price']) ? (float) $criteria['max_price'] : null,
            'in_stock_only' => filter_var($criteria['in_stock_only'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        if (!empty($criteria['url'])) {
            if (!$provider->supportsUrlParsing()) {
                throw new WalmartApiException(
                    "Configured provider ({$provider->getName()}) does not support Walmart product URL parsing. Use keyword, UPC, or GTIN search.",
                    422,
                    $provider->getName()
                );
            }
            $parsed = WalmartHelper::validateIdentifier((string) $criteria['url'], 'url');
            $normalized['item_id'] = $parsed['value'];
        } elseif (!empty($criteria['item_id'])) {
            $parsed = WalmartHelper::validateIdentifier((string) $criteria['item_id'], 'item_id');
            $normalized['item_id'] = $parsed['value'];
        } elseif (!empty($criteria['upc'])) {
            $parsed = WalmartHelper::validateIdentifier((string) $criteria['upc'], 'upc');
            $normalized['upc'] = $parsed['value'];
        } elseif (!empty($criteria['gtin'])) {
            $parsed = WalmartHelper::validateIdentifier((string) $criteria['gtin'], 'gtin');
            $normalized['gtin'] = $parsed['value'];
        } elseif (!empty($criteria['ean'])) {
            $parsed = WalmartHelper::validateIdentifier((string) $criteria['ean'], 'ean');
            $normalized['ean'] = $parsed['value'];
        } elseif (!empty($criteria['isbn'])) {
            $parsed = WalmartHelper::validateIdentifier((string) $criteria['isbn'], 'isbn');
            $normalized['isbn'] = $parsed['value'];
        } elseif (!empty($criteria['query'])) {
            $normalized['query'] = WalmartHelper::sanitizeText((string) $criteria['query'], 200);
        } else {
            throw new WalmartApiException('Provide a search keyword, UPC, GTIN, EAN, ISBN, Item ID, or Walmart URL.', 422, $provider->getName());
        }

        try {
            return $this->apiService->search($normalized);
        } catch (Throwable $e) {
            Log::warning('Walmart product search failed', WalmartHelper::redactForLogs([
                'tenant' => WalmartHelper::tenantKey(),
                'provider' => $provider->getName(),
                'criteria' => $normalized,
                'error' => $e->getMessage(),
            ]));
            throw $e;
        }
    }

    /**
     * Fetch normalized product details for a single identifier or Walmart URL.
     */
    public function getProductDetail(string $identifier, string $identifierType = 'auto'): WalmartProductDTO
    {
        $provider = $this->apiService->resolveProvider();
        $parsed = WalmartHelper::validateIdentifier($identifier, $identifierType);

        if ($identifierType === 'url' && !$provider->supportsUrlParsing()) {
            throw new WalmartApiException(
                "Configured provider ({$provider->getName()}) does not support URL lookups.",
                422,
                $provider->getName()
            );
        }

        return $this->apiService->getProductDetail($parsed['value'], $parsed['type']);
    }

    /**
     * Build a preview response before importing, highlighting missing price/stock/image warnings.
     */
    public function preview(string $identifier, string $identifierType = 'auto'): array
    {
        $dto = $this->getProductDetail($identifier, $identifierType);
        $warnings = $dto->warnings;

        if ($dto->price === null) {
            $warnings[] = 'Price is unavailable from the configured Walmart provider. Imported product will default to Draft until a price is set.';
        }
        if ($dto->availability === null && $dto->stock === null) {
            $warnings[] = 'Stock availability is unavailable from the configured Walmart provider. Configured default stock will be used on import.';
        }
        if ($dto->mainImage === null && empty($dto->galleryImages)) {
            $warnings[] = 'No permitted product images were returned for this item.';
        }

        $warnings = array_values(array_unique($warnings));
        $dto->warnings = $warnings;

        return [
            'product' => $dto->toArray(),
            'warnings' => $warnings,
            'has_price' => $dto->price !== null,
            'has_stock_info' => $dto->availability !== null || $dto->stock !== null,
            'provider' => $dto->dataSource,
            'retrieved_at' => $dto->retrievedAt,
        ];
    }
}
