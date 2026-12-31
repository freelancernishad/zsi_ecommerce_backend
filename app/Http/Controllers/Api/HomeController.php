<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use App\Models\Category;
use App\Models\Product;
use App\Models\Brand;
use App\Services\RecommendationService;
use App\Services\TenantDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class HomeController extends Controller
{
    /**
     * Get all homepage content in a single request for better performance.
     */
    public function index(Request $request, RecommendationService $recommender)
    {
        $sessionId = $request->input('session_id') ?: $request->header('X-Session-Id');
        // Anything that is not a short text is no session number.
        $sessionId = is_string($sessionId) && strlen($sessionId) <= 120 ? $sessionId : null;
        $userId = auth('user')->id();

        // The same for everybody; only the recommendations are personal.
        $payload = Cache::store('file')->remember(self::cacheKey(), 15, function () use ($recommender) {
            return $this->buildHomePayload($recommender);
        });
        if ($userId || $sessionId) {
            [$payload['sections']['browsing_history'], $payload['products']['recommended_for_you']]
                = $this->recommendations($recommender, $userId, $sessionId, $this->cardFormatter());
        }

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ]);
    }

    /** Name of the saved home page of the current store. */
    public static function cacheKey(): string
    {
        return 'home_public_v4_' . (TenantDatabaseManager::currentDatabase() ?: 'default');
    }

    /** The recommendations for the two places on the home page that show them. */
    private function recommendations(RecommendationService $recommender, ?int $userId, ?string $sessionId, \Closure $formatProduct): array
    {
        $products = collect($recommender->forUser($userId, $sessionId, [], [], 12));

        return [$products->map($formatProduct)->values(), $products->map($formatProduct)->values()];
    }

    private function buildHomePayload(RecommendationService $recommender): array
    {
        // 1. Fetch Dynamic Sections from SiteSettings
        $defaultHero = [
            'slides' => [
                [
                    'title' => 'Kitchen & Living Essentials',
                    'image' => '/banners/1.webp',
                    'link' => '/products'
                ],
                [
                    'title' => 'New Collection',
                    'image' => '/banners/2.webp',
                    'link' => '/products'
                ],
                [
                    'title' => 'Special Deals',
                    'image' => '/banners/3.webp',
                    'link' => '/products'
                ],
                [
                    'title' => 'Trending Items',
                    'image' => '/banners/4.webp',
                    'link' => '/products'
                ]
            ],
            'side_banners' => [
                [
                    'mini_title' => 'SPECIAL OFFER',
                    'title' => 'Featured Deals',
                    'image' => '/banners/mini-1.webp',
                    'link' => '/products'
                ],
                [
                    'mini_title' => 'SPECIAL OFFER',
                    'title' => 'Smart Accessories',
                    'image' => '/banners/mini-3.webp',
                    'link' => '/products'
                ]
            ]
        ];

        $hero = SiteSetting::getValue('home_hero', $defaultHero);

        if (!is_array($hero)) {
            $hero = $defaultHero;
        }

        if (empty($hero['slides']) || !is_array($hero['slides'])) {
            $hero['slides'] = $defaultHero['slides'];
        }

        if (empty($hero['side_banners']) || !is_array($hero['side_banners'])) {
            $hero['side_banners'] = $defaultHero['side_banners'];
        }

        // Format image paths for slides and side_banners
        foreach ($hero['slides'] as &$slide) {
            if (isset($slide['image']) && !empty($slide['image']) && !str_starts_with($slide['image'], 'http') && !str_starts_with($slide['image'], '/')) {
                $slide['image'] = asset('storage/' . $slide['image']);
            }
        }
        unset($slide);

        foreach ($hero['side_banners'] as &$card) {
            if (isset($card['image']) && !empty($card['image']) && !str_starts_with($card['image'], 'http') && !str_starts_with($card['image'], '/')) {
                $card['image'] = asset('storage/' . $card['image']);
            }
        }
        unset($card);
        $springFlingConfig = SiteSetting::getValue('home_spring_fling', [
            'title' => 'Spring Fling Sale',
            'subtitle' => 'Refresh Your Wardrobe with Fresh Styles!',
            'button_text' => 'Shop Now',
            'button_link' => '/products',
            'image' => null,
            'product_ids' => []
        ]);
        
        $productWith = [
            'images:id,product_id,image_path',
            'variants:id,product_id,sku,title,combination_label,color,size,price,discount_price,image,available_quantity,stock',
            'category:id,name,slug,parent_id',
            'category.parent:id,name,slug,parent_id',
            'category.parent.parent:id,name,slug,parent_id',
            'category.parent.parent.parent:id,name,slug,parent_id',
        ];

        // Fetch actual products for Spring Fling if IDs are provided
        $springFlingProducts = [];
        if (!empty($springFlingConfig['product_ids'])) {
            $springFlingProducts = Product::with($productWith)
                ->withCount('variants')
                ->where('status', 'published')
                ->whereIn('id', $springFlingConfig['product_ids'])
                ->get();
        }

        $trendsConfig = SiteSetting::getValue('home_trends', [
            'title' => 'Top Trends: Must-Have Categories & Global Favorites',
            'viral_title' => 'Viral Pick – Grab Now!',
            'viral_pick_id' => null,
            'category_ids' => [],
        ]);
        if (!is_array($trendsConfig)) {
            $trendsConfig = [
                'title' => 'Top Trends: Must-Have Categories & Global Favorites',
                'viral_title' => 'Viral Pick – Grab Now!',
                'viral_pick_id' => null,
                'category_ids' => [],
            ];
        }
        $trendsConfig['category_ids'] = is_array($trendsConfig['category_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $trendsConfig['category_ids']))))
            : [];

        $carouselConfig = SiteSetting::getValue('home_carousel_categories', [
            'category_ids' => [],
        ]);
        $carouselCategoryIds = (is_array($carouselConfig) && is_array($carouselConfig['category_ids'] ?? null))
            ? array_values(array_unique(array_filter(array_map('intval', $carouselConfig['category_ids']))))
            : [];

        $viralPick = null;
        if (!empty($trendsConfig['viral_pick_id'])) {
            $viralPick = Product::with($productWith)
                ->withCount('variants')
                ->where('status', 'published')
                ->find($trendsConfig['viral_pick_id']);
        }

        $brands = Brand::where('status', 'active')
            ->where('show_on_home', true)
            ->orderBy('home_order', 'asc')
            ->get()
            ->map(function($brand) {
                if ($brand->logo && !str_starts_with($brand->logo, 'http')) {
                    $brand->logo = asset('storage/' . $brand->logo);
                }
                return $brand;
            });
        
        $brandSectionConfig = SiteSetting::getValue('home_brand_section', [
            'title' => 'Top Picks from The Most Favorite Brands',
            'product_ids' => []
        ]);

        $brandSectionConfig['brands'] = $brands;

        // If brands exist, fetch products for the first brand as default
        $brandSectionProducts = [];
        if ($brands->isNotEmpty()) {
            $firstBrand = $brands->first();
            $brandSectionProducts = Product::with($productWith)
                ->withCount('variants')
                ->where('brand_id', $firstBrand->id)
                ->where('status', 'published')
                ->limit(12)
                ->get();
        } elseif (!empty($brandSectionConfig['product_ids'])) {
            // Fallback to manual selection if no featured brands exist (or as secondary fallback)
            $brandSectionProducts = Product::with($productWith)
                ->withCount('variants')
                ->whereIn('id', $brandSectionConfig['product_ids'])
                ->where('status', 'published')
                ->get();
        }
        
        // 2. Fetch Featured Categories (marked with show_on_home) - For Highlights (Always show)
        $featuredCategories = Category::where('show_on_home', true)
            ->with(['children' => function($q) {
                $q->limit(4);
            }])
            ->orderBy('home_order', 'asc')
            ->get()
            ->map(function($cat) {
                if ($cat->image && !str_starts_with($cat->image, 'http')) {
                    $cat->image = asset('storage/' . $cat->image);
                }
                
                // Format children images
                if ($cat->children) {
                    foreach ($cat->children as $child) {
                        if ($child->image && !str_starts_with($child->image, 'http')) {
                            $child->image = asset('storage/' . $child->image);
                        }
                    }
                }
                return $cat;
            });

        // 2a. Fetch Top Trends Categories (configured via home_trends.category_ids; fallback to show_on_home)
        $trendsCategories = collect();
        $trendIds = $trendsConfig['category_ids'] ?? [];
        if (!empty($trendIds)) {
            $trendRows = Category::where('status', 'active')
                ->whereIn('id', $trendIds)
                ->get()
                ->keyBy('id');

            $trendsCategories = collect($trendIds)
                ->map(fn($id) => $trendRows->get($id))
                ->filter()
                ->values()
                ->map(function($cat) {
                    if ($cat->image && !str_starts_with($cat->image, 'http')) {
                        $cat->image = asset('storage/' . $cat->image);
                    }
                    return $cat;
                });
        }
        if ($trendsCategories->isEmpty()) {
            $trendsCategories = $featuredCategories;
        }

        // 2b. Fetch Filtered Categories - For Carousel Tabs (configured via home_carousel_categories.category_ids; fallback to show_on_home with published products)
        $carouselCategories = collect();
        if (!empty($carouselCategoryIds)) {
            $carouselRows = Category::where('status', 'active')
                ->whereIn('id', $carouselCategoryIds)
                ->where(function($query) {
                    $query->whereHas('products', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('allProducts', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('children.products', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('children.allProducts', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('children.children.products', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('children.children.allProducts', fn($q) => $q->where('status', 'published'));
                })
                ->get()
                ->keyBy('id');

            $carouselCategories = collect($carouselCategoryIds)
                ->map(fn($id) => $carouselRows->get($id))
                ->filter()
                ->values()
                ->map(function($cat) {
                    if ($cat->image && !str_starts_with($cat->image, 'http')) {
                        $cat->image = asset('storage/' . $cat->image);
                    }
                    return $cat;
                });
        }
        if ($carouselCategories->isEmpty()) {
            $carouselCategories = Category::where('show_on_home', true)
                ->where(function($query) {
                    $query->whereHas('products', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('children.products', fn($q) => $q->where('status', 'published'))
                          ->orWhereHas('children.children.products', fn($q) => $q->where('status', 'published'));
                })
                ->orderBy('home_order', 'asc')
                ->get()
                ->map(function($cat) {
                    if ($cat->image && !str_starts_with($cat->image, 'http')) {
                        $cat->image = asset('storage/' . $cat->image);
                    }
                    return $cat;
                });
        }

        $formatProduct = $this->cardFormatter();

        // 3. Fetch Deal Of The Day / On Sale (Products with highest discount percentage)
        $dealOfTheDay = Product::with($productWith)
            ->withCount('variants')
            ->where('status', 'published')
            ->where('price', '>', 0)
            ->where(function($query) {
                $query->whereColumn('original_price', '>', 'price')
                      ->orWhere(function($q) {
                          $q->whereNotNull('sale_price')
                            ->where('sale_price', '>', 0)
                            ->whereColumn('price', '>', 'sale_price');
                      });
            })
            ->orderByRaw('CASE 
                WHEN original_price > price THEN (original_price - price) / original_price 
                WHEN price > sale_price AND sale_price > 0 THEN (price - sale_price) / price 
                ELSE 0 END DESC')
            ->limit(10)
            ->get()
            ->map($formatProduct);

        // 5. Fetch New Arrivals (Last 8 published products)
        $newArrivals = Product::with($productWith)
            ->withCount('variants')
            ->where('status', 'published')
            ->orderBy('created_at', 'desc')
            ->limit(8)
            ->get()
            ->map($formatProduct);

        $springFlingProducts = collect($springFlingProducts)->map($formatProduct)->filter()->values();
        $brandSectionProducts = collect($brandSectionProducts)->map($formatProduct)->filter()->values();
        $viralPick = $formatProduct($viralPick);

        // Fetch Popular Products
        $popularProducts = Product::with($productWith)
            ->withCount('variants')
            ->where('status', 'published')
            ->orderBy('review_count', 'desc')
            ->limit(6)
            ->get()
            ->map($formatProduct);
            
        // Fetch Exclusive Deals (Products with highest absolute discount amount)
        $exclusiveDeals = Product::with($productWith)
            ->withCount('variants')
            ->where('status', 'published')
            ->where('price', '>', 0)
            ->where(function($query) {
                $query->whereColumn('original_price', '>', 'price')
                      ->orWhere(function($q) {
                          $q->whereNotNull('sale_price')
                            ->where('sale_price', '>', 0)
                            ->whereColumn('price', '>', 'sale_price');
                      });
            })
            ->orderByRaw('CASE 
                WHEN original_price > price THEN (original_price - price) 
                WHEN price > sale_price AND sale_price > 0 THEN (price - sale_price) 
                ELSE 0 END DESC')
            ->limit(6)
            ->get()
            ->map($formatProduct);

        // Fetch Global Configs for Footer/PreFooter 
        $preFooterConfig = SiteSetting::getValue('home_pre_footer', [
            'title' => 'Shop with Ease: The Ultimate Shopping Experience',
            'image' => null,
            'features' => [
                ['text' => 'Enjoy free shipping on all eligible orders!', 'icon_type' => 'shipping'],
                ['text' => 'Quality support with 24/7 online assistance!', 'icon_type' => 'support'],
                ['text' => 'Hassle-free returns & refunds within 30 days!', 'icon_type' => 'returns'],
                ['text' => 'Special discounts when you shop online!', 'icon_type' => 'gift'],
            ]
        ]);

        $footerConfig = SiteSetting::getValue('site_footer', [
            'brand_name' => '',
            'tagline' => '',
            'phone' => '',
            'email' => '',
            'website' => '',
            'copyright' => '',
            'socials' => [
                'facebook' => '',
                'pinterest' => '',
                'linkedin' => '',
                'twitter' => ''
            ],
            'quick_links' => [],
            'customer_services' => []
        ]);

        $siteNavigation = SiteSetting::getValue('site_navigation', []);
        $siteLogo = SiteSetting::getValue('site_logo', null);

        [$browsingHistory, $recommended] = $this->recommendations($recommender, null, null, $formatProduct);

        return [
                'site_navigation' => $siteNavigation,
                'site_logo' => $siteLogo,
                'settings' => [
                    'pre_footer' => $preFooterConfig,
                    'footer' => $footerConfig
                ],
                'sections' => [
                    'hero' => $hero,
                    'spring_fling' => $springFlingConfig,
                    'spring_fling_products' => $springFlingProducts,
                    'trends' => $trendsConfig,
                    'brands' => $brands,
                    'brand_section' => [
                        'title' => $brandSectionConfig['title'],
                        'brands' => $brands,
                        'products' => $brandSectionProducts
                    ],
                    'viral_pick' => $viralPick,
                    'browsing_history' => $browsingHistory
                ],
                'categories' => $featuredCategories,
                'trends_categories' => $trendsCategories,
                'carousel_categories' => $carouselCategories,
                'products' => [
                    'new_arrivals' => $newArrivals,
                    'deal_of_the_day' => $dealOfTheDay,
                    'popular' => $popularProducts,
                    'on_sale' => $dealOfTheDay->take(6),
                    'exclusive_deals' => $exclusiveDeals,
                    'recommended_for_you' => $recommended,
                ]
        ];
    }

    /** Turns a product into a card; one formatter avoids showing the same picture twice. */
    private function cardFormatter(): \Closure
    {
        $titleResolver = app(\App\Services\AmazonVariantTitleResolver::class);
        $usedCardImages = [];
        $usedCardSkus = [];
        return function($product) use ($titleResolver, &$usedCardImages, &$usedCardSkus) {
            if (!$product) return null;

            $rawImages = is_array($product)
                ? ($product['images'] ?? [])
                : ($product->relationLoaded('images') ? $product->images->take(2) : []);

            $images = [];
            foreach ($rawImages as $img) {
                if (count($images) >= 2) break;
                $path = is_array($img) ? ($img['image_path'] ?? '') : ($img->image_path ?? '');
                if ($path && !str_starts_with($path, 'http')) {
                    $path = asset('storage/' . $path);
                }
                if ($path) {
                    $images[] = ['image_path' => $path];
                }
            }

            $get = fn(string $key, $default = null) => is_array($product)
                ? ($product[$key] ?? $default)
                : ($product->{$key} ?? $default);

            $resolvedName = $get('name');
            $resolvedPrice = $get('price');
            $matchedVariantSku = $get('matched_variant_sku');

            // Top 1–3 Lowest Variant Smart Picker for multi-variant homepage cards:
            // Picks from the 1st–3rd lowest-priced in-stock variants, avoiding repeated images/SKUs
            // across sibling cards while keeping card title, image, price, and ?sku=... 100% aligned.
            if ($product instanceof Product && $product->relationLoaded('variants') && $product->variants->count() > 1) {
                $allowOos = (int) ($product->continue_selling ?? 0) === 1;
                $inStock = $product->variants->filter(fn($v) => max((int) ($v->available_quantity ?? 0), (int) ($v->stock ?? 0)) > 0);
                $pool = (!$allowOos && $inStock->isNotEmpty()) ? $inStock : $product->variants;
                $effPrice = function ($v): float {
                    $disc = (float) ($v->discount_price ?? 0);
                    $base = (float) ($v->price ?? 0);
                    return ($disc > 0 && ($base <= 0 || $disc < $base)) ? $disc : $base;
                };
                $sortedTop3 = $pool
                    ->sortBy(fn($v) => $effPrice($v) > 0 ? $effPrice($v) : PHP_FLOAT_MAX)
                    ->values()
                    ->take(3);

                // Prefer a top-3 variant whose image & SKU haven't already appeared on a sibling card
                $bestVariant = $sortedTop3->first(function ($v) use ($usedCardImages, $usedCardSkus) {
                    $img = trim((string) ($v->image ?? ''));
                    $sku = strtoupper(trim((string) ($v->sku ?? '')));
                    $imgUsed = $img !== '' && isset($usedCardImages[$img]);
                    $skuUsed = $sku !== '' && isset($usedCardSkus[$sku]);
                    return !$imgUsed && !$skuUsed;
                });

                // Deterministic spread across top 1-3 if all unused or all used
                if (!$bestVariant && $sortedTop3->isNotEmpty()) {
                    $idx = ((int) $product->id) % $sortedTop3->count();
                    $bestVariant = $sortedTop3->get($idx) ?: $sortedTop3->first();
                }

                if ($bestVariant) {
                    $vPrice = $effPrice($bestVariant);
                    if ($vPrice > 0) {
                        $resolvedPrice = number_format($vPrice, 2, '.', '');
                    }
                    $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);
                    $optVals = $titleResolver->extractVariantOptionValues($bestVariant);
                    $resolved = $titleResolver->resolve(
                        $bestVariant->title ?: null,
                        (string) ($resolvedName ?? ''),
                        $optVals,
                        $siblingDims
                    );
                    if (!empty($resolved['title'])) {
                        $resolvedName = $resolved['title'];
                    }
                    if (!empty($bestVariant->sku)) {
                        $matchedVariantSku = (string) $bestVariant->sku;
                        $usedCardSkus[strtoupper(trim((string) $bestVariant->sku))] = true;
                    }
                    $vImg = trim((string) ($bestVariant->image ?? ''));
                    if ($vImg !== '') {
                        $usedCardImages[$vImg] = true;
                        if (!str_starts_with($vImg, 'http')) {
                            $vImg = asset('storage/' . $vImg);
                        }
                        $images = array_slice(
                            array_merge(
                                [['image_path' => $vImg]],
                                array_values(array_filter($images, fn($i) => ($i['image_path'] ?? '') !== $vImg))
                            ),
                            0,
                            2
                        );
                    }
                }
            }

            $formatCategory = function($rawCat, int $depth = 0) use (&$formatCategory) {
                if (!$rawCat || $depth > 5) return null;
                $rawParent = is_array($rawCat)
                    ? ($rawCat['parent'] ?? null)
                    : ($rawCat->relationLoaded('parent') ? $rawCat->parent : null);

                return [
                    'id' => is_array($rawCat) ? ($rawCat['id'] ?? null) : ($rawCat->id ?? null),
                    'name' => is_array($rawCat) ? ($rawCat['name'] ?? null) : ($rawCat->name ?? null),
                    'slug' => is_array($rawCat) ? ($rawCat['slug'] ?? null) : ($rawCat->slug ?? null),
                    'parent_id' => is_array($rawCat) ? ($rawCat['parent_id'] ?? null) : ($rawCat->parent_id ?? null),
                    'parent' => $formatCategory($rawParent, $depth + 1),
                ];
            };

            $rawCategory = is_array($product)
                ? ($product['category'] ?? null)
                : ($product->relationLoaded('category') ? $product->category : null);
            $category = $formatCategory($rawCategory);

            return [
                'id' => $get('id'),
                'name' => $resolvedName,
                'slug' => $get('slug'),
                'matched_variant_sku' => $matchedVariantSku,
                'price' => $resolvedPrice,
                'original_price' => $get('original_price'),
                'sale_price' => $get('sale_price'),
                'stock_quantity' => $get('stock_quantity'),
                'continue_selling' => $get('continue_selling'),
                'rating' => $get('rating'),
                'review_count' => $get('review_count'),
                'badge' => $get('badge'),
                'badge_color' => $get('badge_color'),
                'variant_options' => $get('variant_options'),
                'variants_count' => $get('variants_count', 0),
                'images' => $images,
                'category' => $category,
            ];
        };
    }
}
