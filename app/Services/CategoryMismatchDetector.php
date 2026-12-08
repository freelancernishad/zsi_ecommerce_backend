<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CategoryMismatchDetector
{
    /**
     * Domain keyword groups used to detect obvious category mismatches.
     *
     * @return array<string, array{label: string, keywords: string[]}>
     */
    private const DOMAIN_KEYWORDS = [
        'kitchen' => [
            'label' => 'Kitchen & Dining',
            'keywords' => [
                'slow cooker', 'crock-pot', 'toaster', 'immersion blender', 'hand blender',
                'air fryer', 'oven mitt', 'pot holder', 'can opener', 'bottle opener',
                'kitchen scale', 'food scale', 'vacuum sealer', 'vegetable chopper',
                'spiralizer', 'kitchen shears', 'meat thermometer', 'lunch box',
                'food warmer', 'water bottle', 'tumbler', 'coffee mug', 'travel mug',
                'table runner', 'dish cloth', 'dish towel', 'air fryer liner',
                'parchment paper', 'sponge holder', 'sink caddy', 'cookware', 'frying pan',
                'skillet', 'espresso', 'coffee maker', 'kettle', 'microwave',
            ],
        ],
        'electronics' => [
            'label' => 'Home & Electronics',
            'keywords' => [
                'bluetooth speaker', 'wireless earbuds', 'headphones', 'smartwatch',
                'smart watch', 'usb-c', 'hdmi', 'power bank', 'wireless charger',
                'laptop stand', 'mechanical keyboard', 'gaming mouse', 'webcam',
                'router', 'projector', 'led strip', 'security camera', 'dash cam',
                'tablet', 'ssd', 'flash drive',
            ],
        ],
        'clothing' => [
            'label' => 'Clothing',
            'keywords' => [
                't-shirt', 'hoodie', 'sweatshirt', 'jacket', 'blazer', 'suit set',
                'jeans', 'denim', 'leggings', 'trousers', 'cargo pants', 'midi dress',
                'maxi dress', 'mini dress', 'jumpsuit', 'romper', 'cardigan',
                'sweater', 'blouse', 'skirt', 'lingerie', 'bra ', 'bikini',
                'swimsuit', 'sneakers', 'running shoes', 'high heels', 'ankle boots',
            ],
        ],
        'beauty' => [
            'label' => 'Health & Beauty',
            'keywords' => [
                'lipstick', 'lip gloss', 'mascara', 'eyeshadow', 'foundation',
                'concealer', 'facial cleanser', 'moisturizer', 'vitamin c serum',
                'hyaluronic acid', 'retinol', 'sunscreen', 'shampoo', 'conditioner',
                'hair dryer', 'curling iron', 'straightener', 'makeup brush',
                'nail polish', 'perfume', 'cologne',
            ],
        ],
    ];

    /**
     * Map a Category (including its parent chain) to a domain key.
     */
    public static function resolveCategoryDomain(?Category $category, Collection $categoriesById): ?string
    {
        $visited = [];
        $current = $category;

        while ($current && !in_array($current->id, $visited, true)) {
            $visited[] = $current->id;
            $text = strtolower(($current->name ?? '') . ' ' . ($current->slug ?? ''));

            if (str_contains($text, 'kitchen') || str_contains($text, 'dining')) {
                return 'kitchen';
            }
            if (str_contains($text, 'electronic') || str_contains($text, 'home-essentials') || str_contains($text, 'home essentials')) {
                return 'electronics';
            }
            if (
                str_contains($text, 'clothing') ||
                str_contains($text, 'fashion') ||
                str_contains($text, 'shoes') ||
                str_contains($text, 'footwear') ||
                str_contains($text, 'apparel')
            ) {
                return 'clothing';
            }
            if (
                str_contains($text, 'beauty') ||
                str_contains($text, 'health') ||
                str_contains($text, 'skin care') ||
                str_contains($text, 'skincare') ||
                str_contains($text, 'makeup') ||
                str_contains($text, 'cosmetic') ||
                str_contains($text, 'hair')
            ) {
                return 'beauty';
            }

            $current = $current->parent_id ? $categoriesById->get($current->parent_id) : null;
        }

        return null;
    }

    /**
     * Detect if a product's name strongly suggests a different category domain than its assigned category.
     *
     * @return array{is_mismatch: bool, suggested_category: string|null}
     */
    public static function detectForProduct(string $productName, ?int $categoryId, Collection $categoriesById): array
    {
        if (!$categoryId) {
            return ['is_mismatch' => false, 'suggested_category' => null];
        }

        $category = $categoriesById->get($categoryId);
        $assignedDomain = self::resolveCategoryDomain($category, $categoriesById);
        if (!$assignedDomain) {
            return ['is_mismatch' => false, 'suggested_category' => null];
        }

        $lowerName = strtolower($productName);

        foreach (self::DOMAIN_KEYWORDS as $domain => $meta) {
            if ($domain === $assignedDomain) {
                continue;
            }
            // Kitchen and Electronics both sit under Home & Electronics; don't flag kitchen items inside electronics/home-essentials
            if ($assignedDomain === 'electronics' && $domain === 'kitchen') {
                continue;
            }

            foreach ($meta['keywords'] as $kw) {
                if (str_contains($lowerName, $kw)) {
                    return [
                        'is_mismatch' => true,
                        'suggested_category' => $meta['label'],
                    ];
                }
            }
        }

        return ['is_mismatch' => false, 'suggested_category' => null];
    }

    /**
     * Apply SQL filtering so pagination works natively when category_mismatch=1.
     */
    public static function applyMismatchFilter(Builder $query, Collection $categoriesById): void
    {
        $domainCategoryIds = [
            'kitchen' => [],
            'electronics' => [],
            'clothing' => [],
            'beauty' => [],
        ];

        foreach ($categoriesById as $cat) {
            $domain = self::resolveCategoryDomain($cat, $categoriesById);
            if ($domain && isset($domainCategoryIds[$domain])) {
                $domainCategoryIds[$domain][] = (int) $cat->id;
            }
        }

        $query->where(function (Builder $outer) use ($domainCategoryIds) {
            $hasAnyBranch = false;

            foreach ($domainCategoryIds as $assignedDomain => $catIds) {
                if (empty($catIds)) {
                    continue;
                }

                $foreignKeywords = [];
                foreach (self::DOMAIN_KEYWORDS as $foreignDomain => $meta) {
                    if ($foreignDomain === $assignedDomain) {
                        continue;
                    }
                    if ($assignedDomain === 'electronics' && $foreignDomain === 'kitchen') {
                        continue;
                    }
                    $foreignKeywords = array_merge($foreignKeywords, $meta['keywords']);
                }

                if (empty($foreignKeywords)) {
                    continue;
                }

                $hasAnyBranch = true;
                $outer->orWhere(function (Builder $branch) use ($catIds, $foreignKeywords) {
                    $branch->whereIn('category_id', $catIds)
                        ->where(function (Builder $kwQuery) use ($foreignKeywords) {
                            foreach ($foreignKeywords as $kw) {
                                $kwQuery->orWhereRaw('LOWER(name) LIKE ?', ['%' . $kw . '%']);
                            }
                        });
                });
            }

            if (!$hasAnyBranch) {
                $outer->whereRaw('1 = 0');
            }
        });
    }
}
