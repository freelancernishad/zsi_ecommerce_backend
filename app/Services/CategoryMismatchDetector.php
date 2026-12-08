<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CategoryMismatchDetector
{
    public const CACHE_KEY = 'admin_category_mismatch_map_v4';
    private const CACHE_TTL_SECONDS = 600;

    /**
     * Linguistic stopwords only (no domain/category keywords).
     */
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'from', 'that', 'this', 'your', 'our',
        'are', 'was', 'were', 'has', 'have', 'had', 'not', 'but', 'all',
        'one', 'two', 'three', 'four', 'five', 'pack', 'pcs', 'piece', 'pieces',
        'set', 'sets', 'new', 'pro', 'plus', 'max', 'mini', 'inch', 'inches',
        'size', 'color', 'colors', 'black', 'white', 'grey', 'gray', 'blue',
        'red', 'pink', 'green', 'brown', 'beige', 'silver', 'gold', 'dark',
        'light', 'soft', 'large', 'small', 'medium', 'extra', 'style', 'design',
        'perfect', 'great', 'best', 'high', 'quality', 'easy', 'use', 'made',
        'free', 'gift', 'gifts', 'home', 'decor',
    ];

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{is_mismatch: bool, suggested_category: string|null}
     */
    public static function detectForProduct(int $productId): array
    {
        $map = self::getMismatchMap();
        if (isset($map[$productId])) {
            return [
                'is_mismatch' => true,
                'suggested_category' => $map[$productId],
            ];
        }

        return [
            'is_mismatch' => false,
            'suggested_category' => null,
        ];
    }

    public static function applyMismatchFilter(Builder $query): void
    {
        $ids = array_keys(self::getMismatchMap());
        if (empty($ids)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->whereIn('id', $ids);
    }

    /**
     * @return array<int, string>
     */
    public static function getMismatchMap(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function () {
            return self::computeMismatchMap();
        });
    }

    /**
     * Fully dynamic 2-pass TF-IDF + Cosine Similarity mismatch detector (zero hardcoded domain keywords).
     *
     * @return array<int, string>
     */
    private static function computeMismatchMap(): array
    {
        $categories = Category::all(['id', 'name', 'parent_id'])->keyBy('id');
        if ($categories->isEmpty()) {
            return [];
        }

        $rootOf = [];
        foreach ($categories as $cat) {
            $rootOf[$cat->id] = self::resolveRootId((int) $cat->id, $categories);
        }

        $products = Product::query()
            ->whereNotNull('category_id')
            ->where('category_id', '>', 0)
            ->get(['id', 'name', 'category_id']);

        if ($products->isEmpty()) {
            return [];
        }

        $productTokens = [];
        $df = [];
        $totalDocs = 0;

        foreach ($products as $product) {
            $catId = (int) $product->category_id;
            if (!isset($rootOf[$catId])) {
                continue;
            }
            $tokens = self::tokenize((string) $product->name);
            if (count($tokens) < 2) {
                continue;
            }
            $totalDocs++;
            $productTokens[$product->id] = [
                'cat_id' => $catId,
                'root_id' => $rootOf[$catId],
                'tokens' => $tokens,
            ];
            foreach (array_unique($tokens) as $term) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }

        if ($totalDocs < 10) {
            return [];
        }

        $idf = [];
        foreach ($df as $term => $count) {
            if ($count < 2 || ($count / $totalDocs) > 0.40) {
                continue;
            }
            $idf[$term] = log(($totalDocs + 1) / ($count + 1)) + 1.0;
        }

        // Precompute normalized TF-IDF vector for each product
        $productVectors = [];
        foreach ($productTokens as $productId => $info) {
            $vec = self::toNormalizedTfIdf(array_count_values($info['tokens']), $idf);
            if (!empty($vec)) {
                $productVectors[$productId] = $vec;
            }
        }

        $hasChildren = [];
        foreach ($categories as $cat) {
            if ($cat->parent_id) {
                $hasChildren[(int) $cat->parent_id] = true;
            }
        }

        // 2-pass focused per-category centroid refinement (avoids diluting subcategories into giant root centroids)
        $excludedIds = [];
        $mismatches = [];

        for ($pass = 1; $pass <= 2; $pass++) {
            $catTermTotals = [];
            $catDocCounts = [];

            foreach ($productTokens as $productId => $info) {
                if (isset($excludedIds[$productId])) {
                    continue;
                }
                $cId = $info['cat_id'];
                $catDocCounts[$cId] = ($catDocCounts[$cId] ?? 0) + 1;

                foreach ($info['tokens'] as $term) {
                    if (!isset($idf[$term])) {
                        continue;
                    }
                    $catTermTotals[$cId][$term] = ($catTermTotals[$cId][$term] ?? 0) + 1;
                }
            }

            // Seed category names as priors
            foreach ($categories as $cat) {
                foreach (self::tokenize((string) $cat->name) as $term) {
                    if (isset($idf[$term])) {
                        $catTermTotals[$cat->id][$term] = ($catTermTotals[$cat->id][$term] ?? 0) + 5;
                    }
                }
            }

            $catVectors = [];
            foreach ($catTermTotals as $cId => $termCounts) {
                // Skip parent categories that have children (their true domain is defined by their child categories)
                if (isset($hasChildren[$cId]) || ($catDocCounts[$cId] ?? 0) < 5) {
                    continue;
                }
                $vec = self::toNormalizedTfIdf($termCounts, $idf);
                if (!empty($vec)) {
                    $catVectors[$cId] = $vec;
                }
            }

            if (count($catVectors) < 2) {
                return [];
            }

            $mismatches = [];
            $nextExcluded = [];

            foreach ($productVectors as $productId => $pVec) {
                $assignedCatId = $productTokens[$productId]['cat_id'];
                $assignedRootId = $productTokens[$productId]['root_id'];

                // Best score within the product's own root branch
                $assignedBranchMaxScore = 0.0;
                foreach ($catVectors as $cId => $cVec) {
                    if (($rootOf[$cId] ?? null) === $assignedRootId) {
                        $s = self::cosineDot($pVec, $cVec);
                        if ($s > $assignedBranchMaxScore) {
                            $assignedBranchMaxScore = $s;
                        }
                    }
                }

                // Best score in any OTHER root branch
                $bestOtherCatId = null;
                $bestOtherScore = 0.0;
                foreach ($catVectors as $cId => $cVec) {
                    if (($rootOf[$cId] ?? null) === $assignedRootId) {
                        continue;
                    }
                    $s = self::cosineDot($pVec, $cVec);
                    if ($s > $bestOtherScore) {
                        $bestOtherScore = $s;
                        $bestOtherCatId = $cId;
                    }
                }

                if (
                    $bestOtherCatId !== null &&
                    $bestOtherScore >= 0.055 &&
                    $bestOtherScore > ($assignedBranchMaxScore * 1.4) &&
                    ($bestOtherScore - $assignedBranchMaxScore) >= 0.025
                ) {
                    $nextExcluded[$productId] = true;

                    if ($pass === 2) {
                        // Refine suggested_category using Top-5 Nearest Neighbors (excluding flagged outliers)
                        // so a single shared color/material word (e.g. "quartz") doesn't beat actual sibling products
                        $neighborScores = [];
                        foreach ($productVectors as $otherId => $otherVec) {
                            if ($otherId === $productId || isset($nextExcluded[$otherId])) {
                                continue;
                            }
                            $otherCatId = $productTokens[$otherId]['cat_id'];
                            if (($rootOf[$otherCatId] ?? null) === $assignedRootId || isset($hasChildren[$otherCatId])) {
                                continue;
                            }
                            $sim = self::cosineDot($pVec, $otherVec);
                            if ($sim >= 0.15) {
                                $neighborScores[] = ['cat_id' => $otherCatId, 'sim' => $sim];
                            }
                        }

                        if (!empty($neighborScores)) {
                            usort($neighborScores, fn($a, $b) => $b['sim'] <=> $a['sim']);
                            $topK = array_slice($neighborScores, 0, 5);
                            $catVotes = [];
                            foreach ($topK as $n) {
                                $catVotes[$n['cat_id']] = ($catVotes[$n['cat_id']] ?? 0.0) + $n['sim'];
                            }
                            arsort($catVotes);
                            $knnCatId = (int) array_key_first($catVotes);
                            $bestOtherCatId = $knnCatId;
                        }

                        $suggestedName = $categories->get($bestOtherCatId)?->name;
                        if ($suggestedName) {
                            $mismatches[(int) $productId] = $suggestedName;
                        }
                    }
                }
            }

            $excludedIds = $nextExcluded;
        }

        return $mismatches;
    }

    private static function resolveRootId(int $categoryId, Collection $categories): int
    {
        $visited = [];
        $currentId = $categoryId;

        while ($currentId && !in_array($currentId, $visited, true)) {
            $visited[] = $currentId;
            $cat = $categories->get($currentId);
            if (!$cat || !$cat->parent_id || !$categories->has((int) $cat->parent_id)) {
                return $currentId;
            }
            $currentId = (int) $cat->parent_id;
        }

        return $categoryId;
    }

    /**
     * @return string[]
     */
    private static function tokenize(string $text): array
    {
        $lower = strtolower($text);
        $clean = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? '';
        $parts = preg_split('/\s+/', trim($clean)) ?: [];

        $stop = array_flip(self::STOPWORDS);
        $tokens = [];

        foreach ($parts as $word) {
            if (strlen($word) < 3 || is_numeric($word) || isset($stop[$word])) {
                continue;
            }
            $tokens[] = $word;
        }

        return $tokens;
    }

    /**
     * @param array<string, int|float> $termCounts
     * @param array<string, float> $idf
     * @return array<string, float>
     */
    private static function toNormalizedTfIdf(array $termCounts, array $idf): array
    {
        $vec = [];
        $normSq = 0.0;

        foreach ($termCounts as $term => $count) {
            if (!isset($idf[$term]) || $count <= 0) {
                continue;
            }
            $w = (1.0 + log((float) $count)) * $idf[$term];
            $vec[$term] = $w;
            $normSq += $w * $w;
        }

        if ($normSq <= 0.0) {
            return [];
        }

        $invNorm = 1.0 / sqrt($normSq);
        foreach ($vec as $term => $w) {
            $vec[$term] = $w * $invNorm;
        }

        return $vec;
    }

    /**
     * @param array<string, float> $a
     * @param array<string, float> $b
     */
    private static function cosineDot(array $a, array $b): float
    {
        if (count($a) > count($b)) {
            [$a, $b] = [$b, $a];
        }

        $sum = 0.0;
        foreach ($a as $term => $w) {
            if (isset($b[$term])) {
                $sum += $w * $b[$term];
            }
        }

        return $sum;
    }
}
