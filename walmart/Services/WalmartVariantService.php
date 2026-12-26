<?php

namespace Walmart\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SyncPriceRule;
use App\Services\ProductVariantSyncService;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\Helpers\WalmartHelper;

class WalmartVariantService
{
    public function __construct(
        protected ProductVariantSyncService $variantSyncService
    ) {
    }

    /**
     * Synchronize product variants from Walmart DTO.
     * Never invents variants when the source does not provide them.
     *
     * @return array{variants_count: int, total_stock: int, variant_options: ?array}
     */
    public function syncProductVariants(
        Product $product,
        WalmartProductDTO $dto,
        float $parentRetailPrice,
        string $markupType,
        float $markupValue,
        int $defaultStock
    ): array {
        if (empty($dto->variants)) {
            $product->variant_options = null;
            $product->save();

            // Maintain a single Default variant row for storefront compatibility without inventing variant options
            $existingDefault = $product->variants()->whereNull('walmart_variant_id')->first();
            $payload = [
                'combination_label' => 'Default',
                'sku' => $product->sku,
                'price' => $parentRetailPrice,
                'stock' => $product->stock_quantity,
                'available_quantity' => $product->stock_quantity,
            ];

            if ($existingDefault) {
                $existingDefault->update($payload);
                SyncPriceRule::dropSaleAfterImport($product, 'walmart', (string) $dto->productId, $existingDefault, (float) $product->cost_per_item);
            } elseif ($product->variants()->count() === 0) {
                ProductVariant::create(array_merge(['product_id' => $product->id], $payload));
            }

            return [
                'variants_count' => $product->variants()->count(),
                'total_stock' => (int) $product->stock_quantity,
                'variant_options' => null,
            ];
        }

        $normalizedForOptions = [];
        $keptVariantIds = [];
        $totalStock = 0;

        foreach ($dto->variants as $index => $variantDto) {
            $vid = $variantDto->variantId ? trim($variantDto->variantId) : null;
            $sku = $variantDto->sku ?: ($vid ? "WMT-{$vid}" : ("WMT-{$dto->productId}-" . ($index + 1)));

            $attrs = $variantDto->attributes;
            if (empty($attrs)) {
                $attrs = array_filter([
                    'Color' => $variantDto->color,
                    'Size' => $variantDto->size,
                    'Style' => $variantDto->style,
                ], fn ($v) => $v !== null && trim((string) $v) !== '');
            }

            $label = trim($variantDto->title);
            if ($label === '' && !empty($attrs)) {
                $label = implode(' / ', array_values($attrs));
            }
            if ($label === '') {
                $label = 'Option ' . ($index + 1);
            }

            ['color' => $color, 'size' => $size] = $this->variantSyncService->extractColorAndSize($attrs, $label);
            $color = $color ?: $variantDto->color;
            $size = $size ?: $variantDto->size;

            $vRetailPrice = WalmartHelper::calculateRetailPrice($variantDto->price, $markupType, $markupValue);
            if ($vRetailPrice === null) {
                $vRetailPrice = $parentRetailPrice;
            }

            if ($variantDto->availability === false) {
                $vStock = 0;
            } elseif ($variantDto->stock !== null) {
                $vStock = max(0, $variantDto->stock);
            } elseif ($variantDto->availability === true) {
                $vStock = $defaultStock > 0 ? $defaultStock : 1;
            } else {
                $vStock = 0;
            }

            $payload = [
                'combination_label' => $label,
                'price' => $vRetailPrice,
                'sku' => $sku,
                'available_quantity' => $vStock,
                'stock' => $vStock,
                'color' => $color,
                'size' => $size,
                'image' => $variantDto->image,
                'walmart_variant_id' => $vid,
                'walmart_variant_sku' => $sku,
            ];

            $existing = null;
            if ($vid !== null) {
                $existing = $product->variants()->where('walmart_variant_id', $vid)->first();
            }
            if (!$existing && $sku !== '') {
                $existing = $product->variants()->where('sku', $sku)->first();
            }

            if ($existing) {
                $existing->update($payload);
                SyncPriceRule::dropSaleAfterImport($product, 'walmart', (string) $dto->productId, $existing, (float) $variantDto->price);
                $keptVariantIds[] = $existing->id;
            } else {
                $created = ProductVariant::create(array_merge(['product_id' => $product->id], $payload));
                $keptVariantIds[] = $created->id;
            }

            $normalizedForOptions[] = [
                'attributes' => $attrs,
                'combination_label' => $label,
            ];
            $totalStock += $vStock;
        }

        if (!empty($keptVariantIds)) {
            $product->variants()->whereNotIn('id', $keptVariantIds)->delete();
        }

        $variantOptions = $this->variantSyncService->buildVariantOptions($normalizedForOptions, $product->variant_options ?? []);
        $product->variant_options = $variantOptions;
        $product->stock_quantity = $totalStock;
        $product->save();

        return [
            'variants_count' => count($keptVariantIds),
            'total_stock' => $totalStock,
            'variant_options' => $variantOptions,
        ];
    }
}
