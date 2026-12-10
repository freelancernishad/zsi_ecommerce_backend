<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\UserActivity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RecommendationService
{
    /**
     * Get dynamic, Amazon/AliExpress-style recommendations for a product detail page.
     * Combines co-purchase, co-view, content similarity, popularity, and epsilon-greedy exploration.
     */
    public function forProduct(
        Product $product,
        ?int $userId = null,
        ?string $sessionId = null,
        array $excludeIds = [],
        int $limit = 10
    ): Collection {
        $excludeIds = $this->sanitizeIds(array_merge($excludeIds, [$product->id]));
        $poolLimit = max($limit * 4, 40);

        // 1. Co-purchase signals (Frequently Bought Together)
        $coBuyScores = $this->getCoPurchaseScores($product->id);

        // 2. Co-view signals (Customers Who Viewed This Also Viewed)
        $coViewScores = $this->getCoViewScores($product->id);

        // 3. User affinity profile (optional personalization boost)
        $userProfile = $this->buildUserProfile($userId, $sessionId);

        // 4. Candidate Retrieval
        $priorityIds = array_unique(array_merge(array_keys($coBuyScores), array_keys($coViewScores)));

        $candidatesQuery = Product::with(['images', 'variants', 'category.parent.parent.parent', 'brand'])
            ->where('status', 'published')
            ->whereNotIn('id', $excludeIds);

        // Prefer related category, brand, or co-occurring products first
        $candidates = (clone $candidatesQuery)
            ->where(function ($q) use ($product, $priorityIds) {
                if ($product->category_id) {
                    $q->where('category_id', $product->category_id);
                }
                if ($product->sub_category_id) {
                    $q->orWhere('sub_category_id', $product->sub_category_id);
                }
                if ($product->brand_id) {
                    $q->orWhere('brand_id', $product->brand_id);
                }
                if (!empty($priorityIds)) {
                    $q->orWhereIn('id', $priorityIds);
                }
            })
            ->limit($poolLimit)
            ->get();

        // Backfill with trending/published products if the category pool is small
        if ($candidates->count() < $limit) {
            $existingIds = array_merge($excludeIds, $candidates->pluck('id')->all());
            $backfill = Product::with(['images', 'variants', 'category.parent.parent.parent', 'brand'])
                ->where('status', 'published')
                ->whereNotIn('id', $existingIds)
                ->orderByDesc('review_count')
                ->orderByDesc('rating')
                ->limit($poolLimit - $candidates->count())
                ->get();

            $candidates = $candidates->concat($backfill);
        }

        // If excludeIds filtered out everything, fall back without excludeIds (except current product)
        if ($candidates->isEmpty() && count($excludeIds) > 1) {
            $candidates = Product::with(['images', 'variants', 'category.parent.parent.parent', 'brand'])
                ->where('status', 'published')
                ->where('id', '!=', $product->id)
                ->limit($poolLimit)
                ->get();
        }

        if ($candidates->isEmpty()) {
            return collect();
        }

        $targetTags = $this->normalizeTags($product->tags);
        $targetPrice = (float) ($product->sale_price > 0 ? $product->sale_price : $product->price);

        // 5. Score every candidate
        $scored = $candidates->map(function (Product $candidate) use (
            $product,
            $targetTags,
            $targetPrice,
            $coBuyScores,
            $coViewScores,
            $userProfile
        ) {
            $score = 10.0; // Base epsilon

            // Content similarity
            if ($product->category_id && $candidate->category_id === $product->category_id) {
                $score += 35.0;
            }
            if ($product->sub_category_id && $candidate->sub_category_id === $product->sub_category_id) {
                $score += 20.0;
            }
            if ($product->brand_id && $candidate->brand_id === $product->brand_id) {
                $score += 15.0;
            }

            // Tag overlap
            $candidateTags = $this->normalizeTags($candidate->tags);
            if (!empty($targetTags) && !empty($candidateTags)) {
                $overlap = count(array_intersect($targetTags, $candidateTags));
                $score += min(30.0, $overlap * 10.0);
            }

            // Price band similarity (within +/- 50%)
            $candPrice = (float) ($candidate->sale_price > 0 ? $candidate->sale_price : $candidate->price);
            if ($targetPrice > 0 && $candPrice > 0) {
                $ratio = abs($candPrice - $targetPrice) / $targetPrice;
                if ($ratio <= 0.5) {
                    $score += 15.0 * (1.0 - $ratio);
                }
            }

            // Collaborative filtering signals
            if (isset($coBuyScores[$candidate->id])) {
                $score += min(50.0, $coBuyScores[$candidate->id] * 15.0);
            }
            if (isset($coViewScores[$candidate->id])) {
                $score += min(30.0, $coViewScores[$candidate->id] * 8.0);
            }

            // User affinity boost
            $score += $this->scoreUserAffinity($candidate, $userProfile);

            // Quality, popularity & stock
            $score += $this->scorePopularityAndStock($candidate);

            return [
                'product' => $candidate,
                'score' => max(1.0, $score),
            ];
        });

        // 6. Exploration-Exploitation + Diversity Re-ranking
        $selected = $this->selectWithExplorationAndDiversity($scored, $limit);

        return $selected->map(fn (Product $p) => $this->formatProductImages($p))->values();
    }

    /**
     * Get dynamic personalized + trending "Recommended For You" feed.
     * Works for both authenticated users and guest sessions.
     */
    public function forUser(
        ?int $userId = null,
        ?string $sessionId = null,
        array $recentIds = [],
        array $excludeIds = [],
        int $limit = 12
    ): Collection {
        $recentIds = $this->sanitizeIds($recentIds);
        $excludeIds = $this->sanitizeIds(array_merge($excludeIds, $recentIds));
        $poolLimit = max($limit * 4, 48);

        $userProfile = $this->buildUserProfile($userId, $sessionId, $recentIds);
        $trendingViews = $this->getTrendingViewCounts();

        $candidates = Product::with(['images', 'variants', 'category.parent.parent.parent', 'brand'])
            ->where('status', 'published')
            ->when(!empty($excludeIds), fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->where(function ($q) use ($userProfile, $trendingViews) {
                $hasCondition = false;
                if (!empty($userProfile['category_ids'])) {
                    $q->whereIn('category_id', $userProfile['category_ids']);
                    $hasCondition = true;
                }
                if (!empty($userProfile['brand_ids'])) {
                    $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                    $q->$method('brand_id', $userProfile['brand_ids']);
                    $hasCondition = true;
                }
                if (!empty($trendingViews)) {
                    $method = $hasCondition ? 'orWhereIn' : 'whereIn';
                    $q->$method('id', array_keys($trendingViews));
                    $hasCondition = true;
                }
                if (!$hasCondition) {
                    $q->whereNotNull('id');
                }
            })
            ->limit($poolLimit)
            ->get();

        // Backfill with newest/highest-rated products if pool is small
        if ($candidates->count() < $limit) {
            $existingIds = array_merge($excludeIds, $candidates->pluck('id')->all());
            $backfill = Product::with(['images', 'variants', 'category.parent.parent.parent', 'brand'])
                ->where('status', 'published')
                ->when(!empty($existingIds), fn ($q) => $q->whereNotIn('id', $existingIds))
                ->orderByDesc('created_at')
                ->limit($poolLimit - $candidates->count())
                ->get();

            $candidates = $candidates->concat($backfill);
        }

        // Fallback if excludeIds removed everything
        if ($candidates->isEmpty() && !empty($excludeIds)) {
            $candidates = Product::with(['images', 'variants', 'category.parent.parent.parent', 'brand'])
                ->where('status', 'published')
                ->orderByDesc('created_at')
                ->limit($poolLimit)
                ->get();
        }

        if ($candidates->isEmpty()) {
            return collect();
        }

        $scored = $candidates->map(function (Product $candidate) use ($userProfile, $trendingViews) {
            $score = 10.0; // Base exploration weight

            // Personalization affinity
            $score += $this->scoreUserAffinity($candidate, $userProfile);

            // Recent trending velocity (last 14 days views)
            if (isset($trendingViews[$candidate->id])) {
                $score += min(25.0, log1p($trendingViews[$candidate->id]) * 6.0);
            }

            // Freshness boost for new arrivals (last 14 days)
            if ($candidate->created_at && $candidate->created_at->greaterThanOrEqualTo(now()->subDays(14))) {
                $score += 12.0;
            }

            // Discount deal boost
            if ($this->hasActiveDiscount($candidate)) {
                $score += 8.0;
            }

            // Quality, popularity & stock
            $score += $this->scorePopularityAndStock($candidate);

            return [
                'product' => $candidate,
                'score' => max(1.0, $score),
            ];
        });

        $selected = $this->selectWithExplorationAndDiversity($scored, $limit);

        return $selected->map(fn (Product $p) => $this->formatProductImages($p))->values();
    }

    /**
     * Build user interest profile from UserActivity + recent product IDs.
     */
    public function buildUserProfile(?int $userId, ?string $sessionId, array $recentIds = []): array
    {
        $categoryWeights = [];
        $brandWeights = [];
        $tagWeights = [];
        $prices = [];

        if ($userId || $sessionId) {
            $activities = UserActivity::query()
                ->where(function ($q) use ($userId, $sessionId) {
                    if ($userId) {
                        $q->where('user_id', $userId);
                    }
                    if ($sessionId) {
                        $method = $userId ? 'orWhere' : 'where';
                        $q->$method('session_id', $sessionId);
                    }
                })
                ->latest()
                ->limit(50)
                ->get();

            foreach ($activities as $act) {
                $weight = match ($act->activity_type) {
                    'add_to_cart', 'purchase' => 5,
                    'view_product' => 3,
                    'view_category' => 2,
                    default => 1,
                };

                $meta = is_array($act->metadata) ? $act->metadata : [];

                if ($act->activity_type === 'view_category' && $act->entity_id) {
                    $catId = (int) $act->entity_id;
                    $categoryWeights[$catId] = ($categoryWeights[$catId] ?? 0) + $weight;
                }

                if (!empty($meta['category_id'])) {
                    $catId = (int) $meta['category_id'];
                    $categoryWeights[$catId] = ($categoryWeights[$catId] ?? 0) + $weight;
                }

                if (!empty($meta['brand_id'])) {
                    $brandId = (int) $meta['brand_id'];
                    $brandWeights[$brandId] = ($brandWeights[$brandId] ?? 0) + $weight;
                }

                if (!empty($meta['tags']) && is_array($meta['tags'])) {
                    foreach ($this->normalizeTags($meta['tags']) as $tag) {
                        $tagWeights[$tag] = ($tagWeights[$tag] ?? 0) + $weight;
                    }
                }
            }
        }

        if (!empty($recentIds)) {
            $recentProducts = Product::whereIn('id', $recentIds)
                ->select(['id', 'category_id', 'brand_id', 'tags', 'price', 'sale_price'])
                ->get();

            foreach ($recentProducts as $rp) {
                if ($rp->category_id) {
                    $categoryWeights[$rp->category_id] = ($categoryWeights[$rp->category_id] ?? 0) + 4;
                }
                if ($rp->brand_id) {
                    $brandWeights[$rp->brand_id] = ($brandWeights[$rp->brand_id] ?? 0) + 3;
                }
                foreach ($this->normalizeTags($rp->tags) as $tag) {
                    $tagWeights[$tag] = ($tagWeights[$tag] ?? 0) + 2;
                }
                $p = (float) ($rp->sale_price > 0 ? $rp->sale_price : $rp->price);
                if ($p > 0) {
                    $prices[] = $p;
                }
            }
        }

        arsort($categoryWeights);
        arsort($brandWeights);
        arsort($tagWeights);

        return [
            'category_ids' => array_slice(array_keys($categoryWeights), 0, 5),
            'brand_ids' => array_slice(array_keys($brandWeights), 0, 5),
            'tags' => array_slice(array_keys($tagWeights), 0, 10),
            'avg_price' => !empty($prices) ? array_sum($prices) / count($prices) : null,
        ];
    }

    private function getCoPurchaseScores(int $productId): array
    {
        try {
            return OrderItem::query()
                ->from('order_items as oi1')
                ->join('order_items as oi2', 'oi1.order_id', '=', 'oi2.order_id')
                ->where('oi1.product_id', $productId)
                ->where('oi2.product_id', '!=', $productId)
                ->select('oi2.product_id', DB::raw('COUNT(*) as co_count'))
                ->groupBy('oi2.product_id')
                ->orderByDesc('co_count')
                ->limit(30)
                ->pluck('co_count', 'product_id')
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function getCoViewScores(int $productId): array
    {
        try {
            $recentSessions = UserActivity::query()
                ->where('activity_type', 'view_product')
                ->where('entity_id', $productId)
                ->whereNotNull('session_id')
                ->latest()
                ->limit(50)
                ->pluck('session_id')
                ->unique()
                ->values()
                ->all();

            if (empty($recentSessions)) {
                return [];
            }

            return UserActivity::query()
                ->where('activity_type', 'view_product')
                ->whereIn('session_id', $recentSessions)
                ->where('entity_id', '!=', $productId)
                ->whereNotNull('entity_id')
                ->select('entity_id', DB::raw('COUNT(*) as co_views'))
                ->groupBy('entity_id')
                ->orderByDesc('co_views')
                ->limit(30)
                ->pluck('co_views', 'entity_id')
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function getTrendingViewCounts(): array
    {
        try {
            return UserActivity::query()
                ->where('activity_type', 'view_product')
                ->whereNotNull('entity_id')
                ->where('created_at', '>=', now()->subDays(14))
                ->select('entity_id', DB::raw('COUNT(*) as views'))
                ->groupBy('entity_id')
                ->orderByDesc('views')
                ->limit(60)
                ->pluck('views', 'entity_id')
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function scoreUserAffinity(Product $candidate, array $userProfile): float
    {
        $score = 0.0;

        if (!empty($userProfile['category_ids']) && in_array($candidate->category_id, $userProfile['category_ids'], true)) {
            $score += 35.0;
        }
        if (!empty($userProfile['brand_ids']) && in_array($candidate->brand_id, $userProfile['brand_ids'], true)) {
            $score += 18.0;
        }
        if (!empty($userProfile['tags'])) {
            $candTags = $this->normalizeTags($candidate->tags);
            $overlap = count(array_intersect($userProfile['tags'], $candTags));
            $score += min(30.0, $overlap * 10.0);
        }
        if (!empty($userProfile['avg_price'])) {
            $candPrice = (float) ($candidate->sale_price > 0 ? $candidate->sale_price : $candidate->price);
            if ($candPrice > 0) {
                $ratio = abs($candPrice - $userProfile['avg_price']) / $userProfile['avg_price'];
                if ($ratio <= 0.5) {
                    $score += 12.0 * (1.0 - $ratio);
                }
            }
        }

        return $score;
    }

    private function scorePopularityAndStock(Product $candidate): float
    {
        $rating = (float) ($candidate->rating ?? 0);
        $reviews = (int) ($candidate->review_count ?? 0);
        $score = min(20.0, ($rating * 2.0) + (log1p($reviews) * 3.0));

        if (($candidate->stock_quantity ?? 0) > 0 || !empty($candidate->continue_selling)) {
            $score += 10.0;
        } else {
            $score -= 25.0;
        }

        return $score;
    }

    /**
     * Exploit top ~35% deterministic winners, then weighted-sample the rest for freshness,
     * while avoiding consecutive brand clustering.
     */
    private function selectWithExplorationAndDiversity(Collection $scored, int $limit): Collection
    {
        $sorted = $scored->sortByDesc('score')->values();

        if ($sorted->count() <= $limit) {
            return $sorted->pluck('product');
        }

        $exploitCount = max(2, (int) ceil($limit * 0.35));
        $chosen = collect();
        $pool = $sorted->all();

        // 1. Exploit: take top deterministic winners
        for ($i = 0; $i < $exploitCount && !empty($pool); $i++) {
            $picked = array_shift($pool);
            $chosen->push($picked['product']);
        }

        // 2. Explore: weighted probabilistic sampling from remaining candidates
        while ($chosen->count() < $limit && !empty($pool)) {
            $totalWeight = array_sum(array_column($pool, 'score'));
            if ($totalWeight <= 0) {
                $picked = array_shift($pool);
                $chosen->push($picked['product']);
                continue;
            }

            $rand = (mt_rand() / mt_getrandmax()) * $totalWeight;
            $cumulative = 0.0;
            $pickedIndex = 0;

            foreach ($pool as $idx => $item) {
                $cumulative += $item['score'];
                if ($cumulative >= $rand) {
                    $pickedIndex = $idx;
                    break;
                }
            }

            $chosen->push($pool[$pickedIndex]['product']);
            array_splice($pool, $pickedIndex, 1);
        }

        return $this->diversifyByBrand($chosen);
    }

    /**
     * Soft diversity pass: avoid >2 consecutive products from the same brand if alternatives exist.
     */
    private function diversifyByBrand(Collection $products): Collection
    {
        $items = $products->values()->all();
        $result = [];
        $deferred = [];

        foreach ($items as $item) {
            $count = count($result);
            if (
                $count >= 2 &&
                $item->brand_id &&
                $result[$count - 1]->brand_id === $item->brand_id &&
                $result[$count - 2]->brand_id === $item->brand_id
            ) {
                $deferred[] = $item;
            } else {
                $result[] = $item;
            }
        }

        return collect(array_merge($result, $deferred));
    }

    private function hasActiveDiscount(Product $product): bool
    {
        if ($product->original_price && $product->original_price > $product->price) {
            return true;
        }
        if ($product->sale_price && $product->sale_price > 0 && $product->price > $product->sale_price) {
            return true;
        }
        return false;
    }

    private function normalizeTags($tags): array
    {
        if (is_string($tags)) {
            $decoded = json_decode($tags, true);
            $tags = is_array($decoded) ? $decoded : explode(',', $tags);
        }
        if (!is_array($tags)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map(
            fn ($t) => is_string($t) ? strtolower(trim($t)) : '',
            $tags
        ))));
    }

    private function sanitizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($id) => is_numeric($id) ? (int) $id : null,
            $ids
        ))));
    }

    private function formatProductImages(Product $product): Product
    {
        if ($product->relationLoaded('images')) {
            foreach ($product->images as $img) {
                if ($img->image_path && !str_starts_with($img->image_path, 'http')) {
                    $img->image_path = asset('storage/' . $img->image_path);
                }
            }
        }
        return $product;
    }
}
