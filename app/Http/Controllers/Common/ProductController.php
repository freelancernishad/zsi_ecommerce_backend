<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\RecommendationService;
use App\Support\SyncClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    /** Live supplier checks one visitor can start per hour by opening products. */
    private const LIVE_CHECKS_PER_HOUR = 120;

    /**
     * Detail-page visibility: published products, plus supplier-removed
     * products (auto-unpublished with a stamp) which render an
     * "unavailable" state instead of 404. Ordinary admin drafts and
     * archived products never match, so they stay fully hidden.
     */
    private function detailVisibleQuery(array $with = [])
    {
        $query = Product::query();
        if (!empty($with)) {
            $query->with($with);
        }
        return $query->where(function ($q) {
            $q->where('status', 'published');
            if (Product::hasSupplierUnavailableColumns()) {
                $q->orWhere(function ($sq) {
                    $sq->where('status', '!=', 'published')
                        ->whereNotNull('supplier_unavailable_at');
                });
            }
        });
    }

    private function findDetailProduct($idOrSlug, array $with = []): ?Product
    {
        $query = $this->detailVisibleQuery($with);
        return is_numeric($idOrSlug)
            ? $query->find($idOrSlug)
            : $query->where('slug', $idOrSlug)->first();
    }

    /** Similar published products for the unavailable state (never drafts). */
    private function similarProducts(Product $product, int $limit = 8)
    {
        try {
            $items = app(RecommendationService::class)->forProduct($product, null, null, [], $limit);
            return collect($items)
                ->filter(fn ($p) => ($p->status ?? 'published') === 'published' && (int) $p->id !== (int) $product->id)
                ->take($limit)
                ->values();
        } catch (\Throwable $e) {
            return collect();
        }
    }

    /**
     * Stamp the public unavailable flags onto a detail payload. Supplier
     * identity/reason stay hidden; stock is forced to zero so no client
     * can render a buyable state for a removed product.
     */
    private function decorateUnavailable(Product $product): Product
    {
        $unavailable = $product->isSupplierUnavailable();
        $product->setAttribute('is_unavailable', $unavailable);
        $product->setAttribute('is_supplier_unavailable', $unavailable);
        if ($unavailable) {
            $product->setAttribute('stock_quantity', 0);
            $product->setAttribute('continue_selling', false);
            $product->setAttribute('similar_products', $this->similarProducts($product));
        }
        return $product;
    }

    private function hideSupplierFields(Product $product): Product
    {
        return $product->makeHidden([
            'cost_per_item',
            'sync_markup_type',
            'sync_markup_value',
            'amazon_url',
            'amazon_asin',
            'aliexpress_url',
            'aliexpress_product_id',
            'cj_product_id',
            'walmart_item_id',
            'walmart_url',
            'supplier_unavailable_supplier',
            'supplier_unavailable_reason',
        ]);
    }

    /**
     * The text search reads long texts of every product, so it is limited per visitor.
     * The limit is high because the storefront server searches for many shoppers from one address.
     */
    private function searchText(Request $request): string
    {
        $text = $request->has('q') ? mb_substr(trim((string) $request->q), 0, 100) : '';
        if ($text !== '') {
            $key = 'catalog-search:' . \App\Services\TenantDatabaseManager::currentDatabase() . ':' . $request->ip();
            abort_if(\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, 300), 429, 'Too many searches. Please try again in a minute.');
            \Illuminate\Support\Facades\RateLimiter::hit($key, 60);
        }

        return $text;
    }

    public function index(Request $request)
    {
        $query = Product::with([
            'images:id,product_id,image_path',
            'category:id,name,slug,parent_id',
            'category.parent:id,name,slug,parent_id',
            'category.parent.parent:id,name,slug,parent_id',
            'category.parent.parent.parent:id,name,slug,parent_id',
        ])
            ->withCount('variants')
            ->where('status', 'published');

        // Variant-aware search by product name/description AND variant title/options/SKU
        $rawSearchQuery = $this->searchText($request);
        if ($rawSearchQuery !== '') {
            $searchTerm = $this->likePattern($rawSearchQuery);
            $tokens = array_values(array_filter(
                preg_split('/[\s,\/\-]+/', $rawSearchQuery) ?: [],
                fn($t) => mb_strlen(trim((string) $t)) >= 2
            ));
            $query->where(function ($q) use ($searchTerm, $tokens) {
                $q->whereRaw("name LIKE ? ESCAPE '!'", [$searchTerm])
                  ->orWhereRaw("description LIKE ? ESCAPE '!'", [$searchTerm])
                  ->orWhereRaw("short_description LIKE ? ESCAPE '!'", [$searchTerm])
                  ->orWhereHas('variants', function ($vq) use ($searchTerm) {
                      $vq->whereRaw("title LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("combination_label LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("color LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("size LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("sku LIKE ? ESCAPE '!'", [$searchTerm]);
                  });

                // Multi-word variant search (e.g. "Swaddlers Size 3" or "Boean Pink"):
                // every token must match either the product or one of its variants
                if (count($tokens) >= 2 && count($tokens) <= 6) {
                    $q->orWhere(function ($multi) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $like = $this->likePattern($tok);
                            $multi->where(function ($sub) use ($like) {
                                $sub->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                                    ->orWhereRaw("tags LIKE ? ESCAPE '!'", [$like])
                                    ->orWhereHas('variants', function ($vq) use ($like) {
                                        $vq->whereRaw("title LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("combination_label LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("color LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("size LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("sku LIKE ? ESCAPE '!'", [$like]);
                                    });
                            });
                        }
                    });
                }
            });
        }

        // Filter by category slug (supports recursive children and multiple categories)
        if ($request->has('category') && !empty($request->category)) {
            $slugs = array_filter(explode(',', $request->category));
            $categories = \App\Models\Category::with('children')->whereIn('slug', $slugs)->get();
            
            if ($categories->isNotEmpty()) {
                $allCategoryIds = [];
                foreach ($categories as $cat) {
                    $allCategoryIds = array_merge($allCategoryIds, $this->getCategoryIdsRecursive($cat));
                }
                $catIds = array_unique($allCategoryIds);
                $query->where(function($q) use ($catIds) {
                    $q->whereIn('category_id', $catIds)
                      ->orWhereHas('categories', function($sq) use ($catIds) {
                          $sq->whereIn('categories.id', $catIds);
                      });
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // Effective price = what checkout charges: sale_price when set, else price.
        // CAST gives the expression numeric affinity: without it, SQLite
        // compares the string-bound parameter lexicographically
        // ('100' >= '90' is false) and the filter returns wrong rows.
        // CAST works the same on MySQL and SQLite; a bare "+ 0" does not
        // fix SQLite because the expression still has no affinity.
        $effectivePrice = 'CAST((CASE WHEN sale_price IS NOT NULL AND sale_price > 0 THEN sale_price ELSE price END) AS DECIMAL(12,2))';
        if ($request->has('price_min') && is_numeric($request->price_min)) {
            $query->whereRaw("{$effectivePrice} >= ?", [(float) $request->price_min]);
        }
        if ($request->has('price_max') && is_numeric($request->price_max)) {
            $query->whereRaw("{$effectivePrice} <= ?", [(float) $request->price_max]);
        }

        if ($request->has('brand') && !empty($request->brand)) {
             $brands = array_values(array_filter(explode(',', $request->brand)));
             if (!empty($brands)) {
                 if (is_numeric($brands[0])) {
                     $query->whereIn('brand_id', $brands);
                 } else {
                     $brandIds = \App\Models\Brand::whereIn('slug', $brands)->pluck('id');
                     $query->whereIn('brand_id', $brandIds);
                 }
             }
        } elseif ($request->has('brand_id')) {
            $brandIds = array_filter(explode(',', $request->brand_id));
            $query->whereIn('brand_id', $brandIds);
        }

        if ($request->has('rating') && is_numeric($request->rating)) {
            $query->where('rating', '>=', $request->rating);
        }

        if ($request->boolean('in_stock')) {
            $query->where(function ($q) {
                $q->where('continue_selling', true)
                  ->orWhereHas('variants', fn ($vq) => $vq->where('available_quantity', '>', 0))
                  ->orWhere(fn ($pq) => $pq->where('stock_quantity', '>', 0)->doesntHave('variants'));
            });
        }

        if ($request->boolean('is_campaign') || $request->boolean('campaign')) {
            $query->where('is_campaign', true);
        }

        if ($request->has('color') && !empty($request->color)) {
            $colors = array_filter(explode(',', $request->color));
            $query->where(function($q) use ($colors) {
                // Legacy column check
                $q->whereHas('variants', function($qv) use ($colors) {
                    $qv->whereIn('color', $colors);
                })
                // JSON variant_options check
                ->orWhere(function($qj) use ($colors) {
                    $this->applyVariantOptionValues($qj, $colors);
                });
            });
        }

        if ($request->has('size') && !empty($request->size)) {
            $sizes = array_filter(explode(',', $request->size));
            $query->where(function($q) use ($sizes) {
                // Legacy column check
                $q->whereHas('variants', function($qs) use ($sizes) {
                    $qs->whereIn('size', $sizes);
                })
                // JSON variant_options check
                ->orWhere(function($qj) use ($sizes) {
                    $this->applyVariantOptionValues($qj, $sizes);
                });
            });
        }

        // Support for other attributes like 'material' — allowlist only.
        // Unknown params (utm_source, fbclid, gclid, ...) are ignored so
        // ad/share links never break or empty the catalog.
        $allParams = $request->all();
        $reserved = ['category', 'brand', 'brand_id', 'color', 'size', 'sort', 'page', 'limit', 'per_page', 'price_min', 'price_max', 'q', 'rating', 'in_stock', 'is_campaign', 'campaign', 'ids', 'deals', 'tenant', 'session_id', 'seed'];
        $attributeKeys = $this->catalogAttributeKeys();
        foreach ($allParams as $key => $val) {
            if (in_array($key, $reserved, true) || !is_scalar($val) || trim((string) $val) === '') continue;
            if (!isset($attributeKeys[strtolower((string) $key)])) continue;

            $values = array_filter(array_map('trim', explode(',', (string) $val)));
            if (empty($values)) continue;
            $query->where(function ($q) use ($values) {
                $this->applyVariantOptionValues($q, $values);
            });
        }

        if ($request->has('ids') && !empty($request->ids)) {
            $ids = array_map('trim', explode(',', $request->ids));
            $ids = array_filter($ids, 'is_numeric');
            if (!empty($ids)) {
                $query->whereIn('id', $ids);
            }
        }

        // Personalized Sorting (Authenticated user OR guest session_id)
        $personalized = false;
        $userId = auth('user')->id();
        $sessionId = $request->get('session_id') ?: $request->header('X-Session-Id');
        $shouldPersonalize = ($userId || $sessionId) && (!$request->has('sort') || $request->get('sort') === 'recommended');

        if ($shouldPersonalize) {
            $activityFilter = function ($q) use ($userId, $sessionId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                }
                if ($sessionId) {
                    $method = $userId ? 'orWhere' : 'where';
                    $q->$method('session_id', $sessionId);
                }
            };

            // 1. Category Interest (Weight 30)
            $topCategories = \App\Models\UserActivity::where($activityFilter)
                ->where('activity_type', 'view_category')
                ->whereNotNull('entity_id')
                ->select('entity_id', DB::raw('count(*) as count'))
                ->groupBy('entity_id')
                ->orderBy('count', 'desc')
                ->limit(3)
                ->pluck('entity_id')
                ->toArray();

            // 2. Keyword Interest (Weight 50) - Looking at last 10 searches
            $recentKeywords = \App\Models\UserActivity::where($activityFilter)
                ->where('activity_type', 'search')
                ->latest()
                ->limit(10)
                ->pluck('metadata')
                ->flatMap(fn($meta) => is_array($meta['keywords'] ?? null) ? $meta['keywords'] : [($meta['keywords'] ?? null)])
                ->map(fn($k) => is_string($k) ? trim($k) : null)
                ->filter(fn($k) => $k !== null && $k !== '' && mb_strlen($k) <= 80)
                ->unique()
                ->take(10)
                ->toArray();

            // 3. Tag interest (Weight 10 per tag match) - From last 20 product views
            $recentTags = \App\Models\UserActivity::where($activityFilter)
                ->where('activity_type', 'view_product')
                ->latest()
                ->limit(20)
                ->pluck('metadata')
                ->flatMap(fn($meta) => $meta['tags'] ?? [])
                ->countBy()
                ->sortDesc()
                ->take(5)
                ->keys()
                ->toArray();

            $rawOrder = [];
            $rawBindings = [];

            if (!empty($topCategories)) {
                $topCategoryIds = array_values(array_map('intval', $topCategories));
                $placeholders = implode(',', array_fill(0, count($topCategoryIds), '?'));
                $rawOrder[] = "(CASE WHEN category_id IN ({$placeholders}) THEN 30 ELSE 0 END)";
                foreach ($topCategoryIds as $catId) {
                    $rawBindings[] = $catId;
                }
            }

            if (!empty($recentKeywords)) {
                $keywordCase = "";
                foreach ($recentKeywords as $keyword) {
                    $keywordCase .= "WHEN name LIKE ? ESCAPE '!' THEN 50 ";
                    $rawBindings[] = $this->likePattern((string) $keyword);
                }
                $rawOrder[] = "(CASE {$keywordCase} ELSE 0 END)";
            }

            if (!empty($recentTags)) {
                $tagCases = [];
                foreach ($recentTags as $tag) {
                    if (DB::connection()->getDriverName() === 'sqlite') {
                        $tagCases[] = "(CASE WHEN LOWER(tags) LIKE ? ESCAPE '!' THEN 10 ELSE 0 END)";
                        $rawBindings[] = $this->likePattern(strtolower((string) $tag));
                    } else {
                        $tagCases[] = "(CASE WHEN JSON_CONTAINS(LOWER(tags), ?) THEN 10 ELSE 0 END)";
                        $rawBindings[] = json_encode(strtolower((string) $tag));
                    }
                }
                $rawOrder[] = "(" . implode(' + ', $tagCases) . ")";
            }

            if (!empty($rawOrder)) {
                $personalized = true;
            }
        }
    

        if ($request->get('sort') === 'deals' || $request->boolean('deals')) {
            $query->where(function ($q) {
                $q->whereColumn('original_price', '>', 'price')
                  ->orWhere(function ($sq) {
                      $sq->whereNotNull('sale_price')
                         ->where('sale_price', '>', 0)
                         ->whereColumn('price', '>', 'sale_price');
                  });
            });
        }

        // Standard Sorting (Secondary or Primary if no personalization)
        $sort = $request->get('sort');
        switch ($sort) {
            case 'deals':
                $query->orderByRaw('CASE 
                    WHEN original_price > price THEN (original_price - price) / original_price 
                    WHEN price > sale_price AND sale_price > 0 THEN (price - sale_price) / price 
                    ELSE 0 END DESC')
                    ->orderBy('id', 'desc');
                break;
            case 'newest':         $query->orderBy('created_at', 'desc')->orderBy('id', 'desc'); break;
            case 'oldest':         $query->orderBy('created_at', 'asc')->orderBy('id', 'desc'); break;
            case 'price_asc':      $query->orderByRaw('CAST((CASE WHEN sale_price IS NOT NULL AND sale_price > 0 THEN sale_price ELSE price END) AS DECIMAL(12,2)) ASC')->orderBy('id', 'desc'); break;
            case 'price_desc':     $query->orderByRaw('CAST((CASE WHEN sale_price IS NOT NULL AND sale_price > 0 THEN sale_price ELSE price END) AS DECIMAL(12,2)) DESC')->orderBy('id', 'desc'); break;
            case 'rating_desc':    $query->orderBy('rating', 'desc')->orderBy('id', 'desc'); break;
            case 'best_selling':   $query->withCount('orderItems')->orderBy('order_items_count', 'desc')->orderBy('id', 'desc'); break;
            case 'recommended':
            default:
                // Time-windowed / seeded deterministic ranking: refreshes every 15s on reload
                // while keeping pagination (page 1 -> page 2 -> ...) duplicate-free.
                $seed = $request->filled('seed')
                    ? abs((int) $request->input('seed'))
                    : (int) (crc32(now()->format('Y-m-d') . '|' . (string) config('app.key')) & 0x7fffffff);
                $multiplier = ((($seed * 1103515245) + 12345) & 0x7fffffff) | 1;
                $inStockExpr = "(CASE WHEN stock_quantity > 0 OR continue_selling = 1 THEN 1 ELSE 0 END)";
                $shuffleExpr = "(((id + 17) * ?) % 2147483647)";

                if ($personalized && !empty($rawOrder)) {
                    $personalExpr = "(" . implode(' + ', $rawOrder) . ")";
                    $query->orderByRaw("{$inStockExpr} DESC")
                          ->orderByRaw("{$personalExpr} DESC", $rawBindings)
                          ->orderByRaw("{$shuffleExpr} DESC", [$multiplier])
                          ->orderBy('id', 'desc');
                } else {
                    $query->orderByRaw("{$inStockExpr} DESC")
                          ->orderByRaw("{$shuffleExpr} DESC", [$multiplier])
                          ->orderBy('id', 'desc');
                }
                break; 
        }

        $rawLimit = $request->get('limit', $request->get('per_page', 24));
        $limit = is_numeric($rawLimit) ? max(1, min(100, (int) $rawLimit)) : 24;
        $products = $this->paginateByIds($query, $limit, $sort === 'best_selling');

        $hiddenFields = [
            'description',
            'short_description',
            'specifications',
            'meta_title',
            'meta_description',
            'meta_keywords',
            'cost_per_item',
            'sync_markup_type',
            'sync_markup_value',
            'amazon_url',
            'amazon_asin',
            'aliexpress_url',
            'aliexpress_product_id',
            'cj_product_id',
            'walmart_item_id',
            'walmart_url',
        ];
        $this->alignProductCardsToVariants($products->getCollection(), $rawSearchQuery !== '' ? $rawSearchQuery : null);

        $products->getCollection()->each(function ($p) use ($hiddenFields) {
            $p->makeHidden($hiddenFields);
            if ($p->relationLoaded('images')) {
                $p->setRelation('images', $p->images->take(2)->values());
            }
        });

        return response()->json([
            'status' => 'success',
            'data'   => $products
        ]);
    }

    /**
     * Same result as paginate(), but filters and sorts ids once, for both the
     * total and the page, and then loads the rows of that page. paginate() runs
     * the filters twice and sorts full rows with long descriptions.
     */
    private function paginateByIds($query, int $limit, bool $sortsByComputedColumn)
    {
        if ($sortsByComputedColumn) {
            return $query->paginate($limit);
        }
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage();
        $allIds = $query->clone()->toBase()->select('products.id')->pluck('id');
        $total = $allIds->count();
        $ids = $allIds->forPage($page, $limit)->values()->all();
        $rows = $ids
            ? $query->clone()->whereIn('products.id', $ids)->reorder()->get()->sortBy(fn ($p) => array_search($p->id, $ids))->values()
            : $query->getModel()->newCollection();

        return new \Illuminate\Pagination\LengthAwarePaginator($rows, $total, $limit, $page, [
            'path' => \Illuminate\Pagination\Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    public function suggestions(Request $request)
    {
        $query = Product::with([
            'images' => function($q) {
                $q->select('id', 'product_id', 'image_path')->limit(1);
            },
            'category:id,name,slug,parent_id',
            'category.parent:id,name,slug,parent_id',
            'category.parent.parent:id,name,slug,parent_id',
            'category.parent.parent.parent:id,name,slug,parent_id',
        ])
        ->where('status', 'published')
        ->select('id', 'name', 'slug', 'sku', 'price', 'original_price', 'category_id', 'rating', 'variant_options', 'continue_selling');

        $rawSearchQuery = $this->searchText($request);
        if ($rawSearchQuery !== '') {
            $searchTerm = $this->likePattern($rawSearchQuery);
            $tokens = array_values(array_filter(
                preg_split('/[\s,\/\-]+/', $rawSearchQuery) ?: [],
                fn($t) => mb_strlen(trim((string) $t)) >= 2
            ));
            $query->where(function ($q) use ($searchTerm, $tokens) {
                $q->whereRaw("name LIKE ? ESCAPE '!'", [$searchTerm])
                  ->orWhereRaw("tags LIKE ? ESCAPE '!'", [$searchTerm])
                  ->orWhereHas('variants', function ($vq) use ($searchTerm) {
                      $vq->whereRaw("title LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("combination_label LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("color LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("size LIKE ? ESCAPE '!'", [$searchTerm])
                         ->orWhereRaw("sku LIKE ? ESCAPE '!'", [$searchTerm]);
                  });

                if (count($tokens) >= 2 && count($tokens) <= 6) {
                    $q->orWhere(function ($multi) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $like = $this->likePattern($tok);
                            $multi->where(function ($sub) use ($like) {
                                $sub->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                                    ->orWhereRaw("tags LIKE ? ESCAPE '!'", [$like])
                                    ->orWhereHas('variants', function ($vq) use ($like) {
                                        $vq->whereRaw("title LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("combination_label LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("color LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("size LIKE ? ESCAPE '!'", [$like])
                                           ->orWhereRaw("sku LIKE ? ESCAPE '!'", [$like]);
                                    });
                            });
                        }
                    });
                }
            });
        }

        $products = $query->limit(8)->get();
        $this->alignProductCardsToVariants($products, $rawSearchQuery !== '' ? $rawSearchQuery : null);
        $products->each(fn($p) => $p->makeHidden([
            'variant_options', 'continue_selling', 'cost_per_item',
            'sync_markup_type', 'sync_markup_value', 'amazon_url', 'amazon_asin',
            'aliexpress_url', 'aliexpress_product_id', 'cj_product_id',
            'walmart_item_id', 'walmart_product_url',
        ]));

        return response()->json([
            'status' => 'success',
            'data'   => $products
        ]);
    }

    /**
     * Align each multi-variant product card's title, price, image, and matched_variant_sku
     * to ONE consistent variant:
     * - When a search query specifically matches a variant (e.g. "Swaddlers Size 3" or "Boean Pink"),
     *   picks that best-matching variant so title, image, price, and link (?sku=...) all agree.
     * - Otherwise picks the lowest-priced in-stock variant (matching products.price) so cards never
     *   show one variant's title alongside a different variant's price.
     * Unsets the variants relation afterward so listing responses remain slim.
     */
    protected function alignProductCardsToVariants($products, ?string $searchQuery = null): void
    {
        if ($products->isEmpty()) {
            return;
        }

        $products->load([
            'variants:id,product_id,sku,title,combination_label,color,size,price,discount_price,image,available_quantity,stock',
        ]);

        $titleResolver = app(\App\Services\AmazonVariantTitleResolver::class);
        $queryLower = mb_strtolower(trim((string) $searchQuery));
        $queryTokens = $queryLower !== ''
            ? array_values(array_filter(
                preg_split('/[\s,\/\-]+/', $queryLower) ?: [],
                fn($t) => mb_strlen(trim((string) $t)) >= 2
            ))
            : [];

        $usedCardImages = [];
        $usedCardSkus = [];

        foreach ($products as $p) {
            $variants = $p->relationLoaded('variants') ? $p->variants : collect();
            if ($variants->count() <= 1) {
                $p->unsetRelation('variants');
                continue;
            }

            $allowOos = (int) ($p->continue_selling ?? 0) === 1;
            $inStock = $variants->filter(fn($v) => max((int) ($v->available_quantity ?? 0), (int) ($v->stock ?? 0)) > 0);
            $pool = (!$allowOos && $inStock->isNotEmpty()) ? $inStock : $variants;

            $effectivePrice = function ($v): float {
                $disc = (float) ($v->discount_price ?? 0);
                $base = (float) ($v->price ?? 0);
                return ($disc > 0 && ($base <= 0 || $disc < $base)) ? $disc : $base;
            };

            $selectedVariant = null;

            // Option 2: Variant-specific search match (only when query differentiates a variant from siblings)
            if (!empty($queryTokens)) {
                $scores = [];
                foreach ($pool as $v) {
                    $haystack = mb_strtolower(trim(implode(' ', array_filter([
                        (string) ($v->combination_label ?? ''),
                        (string) ($v->color ?? ''),
                        (string) ($v->size ?? ''),
                        (string) ($v->sku ?? ''),
                    ]))));
                    $titleHay = mb_strtolower((string) ($v->title ?? ''));
                    $score = 0;
                    if ($queryLower !== '' && $haystack !== '' && str_contains($haystack, $queryLower)) {
                        $score += 10;
                    }
                    foreach ($queryTokens as $tok) {
                        if ($haystack !== '' && preg_match('/(?<![a-z0-9])' . preg_quote($tok, '/') . '(?![a-z0-9])/i', $haystack)) {
                            $score += 3;
                        } elseif ($titleHay !== '' && preg_match('/(?<![a-z0-9])' . preg_quote($tok, '/') . '(?![a-z0-9])/i', $titleHay)) {
                            $score += 1;
                        }
                    }
                    $scores[$v->id] = $score;
                }
                $maxScore = !empty($scores) ? max($scores) : 0;
                $minScore = !empty($scores) ? min($scores) : 0;
                if ($maxScore > 0 && $maxScore > $minScore) {
                    $topCandidates = $pool->filter(fn($v) => ($scores[$v->id] ?? 0) === $maxScore);
                    $selectedVariant = $topCandidates
                        ->sortBy(fn($v) => $effectivePrice($v) > 0 ? $effectivePrice($v) : PHP_FLOAT_MAX)
                        ->first();
                }
            }

            // Option 1 (Top 1–3 Lowest Variant Smart Picker):
            // Pick from the 1st–3rd lowest-priced in-stock variants, avoiding duplicate images/SKUs
            // already used by earlier cards on the same page so sibling cards look varied & accurate.
            if (!$selectedVariant) {
                $sortedTop3 = $pool
                    ->sortBy(fn($v) => $effectivePrice($v) > 0 ? $effectivePrice($v) : PHP_FLOAT_MAX)
                    ->values()
                    ->take(3);

                $selectedVariant = $sortedTop3->first(function ($v) use ($usedCardImages, $usedCardSkus) {
                    $img = trim((string) ($v->image ?? ''));
                    $sku = strtoupper(trim((string) ($v->sku ?? '')));
                    $imgUsed = $img !== '' && isset($usedCardImages[$img]);
                    $skuUsed = $sku !== '' && isset($usedCardSkus[$sku]);
                    return !$imgUsed && !$skuUsed;
                });

                if (!$selectedVariant && $sortedTop3->isNotEmpty()) {
                    $idx = ((int) $p->id) % $sortedTop3->count();
                    $selectedVariant = $sortedTop3->get($idx) ?: $sortedTop3->first();
                }
            }

            if ($selectedVariant) {
                $vPrice = $effectivePrice($selectedVariant);
                if ($vPrice > 0) {
                    $p->price = number_format($vPrice, 2, '.', '');
                }

                $siblingDims = $titleResolver->extractSiblingOptionsByDimension($p);
                $optVals = $titleResolver->extractVariantOptionValues($selectedVariant);
                $resolved = $titleResolver->resolve(
                    $selectedVariant->title ?: null,
                    (string) ($p->name ?? ''),
                    $optVals,
                    $siblingDims
                );
                if (!empty($resolved['title'])) {
                    $p->name = $resolved['title'];
                }

                if (!empty($selectedVariant->sku)) {
                    $p->setAttribute('matched_variant_sku', (string) $selectedVariant->sku);
                    $usedCardSkus[strtoupper(trim((string) $selectedVariant->sku))] = true;
                }

                $vImg = trim((string) ($selectedVariant->image ?? ''));
                if ($vImg !== '' && $p->relationLoaded('images')) {
                    $usedCardImages[$vImg] = true;
                    $existingImgs = $p->images->filter(fn($img) => trim((string) $img->image_path) !== $vImg)->values();
                    $lead = new \App\Models\ProductImage(['product_id' => $p->id, 'image_path' => $vImg]);
                    $p->setRelation('images', collect([$lead])->merge($existingImgs)->take(2)->values());
                }
            }

            $p->unsetRelation('variants');
        }
    }

    /**
     * Resolve a storefront URL path (e.g. "accessories/bag-purses" or
     * "accessories/bag-purses/corduroy-tote-bag") in a single API call,
     * with full-path disambiguation if a category and product share a slug.
     */
    public function resolvePath(Request $request)
    {
        $rawPath = trim((string) $request->query('path', ''), " \t\n\r\0\x0B/");
        if ($rawPath === '') {
            return response()->json([
                'status' => 'error',
                'type' => 'not_found',
                'message' => 'Path not found',
            ], 404);
        }

        $segments = array_values(array_filter(
            explode('/', $rawPath),
            fn ($s) => $s !== ''
        ));

        if (empty($segments)) {
            return response()->json([
                'status' => 'error',
                'type' => 'not_found',
                'message' => 'Path not found',
            ], 404);
        }

        $requestedPath = '/' . implode('/', $segments);
        $lastSegment = $segments[count($segments) - 1];

        $category = \App\Models\Category::where('slug', $lastSegment)
            ->with([
                'parent:id,name,slug,parent_id',
                'parent.parent:id,name,slug,parent_id',
                'parent.parent.parent:id,name,slug,parent_id',
            ])
            ->first();

        $productStub = $this->detailVisibleQuery()
            ->where('slug', $lastSegment)
            ->select('id', 'slug', 'category_id', 'status')
            ->with([
                'category:id,name,slug,parent_id',
                'category.parent:id,name,slug,parent_id',
                'category.parent.parent:id,name,slug,parent_id',
                'category.parent.parent.parent:id,name,slug,parent_id',
            ])
            ->first();

        if (!$category && !$productStub) {
            return response()->json([
                'status' => 'error',
                'type' => 'not_found',
                'message' => 'Not found',
            ], 404);
        }

        $buildCategorySlugs = function ($cat): array {
            $slugs = [];
            $visited = [];
            $cur = $cat;
            while ($cur && !isset($visited[$cur->id])) {
                $visited[$cur->id] = true;
                if (!empty($cur->slug)) {
                    array_unshift($slugs, $cur->slug);
                }
                $cur = $cur->relationLoaded('parent') ? $cur->parent : null;
            }
            return $slugs;
        };

        $categorySlugs = $category ? $buildCategorySlugs($category) : [];
        $categoryCanonical = $category ? '/' . implode('/', $categorySlugs) : null;

        $productCategorySlugs = ($productStub && $productStub->category)
            ? $buildCategorySlugs($productStub->category)
            : [];
        $productCanonical = $productStub
            ? '/' . implode('/', array_merge($productCategorySlugs, [$productStub->slug]))
            : null;

        // Disambiguate when both a category and a product share the same slug
        $chosenType = null;
        if ($category && $productStub) {
            if ($requestedPath === $productCanonical) {
                $chosenType = 'product';
            } elseif ($requestedPath === $categoryCanonical) {
                $chosenType = 'category';
            } elseif (count($segments) > count($categorySlugs)) {
                $chosenType = 'product';
            } else {
                $chosenType = 'category';
            }
        } elseif ($category) {
            $chosenType = 'category';
        } else {
            $chosenType = 'product';
        }

        if ($chosenType === 'category') {
            $category->load(['children' => function ($query) {
                $query->where('status', 'active')
                    ->orderBy('home_order', 'asc')
                    ->orderBy('created_at', 'desc');
            }]);

            return response()->json([
                'status' => 'success',
                'type' => 'category',
                'canonical_path' => $categoryCanonical,
                'data' => $category,
            ]);
        }

        $product = $this->detailVisibleQuery(['images', 'category.parent.parent.parent', 'brand', 'variants', 'reviews' => fn ($q) => $q->where('status', 'active')->with('user:id,name')->latest()->limit(50)])
            ->findOrFail($productStub->id);

        $this->hideSupplierFields($product);
        $this->decorateUnavailable($product);

        return response()->json([
            'status' => 'success',
            'type' => 'product',
            'canonical_path' => $productCanonical,
            'is_unavailable' => (bool) $product->is_unavailable,
            'data' => $this->attachSyncTimestampsUtc($product),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function show($idOrSlug)
    {
        $product = $this->findDetailProduct($idOrSlug, ['images', 'category.parent.parent.parent', 'brand', 'variants', 'reviews' => fn ($q) => $q->where('status', 'active')->with('user:id,name')->latest()->limit(50)]);
        if (!$product) {
            abort(404);
        }

        $this->hideSupplierFields($product);
        $this->decorateUnavailable($product);

        return response()->json([
            'status' => 'success',
            'is_unavailable' => (bool) $product->is_unavailable,
            'data' => $this->attachSyncTimestampsUtc($product)
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Each live check costs the store money, so one visitor gets a fixed number per
     * hour. Over the limit the page simply shows the saved price and stock.
     */
    private function syncForVisitor(Request $request, Product $product, string $stage, array $excludeAsins = [], ?int $variantId = null): array
    {
        $key = 'view-sync:' . (\App\Services\TenantDatabaseManager::currentDatabase() ?: 'default') . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, self::LIVE_CHECKS_PER_HOUR)) {
            return ['synced' => false, 'reason' => 'visitor_limit_reached', 'stage' => $stage, 'has_remaining' => false];
        }

        $result = app(\App\Services\InventorySyncService::class)->syncProductOnDetailView($product, $stage, $excludeAsins, $variantId);

        // Every answer given without asking the supplier carries a reason, except these.
        $reason = $result['reason'] ?? null;
        if ($reason === null || in_array($reason, ['unavailable_batch_empty', 'unavailable_sync_error', 'variant_gallery_populated'], true)) {
            RateLimiter::hit($key, 3600);
        }

        return $result;
    }

    /**
     * Lightweight endpoint for Quick View / "+ Option" modal:
     * triggers primary JIT sync (if applicable) and returns only variant & pricing data.
     */
    public function options(Request $request, $idOrSlug)
    {
        $product = $this->findDetailProduct($idOrSlug, ['images:id,product_id,image_path', 'variants']);
        if (!$product) {
            abort(404);
        }

        $synced = false;
        try {
            $syncResult = $this->syncForVisitor($request, $product, 'primary');
            if (!empty($syncResult['synced'])) {
                $synced = true;
            }
            $product->refresh();
            $product->load(['images:id,product_id,image_path', 'variants']);
        } catch (\Throwable $e) {
            // Fall back gracefully to stored variants/pricing if live sync fails
        }

        $unavailable = $product->isSupplierUnavailable();

        return response()->json([
            'status' => 'success',
            'synced' => $synced,
            'data' => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'price' => $product->price,
                'original_price' => $product->original_price,
                'sale_price' => $product->sale_price,
                'is_unavailable' => $unavailable,
                'is_supplier_unavailable' => $unavailable,
                'stock_quantity' => $unavailable ? 0 : $product->stock_quantity,
                'continue_selling' => $unavailable ? false : $product->continue_selling,
                'variant_options' => $product->variant_options,
                'default_variant_id' => self::defaultVariantId($product),
                'variants' => $product->variants,
                'images' => $product->images->take(5)->values(),
            ],
        ]);
    }

    /**
     * Dynamic product-page recommendations (Co-purchase, Co-view, Similarity + Exploration).
     */
    public function recommendations(Request $request, $idOrSlug, RecommendationService $recommender)
    {
        // Supplier-unavailable products still get similar-product suggestions.
        $product = $this->findDetailProduct($idOrSlug);
        if (!$product) {
            abort(404);
        }

        $userId = auth('user')->id();
        $sessionId = $request->get('session_id') ?: $request->header('X-Session-Id');
        $excludeIds = $this->parseCsvIds($request->get('exclude_ids', ''));
        $limit = max(1, min(30, (int) $request->get('limit', 10)));

        $items = $recommender->forProduct($product, $userId, $sessionId, $excludeIds, $limit);

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    /**
     * Dynamic personalized + trending feed ("Recommended For You").
     */
    public function recommendedForYou(Request $request, RecommendationService $recommender)
    {
        $userId = auth('user')->id();
        $sessionId = $request->get('session_id') ?: $request->header('X-Session-Id');
        $recentIds = $this->parseCsvIds($request->get('recent_ids', ''));
        $excludeIds = $this->parseCsvIds($request->get('exclude_ids', ''));
        $limit = max(1, min(30, (int) $request->get('limit', 12)));

        $items = $recommender->forUser($userId, $sessionId, $recentIds, $excludeIds, $limit);

        return response()->json([
            'status' => 'success',
            'data' => $items,
        ]);
    }

    public static function defaultVariantId(Product $product): ?int
    {
        if (!$product->relationLoaded('variants') || !$product->variants) return null;
        $variants = $product->variants;
        $available = $variants->filter(fn ($v) => (int) ($v->available_quantity ?? $v->stock ?? 0) > 0 || !empty($v->is_available));
        $pool = $available->isNotEmpty() ? $available : $variants;
        if ($pool->isEmpty()) return null;
        $target = (float) ($product->sale_price ?: $product->price ?: 0);
        $best = $pool->sortBy(fn ($v) => abs(((float) ($v->price ?? 0)) - $target))->first();
        return $best ? (int) $best->id : null;
    }

    private function attachSyncTimestampsUtc(Product $product): Product
    {
        $product->setAttribute('default_variant_id', self::defaultVariantId($product));
        $product->setAttribute('amazon_synced_at_utc', SyncClock::toIsoUtc($product->amazon_synced_at));
        $product->setAttribute('cj_synced_at_utc', SyncClock::toIsoUtc($product->cj_synced_at));
        $product->setAttribute('aliexpress_synced_at_utc', SyncClock::toIsoUtc($product->aliexpress_synced_at));
        $product->setAttribute('walmart_synced_at_utc', SyncClock::toIsoUtc($product->walmart_synced_at));

        if ($product->relationLoaded('variants') && $product->variants) {
            foreach ($product->variants as $variant) {
                if (isset($variant->last_synced_at)) {
                    $variant->setAttribute('last_synced_at_utc', SyncClock::toIsoUtc($variant->last_synced_at));
                }
            }
        }

        return $product;
    }

    private function parseCsvIds(?string $csv): array
    {
        if (!$csv) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $csv)), 'is_numeric'));
    }

    /**
     * Trigger supplier sync / auto-repair ONLY when an actual customer opens the single Product Details page.
     * Kept separate from GET show() so Next.js <Link> prefetching, SEO bots, and QuickView do not trigger syncs.
     */
    public function syncOnDetailView(Request $request, $idOrSlug)
    {
        // Supplier-unavailable products are included so a later visit can
        // re-check the supplier and restore the product if it returns.
        $product = $this->findDetailProduct($idOrSlug, ['variants', 'images']);
        if (!$product) {
            abort(404);
        }

        $rawStage = (string) $request->input('stage', 'full');
        $stage = in_array($rawStage, ['full', 'primary', 'remaining', 'variant', 'unavailable'], true) ? $rawStage : 'full';
        $rawExclude = $request->input('exclude_asins');
        $excludeAsins = is_array($rawExclude)
            ? array_values(array_filter(array_map(fn($a) => strtoupper(trim((string) $a)), $rawExclude)))
            : [];
        $variantId = $request->filled('variant_id') ? (int) $request->input('variant_id') : null;

        try {
            $syncResult = $this->syncForVisitor($request, $product, $stage, $excludeAsins, $variantId);
            $product->refresh();
            $unavailable = $product->isSupplierUnavailable() || !empty($syncResult['unavailable']);

            if (!empty($syncResult['synced']) || $unavailable) {
                $product->load(['images', 'category.parent.parent.parent', 'brand', 'variants', 'reviews' => fn ($q) => $q->where('status', 'active')->with('user:id,name')->latest()->limit(50)]);
                $this->hideSupplierFields($product);
                $this->decorateUnavailable($product);

                return response()->json([
                    'status' => 'success',
                    'synced' => !empty($syncResult['synced']),
                    'is_unavailable' => $unavailable,
                    'repaired' => !empty($syncResult['repaired']),
                    'stage' => $syncResult['stage'] ?? $stage,
                    'has_remaining' => $unavailable ? false : !empty($syncResult['has_remaining']),
                    'synced_asins' => $syncResult['synced_asins'] ?? [],
                    'checked_asins' => $syncResult['checked_asins'] ?? ($syncResult['synced_asins'] ?? []),
                    'synced_variant_ids' => $syncResult['synced_variant_ids'] ?? [],
                    'reason' => $unavailable ? 'supplier_unavailable' : ($syncResult['reason'] ?? null),
                    'data' => $this->attachSyncTimestampsUtc($product),
                ]);
            }

            return response()->json([
                'status' => 'success',
                'synced' => false,
                'is_unavailable' => false,
                'stage' => $syncResult['stage'] ?? $stage,
                'has_remaining' => !empty($syncResult['has_remaining']),
                'synced_asins' => $syncResult['synced_asins'] ?? [],
                'checked_asins' => $syncResult['checked_asins'] ?? [],
                'synced_variant_ids' => $syncResult['synced_variant_ids'] ?? [],
                'reason' => $syncResult['reason'] ?? null,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("On-view supplier sync skipped for product #{$product->id}: " . $e->getMessage());
            return response()->json([
                'status' => 'success',
                'synced' => false,
                'stage' => $stage,
                'has_remaining' => false,
                'reason' => 'sync_error',
            ]);
        }
    }

    public function getFilters()
    {
        $cacheKey = 'catalog:filters:' . preg_replace('/[^a-zA-Z0-9_-]/','_', (string) (\App\Services\TenantDatabaseManager::currentDatabase() ?: 'default'));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['status' => 'success', 'data' => $cached]);
        }
        $categories = \App\Models\Category::where('status', 'active')->whereNull('parent_id')->with('children')->get();
        $brands = \App\Models\Brand::where('status', 'active')->get();
        
        // 1. Get legacy variants from product_variants columns (fallback)
        $legacyColors = \App\Models\ProductVariant::whereHas('product', fn($q) => $q->where('status', 'published'))
            ->whereNotNull('color')->distinct()->pluck('color')->filter()->toArray();
        $legacySizes = \App\Models\ProductVariant::whereHas('product', fn($q) => $q->where('status', 'published'))
            ->whereNotNull('size')->distinct()->pluck('size')->filter()->toArray();
        
        // 2. Get dynamic variants from product-level JSON 'variant_options'
        $allVariantOptions = \App\Models\Product::where('status', 'published')
            ->whereNotNull('variant_options')->pluck('variant_options');
        
        $variantFilters = [];
        
        // Seed with legacy values
        if (!empty($legacyColors)) $variantFilters['Color'] = array_values(array_unique($legacyColors));
        if (!empty($legacySizes)) $variantFilters['Size'] = array_values(array_unique($legacySizes));

        foreach ($allVariantOptions as $options) {
            if (!is_array($options)) continue;
            
            foreach ($options as $opt) {
                $name = $opt['name'] ?? null;
                $values = $opt['values'] ?? [];
                if (!$name || empty($values)) continue;
                
                // Use the exact name from database for the filter group
                if (!isset($variantFilters[$name])) {
                    $variantFilters[$name] = [];
                }
                
                // Normalize values to Title Case to prevent duplicates (e.g. 'black' vs 'Black')
                $normalizedValues = array_map(function($v) {
                    return mb_convert_case(trim($v), MB_CASE_TITLE, "UTF-8");
                }, $values);

                $variantFilters[$name] = array_values(array_unique(array_merge($variantFilters[$name], $normalizedValues)));
            }
        }

        // Final cleanup for each group: normalize existing legacy values too
        foreach ($variantFilters as $key => $vals) {
            $variantFilters[$key] = array_values(array_unique(array_map(function($v) {
                return mb_convert_case(trim($v), MB_CASE_TITLE, "UTF-8");
            }, $vals)));
        }

        // 3. Get Price Bounds (Min/Max) for Slider
        $minPrice = (float) \App\Models\Product::where('status', 'published')->min('price') ?: 0;
        $maxPrice = (float) \App\Models\Product::where('status', 'published')->max('price') ?: 1000;

        $data = [
            'categories' => $categories,
            'brands'      => $brands,
            'variant_filters' => $variantFilters,
            'min_price' => floor($minPrice),
            'max_price' => ceil($maxPrice),
        ];
        Cache::put($cacheKey, $data, now()->addMinutes(5));
        return response()->json(['status' => 'success', 'data' => $data]);
    }

    /**
     * Real catalog attribute names, from published products' variant_options
     * (same source getFilters() uses). Lowercase name => original name.
     * Anything not in this list (utm_source, fbclid, ...) is ignored.
     */
    private function catalogAttributeKeys(): array
    {
        return Cache::remember('catalog:attribute-keys:' . preg_replace('/[^a-zA-Z0-9_-]/','_', (string) (\App\Services\TenantDatabaseManager::currentDatabase() ?: 'default')), now()->addMinutes(10), function () {
            $keys = [];
            Product::where('status', 'published')
                ->whereNotNull('variant_options')
                ->pluck('variant_options')
                ->each(function ($options) use (&$keys) {
                    if (!is_array($options)) {
                        return;
                    }
                    foreach ($options as $opt) {
                        $name = trim((string) ($opt['name'] ?? ''));
                        if ($name !== '') {
                            $keys[strtolower($name)] = $name;
                        }
                    }
                });
            return $keys;
        });
    }

    /**
     * Match any of $values inside variant_options values, on MySQL and
     * SQLite alike (JSON_SEARCH does not exist on SQLite).
     * Adds orWhere conditions to the given query builder.
     */
    private function applyVariantOptionValues($query, array $values): void
    {
        $isMysql = DB::connection()->getDriverName() === 'mysql';
        foreach ($values as $v) {
            $value = strtolower(trim((string) $v));
            if ($value === '') {
                continue;
            }
            if ($isMysql) {
                $query->orWhereRaw("JSON_SEARCH(LOWER(variant_options), 'one', ?, NULL, '$[*].values') IS NOT NULL", [$value]);
            } else {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
                $query->orWhereRaw("LOWER(variant_options) LIKE ? ESCAPE '!'", ['%"' . $escaped . '"%']);
            }
        }
    }

    /** Escape LIKE wildcards so user input matches literally (ESCAPE '!'). */
    private function likePattern(string $value): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value) . '%';
    }

    private function getCategoryIdsRecursive($category)
    {
        $ids = [$category->id];
        foreach ($category->children as $child) {
            $ids = array_merge($ids, $this->getCategoryIdsRecursive($child));
        }
        return $ids;
    }
}
