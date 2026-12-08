<?php

namespace Walmart\Interfaces;

use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartSearchResultDTO;

interface WalmartProviderInterface
{
    /**
     * Canonical provider key (e.g. 'walmart_io', 'walmart_marketplace', 'authorized_partner').
     */
    public function getName(): string;

    /**
     * Whether extracting an item identifier from a Walmart product URL is supported.
     */
    public function supportsUrlParsing(): bool;

    /**
     * Whether local downloading/re-hosting of product images is permitted by provider terms.
     */
    public function allowsImageStorage(): bool;

    /**
     * Whether referencing/hotlinking the provider's image URLs is permitted.
     */
    public function allowsImageHotlinking(): bool;

    /**
     * Verify live connectivity and credentials against the configured provider.
     *
     * @return array{connected: bool, message: string, provider: string, latency_ms: ?int, details: array}
     */
    public function testConnection(): array;

    /**
     * Search Walmart products by keyword or standard identifiers (UPC/GTIN/EAN/ISBN/Item ID).
     *
     * @param array{
     *   query?: ?string,
     *   upc?: ?string,
     *   gtin?: ?string,
     *   ean?: ?string,
     *   isbn?: ?string,
     *   item_id?: ?string,
     *   page?: int,
     *   size?: int,
     *   sort?: ?string
     * } $criteria
     */
    public function search(array $criteria): WalmartSearchResultDTO;

    /**
     * Fetch full product details for a single item identifier.
     */
    public function getProductDetail(string $identifier, string $identifierType = 'item_id'): WalmartProductDTO;
}
