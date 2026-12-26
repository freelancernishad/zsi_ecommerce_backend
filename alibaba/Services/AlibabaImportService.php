<?php

namespace Alibaba\Services;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Support\SyncPriceRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AlibabaImportService
{
    public function __construct(
        protected AlibabaService $alibabaService,
        protected AlibabaAuthService $authService
    ) {
    }

    /**
     * Import or update a single Alibaba product into the local catalog.
     */
    public function importProduct(
        string $productIdOrUrl,
        ?float $profitMarginPercent = null,
        ?int $categoryId = null,
        ?int $defaultStock = null,
        ?string $status = null,
        string $markupType = 'percentage'
    ): Product {
        $cfg = $this->authService->getConfiguration();
        $resolvedMarkupType = in_array($markupType, ['percentage', 'fixed'], true) ? $markupType : 'percentage';
        $stockFallback = $defaultStock ?? $cfg['default_stock'];
        $productStatus = in_array($status, ['published', 'draft'], true) ? $status : 'published';

        $detail = $this->alibabaService->getProductDetail($productIdOrUrl);
        $alibabaId = (string) $detail['product_id'];

        // Without a chosen margin (nothing or 0), importing again keeps the markup of the product.
        $saved = (float) $profitMarginPercent === 0.0 ? Product::where('alibaba_product_id', $alibabaId)->first() : null;
        if ($saved) {
            SyncPriceRule::start($saved);
        }
        if ($saved && $saved->sync_markup_value !== null) {
            $margin = (float) $saved->sync_markup_value;
            $resolvedMarkupType = $saved->sync_markup_type === 'fixed' ? 'fixed' : 'percentage';
        } else {
            $margin = $profitMarginPercent ?? $cfg['default_profit_margin'];
            $margin = is_numeric($margin) ? max(0.0, (float) $margin) : 0.0;
        }

        return DB::transaction(function () use ($detail, $alibabaId, $margin, $resolvedMarkupType, $categoryId, $stockFallback, $productStatus) {
            $basePrice = (float) ($detail['price'] ?? 0);
            $sellingPrice = $this->applyMargin($basePrice, $margin, $resolvedMarkupType);
            $stockQty = max(0, (int) ($detail['stock'] ?? $stockFallback));

            $product = Product::where('alibaba_product_id', $alibabaId)->first();
            $isNew = !$product;
            // Importing again never publishes a product that an admin took offline.
            if (!$isNew && $product->status) $productStatus = $product->status;
            if ($isNew) \App\Services\ProductDuplicateGuard::assertNotDuplicate((string) ($detail['title'] ?? ''), 'alibaba_product_id', $alibabaId);
            if (\App\Services\ProductDuplicateGuard::isPlaceholderName($detail['title'] ?? '') || $sellingPrice <= 0) $productStatus = 'draft';

            if ($isNew) {
                $product = new Product();
                $product->slug = $this->generateUniqueSlug($detail['title'] ?? 'alibaba-product-' . $alibabaId);
                $product->sku = 'ALB-' . $alibabaId;
            }

            $description = \App\Services\ProductDescriptionFallback::ensure((string) ($detail['title'] ?? ''),
                (strlen(trim(strip_tags((string) ($detail['description'] ?? '')))) >= 30 || $isNew) ? ($detail['description'] ?? '') : $product->description);
            $cleanDescText = preg_replace('/<(style|script)\b[^>]*>.*?<\/\1>/is', ' ', $description) ?? $description;
            $cleanDescText = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($cleanDescText), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            $product->fill([
                'name' => Str::limit((string) ($detail['title'] ?? 'Alibaba Product #' . $alibabaId), 240),
                'description' => $description,
                'short_description' => Str::limit($cleanDescText, 250),
                'cost_per_item' => $basePrice,
                'supplier_shipping_cost' => round((float) ($detail['shipping_fee'] ?? 0), 2),
                'sync_markup_type' => $resolvedMarkupType,
                'sync_markup_value' => round((float) $margin, 2),
                'price' => $sellingPrice,
                'original_price' => $sellingPrice,
                'stock_quantity' => $stockQty,
                'status' => $productStatus,
                'category_id' => $categoryId ?? $product->category_id,
                'import_source' => 'alibaba',
                'alibaba_product_id' => $alibabaId,
                'alibaba_url' => $detail['url'] ?? null,
                'is_alibaba_product' => true,
                'alibaba_synced_at' => now(),
                'alibaba_supplier_name' => $detail['supplier_name'] ?? 'Alibaba Supplier',
                'alibaba_moq' => $detail['moq'] ?? 1,
            ]);
            $product->save();
            \App\Support\SyncPriceRule::dropSaleAfterImport($product, 'alibaba', (string) $alibabaId);

            // Images
            $images = (array) ($detail['images'] ?? []);
            if (!empty($images)) {
                ProductImage::where('product_id', $product->id)->delete();
                foreach ($images as $idx => $imgUrl) {
                    ProductImage::create([
                        'product_id' => $product->id,
                        'image_path' => $imgUrl,
                        'is_primary' => $idx === 0,
                    ]);
                }
            }

            // Variants
            $variants = (array) ($detail['variants'] ?? []);
            if (!empty($variants)) {
                $rows = [];
                foreach ($variants as $vIdx => $variantData) {
                    $vSkuId = (string) ($variantData['sku_id'] ?? ('v-' . ($vIdx + 1)));
                    $vCost = (float) ($variantData['price'] ?? $basePrice);
                    $vPrice = $this->applyMargin($vCost, $margin, $resolvedMarkupType);
                    $vStock = max(0, (int) ($variantData['stock'] ?? $stockFallback));

                    $rows[] = [
                        'generated_sku' => empty($variantData['sku_id']),
                        'combination_label' => (string) ($variantData['title'] ?? 'Option ' . ($vIdx + 1)),
                        'price' => $vPrice,
                        'supplier_shipping_cost' => round((float) ($variantData['shipping_fee'] ?? $detail['shipping_fee'] ?? 0), 2),
                        'sku' => 'ALB-' . $alibabaId . '-' . $vSkuId,
                        'available_quantity' => $vStock,
                        'stock' => $vStock,
                        'image' => $variantData['image'] ?? ($images[0] ?? null),
                        'alibaba_sku_id' => $vSkuId,
                        'alibaba_variant_sku' => (string) ($variantData['sku_code'] ?? $vSkuId),
                    ];
                }
                \App\Services\ImportedVariantWriter::save($product, $rows, 'alibaba_sku_id');
            } elseif ($product->variants()->count() === 0) {
                ProductVariant::create([
                    'product_id' => $product->id,
                    'combination_label' => 'Default',
                    'sku' => $product->sku,
                    'price' => $sellingPrice,
                    'supplier_shipping_cost' => round((float) ($detail['shipping_fee'] ?? 0), 2),
                    'stock' => $stockQty,
                    'available_quantity' => $stockQty,
                ]);
            } elseif ($product->variants()->count() === 1) {
                // One option only: it must follow the product, or its old price and stock win below.
                $product->variants()->first()->update(['price' => $sellingPrice, 'stock' => $stockQty, 'available_quantity' => $stockQty]);
            }

            if (method_exists($product, 'syncLowestVariantPrice')) {
                $product->syncLowestVariantPrice();
            }

            return $product->fresh(['images', 'variants']);
        });
    }

