<?php

namespace Walmart\Services\Providers;

use Throwable;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartSearchResultDTO;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Helpers\WalmartHelper;

class WalmartMarketplaceProvider extends AbstractWalmartProvider
{
    public function getName(): string
    {
        return 'walmart_marketplace';
    }

    public function supportsUrlParsing(): bool
    {
        return false;
    }

    public function allowsImageStorage(): bool
    {
        return false;
    }

    public function allowsImageHotlinking(): bool
    {
        return true;
    }

    protected function supportsTokenRefresh(): bool
    {
        return true;
    }

    public function testConnection(): array
    {
        $config = $this->authService->getConfiguration();
        $start = microtime(true);

        try {
            $baseUrl = $this->resolveValidatedBaseUrl($config);
            // Force fresh OAuth exchange to validate Client ID & Client Secret
            $this->authService->getMarketplaceAccessToken($config, true);

            $payload = $this->requestJson(
                "{$baseUrl}/v3/items/walmart/search",
                ['query' => 'usb'],
                fn (bool $refresh) => $this->authService->buildMarketplaceHeaders($config, $refresh),
                $config
            );

            $latencyMs = (int) round((microtime(true) - $start) * 1000);
            $items = $this->extractSearchItems($payload);

            return [
                'connected' => true,
                'message' => 'Authenticated with Walmart Marketplace API v3 (OAuth 2.0) and Item Search endpoint.',
                'provider' => $this->getName(),
                'latency_ms' => $latencyMs,
                'details' => [
                    'environment' => $config['environment'] ?? 'production',
                    'sample_count' => count($items),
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
        $page = max(1, (int) ($criteria['page'] ?? 1));
        $size = max(1, min(50, (int) ($criteria['size'] ?? 20)));

        $queryParams = [];
        foreach (['upc', 'gtin', 'ean', 'isbn'] as $idField) {
            if (!empty($criteria[$idField])) {
                $queryParams[$idField] = (string) $criteria[$idField];
                break;
            }
        }

        if (empty($queryParams) && !empty($criteria['query'])) {
            $queryParams['query'] = trim((string) $criteria['query']);
        }

        if (empty($queryParams) && !empty($criteria['item_id'])) {
            // Marketplace Item Search v3 matches standard identifiers or keywords
            $queryParams['query'] = (string) $criteria['item_id'];
        }

        if (empty($queryParams)) {
            throw new WalmartApiException(
                'Provide a search keyword or UPC/GTIN/EAN/ISBN for Walmart Marketplace Item Search.',
                422,
                $this->getName()
            );
        }

        $payload = $this->requestJson(
            "{$baseUrl}/v3/items/walmart/search",
            $queryParams,
            fn (bool $refresh) => $this->authService->buildMarketplaceHeaders($config, $refresh),
            $config
        );

        $rawItems = $this->extractSearchItems($payload);
        $dtos = [];
        foreach ($rawItems as $row) {
            if (is_array($row)) {
                $dto = $this->mapMarketplaceItemToDto($row, $config);
                if ($dto->productId !== '') {
                    $dtos[] = $dto;
                }
            }
        }

        $total = count($dtos);
        $offset = ($page - 1) * $size;
        $sliced = array_slice($dtos, $offset, $size);

        return new WalmartSearchResultDTO(
            items: $sliced,
            total: $total,
            page: $page,
            size: $size,
            hasMore: ($offset + count($sliced)) < $total,
            provider: $this->getName(),
            warnings: [
                'Walmart Marketplace Item Search API is designed for Seller Offer Setup by Match and does not expose live retail warehouse stock quantities.',
            ]
        );
    }

    public function getProductDetail(string $identifier, string $identifierType = 'item_id'): WalmartProductDTO
    {
        $criteria = match ($identifierType) {
            'upc', 'gtin', 'ean', 'isbn' => [$identifierType => $identifier],
            default => ['item_id' => $identifier],
        };

        $res = $this->search($criteria);
        foreach ($res->items as $item) {
            if ($item->productId === $identifier || $item->upc === $identifier || $item->gtin === $identifier) {
                return $item;
            }
        }

        if (!empty($res->items[0])) {
            return $res->items[0];
        }

        throw new WalmartApiException("Item {$identifier} not found in Walmart Marketplace catalog search.", 404, $this->getName());
    }

    protected function extractSearchItems(array $payload): array
    {
        if (!empty($payload['items']) && is_array($payload['items'])) {
            return $payload['items'];
        }
        if (!empty($payload['payload']['items']) && is_array($payload['payload']['items'])) {
            return $payload['payload']['items'];
        }
        return [];
    }

    protected function mapMarketplaceItemToDto(array $row, array $config): WalmartProductDTO
    {
        $itemId = (string) ($row['itemId'] ?? $row['wpid'] ?? $row['gtin'] ?? $row['upc'] ?? '');
        $title = WalmartHelper::sanitizeText((string) ($row['title'] ?? $row['productName'] ?? ''), 500);
        $description = WalmartHelper::sanitizeHtml((string) ($row['description'] ?? ''));

        $gallery = [];
        $rawImages = is_array($row['images'] ?? null) ? $row['images'] : [];
        foreach ($rawImages as $img) {
            $url = is_string($img) ? $img : ($img['url'] ?? null);
            $clean = trim((string) $url);
            if ($clean !== '' && str_starts_with($clean, 'https://') && !in_array($clean, $gallery, true)) {
                $gallery[] = $clean;
            }
        }

        $price = WalmartHelper::parsePositiveFloat($row['price'] ?? null);
        $currency = is_array($row['price'] ?? null)
            ? (string) ($row['price']['currency'] ?? $config['currency'] ?? 'USD')
            : (string) ($config['currency'] ?? 'USD');

        $warnings = [
            'Walmart Marketplace Item Search API does not return retail stock availability.',
        ];
        if ($price === null) {
            $warnings[] = 'Retail price was not returned for this item.';
        }

        $specs = [];
        foreach ([
            'Product Type' => $row['productType'] ?? null,
            'Condition' => $row['condition'] ?? null,
            'Category' => $row['category'] ?? null,
        ] as $label => $val) {
            if ($val !== null && trim((string) $val) !== '') {
                $specs[] = ['name' => $label, 'value' => WalmartHelper::sanitizeText((string) $val, 200)];
            }
        }

        return new WalmartProductDTO(
            productId: $itemId,
            title: $title !== '' ? $title : "Walmart Item {$itemId}",
            brand: !empty($row['brand']) ? WalmartHelper::sanitizeText((string) $row['brand'], 150) : null,
            description: $description !== '' ? $description : null,
            shortDescription: $description !== '' ? WalmartHelper::sanitizeText($description, 250) : null,
            mainImage: $gallery[0] ?? null,
            galleryImages: $gallery,
            productUrl: !empty($row['productUrl']) ? (string) $row['productUrl'] : ($itemId !== '' ? "https://www.walmart.com/ip/{$itemId}" : null),
            price: $price,
            msrp: null,
            currency: $currency,
            availability: null,
            stock: null,
            availabilityText: null,
            sku: $itemId !== '' ? "WMT-{$itemId}" : null,
            upc: !empty($row['upc']) ? (string) $row['upc'] : null,
            gtin: !empty($row['gtin']) ? (string) $row['gtin'] : null,
            ean: !empty($row['ean']) ? (string) $row['ean'] : null,
            isbn: !empty($row['isbn']) ? (string) $row['isbn'] : null,
            variants: [],
            specifications: $specs,
            rating: isset($row['customerRating']) && is_numeric($row['customerRating']) ? (float) $row['customerRating'] : null,
            reviewCount: isset($row['numReviews']) && is_numeric($row['numReviews']) ? (int) $row['numReviews'] : null,
            dataSource: $this->getName(),
            warnings: $warnings,
            rawMetadata: [
                'wpid' => $row['wpid'] ?? null,
                'condition' => $row['condition'] ?? null,
                'product_type' => $row['productType'] ?? null,
            ]
        );
    }
}
