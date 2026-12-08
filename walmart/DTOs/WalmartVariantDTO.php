<?php

namespace Walmart\DTOs;

class WalmartVariantDTO
{
    public function __construct(
        public ?string $variantId = null,
        public ?string $sku = null,
        public string $title = 'Default',
        public ?string $color = null,
        public ?string $size = null,
        public ?string $style = null,
        public ?float $price = null,
        public string $currency = 'USD',
        public ?bool $availability = null,
        public ?int $stock = null,
        public ?string $image = null,
        public array $attributes = []
    ) {
    }

    public function toArray(): array
    {
        return [
            'variant_id' => $this->variantId,
            'sku' => $this->sku,
            'title' => $this->title,
            'color' => $this->color,
            'size' => $this->size,
            'style' => $this->style,
            'price' => $this->price,
            'currency' => $this->currency,
            'availability' => $this->availability,
            'stock' => $this->stock,
            'image' => $this->image,
            'attributes' => $this->attributes,
        ];
    }
}