    /**
     * Bulk import multiple Alibaba URLs or Product IDs.
     */
    public function bulkImportProducts(
        array $items,
        ?float $profitMarginPercent = null,
        ?int $categoryId = null,
        ?int $defaultStock = null,
        ?string $status = null,
        ?callable $onProgress = null,
        string $markupType = 'percentage'
    ): array {
        $results = [];
        $total = count($items);

        foreach ($items as $idx => $item) {
            $itemStr = trim((string) $item);
            $itemResult = [
                'product_id_or_url' => $itemStr,
                'status' => 'pending',
            ];

            try {
                $product = $this->importProduct($itemStr, $profitMarginPercent, $categoryId, $defaultStock, $status, $markupType);
                $itemResult['status'] = 'completed';
                $itemResult['product_id'] = $product->id;
                $itemResult['name'] = $product->name;
            } catch (Throwable $e) {
                $itemResult['status'] = 'failed';
                $itemResult['error'] = $e->getMessage();
            }

            $results[] = $itemResult;

            if (is_callable($onProgress)) {
                $onProgress($idx + 1, $total, $itemResult);
            }
        }

        return $results;
    }

    protected function applyMargin(float $basePrice, float $marginValue, string $markupType = 'percentage'): float
    {
        if ($basePrice <= 0) {
            return 0.0;
        }
        if ($markupType === 'fixed') {
            return round(max(0.01, $basePrice + $marginValue), 2);
        }
        return round(max(0.01, $basePrice * (1 + ($marginValue / 100))), 2);
    }

    protected function generateUniqueSlug(string $title): string
    {
        $base = Str::slug(Str::limit($title, 80, '')) ?: 'alibaba-product';
        $slug = $base;
        $counter = 1;
        while (Product::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $counter++;
        }
        return $slug;
    }
}
