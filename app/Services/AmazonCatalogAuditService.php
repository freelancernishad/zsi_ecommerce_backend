<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

class AmazonCatalogAuditService
{
    public function __construct(
        protected AmazonVariantTitleResolver $titleResolver,
        protected ?AmazonContentSanitizer $sanitizer = null
    ) {
        $this->sanitizer = $sanitizer ?? new AmazonContentSanitizer();
    }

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

        // 2. Margin label accuracy check (negative margin itself is intentional when set by owner)
        $cost = (float) ($product->cost_per_item ?? 0);
        $price = (float) ($product->price ?? 0);
        $markupType = $product->sync_markup_type;
        $markupVal = $product->sync_markup_value !== null ? (float) $product->sync_markup_value : null;
        if ($cost > 0 && $price > 0 && $price < $cost) {
            $issues[] = [
                'code' => 'negative_margin',
                'severity' => 'info',
                'message' => sprintf(
                    'Intentional negative margin: price $%.2f is below cost $%.2f (actual diff -$%.2f).',
                    $price,
                    $cost,
                    $cost - $price
                ),
            ];
        }
        if ($cost > 0 && $price > 0 && $markupVal !== null && $markupVal < 0 && $price >= $cost) {
            $issues[] = [
                'code' => 'margin_label_false_negative',
                'severity' => 'warning',
                'message' => sprintf(
                    'False negative margin rule: markup=%s:%.2f but selling price $%.2f >= cost $%.2f.',
                    (string) $markupType,
                    $markupVal,
                    $price,
                    $cost
                ),
            ];
        }

        // 3. Description script/junk check
        $desc = (string) ($product->description ?? '');
        $junkFlags = $this->sanitizer->detectJunk($desc);
        if (!empty($junkFlags)) {
            $issues[] = [
                'code' => 'description_junk',
                'severity' => 'warning',
                'flags' => $junkFlags,
                'message' => 'Stored description contains junk: ' . implode(', ', $junkFlags),
            ];
        }

        $specsColor = $this->extractDescriptionSpecsColor($desc);
        $parentTitle = trim((string) ($product->name ?? ''));
        $siblingDims = $this->titleResolver->extractSiblingOptionsByDimension($product);

