<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

class AmazonCatalogAuditService
{
    public function __construct(
        protected AmazonVariantTitleResolver $titleResolver
    ) {}

    /**
     * Return all Amazon-sourced products (flag, ASIN, AMZ- SKU, amazon_url, or import_source).
     */
    public function getAmazonProducts(): Collection
    {
        return Product::with(['variants', 'images'])
            ->where(function ($q) {
                $q->where('is_amazon_product', true)
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('amazon_asin')->where('amazon_asin', '!=', '');
                    })
                    ->orWhere('sku', 'like', 'AMZ-%')
                    ->orWhere('import_source', 'like', '%amazon%')
                    ->orWhere(function ($q3) {
                        $q3->whereNotNull('amazon_url')->where('amazon_url', '!=', '');
                    });
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * Validate a single Amazon product post-sync and return structured warnings/issues.
     */
    public function validateProduct(Product $product): array
    {
        $product->loadMissing(['variants', 'images']);
        $issues = [];

        // 1. Missing Amazon tag / source marker
        $hasAmazonTag = (bool) $product->is_amazon_product
            && stripos((string) ($product->import_source ?? ''), 'amazon') !== false;
        if (!$hasAmazonTag) {
            $issues[] = [
                'code' => 'missing_amazon_tag',
                'severity' => 'warning',
                'message' => sprintf(
                    'Product #%d is missing Amazon source marker (is_amazon_product=%s, import_source=%s).',
                    $product->id,
                    $product->is_amazon_product ? '1' : '0',
                    $product->import_source ?? 'null'
                ),
            ];
        }

        // 2. Negative margin check
        $cost = (float) ($product->cost_per_item ?? 0);
        $price = (float) ($product->price ?? 0);
        if ($cost > 0 && $price > 0 && $price < $cost) {
            $issues[] = [
                'code' => 'negative_margin',
                'severity' => 'warning',
                'message' => sprintf(
                    'Negative margin: price $%.2f is below cost $%.2f (diff -$%.2f, markup %s:%s).',
                    $price,
                    $cost,
                    $cost - $price,
                    $product->sync_markup_type ?? 'none',
                    $product->sync_markup_value ?? 'null'
                ),
            ];
        }

        $specsColor = $this->extractDescriptionSpecsColor((string) ($product->description ?? ''));
        $parentTitle = trim((string) ($product->name ?? ''));
        $parentModelCodes = $this->extractModelCodes($parentTitle);

        $variantIssues = [];
        foreach ($product->variants as $variant) {
            $vIssues = [];
            $vTitle = trim((string) ($variant->title ?? ''));
            $optVals = $this->titleResolver->extractVariantOptionValues($variant);
            $img = trim((string) ($variant->image ?? ''));

            if ($vTitle === '') {
                $vIssues[] = 'missing_title';
            } elseif (count($product->variants) > 1 && strcasecmp($vTitle, $parentTitle) === 0) {
                $vIssues[] = 'equals_parent_title';
            }

            $effectiveTitle = $vTitle !== '' ? $vTitle : $parentTitle;
            foreach ($optVals as $ov) {
                if (mb_strlen($ov) >= 2 && stripos($effectiveTitle, $ov) === false) {
                    $vIssues[] = 'title_missing_option:' . $ov;
                    break;
                }
            }

            if ($img === '') {
                $vIssues[] = 'blank_image';
            }

            // Specs-color mismatch check
            $vColor = $this->extractPrimaryColor($variant, $optVals);
            if ($specsColor !== null && $vColor !== null && stripos($vColor, $specsColor) === false && stripos($specsColor, $vColor) === false) {
                $vIssues[] = "specs_color_mismatch:{$specsColor}!={$vColor}";
            }

            // Model-code mismatch check (e.g. MDREX15LP parent vs IER-EX15C variant)
            if ($vTitle !== '' && !empty($parentModelCodes)) {
                $vModelCodes = $this->extractModelCodes($vTitle);
                if (!empty($vModelCodes) && empty(array_intersect($parentModelCodes, $vModelCodes))) {
                    $vIssues[] = 'possible_different_model:' . implode(',', $vModelCodes);
                }
            }

            // Cross-dimension anomaly: single-connector-only color variant in a multi-connector family
            if ($this->isSingleConnectorOutlier($product, $variant)) {
                $vIssues[] = 'possible_different_model_connector_outlier';
            }

            if (!empty($vIssues)) {
                $variantIssues[] = [
                    'variant_id' => $variant->id,
                    'asin' => $variant->amazon_asin,
                    'sku' => $variant->sku,
                    'label' => $variant->combination_label,
                    'issues' => $vIssues,
                ];
            }
        }

        if (!empty($variantIssues)) {
            $issues[] = [
                'code' => 'variant_validation_issues',
                'severity' => 'warning',
                'count' => count($variantIssues),
                'variants' => $variantIssues,
            ];
        }

        return [
            'product_id' => $product->id,
            'asin' => $product->amazon_asin,
            'valid' => empty($issues),
            'specs_color' => $specsColor,
            'issues' => $issues,
        ];
    }

    /**
     * Run a full read-only audit across all Amazon products and variants.
     */
    public function auditAll(): array
    {
        $products = $this->getAmazonProducts();

        $summary = [
            'total_products' => $products->count(),
            'total_variants' => 0,
            'variants_with_no_title' => 0,
            'variants_title_equals_parent' => 0,
            'variants_title_missing_option' => 0,
            'variants_with_blank_image' => 0,
            'products_missing_amazon_tag' => 0,
            'products_negative_margin' => 0,
            'variants_specs_color_mismatch' => 0,
            'model_mismatch_flags' => 0,
        ];

        $rows = [];
        $modelMismatchItems = [];

        foreach ($products as $p) {
            $hasAmazonTag = (bool) $p->is_amazon_product
                && stripos((string) ($p->import_source ?? ''), 'amazon') !== false;
            if (!$hasAmazonTag) {
                $summary['products_missing_amazon_tag']++;
            }

            $cost = (float) ($p->cost_per_item ?? 0);
            $pPrice = (float) ($p->price ?? 0);
            if ($cost > 0 && $pPrice > 0 && $pPrice < $cost) {
                $summary['products_negative_margin']++;
            }

            $specsColor = $this->extractDescriptionSpecsColor((string) ($p->description ?? ''));
            $parentTitle = trim((string) ($p->name ?? ''));
            $parentModelCodes = $this->extractModelCodes($parentTitle);

            foreach ($p->variants as $v) {
                $summary['total_variants']++;
                $vTitle = trim((string) ($v->title ?? ''));
                $optVals = $this->titleResolver->extractVariantOptionValues($v);
                $img = trim((string) ($v->image ?? ''));

                if ($vTitle === '') {
                    $summary['variants_with_no_title']++;
                }
                if ($vTitle !== '' && strcasecmp($vTitle, $parentTitle) === 0) {
                    $summary['variants_title_equals_parent']++;
                }

                $effectiveTitle = $vTitle !== '' ? $vTitle : $parentTitle;
                $missingOpt = false;
                foreach ($optVals as $ov) {
                    if (mb_strlen($ov) >= 2 && stripos($effectiveTitle, $ov) === false) {
                        $missingOpt = true;
                        break;
                    }
                }
                if ($missingOpt) {
                    $summary['variants_title_missing_option']++;
                }

                if ($img === '') {
                    $summary['variants_with_blank_image']++;
                }

                $vColor = $this->extractPrimaryColor($v, $optVals);
                if ($specsColor !== null && $vColor !== null && stripos($vColor, $specsColor) === false && stripos($specsColor, $vColor) === false) {
                    $summary['variants_specs_color_mismatch']++;
                }

                $isModelMismatch = false;
                if ($vTitle !== '' && !empty($parentModelCodes)) {
                    $vModelCodes = $this->extractModelCodes($vTitle);
                    if (!empty($vModelCodes) && empty(array_intersect($parentModelCodes, $vModelCodes))) {
                        $isModelMismatch = true;
                    }
                }
                if ($this->isSingleConnectorOutlier($p, $v)) {
                    $isModelMismatch = true;
                }
                if ($isModelMismatch) {
                    $summary['model_mismatch_flags']++;
                    $modelMismatchItems[] = [
                        'product_id' => $p->id,
                        'product_name' => $parentTitle,
                        'variant_id' => $v->id,
                        'variant_asin' => $v->amazon_asin,
                        'variant_label' => $v->combination_label,
                        'variant_title' => $vTitle ?: null,
                        'reason' => 'Different model code or forced connector-only outlier in multi-connector family',
                    ];
                }

                $rows[] = [
                    'product_id' => $p->id,
                    'product_name' => $parentTitle,
                    'product_sku' => $p->sku,
                    'is_amazon_product' => (bool) $p->is_amazon_product,
                    'import_source' => $p->import_source,
                    'product_price' => $pPrice,
                    'cost_per_item' => $cost,
                    'variant_id' => $v->id,
                    'variant_asin' => $v->amazon_asin,
                    'variant_sku' => $v->sku,
                    'variant_title' => $vTitle !== '' ? $vTitle : null,
                    'option_values' => $optVals,
                    'image' => $img !== '' ? $img : null,
                    'price' => (float) $v->price,
                    'stock' => (int) ($v->available_quantity ?: $v->stock),
                    'specs_color' => $specsColor,
                    'last_sync' => $p->amazon_synced_at ? (string) $p->amazon_synced_at : null,
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => $summary,
            'model_mismatch_items' => $modelMismatchItems,
            'rows' => $rows,
        ];
    }

    /**
     * Extract the Color value from an embedded Specifications HTML table in description (if present).
     */
    public function extractDescriptionSpecsColor(string $description): ?string
    {
        if ($description === '') {
            return null;
        }
        if (preg_match('/<t[hd][^>]*>\s*Colou?r\s*<\/t[hd]>\s*<td[^>]*>(.*?)<\/td>/is', $description, $m)) {
            $val = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $val !== '' ? $val : null;
        }
        return null;
    }

    protected function extractPrimaryColor(ProductVariant $variant, array $optVals): ?string
    {
        $c = trim((string) ($variant->color ?? ''));
        if ($c !== '' && !str_contains($c, '/')) {
            return $c;
        }
        return $optVals[0] ?? null;
    }

    protected function extractModelCodes(string $title): array
    {
        preg_match_all('/\b[A-Z]{2,}[-]?(?:[A-Z0-9]*\d[A-Z0-9]*)\b/', strtoupper($title), $m);
        $ignore = ['USB-C', 'USB2', 'USB3', 'IPX4', 'IPX5', 'IPX7', 'IP67', 'IP68', 'BT5', '5G', '4K', '3D', '2K'];
        return array_values(array_unique(array_diff($m[0] ?? [], $ignore)));
    }

    /**
     * Detect if a variant's primary option (e.g. "Pink") ONLY exists under a single secondary connector
     * (e.g. "USB-C, Mic") while the parent product's default variant uses a different connector (e.g. "3.5mm Aux").
     */
    protected function isSingleConnectorOutlier(Product $product, ProductVariant $variant): bool
    {
        $label = trim((string) ($variant->combination_label ?? ''));
        if (!str_contains($label, '/')) {
            return false;
        }
        $parts = array_map('trim', explode('/', $label, 2));
        if (count($parts) < 2) {
            return false;
        }
        [$primary, $secondary] = $parts;
        if (!preg_match('/usb-?c|type-?c|lightning/i', $secondary)) {
            return false;
        }

        // Check if parent product title or default variant uses 3.5mm Aux
        $parentIs35mm = (bool) preg_match('/3\.5\s*mm|aux|MDREX15LP/i', (string) $product->name);
        if (!$parentIs35mm) {
            foreach ($product->variants as $v) {
                if (strcasecmp((string) $v->sku, (string) $product->sku) === 0 && preg_match('/3\.5\s*mm|aux/i', (string) $v->combination_label)) {
                    $parentIs35mm = true;
                    break;
                }
            }
        }
        if (!$parentIs35mm) {
            return false;
        }

        // Check if this primary color ONLY has USB-C/Lightning variants (no 3.5mm variant)
        $samePrimary = $product->variants->filter(function ($v) use ($primary) {
            $vp = array_map('trim', explode('/', (string) $v->combination_label, 2));
            return isset($vp[0]) && strcasecmp($vp[0], $primary) === 0;
        });

        if ($samePrimary->count() === 1) {
            return true;
        }
        return false;
    }
}
