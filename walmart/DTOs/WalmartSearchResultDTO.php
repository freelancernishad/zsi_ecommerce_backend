<?php

namespace Walmart\DTOs;

class WalmartSearchResultDTO
{
    /**
     * @param WalmartProductDTO[] $items
     * @param string[] $warnings
     */
    public function __construct(
        public array $items = [],
        public int $total = 0,
        public int $page = 1,
        public int $size = 20,
        public bool $hasMore = false,
        public string $provider = 'walmart_io',
        public ?string $retrievedAt = null,
        public array $warnings = []
    ) {
        $this->retrievedAt = $retrievedAt ?: now()->toIso8601String();
    }

    public function toArray(): array
    {
        return [
            'items' => array_map(fn (WalmartProductDTO $item) => $item->toArray(), $this->items),
            'total' => $this->total,
            'page' => $this->page,
            'size' => $this->size,
            'has_more' => $this->hasMore,
            'provider' => $this->provider,
            'retrieved_at' => $this->retrievedAt,
            'warnings' => array_values(array_unique($this->warnings)),
        ];
    }
}