        $variantIssues = [];
        foreach ($product->variants as $variant) {
            $vIssues = [];
            $vTitle = trim((string) ($variant->title ?? ''));
            $optVals = $this->titleResolver->extractVariantOptionValues($variant);
            $img = trim((string) ($variant->image ?? ''));

            if ($vTitle === '') {
                $vIssues[] = 'missing_title';
            } elseif ($product->variants->count() > 1 && strcasecmp($vTitle, $parentTitle) === 0) {
                $vIssues[] = 'equals_parent_title';
            }

            $effectiveTitle = $vTitle !== '' ? $vTitle : $parentTitle;
            foreach ($optVals as $ov) {
                if (mb_strlen($ov) >= 2 && stripos($effectiveTitle, $ov) === false) {
                    $vIssues[] = 'title_missing_option:' . $ov;
                    break;
                }
            }

            if ($product->variants->count() > 1) {
                $titleCheck = $this->titleResolver->validateVariantTitle($effectiveTitle, $optVals, $siblingDims, $parentTitle);
                if (!$titleCheck['valid']) {
                    $vIssues[] = 'title_token_conflict:' . implode(',', array_slice($titleCheck['conflicts'], 0, 2));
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

            // Mixed-model detection
            $mixedReason = $this->detectMixedModelReason($product, $variant);
            if ($mixedReason !== null) {
                $vIssues[] = 'possible_different_model:' . $mixedReason;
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
            'variants_title_token_conflicts_raw' => 0,
            'variants_title_token_conflicts_resolved' => 0,
            'variants_with_blank_image' => 0,
            'products_missing_amazon_tag' => 0,
            'products_negative_margin_intentional' => 0,
            'products_margin_label_wrong_amount' => 0,
            'products_margin_label_false_negative' => 0,
            'variants_specs_color_mismatch' => 0,
            'variants_non_color_in_color_col' => 0,
            'products_desc_asin_stale_or_wrong' => 0,
            'products_desc_script_or_junk' => 0,
            'products_slash_option_values' => 0,
            'products_generic_selector_labels' => 0,
            'products_high_variant_timeout_risk' => 0,
            'variants_duplicated_title_option' => 0,
            'variants_stock_avail_neq_stock' => 0,
            'variants_low_stock_scarcity' => 0,
            'variants_suspicious_fallback_price' => 0,
            'products_description_wrong_product' => 0,
            'variants_color_needs_plain_extract' => 0,
            'soft_deleted_variants_restore_candidates' => 0,
            'duplicate_asin_clusters' => 0,
            'duplicate_asin_products' => 0,
            'model_mismatch_flags' => 0,
        ];

        $rows = [];
        $modelMismatchItems = [];
        $suspiciousPriceItems = [];
        $wrongDescriptionItems = [];
        $softDeletedRestoreItems = [];

        foreach ($products as $p) {
            $hasAmazonTag = (bool) $p->is_amazon_product
                && stripos((string) ($p->import_source ?? ''), 'amazon') !== false;
            if (!$hasAmazonTag) {
                $summary['products_missing_amazon_tag']++;
            }

            $cost = (float) ($p->cost_per_item ?? 0);
            $pPrice = (float) ($p->price ?? 0);
            $mType = $p->sync_markup_type;
            $mVal = $p->sync_markup_value !== null ? (float) $p->sync_markup_value : null;
            if ($cost > 0 && $pPrice > 0 && $pPrice < $cost) {
                $summary['products_negative_margin_intentional']++;
            }
            if ($cost > 0 && $pPrice > 0 && $mVal !== null) {
                $actualDiff = round($pPrice - $cost, 2);
                if ($mType === 'fixed' && abs($actualDiff - $mVal) > 0.02) {
                    $summary['products_margin_label_wrong_amount']++;
                } elseif ($mType === 'percentage' && abs($actualDiff - round(($cost * $mVal) / 100, 2)) > 0.05) {
                    $summary['products_margin_label_wrong_amount']++;
                }
                if ($mVal < 0 && $pPrice >= $cost) {
                    $summary['products_margin_label_false_negative']++;
                }
            }

            $desc = (string) ($p->description ?? '');
            $junkFlags = $this->sanitizer->detectJunk($desc);
            if (!empty($junkFlags)) {
                $summary['products_desc_script_or_junk']++;
            }

            if (preg_match('/<t[hd][^>]*>\s*ASIN\s*<\/t[hd]>\s*<td[^>]*>(.*?)<\/td>/is', $desc, $am)) {
                $descAsin = strtoupper(trim(strip_tags($am[1])));
                $vAsins = $p->variants->pluck('amazon_asin')->filter()->map(fn($a) => strtoupper(trim((string) $a)))->unique()->all();
                if ($p->variants->count() > 1 || ($descAsin !== '' && strtoupper(trim((string) $p->amazon_asin)) !== $descAsin && !in_array($descAsin, $vAsins, true))) {
                    $summary['products_desc_asin_stale_or_wrong']++;
                }
            }

            $rawOpts = is_array($p->variant_options) ? $p->variant_options : json_decode((string) $p->variant_options, true);
            $hasSlashOpt = false;
            $hasGenericLabel = false;
            if (is_array($rawOpts)) {
                foreach ($rawOpts as $o) {
                    $oName = trim((string) ($o['name'] ?? ''));
                    if (preg_match('/^(?:option\s*\d+|\d+)$/i', $oName)) {
                        $hasGenericLabel = true;
                    }
                    foreach (($o['values'] ?? []) as $val) {
                        if (str_contains((string) $val, '/')) {
                            $hasSlashOpt = true;
                        }
                    }
                }
            }
            if ($hasSlashOpt) {
                $summary['products_slash_option_values']++;
            }
            if ($hasGenericLabel) {
                $summary['products_generic_selector_labels']++;
            }
            if ($p->variants->count() >= 20) {
                $summary['products_high_variant_timeout_risk']++;
            }

            $specsColor = $this->extractDescriptionSpecsColor($desc);
            $parentTitle = trim((string) ($p->name ?? ''));
            $siblingDims = $this->titleResolver->extractSiblingOptionsByDimension($p);

            // Detect wrong-product description (e.g. "Pampers Gift Set" with "Pampers Splashers Swim Diapers" description)
            $wrongDescReason = $this->detectWrongProductDescription($parentTitle, $desc);
            if ($wrongDescReason !== null) {
                $summary['products_description_wrong_product']++;
                $wrongDescriptionItems[] = [
                    'product_id' => $p->id,
                    'product_name' => $parentTitle,
                    'reason' => $wrongDescReason,
                ];
            }

            // Detect suspicious identical fallback prices across multi-variant products (e.g. OOS variant inheriting parent price, or >=40% of sizes stuck on base price)
            $suspiciousPriceVariantIds = $this->detectSuspiciousFallbackPrices($p);
            foreach ($suspiciousPriceVariantIds as $svInfo) {
                $summary['variants_suspicious_fallback_price']++;
                $suspiciousPriceItems[] = $svInfo;
            }

            // Collect soft-deleted variants as dry-run restore candidates (e.g. Sony WF-C510 Blue)
            $trashedVariants = ProductVariant::onlyTrashed()->where('product_id', $p->id)->get();
            foreach ($trashedVariants as $tv) {
                $summary['soft_deleted_variants_restore_candidates']++;
                $softDeletedRestoreItems[] = [
                    'product_id' => $p->id,
                    'product_name' => $parentTitle,
                    'variant_id' => $tv->id,
                    'variant_asin' => $tv->amazon_asin,
                    'variant_label' => $tv->combination_label,
                    'deleted_at' => (string) $tv->deleted_at,
                ];
            }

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

                $resolvedTitleInfo = $this->titleResolver->resolve($vTitle ?: null, $parentTitle, $optVals, $siblingDims);
                if ($p->variants->count() > 1) {
                    $rawCheck = $this->titleResolver->validateVariantTitle($effectiveTitle, $optVals, $siblingDims, $parentTitle);
                    if (!$rawCheck['valid']) {
                        $summary['variants_title_token_conflicts_raw']++;
                    }
                    $resolvedCheck = $this->titleResolver->validateVariantTitle($resolvedTitleInfo['title'], $optVals, $siblingDims, $parentTitle);
                    if (!$resolvedCheck['valid']) {
                        $summary['variants_title_token_conflicts_resolved']++;
                        foreach ($resolvedCheck['conflicts'] as $cf) {
                            if (str_starts_with($cf, 'duplicated_option_token:')) {
                                $summary['variants_duplicated_title_option']++;
                                break;
                            }
                        }
                    }
                }

                if ($img === '') {
                    $summary['variants_with_blank_image']++;
                }

                $avail = (int) ($v->available_quantity ?? 0);
                $stk = (int) ($v->stock ?? 0);
                if ($avail !== $stk) {
                    $summary['variants_stock_avail_neq_stock']++;
                }
                if ($avail > 0 && $avail <= 5) {
                    $summary['variants_low_stock_scarcity']++;
                }

                $rawColorCol = trim((string) ($v->color ?? ''));
                if ($rawColorCol !== '' && !$this->sanitizer->isGenuineColorValue($rawColorCol)) {
                    $summary['variants_non_color_in_color_col']++;
                } elseif ($rawColorCol !== '') {
                    $plainColor = $this->sanitizer->extractPlainColor($rawColorCol);
                    if ($plainColor !== null && strcasecmp($plainColor, $rawColorCol) !== 0) {
                        $summary['variants_color_needs_plain_extract']++;
                    }
                }

                $vColor = $this->extractPrimaryColor($v, $optVals);
                if ($specsColor !== null && $vColor !== null && stripos($vColor, $specsColor) === false && stripos($specsColor, $vColor) === false) {
                    $summary['variants_specs_color_mismatch']++;
                }

                $mixedReason = $this->detectMixedModelReason($p, $v);
                if ($mixedReason !== null) {
                    $summary['model_mismatch_flags']++;
                    $modelMismatchItems[] = [
                        'product_id' => $p->id,
                        'product_name' => $parentTitle,
                        'variant_id' => $v->id,
                        'variant_asin' => $v->amazon_asin,
                        'variant_label' => $v->combination_label,
                        'variant_title' => $vTitle ?: null,
                        'reason' => $mixedReason,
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
                    'desc_junk_flags' => $junkFlags,
                    'variant_id' => $v->id,
                    'variant_asin' => $v->amazon_asin,
                    'variant_sku' => $v->sku,
                    'combination_label' => $v->combination_label,
                    'variant_title' => $vTitle !== '' ? $vTitle : null,
                    'resolved_title' => $resolvedTitleInfo['title'],
                    'option_values' => $optVals,
                    'image' => $img !== '' ? $img : null,
                    'price' => (float) $v->price,
                    'available_quantity' => $avail,
                    'stock' => $stk,
                    'specs_color' => $specsColor,
                    'last_sync' => $p->amazon_synced_at ? (string) $p->amazon_synced_at : null,
                ];
            }
        }

        // Detect duplicate ASIN sets across products (read-only dry-run cleanup plan)
        $duplicateClusters = $this->detectDuplicateAsinSets($products);
        $summary['duplicate_asin_clusters'] = count($duplicateClusters);
        $dupProductIds = [];
        foreach ($duplicateClusters as $cluster) {
            foreach ($cluster['products'] as $cp) {
                $dupProductIds[$cp['product_id']] = true;
            }
        }
        $summary['duplicate_asin_products'] = count($dupProductIds);

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => $summary,
            'duplicate_clusters' => $duplicateClusters,
            'model_mismatch_items' => $modelMismatchItems,
            'suspicious_price_items' => $suspiciousPriceItems,
            'wrong_description_items' => $wrongDescriptionItems,
            'soft_deleted_restore_items' => $softDeletedRestoreItems,
            'rows' => $rows,
        ];
    }

    /**
     * Detect stored descriptions that belong to a different product line than the product title
     * (e.g. "Pampers Gift Set" containing "Pampers Splashers Swim Diapers").
     */
    public function detectWrongProductDescription(string $parentTitle, string $description): ?string
    {
        if ($parentTitle === '' || $description === '') {
            return null;
        }
        $plainDesc = strip_tags($description);
        $mutuallyExclusive = [
            ['splashers', 'swim diaper'],
            ['gift set', 'milestone'],
        ];
        if (stripos($parentTitle, 'gift set') !== false && stripos($plainDesc, 'splashers') !== false && stripos($parentTitle, 'splashers') === false) {
            return 'title_is_gift_set_but_description_is_splashers';
        }
        return null;
    }

    /**
     * Detect variants whose price suspiciously equals a different variant's / parent's fallback price
     * (e.g. OOS variant inheriting parent price, or >=40% of variants in a size/pack product stuck at one price).
     */
    public function detectSuspiciousFallbackPrices(Product $product): array
    {
        $flagged = [];
        $variants = $product->variants;
        if ($variants->count() < 2) {
            return [];
        }

        $priceCounts = [];
        foreach ($variants as $v) {
            $pKey = number_format((float) $v->price, 2, '.', '');
            $priceCounts[$pKey] = ($priceCounts[$pKey] ?? 0) + 1;
        }

        // 1. Flag OOS variants whose price equals a higher-pack or different in-stock variant's price
        foreach ($variants as $v) {
            $avail = (int) ($v->available_quantity ?? 0);
            $vPrice = (float) $v->price;
            $pKey = number_format($vPrice, 2, '.', '');
            if ($avail === 0 && $vPrice > 0 && ($priceCounts[$pKey] ?? 0) >= 2) {
                $flagged[$v->id] = [
                    'product_id' => $product->id,
                    'variant_id' => $v->id,
                    'asin' => $v->amazon_asin,
                    'label' => $v->combination_label,
                    'price' => $vPrice,
                    'stock' => 0,
                    'reason' => 'oos_variant_shares_sibling_fallback_price',
                ];
            }
        }

        // 2. Flag large multi-size/pack products (>= 6 variants) where >= 40% share one exact fallback price while others differ
        if ($variants->count() >= 6 && count($priceCounts) >= 2) {
            arsort($priceCounts);
            $topPrice = array_key_first($priceCounts);
            $topCount = $priceCounts[$topPrice];
            if ($topCount / $variants->count() >= 0.4 && $topCount >= 4) {
                foreach ($variants as $v) {
                    $pKey = number_format((float) $v->price, 2, '.', '');
                    if ($pKey === $topPrice && !isset($flagged[$v->id])) {
                        $flagged[$v->id] = [
                            'product_id' => $product->id,
                            'variant_id' => $v->id,
                            'asin' => $v->amazon_asin,
                            'label' => $v->combination_label,
                            'price' => (float) $v->price,
                            'stock' => (int) ($v->available_quantity ?? 0),
                            'reason' => "shared_fallback_price_{$topPrice}_across_{$topCount}_of_{$variants->count()}_variants",
                        ];
                    }
                }
            }
        }

        return array_values($flagged);
    }

    /**
     * Detect duplicate product listings sharing overlapping variant ASINs (dry-run cleanup plan only).
     */
    public function detectDuplicateAsinSets(Collection $products): array
    {
        $asinToProductIds = [];
        $productById = [];

        foreach ($products as $p) {
            $productById[$p->id] = $p;
            $asins = $p->variants->pluck('amazon_asin')
                ->push($p->amazon_asin)
                ->filter()
                ->map(fn($a) => strtoupper(trim((string) $a)))
                ->unique()
                ->values()
                ->all();

            foreach ($asins as $asin) {
                $asinToProductIds[$asin][$p->id] = true;
            }
        }

        // Build adjacency graph of products sharing >= 1 ASIN
        $adj = [];
        $sharedAsinsMap = [];
        foreach ($asinToProductIds as $asin => $pidSet) {
            $pids = array_keys($pidSet);
            if (count($pids) < 2) {
                continue;
            }
            sort($pids);
            for ($i = 0; $i < count($pids); $i++) {
                for ($j = $i + 1; $j < count($pids); $j++) {
                    $a = $pids[$i];
                    $b = $pids[$j];
                    $adj[$a][$b] = true;
                    $adj[$b][$a] = true;
                    $sharedAsinsMap["{$a}:{$b}"][] = $asin;
                }
            }
        }

        // Connected components = duplicate clusters
        $visited = [];
        $clusters = [];
        foreach (array_keys($adj) as $startId) {
            if (isset($visited[$startId])) {
                continue;
            }
            $queue = [$startId];
            $component = [];
            $visited[$startId] = true;
            while (!empty($queue)) {
                $curr = array_shift($queue);
                $component[] = $curr;
                foreach (array_keys($adj[$curr] ?? []) as $next) {
                    if (!isset($visited[$next])) {
                        $visited[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
            sort($component);

            $sharedAll = [];
            for ($i = 0; $i < count($component); $i++) {
                for ($j = $i + 1; $j < count($component); $j++) {
                    $key = $component[$i] . ':' . $component[$j];
                    if (!empty($sharedAsinsMap[$key])) {
                        $sharedAll = array_merge($sharedAll, $sharedAsinsMap[$key]);
                    }
                }
            }
            $sharedAll = array_values(array_unique($sharedAll));

            $clusterProducts = [];
            foreach ($component as $pid) {
                $prod = $productById[$pid];
                $clusterProducts[] = [
                    'product_id' => $prod->id,
                    'name' => $prod->name,
                    'sku' => $prod->sku,
                    'amazon_asin' => $prod->amazon_asin,
                    'status' => $prod->status,
                    'variant_count' => $prod->variants->count(),
                    'total_sale' => (int) ($prod->total_sale ?? 0),
                ];
            }

            // Recommend keeping the product with highest sales, then most variants, then lowest ID
            $sorted = $clusterProducts;
            usort($sorted, function ($a, $b) {
                if ($b['total_sale'] !== $a['total_sale']) {
                    return $b['total_sale'] <=> $a['total_sale'];
                }
                if ($b['variant_count'] !== $a['variant_count']) {
                    return $b['variant_count'] <=> $a['variant_count'];
                }
                return $a['product_id'] <=> $b['product_id'];
            });

            $clusters[] = [
                'shared_asin_count' => count($sharedAll),
                'sample_shared_asins' => array_slice($sharedAll, 0, 10),
                'recommended_keep_product_id' => $sorted[0]['product_id'],
                'review_merge_or_archive_ids' => array_values(array_map(fn($x) => $x['product_id'], array_slice($sorted, 1))),
                'products' => $clusterProducts,
            ];
        }

        usort($clusters, fn($a, $b) => $b['shared_asin_count'] <=> $a['shared_asin_count']);
        return $clusters;
    }

    /**
     * Detect whether a variant appears to be a different model or product line from its parent.
     */
    public function detectMixedModelReason(Product $product, ProductVariant $variant): ?string
    {
        $parentTitle = trim((string) ($product->name ?? ''));
        $vTitle = trim((string) ($variant->title ?? ''));
        $vLabel = trim((string) ($variant->combination_label ?? ''));
        $parentModelCodes = $this->extractModelCodes($parentTitle);

        // 1. Model code mismatch in variant title (e.g. MDREX15LP vs IER-EX15C)
        if ($vTitle !== '' && !empty($parentModelCodes)) {
            $vModelCodes = $this->extractModelCodes($vTitle);
            if (!empty($vModelCodes) && empty(array_intersect($parentModelCodes, $vModelCodes))) {
                return 'variant_title_model_code_mismatch:' . implode(',', $vModelCodes) . '!=parent:' . implode(',', $parentModelCodes);
            }
        }

        // 2. Model code mismatch in combination_label (e.g. WOLFBOX MF60 parent with "Gray-MF70" variant)
        if ($vLabel !== '' && !empty($parentModelCodes)) {
            $labelModelCodes = $this->extractModelCodes($vLabel);
            if (!empty($labelModelCodes) && empty(array_intersect($parentModelCodes, $labelModelCodes))) {
                return 'variant_label_model_code_mismatch:' . implode(',', $labelModelCodes) . '!=parent:' . implode(',', $parentModelCodes);
            }
        }

        // 3. Cross-line diaper mismatch (e.g. Little Movers parent with Little Snugglers variant)
        $diaperLines = ['little movers', 'little snugglers', 'snug & dry', 'swaddlers', 'baby dry', 'cruisers', 'splashers'];
        $parentLine = null;
        foreach ($diaperLines as $line) {
            if (stripos($parentTitle, $line) !== false) {
                $parentLine = $line;
                break;
            }
        }
        if ($parentLine !== null) {
            $checkText = $vTitle !== '' ? $vTitle : $vLabel;
            foreach ($diaperLines as $line) {
                if ($line !== $parentLine && stripos($checkText, $line) !== false) {
                    return "product_line_mismatch:{$line}!=parent:{$parentLine}";
                }
            }
            // Little Movers starts at Size 3; Newborn/Preemie/Size 1 inside Little Movers is Little Snugglers
            if ($parentLine === 'little movers' && preg_match('/\b(?:Newborn|Preemie|Size\s*1|Size\s*2)\b/i', $vLabel)) {
                return 'diaper_size_line_mismatch:little_movers_has_' . strtolower(trim($vLabel));
            }
        }

        // 4. Distinct action-figure / character product set (e.g. Bullseye listing containing Woody/Buzz)
        if (preg_match('/Action Figure|Talking Action/i', $parentTitle)) {
            $characters = ['bullseye', 'woody', 'buzz', 'jessie', 'rex', 'forky', 'zurg', 'aliens'];
            $parentChar = null;
            foreach ($characters as $ch) {
                if (stripos($parentTitle, $ch) !== false) {
                    $parentChar = $ch;
                    break;
                }
            }
            if ($parentChar !== null && $vLabel !== '' && stripos($vLabel, $parentChar) === false) {
                foreach ($characters as $ch) {
                    if ($ch !== $parentChar && stripos($vLabel, $ch) !== false) {
                        return "distinct_character_in_single_listing:{$ch}!=parent:{$parentChar}";
                    }
                }
            }
        }

        // 5. Single-connector outlier in a multi-connector family (e.g. Sony MDREX15LP Pink USB-C only)
        if ($this->isSingleConnectorOutlier($product, $variant)) {
            return 'single_connector_outlier_in_35mm_family';
        }

        return null;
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
        if ($c !== '' && !str_contains($c, ' / ') && $this->sanitizer->isGenuineColorValue($c)) {
            return $c;
        }
        foreach ($optVals as $ov) {
            if ($this->sanitizer->isGenuineColorValue($ov) && $this->sanitizer->containsColorWord($ov)) {
                return $ov;
            }
        }
        return null;
    }

    protected function extractModelCodes(string $title): array
    {
        preg_match_all('/\b[A-Z]{2,}[-]?(?:[A-Z0-9]*\d[A-Z0-9]*)\b/', strtoupper($title), $m);
        $ignore = ['USB-C', 'USB2', 'USB3', 'IPX4', 'IPX5', 'IPX7', 'IP67', 'IP68', 'BT5', '5G', '4K', '3D', '2K', 'H2', 'XL'];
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

        $samePrimary = $product->variants->filter(function ($v) use ($primary) {
            $vp = array_map('trim', explode('/', (string) $v->combination_label, 2));
            return isset($vp[0]) && strcasecmp($vp[0], $primary) === 0;
        });

        return $samePrimary->count() === 1;
    }
}
