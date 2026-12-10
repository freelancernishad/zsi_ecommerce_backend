<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\RecommendationService;
use App\Support\SyncClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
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

        // Search by name or description
        if ($request->has('q') && !empty($request->q)) {
            $searchTerm = '%' . $request->q . '%';
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'like', $searchTerm)
                  ->orWhere('description', 'like', $searchTerm)
                  ->orWhere('short_description', 'like', $searchTerm);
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

        if ($request->has('price_min') && is_numeric($request->price_min)) {
            $query->where('price', '>=', $request->price_min);
        }
        if ($request->has('price_max') && is_numeric($request->price_max)) {
            $query->where('price', '<=', $request->price_max);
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
            $query->where('stock_quantity', '>', 0);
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
                    foreach ($colors as $c) {
                        $qj->orWhereRaw("JSON_SEARCH(LOWER(variant_options), 'one', ?, NULL, '$[*].values') IS NOT NULL", [strtolower(trim($c))]);
                    }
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
                    foreach ($sizes as $s) {
                        $qj->orWhereRaw("JSON_SEARCH(LOWER(variant_options), 'one', ?, NULL, '$[*].values') IS NOT NULL", [strtolower(trim($s))]);
                    }
                });
            });
        }

        // Support for other attributes like 'material'
        $allParams = $request->all();
        $reserved = ['category', 'brand', 'brand_id', 'color', 'size', 'sort', 'page', 'limit', 'per_page', 'price_min', 'price_max', 'q', 'rating', 'in_stock', 'ids', 'deals', 'tenant', 'session_id', 'seed'];
        foreach ($allParams as $key => $val) {
            if (in_array($key, $reserved) || empty($val)) continue;
            
            $values = array_filter(explode(',', $val));
            $query->where(function($q) use ($values) {
                foreach ($values as $v) {
                    $q->orWhereRaw("JSON_SEARCH(LOWER(variant_options), 'one', ?, NULL, '$[*].values') IS NOT NULL", [strtolower(trim($v))]);
                }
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
                ->map(fn($meta) => $meta['keywords'] ?? null)
                ->filter()
                ->unique()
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
                    $keywordCase .= "WHEN name LIKE ? THEN 50 ";
                    $rawBindings[] = '%' . (string) $keyword . '%';
                }
                $rawOrder[] = "(CASE {$keywordCase} ELSE 0 END)";
            }

            if (!empty($recentTags)) {
                $tagCases = [];
                foreach ($recentTags as $tag) {
                    $tagCases[] = "(CASE WHEN JSON_CONTAINS(LOWER(tags), ?) THEN 10 ELSE 0 END)";
                    $rawBindings[] = json_encode(strtolower((string) $tag));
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
            case 'price_asc':      $query->orderBy('price', 'asc')->orderBy('id', 'desc'); break;
            case 'price_desc':     $query->orderBy('price', 'desc')->orderBy('id', 'desc'); break;
            case 'rating_desc':    $query->orderBy('rating', 'desc')->orderBy('id', 'desc'); break;
            case 'best_selling':   $query->withCount('orderItems')->orderBy('order_items_count', 'desc')->orderBy('id', 'desc'); break;
            case 'recommended':
            default:
                // Time-windowed / seeded deterministic ranking: refreshes every 15s on reload
                // while keeping pagination (page 1 -> page 2 -> ...) duplicate-free.
                $seed = $request->filled('seed')
                    ? abs((int) $request->input('seed'))
                    : (int) floor(time() / 15);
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

        $limit   = max(1, min(100, (int) $request->get('limit', 24)));
        $products = $query->paginate($limit);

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
        ->select('id', 'name', 'slug', 'price', 'original_price', 'category_id', 'rating');

        if ($request->has('q') && !empty($request->q)) {
            $searchTerm = '%' . $request->q . '%';
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'like', $searchTerm)
                  ->orWhere('tags', 'like', $searchTerm);
            });
        }

        $products = $query->limit(8)->get();

        return response()->json([
            'status' => 'success',
            'data'   => $products
        ]);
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

        $productStub = Product::where('slug', $lastSegment)
            ->select('id', 'slug', 'category_id')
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

        $product = Product::with(['images', 'category.parent.parent.parent', 'brand', 'variants', 'reviews.user'])
            ->findOrFail($productStub->id);

        $product->makeHidden([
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
        ]);

        return response()->json([
            'status' => 'success',
            'type' => 'product',
            'canonical_path' => $productCanonical,
            'data' => $this->attachSyncTimestampsUtc($product),
        ]);
    }

    public function show($idOrSlug)
    {
        $query = Product::with(['images', 'category.parent.parent.parent', 'brand', 'variants', 'reviews.user']);

        if (is_numeric($idOrSlug)) {
            $product = $query->findOrFail($idOrSlug);
        } else {
            $product = $query->where('slug', $idOrSlug)->firstOrFail();
        }

        $product->makeHidden([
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
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->attachSyncTimestampsUtc($product)
        ]);
    }

    /**
     * Lightweight endpoint for Quick View / "+ Option" modal:
     * triggers primary JIT sync (if applicable) and returns only variant & pricing data.
     */
    public function options(Request $request, $idOrSlug)
    {
        $query = Product::with(['images:id,product_id,image_path', 'variants']);

        if (is_numeric($idOrSlug)) {
            $product = $query->findOrFail($idOrSlug);
        } else {
            $product = $query->where('slug', $idOrSlug)->firstOrFail();
        }

        $synced = false;
        try {
            $syncResult = app(\App\Services\InventorySyncService::class)->syncProductOnDetailView($product, 'primary');
            if (!empty($syncResult['synced'])) {
                $synced = true;
                $product->refresh();
                $product->load(['images:id,product_id,image_path', 'variants']);
            }
        } catch (\Throwable $e) {
            // Fall back gracefully to stored variants/pricing if live sync fails
        }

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
                'stock_quantity' => $product->stock_quantity,
                'continue_selling' => $product->continue_selling,
                'variant_options' => $product->variant_options,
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
        $product = is_numeric($idOrSlug)
            ? Product::findOrFail($idOrSlug)
            : Product::where('slug', $idOrSlug)->firstOrFail();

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

    private function attachSyncTimestampsUtc(Product $product): Product
    {
        $product->setAttribute('amazon_synced_at_utc', SyncClock::toIsoUtc($product->amazon_synced_at));
        $product->setAttribute('cj_synced_at_utc', SyncClock::toIsoUtc($product->cj_synced_at));
        $product->setAttribute('aliexpress_synced_at_utc', SyncClock::toIsoUtc($product->aliexpress_synced_at));
        $product->setAttribute('walmart_synced_at_utc', SyncClock::toIsoUtc($product->walmart_synced_at));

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
        $query = Product::with(['variants', 'images']);

        if (is_numeric($idOrSlug)) {
            $product = $query->findOrFail($idOrSlug);
        } else {
            $product = $query->where('slug', $idOrSlug)->firstOrFail();
        }

        $rawStage = (string) $request->input('stage', 'full');
        $stage = in_array($rawStage, ['full', 'primary', 'remaining', 'variant'], true) ? $rawStage : 'full';
        $rawExclude = $request->input('exclude_asins');
        $excludeAsins = is_array($rawExclude)
            ? array_values(array_filter(array_map(fn($a) => strtoupper(trim((string) $a)), $rawExclude)))
            : [];
        $variantId = $request->filled('variant_id') ? (int) $request->input('variant_id') : null;

        try {
            $syncResult = app(\App\Services\InventorySyncService::class)->syncProductOnDetailView($product, $stage, $excludeAsins, $variantId);
            if (!empty($syncResult['synced'])) {
                $product->refresh();
                $product->load(['images', 'category.parent.parent.parent', 'brand', 'variants', 'reviews.user']);

                return response()->json([
                    'status' => 'success',
                    'synced' => true,
                    'repaired' => !empty($syncResult['repaired']),
                    'stage' => $syncResult['stage'] ?? $stage,
                    'has_remaining' => !empty($syncResult['has_remaining']),
                    'synced_asins' => $syncResult['synced_asins'] ?? [],
                    'synced_variant_ids' => $syncResult['synced_variant_ids'] ?? [],
                    'data' => $this->attachSyncTimestampsUtc($product),
                ]);
            }

            return response()->json([
                'status' => 'success',
                'synced' => false,
                'stage' => $syncResult['stage'] ?? $stage,
                'has_remaining' => false,
                'synced_asins' => $syncResult['synced_asins'] ?? [],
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
        $categories = \App\Models\Category::where('status', 'active')->whereNull('parent_id')->with('children')->get();
        $brands = \App\Models\Brand::where('status', 'active')->get();
        
        // 1. Get legacy variants from product_variants columns (fallback)
        $legacyColors = \App\Models\ProductVariant::whereNotNull('color')->distinct()->pluck('color')->filter()->toArray();
        $legacySizes = \App\Models\ProductVariant::whereNotNull('size')->distinct()->pluck('size')->filter()->toArray();
        
        // 2. Get dynamic variants from product-level JSON 'variant_options'
        $allVariantOptions = \App\Models\Product::whereNotNull('variant_options')->pluck('variant_options');
        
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
        $minPrice = (float) \App\Models\Product::where('status', 'active')->min('price') ?: 0;
        $maxPrice = (float) \App\Models\Product::where('status', 'active')->max('price') ?: 1000;

        return response()->json([
            'status' => 'success',
            'data' => [
                'categories' => $categories,
                'brands'      => $brands,
                'variant_filters' => $variantFilters,
                'min_price' => floor($minPrice),
                'max_price' => ceil($maxPrice)
            ]
        ]);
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
