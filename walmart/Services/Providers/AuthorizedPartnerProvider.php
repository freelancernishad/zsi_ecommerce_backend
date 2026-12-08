<?php

namespace Walmart\Services\Providers;

use Throwable;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartSearchResultDTO;
use Walmart\DTOs\WalmartVariantDTO;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Helpers\WalmartHelper;

class AuthorizedPartnerProvider extends AbstractWalmartProvider
{
    public function getName(): string
    {
        return 'authorized_partner';
    }

    public function supportsUrlParsing(): bool
    {
        return true;
    }

    public function allowsImageStorage(): bool
    {
        $config = $this->authService->getConfiguration();
        return (bool) ($config['allow_image_storage'] ?? false);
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
                ['query' => 'test', 'limit' => 1],
                fn () => $this->authService->buildPartnerHeaders($config),
                $config
            );

            return [
                'connected' => true,
                'message' => 'Connected to Authorized Walmart Data Partner API successfully.',
                'provider' => $this->getName(),
                'latency_ms' => (int) round((microtime(true) - $start) * 1000),
                'details' => [
                    'environment' => $config['environment'] ?? 'production',
                    'sample_count' => count($payload['items'] ?? ($payload['data']['items'] ?? [])),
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

        $query = array_filter([
            'query' => $criteria['query'] ?? null,
            'upc' => $criteria['upc'] ?? null,
            'gtin' => $criteria['gtin'] ?? null,
            'ean' => $criteria['ean'] ?? null,
            'isbn' => $criteria['isbn'] ?? null,
            'page' => $page,
            'limit' => $size,
            'sort' => $criteria['sort'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $payload = $this->requestJson(
            "{$baseUrl}/search",
            $query,
            fn () => $this->authService->buildPartnerHeaders($config),
            $config
        );

        $rawItems = $payload['items'] ?? $payload['data']['items'] ?? $payload['results'] ?? [];
        $dtos = [];
        foreach (is_array($rawItems) ? $rawItems : [] as $row) {
            if (is_array($row)) {
                $dto = $this->mapPartnerItemToDto($row, $config);
                if ($dto->productId !== '') {
                    $dtos[] = $dto;
                }
            }
        }

        $total = (int) ($payload['total'] ?? $payload['data']['total'] ?? count($dtos));
        $hasMore = (bool) ($payload['has_more'] ?? ((($page - 1) * $size + count($dtos)) < $total));

        return new WalmartSearchResultDTO(
            items: $dtos,
            total: $total,
            page: $page,
            size: $size,
            hasMore: $hasMore,
            provider: $this->getName()
        );
    }

    public function getProductDetail(string $identifier, string $identifierType = 'item_id'): WalmartProductDTO
    {
        $config = $this->authService->getConfiguration();
        $baseUrl = $this->resolveValidatedBaseUrl($config);

        $query = in_array($identifierType, ['upc', 'gtin', 'ean', 'isbn'], true)
            ? [$identifierType => $identifier]
            : [];

        $endpoint = empty($query)
            ? "{$baseUrl}/products/" . urlencode($identifier)
            : "{$baseUrl}/products";

        $payload = $this->requestJson(
            $endpoint,
            $query,
            fn () => $this->authService->buildPartnerHeaders($config),
            $config
        );

        $row = $payload['product'] ?? $payload['data'] ?? $payload;
        if (!is_array($row) || empty($row['product_id'] ?? $row['item_id'] ?? $row['itemId'] ?? $row['id'] ?? null)) {
            throw new WalmartApiException("Authorized Partner API did not return product details for {$identifier}", 404, $this->getName());
        }

        return $this->mapPartnerItemToDto($row, $config);
    }

    protected function mapPartnerItemToDto(array $row, array $config): WalmartProductDTO
    {
        $id = (string) ($row['product_id'] ?? $row['item_id'] ?? $row['itemId'] ?? $row['id'] ?? '');
        $title = WalmartHelper::sanitizeText((string) ($row['title'] ?? $row['name'] ?? ''), 500);
        $rawDesc = (string) ($row['description'] ?? '');
        $description = WalmartHelper::sanitizeHtml($rawDesc);

        $gallery = [];
        $pushImg = function (?string $u) use (&$gallery): void {
            $c = trim((string) $u);
            if ($c !== '' && str_starts_with($c, 'https://') && !in_array($c, $gallery, true)) {
                $gallery[] = $c;
            }
        };
        $pushImg($row['main_image'] ?? $row['image'] ?? null);
        foreach (is_array($row['gallery_images'] ?? $row['images'] ?? null) ? ($row['gallery_images'] ?? $row['images']) : [] as $img) {
            $pushImg(is_string($img) ? $img : ($img['url'] ?? null));
        }

        $price = WalmartHelper::parsePositiveFloat($row['price'] ?? null);
        $stock = isset($row['stock']) && is_numeric($row['stock']) ? max(0, (int) $row['stock']) : null;
        $availability = array_key_exists('availability', $row) && $row['availability'] !== null
            ? (bool) $row['availability']
            : (array_key_exists('available', $row) && $row['available'] !== null ? (bool) $row['available'] : null);

        $variants = [];
        foreach (is_array($row['variants'] ?? null) ? $row['variants'] : [] as $v) {
            if (!is_array($v)) {
                continue;
            }
            $attrs = is_array($v['attributes'] ?? null) ? $v['attributes'] : array_filter([
                'Color' => $v['color'] ?? null,
                'Size' => $v['size'] ?? null,
                'Style' => $v['style'] ?? null,
            ], fn ($val) => $val !== null && $val !== '');

            $variants[] = new WalmartVariantDTO(
                variantId: isset($v['variant_id']) || isset($v['id']) ? (string) ($v['variant_id'] ?? $v['id']) : null,
                sku: !empty($v['sku']) ? (string) $v['sku'] : null,
                title: WalmartHelper::sanitizeText((string) ($v['title'] ?? $v['name'] ?? 'Option'), 120),
                color: $v['color'] ?? $attrs['Color'] ?? null,
                size: $v['size'] ?? $attrs['Size'] ?? null,
                style: $v['style'] ?? $attrs['Style'] ?? null,
                price: WalmartHelper::parsePositiveFloat($v['price'] ?? null),
                currency: (string) ($v['currency'] ?? $row['currency'] ?? $config['currency'] ?? 'USD'),
                availability: isset($v['availability']) ? (bool) $v['availability'] : null,
                stock: isset($v['stock']) && is_numeric($v['stock']) ? max(0, (int) $v['stock']) : null,
                image: !empty($v['image']) ? (string) $v['image'] : null,
                attributes: $attrs
            );
        }

        $warnings = [];
        if ($price === null) {
            $warnings[] = 'Price unavailable from partner provider.';
        }
        if ($availability === null && $stock === null) {
            $warnings[] = 'Stock availability unavailable from partner provider.';
        }

        return new WalmartProductDTO(
            productId: $id,
            title: $title !== '' ? $title : "Walmart Item {$id}",
            brand: !empty($row['brand']) ? WalmartHelper::sanitizeText((string) $row['brand'], 150) : null,
            description: $description !== '' ? $description : null,
            shortDescription: $description !== '' ? WalmartHelper::sanitizeText($description, 250) : null,
            mainImage: $gallery[0] ?? null,
            galleryImages: $gallery,
            productUrl: !empty($row['product_url'] ?? $row['url'] ?? null) ? (string) ($row['product_url'] ?? $row['url']) : "https://www.walmart.com/ip/{$id}",
            price: $price,
            msrp: WalmartHelper::parsePositiveFloat($row['msrp'] ?? null),
            currency: (string) ($row['currency'] ?? $config['currency'] ?? 'USD'),
            availability: $availability,
            stock: $stock,
            availabilityText: !empty($row['availability_text']) ? (string) $row['availability_text'] : null,
            sku: !empty($row['sku']) ? (string) $row['sku'] : "WMT-{$id}",
            upc: !empty($row['upc']) ? (string) $row['upc'] : null,
            gtin: !empty($row['gtin']) ? (string) $row['gtin'] : null,
            ean: !empty($row['ean']) ? (string) $row['ean'] : null,
            isbn: !empty($row['isbn']) ? (string) $row['isbn'] : null,
            variants: $variants,
            specifications: is_array($row['specifications'] ?? null) ? $row['specifications'] : [],
            rating: isset($row['rating']) && is_numeric($row['rating']) ? (float) $row['rating'] : null,
            reviewCount: isset($row['review_count']) && is_numeric($row['review_count']) ? (int) $row['review_count'] : null,
            dataSource: $this->getName(),
            warnings: $warnings
        );
    }
}
