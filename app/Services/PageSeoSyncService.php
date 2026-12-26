<?php

namespace App\Services;

use App\Models\Blog\BlogPost;
use App\Models\Page;
use App\Models\PageSeoMeta;
use App\Models\SiteSetting;
use App\Models\SystemSetting;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PageSeoSyncService
{
    /**
     * Resolve active tenant store name & storefront base URL dynamically from DB/config.
     *
     * @return array{storeName: string, storeUrl: string}
     */
    public static function resolveTenantBranding(): array
    {
        $settings = collect();
        $systemSettings = collect();

        try {
            if (Schema::hasTable('site_settings')) {
                $settings = SiteSetting::whereIn('key', [
                    'store_name',
                    'site_name',
                    'store_url',
                    'canonical_url',
                    'site_footer',
                    'admin_url',
                ])->get()->pluck('value', 'key');
            }

            if (Schema::hasTable('system_settings')) {
                $systemSettings = SystemSetting::whereIn('key', [
                    'FRONTEND_URL',
                    'STORE_URL',
                    'store_url',
                    'ADMIN_URL',
                    'admin_url',
                ])->get()->pluck('value', 'key');
            }
        } catch (\Throwable $e) {
            // Fall back cleanly if DB is unavailable
        }

        $storeName = trim((string) ($settings->get('store_name') ?: $settings->get('site_name') ?: ''));
        if ($storeName === '') {
            $storeName = 'Online Store';
        }

        $urls = AppServiceProvider::resolveTenantUrls($settings, $systemSettings);
        $storeUrl = rtrim((string) ($urls['storeUrl'] ?? ''), '/');

        return [
            'storeName' => $storeName,
            'storeUrl' => $storeUrl,
        ];
    }

    /**
     * Return all 29 default static storefront routes with tenant-aware default meta templates.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getDefaultStaticPages(string $storeName): array
    {
        return [
            [
                'name' => 'Home Page',
                'path' => '/',
                'category' => 'Core Storefront',
                'meta_title' => "{$storeName} | Curated Tech, Fashion & Lifestyle Essentials",
                'meta_description' => "Shop top-rated electronics, home essentials, and trending fashion at {$storeName} with fast delivery and secure checkout.",
                'keywords' => 'online shopping, electronics, fashion, deals',
                'robots' => 'index, follow',
                'og_title' => "{$storeName} — Everyday Essentials & Deals",
                'og_description' => 'Discover curated collections, flash deals, and fast nationwide shipping.',
                'schema_type' => 'WebSite',
            ],
            [
                'name' => 'All Products Catalog',
                'path' => '/products',
                'category' => 'Core Storefront',
                'meta_title' => "Shop All Products",
                'meta_description' => "Browse verified products across electronics, home & kitchen, beauty, bags, and accessories at {$storeName}.",
                'keywords' => 'shop all, products, catalog, best sellers',
                'robots' => 'index, follow',
                'og_title' => "Shop All Products — {$storeName}",
                'og_description' => 'Explore our full product catalog with exclusive pricing.',
                'schema_type' => 'CollectionPage',
            ],
            [
                'name' => 'Help Center',
                'path' => '/help',
                'category' => 'CMS Page',
                'meta_title' => "Help Center & FAQs",
                'meta_description' => "Find answers to common questions about shipping, orders, returns, and payments at {$storeName}.",
                'keywords' => 'help center, faq, customer support',
                'robots' => 'index, follow',
                'og_title' => "Help Center | {$storeName}",
                'og_description' => '',
                'schema_type' => 'FAQPage',
            ],
            [
                'name' => 'Contact & Support',
                'path' => '/help/contact',
                'category' => 'CMS Page',
                'meta_title' => "Contact Us",
                'meta_description' => "Get in touch with {$storeName} customer support for order assistance and inquiries.",
                'keywords' => 'contact us, support, customer service',
                'robots' => 'index, follow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'ContactPage',
            ],
            [
                'name' => 'Track Order',
                'path' => '/track-order',
                'category' => 'Core Storefront',
                'meta_title' => "Track Your Order",
                'meta_description' => "Check real-time shipping and delivery status for your {$storeName} order.",
                'keywords' => 'track order, order status, delivery tracking',
                'robots' => 'index, follow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Blog & Journal',
                'path' => '/blog',
                'category' => 'CMS Page',
                'meta_title' => "{$storeName} Journal — Buying Guides, Tips & Store News",
                'meta_description' => "Read expert buying guides, product comparisons, and lifestyle tips from the {$storeName} editorial team.",
                'keywords' => 'blog, buying guides, product reviews, tips',
                'robots' => 'index, follow',
                'og_title' => "{$storeName} Journal",
                'og_description' => 'Guides, product reviews, and announcements.',
                'schema_type' => 'Blog',
            ],
            [
                'name' => 'Privacy Policy',
                'path' => '/privacy-policy',
                'category' => 'Policy',
                'meta_title' => 'Privacy Policy',
                'meta_description' => "Learn how {$storeName} collects, uses, and protects your personal information.",
                'keywords' => 'privacy policy, data protection',
                'robots' => 'index, follow',
                'og_title' => 'Privacy Policy',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Return & Refund Policy',
                'path' => '/return-policy',
                'category' => 'Policy',
                'meta_title' => 'Return & Refund Policy',
                'meta_description' => "Hassle-free return and refund policy on eligible orders at {$storeName}.",
                'keywords' => 'returns, refunds, warranty',
                'robots' => 'index, follow',
                'og_title' => 'Return & Refund Policy',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Wishlist',
                'path' => '/wishlist',
                'category' => 'System',
                'meta_title' => 'My Wishlist',
                'meta_description' => 'View and manage your saved favorite products.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Shopping Cart',
                'path' => '/cart',
                'category' => 'System',
                'meta_title' => 'Your Shopping Cart',
                'meta_description' => 'Review items in your shopping cart before checkout.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Checkout',
                'path' => '/checkout',
                'category' => 'System',
                'meta_title' => "Secure Checkout",
                'meta_description' => 'Complete your order securely.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'CheckoutPage',
            ],
            [
                'name' => 'Customer Login',
                'path' => '/login',
                'category' => 'System',
                'meta_title' => "Sign In",
                'meta_description' => "Sign in to your {$storeName} account.",
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Customer Register',
                'path' => '/register',
                'category' => 'System',
                'meta_title' => "Create Account",
                'meta_description' => "Register a new account at {$storeName}.",
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Account',
                'path' => '/my-account',
                'category' => 'System',
                'meta_title' => "My Account",
                'meta_description' => 'Manage your orders, addresses, and profile.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Forgot Password',
                'path' => '/forgot-password',
                'category' => 'System',
                'meta_title' => "Forgot Password",
                'meta_description' => "Reset your {$storeName} account password.",
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Reset Password',
                'path' => '/reset-password',
                'category' => 'System',
                'meta_title' => "Reset Password",
                'meta_description' => "Set a new password for your {$storeName} account.",
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Verify OTP',
                'path' => '/verify-otp',
                'category' => 'System',
                'meta_title' => "Verify OTP",
                'meta_description' => 'Verify your one-time password.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Request Account Deletion',
                'path' => '/request-account-deletion',
                'category' => 'Policy',
                'meta_title' => "Account Deletion Request",
                'meta_description' => "Submit a request to delete your {$storeName} account and personal data.",
                'keywords' => 'account deletion, privacy',
                'robots' => 'noindex, follow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Payment Page',
                'path' => '/payment',
                'category' => 'System',
                'meta_title' => "Payment",
                'meta_description' => 'Complete your order payment securely.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Order Success',
                'path' => '/checkout/success',
                'category' => 'System',
                'meta_title' => "Order Confirmed",
                'meta_description' => "Thank you for your order at {$storeName}.",
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Payment Declined',
                'path' => '/checkout/declined',
                'category' => 'System',
                'meta_title' => "Payment Declined",
                'meta_description' => 'Your payment could not be processed.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Orders',
                'path' => '/my-account/orders',
                'category' => 'System',
                'meta_title' => "My Orders",
                'meta_description' => 'View and track your past and active orders.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Addresses',
                'path' => '/my-account/addresses',
                'category' => 'System',
                'meta_title' => "Saved Addresses",
                'meta_description' => 'Manage your shipping and billing addresses.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Payments',
                'path' => '/my-account/payments',
                'category' => 'System',
                'meta_title' => "Payment Methods",
                'meta_description' => 'Manage your saved payment methods.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Returns',
                'path' => '/my-account/returns',
                'category' => 'System',
                'meta_title' => "Returns & Refunds",
                'meta_description' => 'Manage your product return requests.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Reviews',
                'path' => '/my-account/reviews',
                'category' => 'System',
                'meta_title' => "My Reviews",
                'meta_description' => 'View and manage your product reviews.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'Account Wishlist',
                'path' => '/my-account/wishlist',
                'category' => 'System',
                'meta_title' => 'My Wishlist',
                'meta_description' => 'View your saved wishlist items.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Orders (Direct)',
                'path' => '/my-orders',
                'category' => 'System',
                'meta_title' => "My Orders",
                'meta_description' => 'View and manage your orders.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
            [
                'name' => 'My Reviews (Direct)',
                'path' => '/my-reviews',
                'category' => 'System',
                'meta_title' => "My Reviews",
                'meta_description' => 'View and manage your product reviews.',
                'keywords' => '',
                'robots' => 'noindex, nofollow',
                'og_title' => '',
                'og_description' => '',
                'schema_type' => 'WebPage',
            ],
        ];
    }

    /**
     * Ensure all static pages, CMS pages, blog posts, and optional storefront routes exist in DB.
     *
     * @param  array<int, array<string, mixed>>  $discoveredRoutes
     * @return array{created: int, updated: int, total: int}
     */
    public static function ensureDefaultsAndSync(array $discoveredRoutes = [], bool $fetchStorefrontRoutes = false): array
    {
        if (!Schema::hasTable('page_seo_metas')) {
            return ['created' => 0, 'updated' => 0, 'total' => 0];
        }

        $branding = self::resolveTenantBranding();
        $storeName = $branding['storeName'];
        $created = 0;
        $updated = 0;

        // 1. Seed missing static pages (preserving customized rows)
        foreach (self::getDefaultStaticPages($storeName) as $staticPage) {
            $path = PageSeoMeta::normalizePath($staticPage['path']);
            $existing = PageSeoMeta::where('path', $path)->first();

            if (!$existing) {
                PageSeoMeta::create([
                    'path' => $path,
                    'name' => $staticPage['name'],
                    'category' => $staticPage['category'],
                    'source_type' => 'static',
                    'meta_title' => $staticPage['meta_title'],
                    'meta_description' => $staticPage['meta_description'],
                    'keywords' => $staticPage['keywords'],
                    'canonical_url' => null,
                    'robots' => $staticPage['robots'],
                    'og_title' => $staticPage['og_title'] ?: null,
                    'og_description' => $staticPage['og_description'] ?: null,
                    'og_image' => null,
                    'schema_type' => $staticPage['schema_type'],
                    'schema_mode' => 'default',
                    'is_customized' => false,
                    'is_active' => true,
                ]);
                PageSeoMeta::clearCacheForPath($path);
                $created++;
            }
        }

        // 2. Sync existing CMS pages
        if (Schema::hasTable('pages')) {
            foreach (Page::orderBy('id')->get() as $cmsPage) {
                $res = self::syncCmsPage($cmsPage, $storeName);
                $created += $res['created'];
                $updated += $res['updated'];
            }
        }

        // 3. Sync existing Blog posts
        if (Schema::hasTable('blog_posts')) {
            foreach (BlogPost::orderBy('id')->get() as $post) {
                $res = self::syncBlogPost($post, $storeName);
                $created += $res['created'];
                $updated += $res['updated'];
            }
        }

        // 4. Optional storefront route discovery fetch
        if ($fetchStorefrontRoutes && empty($discoveredRoutes)) {
            $discoveredRoutes = self::fetchStorefrontRoutes($branding['storeUrl']);
        }

        // 5. Register any newly discovered static storefront routes
        foreach ($discoveredRoutes as $route) {
            $rawPath = is_array($route) ? ($route['path'] ?? null) : (is_string($route) ? $route : null);
            if (!is_string($rawPath) || trim($rawPath) === '') {
                continue;
            }

            $path = PageSeoMeta::normalizePath($rawPath);
            if (PageSeoMeta::where('path', $path)->exists()) {
                continue;
            }

            $name = is_array($route) && !empty($route['name'])
                ? trim((string) $route['name'])
                : self::humanizePath($path);
            $category = is_array($route) && !empty($route['category'])
                ? trim((string) $route['category'])
                : self::inferCategoryFromPath($path);
            $robots = self::inferRobotsFromPath($path);

            PageSeoMeta::create([
                'path' => $path,
                'name' => $name,
                'category' => $category,
                'source_type' => 'auto_discovered',
                'meta_title' => "{$name}",
                'meta_description' => null,
                'robots' => $robots,
                'schema_type' => 'WebPage',
                'schema_mode' => 'default',
                'is_customized' => false,
                'is_active' => true,
            ]);
            PageSeoMeta::clearCacheForPath($path);
            $created++;
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'total' => PageSeoMeta::count(),
        ];
    }

    /**
     * Sync a CMS Page model into page_seo_metas without overwriting admin customizations.
     *
     * @return array{created: int, updated: int}
     */
    public static function syncCmsPage(Page $page, ?string $storeName = null): array
    {
        if (!Schema::hasTable('page_seo_metas') || !$page->slug) {
            return ['created' => 0, 'updated' => 0];
        }

        $storeName ??= self::resolveTenantBranding()['storeName'];
        $path = self::cmsPathForSlug($page->slug);
        $category = in_array($page->slug, ['return-policy', 'privacy-policy'], true) ? 'Policy' : 'CMS Page';

        $record = PageSeoMeta::where('source_type', 'cms_page')
            ->where('source_id', $page->id)
            ->first();

        if (!$record) {
            $record = PageSeoMeta::where('path', $path)->first();
        }

        if (!$record) {
            PageSeoMeta::create([
                'path' => $path,
                'name' => $page->title ?: $page->slug,
                'category' => $category,
                'source_type' => 'cms_page',
                'source_id' => $page->id,
                'meta_title' => $page->meta_title ?: ($page->title ? "{$page->title}" : null),
                'meta_description' => $page->meta_description ?: null,
                'keywords' => is_array($page->tags) ? implode(', ', $page->tags) : null,
                'robots' => 'index, follow',
                'schema_type' => 'WebPage',
                'schema_mode' => 'default',
                'is_customized' => false,
                'is_active' => ($page->status ?? 'published') === 'published',
            ]);
            PageSeoMeta::clearCacheForPath($path);

            return ['created' => 1, 'updated' => 0];
        }

        $oldPath = $record->path;
        $changed = false;

        if ($record->source_type === 'static') {
            if ($record->source_id !== $page->id) {
                $record->source_id = $page->id;
                $changed = true;
            }
        } else {
            if ($record->path !== $path && !PageSeoMeta::where('path', $path)->where('id', '!=', $record->id)->exists()) {
                $record->path = $path;
                $changed = true;
            }
            if ($page->title && $record->name !== $page->title) {
                $record->name = $page->title;
                $changed = true;
            }
        }

        if (!$record->is_customized) {
            if ($page->meta_title && $record->meta_title !== $page->meta_title) {
                $record->meta_title = $page->meta_title;
                $changed = true;
            }
            if ($page->meta_description && $record->meta_description !== $page->meta_description) {
                $record->meta_description = $page->meta_description;
                $changed = true;
            }
        }

        if ($changed) {
            $record->save();
            PageSeoMeta::clearCacheForPath($oldPath);
            PageSeoMeta::clearCacheForPath($record->path);

            return ['created' => 0, 'updated' => 1];
        }

        return ['created' => 0, 'updated' => 0];
    }

    public static function deleteCmsPage(Page $page): void
    {
        if (!Schema::hasTable('page_seo_metas')) {
            return;
        }

        $record = PageSeoMeta::where('source_type', 'cms_page')
            ->where('source_id', $page->id)
            ->first();

        if ($record) {
            $path = $record->path;
            $record->delete();
            PageSeoMeta::clearCacheForPath($path);
        }
    }

    /**
     * Sync a BlogPost model into page_seo_metas without overwriting admin customizations.
     *
     * @return array{created: int, updated: int}
     */
    public static function syncBlogPost(BlogPost $post, ?string $storeName = null): array
    {
        if (!Schema::hasTable('page_seo_metas') || !$post->slug) {
            return ['created' => 0, 'updated' => 0];
        }

        $storeName ??= self::resolveTenantBranding()['storeName'];
        $path = PageSeoMeta::normalizePath('/blog/' . $post->slug);

        $record = PageSeoMeta::where('source_type', 'blog')
            ->where('source_id', $post->id)
            ->first();

        if (!$record) {
            $record = PageSeoMeta::where('path', $path)->first();
        }

        $defaultDescription = $post->meta_description
            ?: ($post->excerpt ?: Str::limit(strip_tags((string) $post->content), 155, ''));

        if (!$record) {
            PageSeoMeta::create([
                'path' => $path,
                'name' => $post->title ?: $post->slug,
                'category' => 'Blog',
                'source_type' => 'blog',
                'source_id' => $post->id,
                'meta_title' => $post->meta_title ?: ($post->title ? "{$post->title}" : null),
                'meta_description' => $defaultDescription ?: null,
                'keywords' => $post->focus_keyword ?: null,
                'canonical_url' => $post->canonical_url ?: null,
                'robots' => ($post->status ?? 'published') === 'published' ? 'index, follow' : 'noindex, nofollow',
                'og_image' => $post->banner_image ?: null,
                'schema_type' => 'BlogPosting',
                'schema_mode' => 'default',
                'is_customized' => false,
                'is_active' => ($post->status ?? 'published') === 'published',
            ]);
            PageSeoMeta::clearCacheForPath($path);

            return ['created' => 1, 'updated' => 0];
        }

        $oldPath = $record->path;
        $changed = false;

        if ($record->path !== $path && !PageSeoMeta::where('path', $path)->where('id', '!=', $record->id)->exists()) {
            $record->path = $path;
            $changed = true;
        }
        if ($post->title && $record->name !== $post->title) {
            $record->name = $post->title;
            $changed = true;
        }

        if (!$record->is_customized) {
            if ($post->meta_title && $record->meta_title !== $post->meta_title) {
                $record->meta_title = $post->meta_title;
                $changed = true;
            }
            if ($defaultDescription && $record->meta_description !== $defaultDescription) {
                $record->meta_description = $defaultDescription;
                $changed = true;
            }
            if ($post->focus_keyword && $record->keywords !== $post->focus_keyword) {
                $record->keywords = $post->focus_keyword;
                $changed = true;
            }
        }

        if ($changed) {
            $record->save();
            PageSeoMeta::clearCacheForPath($oldPath);
            PageSeoMeta::clearCacheForPath($record->path);

            return ['created' => 0, 'updated' => 1];
        }

        return ['created' => 0, 'updated' => 0];
    }

    public static function deleteBlogPost(BlogPost $post): void
    {
        if (!Schema::hasTable('page_seo_metas')) {
            return;
        }

        $record = PageSeoMeta::where('source_type', 'blog')
            ->where('source_id', $post->id)
            ->first();

        if ($record) {
            $path = $record->path;
            $record->delete();
            PageSeoMeta::clearCacheForPath($path);
        }
    }

    public static function cmsPathForSlug(string $slug): string
    {
        $clean = ltrim(trim($slug), '/');
        if (in_array($clean, ['return-policy', 'privacy-policy'], true)) {
            return PageSeoMeta::normalizePath('/' . $clean);
        }

        return PageSeoMeta::normalizePath('/p/' . $clean);
    }

    /**
     * Fetch static routes manifest from the Next.js storefront internal endpoint.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function fetchStorefrontRoutes(?string $storeUrl = null): array
    {
        $candidates = array_values(array_unique(array_filter([
            $storeUrl ? rtrim($storeUrl, '/') : null,
            config('app.frontend_url') ? rtrim((string) config('app.frontend_url'), '/') : null,
            'http://127.0.0.1:3001',
            'http://localhost:3001',
        ])));

        foreach ($candidates as $baseUrl) {
            try {
                $response = Http::connectTimeout(1)
                    ->timeout(1)
                    ->acceptJson()
                    ->withoutRedirecting()
                    ->withHeaders(self::storefrontSecretHeader($baseUrl))
                    ->get("{$baseUrl}/api/internal/seo-routes");

                if ($response->successful()) {
                    $routes = $response->json('routes');
                    if (is_array($routes)) {
                        return $routes;
                    }
                }
            } catch (\Throwable $e) {
                // Storefront might not be running or reachable from backend; try next candidate
            }
        }

        return [];
    }

    /** The shared secret goes only to our own storefronts, never to an address that was typed in the settings. */
    private static function storefrontSecretHeader(string $baseUrl): array
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $own = [
            '127.0.0.1', 'localhost',
            strtolower((string) parse_url((string) config('services.revalidate.frontend_url'), PHP_URL_HOST)),
            strtolower((string) parse_url((string) config('app.frontend_url'), PHP_URL_HOST)),
            ...array_map('strtolower', array_keys((array) config('tenants.domains', []))),
        ];
        $secret = (string) config('services.revalidate.secret');

        return $secret !== '' && $host !== '' && in_array($host, $own, true) ? ['x-revalidate-secret' => $secret] : [];
    }

    public static function humanizePath(string $path): string
    {
        if ($path === '/') {
            return 'Home Page';
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        $last = end($segments) ?: 'Page';

        return Str::title(str_replace(['-', '_'], ' ', $last));
    }

    public static function inferCategoryFromPath(string $path): string
    {
        if (str_starts_with($path, '/my-account') || str_starts_with($path, '/checkout') || in_array($path, ['/cart', '/wishlist', '/login', '/register', '/forgot-password', '/reset-password', '/verify-otp', '/payment', '/my-orders', '/my-reviews'], true)) {
            return 'System';
        }
        if (str_contains($path, 'policy') || $path === '/request-account-deletion') {
            return 'Policy';
        }
        if (str_starts_with($path, '/blog')) {
            return 'Blog';
        }
        if (str_starts_with($path, '/p/') || str_starts_with($path, '/help')) {
            return 'CMS Page';
        }

        return 'Core Storefront';
    }

    public static function inferRobotsFromPath(string $path): string
    {
        $category = self::inferCategoryFromPath($path);
        if ($category === 'System') {
            return 'noindex, nofollow';
        }
        if ($path === '/request-account-deletion') {
            return 'noindex, follow';
        }

        return 'index, follow';
    }
}
