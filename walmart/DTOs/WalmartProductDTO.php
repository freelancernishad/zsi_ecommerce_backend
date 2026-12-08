<?php

namespace Walmart\DTOs;

class WalmartProductDTO
{
    /**
     * @param string[] $galleryImages
     * @param WalmartVariantDTO[] $variants
     * @param array<int|string, mixed> $specifications
     * @param string[] $warnings
     * @param array<string, mixed> $rawMetadata
     */
    public function __construct(
        public string $productId,
        public string $title,
        public ?string $brand = null,
        public ?string $description = null,
        public ?string $shortDescription = null,
        public ?string $mainImage = null,
        public array $galleryImages = [],
        public ?string $productUrl = null,
        public ?float $price = null,
        public ?float $msrp = null,
        public string $currency = 'USD',
        public ?bool $availability = null,
        public ?int $stock = null,
        public ?string $availabilityText = null,
        public ?string $sku = null,
        public ?string $upc = null,
        public ?string $gtin = null,
        public ?string $ean = null,
        public ?string $isbn = null,
        public array $variants = [],
        public array $specifications = [],
        public ?float $rating = null,
        public ?int $reviewCount = null,
        public string $dataSource = 'walmart',
        public ?string $retrievedAt = null,
        public array $warnings = [],
        public array $rawMetadata = []
    ) {
        $this->retrievedAt = $retrievedAt ?: now()->toIso8601String();
    }

    public function toArray(): array
    {
        return [
            'product_id' => $this->productId,
            'title' => $this->title,
            'brand' => $this->brand,
            'description' => $this->description,
            'short_description' => $this->shortDescription,
            'main_image' => $this->mainImage,
            'gallery_images' => array_values($this->galleryImages),
            'product_url' => $this->productUrl,
            'price' => $this->price,
            'msrp' => $this->msrp,
            'currency' => $this->currency,
            'availability' => $this->availability,
            'stock' => $this->stock,
            'availability_text' => $this->availabilityText,
            'sku' => $this->sku,
            'upc' => $this->upc,
            'gtin' => $this->gtin,
            'ean' => $this->ean,
            'isbn' => $this->isbn,
            'variants' => array_map(fn (WalmartVariantDTO $v) => $v->toArray(), $this->variants),
            'specifications' => $this->specifications,
            'rating' => $this->rating,
            'review_count' => $this->reviewCount,
            'data_source' => $this->dataSource,
            'retrieved_at' => $this->retrievedAt,
            'warnings' => array_values(array_unique($this->warnings)),
            'raw_metadata' => $this->rawMetadata,
        ];
    }
}
