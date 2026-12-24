<?php

namespace App\Services;

use App\Models\Blog\BlogPost;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class TenantSitemapService
{
    public const SECTION_META = [
        'main_pages' => [
            'id' => 'main_pages',
            'xml_slug' => 'pages',
            'xml_path' => '/sitemap-pages.xml',
            'label' => 'Main Storefront Pages',
            'description' => 'Core navigation routes like Home, Products, Blog, and Help.',
            'default_max_items' => 20,
        ],
        'categories' => [
            'id' => 'categories',
            'xml_slug' => 'categories',
            'xml_path' => '/sitemap-categories.xml',
            'label' => 'Product Categories',
            'description' => 'Top-level and nested product collections.',
            'default_max_items' => 50,
        ],
        'products' => [
            'id' => 'products',
            'xml_slug' => 'products',
            'xml_path' => '/sitemap-products.xml',
            'label' => 'Top & Latest Products',
            'description' => 'Automatically lists active catalog products.',
            'default_max_items' => 40,
        ],
        'blog' => [
            'id' => 'blog',
            'xml_slug' => 'blog',
            'xml_path' => '/sitemap-blog.xml',
            'label' => 'Blog & Buying Guides',
            'description' => 'Published articles from Blog Management.',
            'default_max_items' => 30,
        ],
        'policies' => [
            'id' => 'policies',
            'xml_slug' => 'policies',
            'xml_path' => '/sitemap-policies.xml',
            'label' => 'Legal & Policy Pages',
            'description' => 'Privacy policy, return policy, and custom informational pages.',
            'default_max_items' => 15,
        ],
    ];

    public const XML_SLUG_TO_SECTION = [
        'pages' => 'main_pages',
        'categories' => 'categories',
        'products' => 'products',
        'blog' => 'blog',
        'policies' => 'policies',
    ];

    public function getTenantCachePrefix(): string
    {
        $db = TenantDatabaseManager::currentDatabase() ?: 'default';
        return 'seo_files:' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $db);
    }

    public function clearCache(): void
    {
        $prefix = $this->getTenantCachePrefix();
        Cache::forget("{$prefix}:index");
        Cache::forget("{$prefix}:html");
        Cache::forget("{$prefix}:robots");
        foreach (array_keys(self::XML_SLUG_TO_SECTION) as $xmlSlug) {
            Cache::forget("{$prefix}:xml:{$xmlSlug}");
            for ($page = 1; $page <= 100; $page++) {
                Cache::forget("{$prefix}:xml:{$xmlSlug}:{$page}");
            }
        }
    }

    /**
     * Resolve the public storefront base URL (scheme + host) for the current tenant.
     */
    public function resolveStorefrontBaseUrl(?Request $request = null): string
    {
        // 1. Explicit storefront base URL passed by frontend SSR / Route Handler
        if ($request) {
            $explicit = $request->query('site_url') ?: $request->header('X-Storefront-Url');
            if (is_string($explicit) && preg_match('#^https?://#i', trim($explicit))) {
                $candidate = rtrim(trim($explicit), '/');
                $host = strtolower((string) parse_url($candidate, PHP_URL_HOST));
                $allowed = [];
                foreach ([$this->getConfiguredStoreUrl(), env('FRONTEND_URL')] as $u) {
                    if (is_string($u) && parse_url($u, PHP_URL_HOST)) $allowed[] = strtolower((string) parse_url($u, PHP_URL_HOST));
                }
                $tenantDomain = TenantDatabaseManager::currentTenantDomain($request);
                if (is_string($tenantDomain) && $tenantDomain !== '') {
                    $td = strtolower(trim($tenantDomain));
                    foreach (['admin.','api.'] as $pre) if (str_starts_with($td, $pre)) $td = substr($td, strlen($pre));
                    $allowed[] = $td; $allowed[] = 'www.' . $td;
                }
                if (in_array($host, array_unique($allowed), true) || str_starts_with($host, 'localhost') || $host === '127.0.0.1') {
                    return $candidate;
                }
            }
        }

        // 2. Resolved tenant domain from TenantDatabaseManager
        $domain = TenantDatabaseManager::currentTenantDomain($request);
        if (is_string($domain) && $domain !== '') {
            $cleanHost = strtolower(trim($domain));
            // Strip admin. prefix so admin.bismillahfashionusa.com -> bismillahfashionusa.com
            if (str_starts_with($cleanHost, 'admin.')) {
                $cleanHost = substr($cleanHost, 6);
            }
            if (str_starts_with($cleanHost, 'api.')) {
                $cleanHost = substr($cleanHost, 4);
            }

            // If localhost / 127.0.0.1, prefer configured store_url/canonical_url or http://localhost:3001
            if (str_starts_with($cleanHost, 'localhost') || str_starts_with($cleanHost, '127.0.0.1')) {
                $configured = $this->getConfiguredStoreUrl();
                if ($configured) {
                    return $configured;
                }
                return 'http://localhost:3001';
            }

            if ($cleanHost === 'ecommerce-admin-zsi.vercel.app') {
                return 'https://goldenmarkstore.com';
            }

            return 'https://' . $cleanHost;
        }

        // 3. Configured store URL in tenant site_settings
        $configured = $this->getConfiguredStoreUrl();
        if ($configured) {
            return $configured;
        }

        return rtrim((string) env('FRONTEND_URL', 'https://goldenmarkstore.com'), '/');
    }

    private function getConfiguredStoreUrl(): ?string
    {
        $candidates = [
            SiteSetting::getValue('store_url'),
            SiteSetting::getValue('site_url'),
            SiteSetting::getValue('canonical_url'),
        ];

        foreach ($candidates as $url) {
            if (is_string($url) && preg_match('#^https?://#i', trim($url))) {
                return rtrim(trim($url), '/');
            }
        }

        return null;
    }

    public function getTenantStoreName(): string
    {
        $name = SiteSetting::getValue('site_name')
            ?: SiteSetting::getValue('store_name')
            ?: SiteSetting::getValue('company_name');

        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        return 'Our Store';
    }

    /**
     * Load normalized sitemap configuration for the current tenant.
     */
    public function getSitemapConfig(): array
    {
        $raw = SiteSetting::where('group', 'sitemap')
            ->get()
            ->pluck('value', 'key')
            ->toArray();

        $storeName = $this->getTenantStoreName();

        $savedSections = is_array($raw['sections'] ?? null) ? $raw['sections'] : [];
        $savedById = [];
        foreach ($savedSections as $sec) {
            if (is_array($sec) && !empty($sec['id'])) {
                $savedById[(string) $sec['id']] = $sec;
            }
        }

        $sections = [];
        foreach (self::SECTION_META as $id => $meta) {
            $saved = $savedById[$id] ?? [];
            $sections[] = [
                'id' => $id,
                'xml_slug' => $meta['xml_slug'],
                'xml_path' => $meta['xml_path'],
                'label' => $meta['label'],
                'description' => $meta['description'],
                'enabled' => array_key_exists('enabled', $saved)
                    ? filter_var($saved['enabled'], FILTER_VALIDATE_BOOLEAN)
                    : true,
                'maxItems' => max(1, min(500, (int) ($saved['maxItems'] ?? $meta['default_max_items']))),
            ];
        }

        $customLinks = [];
        if (is_array($raw['custom_links'] ?? null)) {
            foreach ($raw['custom_links'] as $idx => $link) {
                if (!is_array($link)) {
                    continue;
                }
                $label = trim((string) ($link['label'] ?? ''));
                $href = trim((string) ($link['href'] ?? ''));
                if ($label === '' || $href === '') {
                    continue;
                }
                if (!str_starts_with($href, '/') && !preg_match('#^https?://#i', $href)) {
                    $href = '/' . $href;
                }
                $customLinks[] = [
                    'id' => (string) ($link['id'] ?? ('cl-' . ($idx + 1))),
                    'label' => $label,
                    'href' => $href,
                ];
            }
        }

        $columns = (string) ($raw['columns'] ?? '3');
        if (!in_array($columns, ['2', '3', '4'], true)) {
            $columns = '3';
        }

        return [
            'enabled' => array_key_exists('enabled', $raw)
                ? filter_var($raw['enabled'], FILTER_VALIDATE_BOOLEAN)
                : true,
            'page_title' => is_string($raw['page_title'] ?? null) && trim($raw['page_title']) !== ''
                ? trim($raw['page_title'])
                : 'Storefront Sitemap',
            'subtitle' => is_string($raw['subtitle'] ?? null) && trim($raw['subtitle']) !== ''
                ? trim($raw['subtitle'])
                : "Browse every section, category, guide, and policy across {$storeName}.",
            'route_slug' => '/sitemap',
            'columns' => $columns,
            'show_counts' => array_key_exists('show_counts', $raw)
                ? filter_var($raw['show_counts'], FILTER_VALIDATE_BOOLEAN)
                : true,
            'sections' => $sections,
            'custom_links' => $customLinks,
            'last_xml_sync' => $raw['last_xml_sync'] ?? null,
        ];
    }

    /**
     * Save sitemap settings to current tenant's site_settings table.
     */
    public function saveSitemapConfig(array $input): array
    {
        $current = $this->getSitemapConfig();

        $sectionsInput = is_array($input['sections'] ?? null) ? $input['sections'] : $current['sections'];
        $normalizedSections = [];
        foreach ($sectionsInput as $sec) {
            if (!is_array($sec) || empty($sec['id']) || !isset(self::SECTION_META[$sec['id']])) {
                continue;
            }
            $normalizedSections[] = [
                'id' => (string) $sec['id'],
                'enabled' => filter_var($sec['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'maxItems' => max(1, min(500, (int) ($sec['maxItems'] ?? self::SECTION_META[$sec['id']]['default_max_items']))),
            ];
        }

        $customLinks = [];
        if (is_array($input['custom_links'] ?? null)) {
            foreach ($input['custom_links'] as $idx => $link) {
                if (!is_array($link)) {
                    continue;
                }
                $label = trim((string) ($link['label'] ?? ''));
                $href = trim((string) ($link['href'] ?? ''));
                if ($label === '' || $href === '') {
                    continue;
                }
                if (!str_starts_with($href, '/') && !preg_match('#^https?://#i', $href)) {
                    $href = '/' . $href;
                }
                $customLinks[] = [
                    'id' => (string) ($link['id'] ?? ('cl-' . ($idx + 1))),
                    'label' => $label,
                    'href' => $href,
                ];
            }
        }

        $columns = (string) ($input['columns'] ?? $current['columns']);
        if (!in_array($columns, ['2', '3', '4'], true)) {
            $columns = '3';
        }

        $payload = [
            'enabled' => array_key_exists('enabled', $input)
                ? filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN)
                : $current['enabled'],
            'page_title' => trim((string) ($input['page_title'] ?? $current['page_title'])) ?: 'Storefront Sitemap',
            'subtitle' => trim((string) ($input['subtitle'] ?? $current['subtitle'])),
            'route_slug' => '/sitemap',
            'columns' => $columns,
            'show_counts' => array_key_exists('show_counts', $input)
                ? filter_var($input['show_counts'], FILTER_VALIDATE_BOOLEAN)
                : $current['show_counts'],
            'sections' => $normalizedSections,
            'custom_links' => $customLinks,
            'last_xml_sync' => now()->toIso8601String(),
        ];

        foreach ($payload as $key => $value) {
            SiteSetting::updateOrCreate(
                ['key' => $key, 'group' => 'sitemap'],
                ['value' => $value, 'type' => is_array($value) ? 'json' : 'text']
            );
        }

        $this->clearCache();

        return $this->getSitemapConfig();
    }

    /**
     * Build the automatic list of XML sitemaps for the current tenant:
     * - Master index: /sitemap.xml
     * - Child XML sitemaps for every enabled section (linked automatically in /sitemap.xml & /robots.txt)
     */
    public function getSitemapIndexData(string $baseUrl): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $prefix = $this->getTenantCachePrefix();
        $cacheKey = "{$prefix}:index";

        $cached = Cache::remember($cacheKey, 3600, function () {
            $config = $this->getSitemapConfig();
            $nowIso = now()->toIso8601String();
            $children = [];

            foreach ($config['sections'] as $sec) {
                if (!$sec['enabled']) {
                    continue;
                }
                $xmlSlug = $sec['xml_slug'];
                $total = $this->sectionCount($sec['id'], $config['custom_links']);
                $pages = max(1, (int) ceil($total / 5000));
                for ($page = 1; $page <= $pages; $page++) {
                    $urls = $page === 1 ? $this->getXmlSectionUrls($xmlSlug, 5000, 1) : [];
                    $latestMod = $nowIso;
                    foreach ($urls as $u) { if (!empty($u['lastmod'])) { $latestMod = $u['lastmod']; break; } }
                    $children[] = [
                        'id' => $sec['id'],
                        'xml_slug' => $page > 1 ? $xmlSlug . '-' . $page : $xmlSlug,
                        'label' => $sec['label'] . ($page > 1 ? ' (page ' . $page . ')' : ''),
                        'path' => $page > 1 ? '/sitemap-' . $xmlSlug . '-' . $page . '.xml' : $sec['xml_path'],
                        'count' => max(0, min(5000, $total - (($page - 1) * 5000))),
                        'page' => $page,
                        'pages' => $pages,
                        'lastmod' => $latestMod,
                    ];
                }
            }

            return [
                'last_xml_sync' => $config['last_xml_sync'] ?? $nowIso,
                'children' => $children,
            ];
        });

        $childrenWithUrls = array_map(function (array $child) use ($baseUrl) {
            return [
                ...$child,
                'url' => $baseUrl . $child['path'],
            ];
        }, $cached['children']);

        return [
            'base_url' => $baseUrl,
            'index_url' => $baseUrl . '/sitemap.xml',
            'last_xml_sync' => $cached['last_xml_sync'],
            'sitemaps' => $childrenWithUrls,
            'total_urls' => array_sum(array_column($childrenWithUrls, 'count')),
        ];
    }

    /**
     * Return automatic Sitemap directive URLs for robots.txt.
     * Always starts with the master /sitemap.xml followed by every enabled child XML sitemap.
     */
    public function getAutoSitemapDirectiveUrls(string $baseUrl): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $config = $this->getSitemapConfig();

        $urls = [$baseUrl . '/sitemap.xml'];
        foreach ($this->getSitemapIndexData($baseUrl)['sitemaps'] as $child) {
            $urls[] = $child['url'];
        }

        return array_values(array_unique($urls));
    }

    /**
     * Get URLs for a single XML sitemap section (pages, categories, products, blog, policies).
     */
    public function getXmlSectionUrls(string $xmlSlug, int $limit = 5000, int $page = 1): array
    {
        if (!isset(self::XML_SLUG_TO_SECTION[$xmlSlug])) {
            return [];
        }

        $sectionId = self::XML_SLUG_TO_SECTION[$xmlSlug];
        $config = $this->getSitemapConfig();

        $isEnabled = false;
        foreach ($config['sections'] as $sec) {
            if ($sec['id'] === $sectionId) {
                $isEnabled = (bool) $sec['enabled'];
                break;
            }
        }

        if (!$isEnabled) {
            return [];
        }

        $page = max(1, $page);
        $prefix = $this->getTenantCachePrefix();
        $cacheKey = "{$prefix}:xml:{$xmlSlug}:{$page}";

        return Cache::remember($cacheKey, 3600, function () use ($sectionId, $config, $limit, $page) {
            return $this->querySectionItems($sectionId, $limit, $config['custom_links'], ($page - 1) * $limit);
        });
    }

    /**
     * Build HTML sitemap payload (respecting maxItems per section) for both storefront and admin preview.
     */
    public function getHtmlSitemapData(?int $previewLimit = null): array
    {
        $config = $this->getSitemapConfig();
        $sectionsOutput = [];

        foreach ($config['sections'] as $sec) {
            $effectiveLimit = $previewLimit !== null
                ? min($previewLimit, (int) $sec['maxItems'])
                : (int) $sec['maxItems'];

            $items = $sec['enabled']
                ? $this->querySectionItems($sec['id'], $effectiveLimit, [])
                : [];

            $sectionsOutput[] = [
                'id' => $sec['id'],
                'xml_slug' => $sec['xml_slug'],
                'xml_path' => $sec['xml_path'],
                'label' => $sec['label'],
                'description' => $sec['description'],
                'enabled' => $sec['enabled'],
                'maxItems' => $sec['maxItems'],
                'links' => array_map(fn (array $item) => [
                    'label' => $item['label'],
                    'href' => $item['path'],
                ], $items),
            ];
        }

        return [
            'enabled' => $config['enabled'],
            'page_title' => $config['page_title'],
            'subtitle' => $config['subtitle'],
            'route_slug' => $config['route_slug'],
            'columns' => $config['columns'],
            'show_counts' => $config['show_counts'],
            'last_xml_sync' => $config['last_xml_sync'],
            'sections' => $sectionsOutput,
            'custom_links' => $config['custom_links'],
        ];
    }

    /**
     * Query real items from the current tenant database for a section.
     *
     * @return array<int, array{label: string, path: string, lastmod: ?string, changefreq: string, priority: string}>
     */
    public function sectionCount(string $sectionId, array $customLinks = []): int
    {
        try {
            return match ($sectionId) {
                'main_pages' => 6 + count($customLinks),
                'categories' => Schema::hasTable('categories') ? Category::whereNotNull('slug')->where('slug','!=','')
                    ->where(fn ($q) => $q->whereIn('status',['active','1',1])->orWhereNull('status'))->count() : 0,
                'products' => Schema::hasTable('products') ? Product::whereNotNull('slug')->where('slug','!=','')
                    ->whereIn('status',['active','published','1',1])->count() : 0,
                'blog' => Schema::hasTable('blog_posts') ? BlogPost::whereNotNull('slug')->where('slug','!=','')
                    ->whereIn('status',['published','active','1',1])->count() : 0,
                'policies' => Schema::hasTable('pages') ? Page::whereNotNull('slug')->where('slug','!=','')
                    ->where(fn ($q) => $q->whereIn('status',['published','active','1',1])->orWhereNull('status'))->count() : 0,
                default => 0,
            };
        } catch (\Throwable) { return 0; }
    }

    private function querySectionItems(string $sectionId, int $limit, array $customLinks = [], int $offset = 0): array
    {
        $items = [];

        if ($sectionId === 'main_pages') {
            $defaults = [
                ['label' => 'Home', 'path' => '/', 'changefreq' => 'daily', 'priority' => '1.0'],
                ['label' => 'Shop All Products', 'path' => '/products', 'changefreq' => 'daily', 'priority' => '0.9'],
                ['label' => 'Blog & Guides', 'path' => '/blog', 'changefreq' => 'weekly', 'priority' => '0.7'],
                ['label' => 'Help & Support', 'path' => '/help', 'changefreq' => 'monthly', 'priority' => '0.5'],
                ['label' => 'Track Order', 'path' => '/track-order', 'changefreq' => 'monthly', 'priority' => '0.4'],
                ['label' => 'HTML Sitemap', 'path' => '/sitemap', 'changefreq' => 'weekly', 'priority' => '0.4'],
            ];

            foreach ($defaults as $row) {
                $items[] = [
                    'label' => $row['label'],
                    'path' => $row['path'],
                    'lastmod' => now()->toIso8601String(),
                    'changefreq' => $row['changefreq'],
                    'priority' => $row['priority'],
                ];
            }

            foreach ($customLinks as $link) {
                $href = trim((string) ($link['href'] ?? ''));
                if ($href === '') {
                    continue;
                }
                $items[] = [
                    'label' => (string) ($link['label'] ?? $href),
                    'path' => $href,
                    'lastmod' => now()->toIso8601String(),
                    'changefreq' => 'weekly',
                    'priority' => '0.6',
                ];
            }

            return array_slice($items, $offset, $limit);
        }

        if ($sectionId === 'categories' && Schema::hasTable('categories')) {
            $allCategories = Category::query()
                ->select(['id', 'name', 'slug', 'parent_id', 'status', 'updated_at'])
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->where(function ($q) {
                    $q->where('status', 'active')
                      ->orWhere('status', '1')
                      ->orWhere('status', 1)
                      ->orWhereNull('status');
                })
                ->orderByDesc('updated_at')->orderBy('id')
                ->get()
                ->keyBy('id');

            $skipped = 0;
            foreach ($allCategories as $cat) {
                if (count($items) >= $limit) {
                    break;
                }
                if ($skipped < $offset) { $skipped++; continue; }
                $trail = $this->buildCategorySlugTrail($cat, $allCategories);
                if (empty($trail)) {
                    continue;
                }
                $items[] = [
                    'label' => (string) ($cat->name ?: $cat->slug),
                    'path' => '/' . implode('/', $trail),
                    'lastmod' => $cat->updated_at ? $cat->updated_at->toIso8601String() : null,
                    'changefreq' => 'weekly',
                    'priority' => count($trail) === 1 ? '0.85' : '0.8',
                ];
            }

            return $items;
        }

        if ($sectionId === 'products' && Schema::hasTable('products')) {
            $allCategories = Schema::hasTable('categories')
                ? Category::query()->select(['id', 'slug', 'parent_id'])->get()->keyBy('id')
                : collect();

            $products = Product::query()
                ->select(['id', 'name', 'slug', 'category_id', 'sub_category_id', 'sub_sub_category_id', 'updated_at'])
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->where(function ($q) {
                    $q->where('status', 'active')
                      ->orWhere('status', 'published')
                      ->orWhere('status', '1')
                      ->orWhere('status', 1);
                })
                ->orderByDesc('updated_at')->orderBy('id')
                ->offset($offset)->limit($limit)
                ->get();

            foreach ($products as $product) {
                $slug = trim((string) $product->slug);
                if ($slug === '') {
                    continue;
                }

                $deepestCatId = $product->sub_sub_category_id
                    ?: ($product->sub_category_id ?: $product->category_id);

                $trail = [];
                if ($deepestCatId && $allCategories->has($deepestCatId)) {
                    $trail = $this->buildCategorySlugTrail($allCategories->get($deepestCatId), $allCategories);
                }

                $path = !empty($trail)
                    ? '/' . implode('/', array_merge($trail, [$slug]))
                    : '/' . $slug;

                $items[] = [
                    'label' => (string) ($product->name ?: $slug),
                    'path' => $path,
                    'lastmod' => $product->updated_at ? $product->updated_at->toIso8601String() : null,
                    'changefreq' => 'weekly',
                    'priority' => '0.8',
                ];
            }

            return $items;
        }

        if ($sectionId === 'blog' && Schema::hasTable('blog_posts')) {
            $posts = BlogPost::query()
                ->select(['id', 'title', 'slug', 'updated_at', 'published_at'])
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->where(function ($q) {
                    $q->where('status', 'published')
                      ->orWhere('status', 'active')
                      ->orWhere('status', '1')
                      ->orWhere('status', 1);
                })
                ->orderByDesc('published_at')
                ->orderByDesc('updated_at')->orderBy('id')
                ->offset($offset)->limit($limit)
                ->get();

            foreach ($posts as $post) {
                $slug = trim((string) $post->slug);
                if ($slug === '') {
                    continue;
                }
                $items[] = [
                    'label' => (string) ($post->title ?: $slug),
                    'path' => '/blog/' . $slug,
                    'lastmod' => $post->updated_at ? $post->updated_at->toIso8601String() : null,
                    'changefreq' => 'weekly',
                    'priority' => '0.7',
                ];
            }

            return $items;
        }

        if ($sectionId === 'policies' && Schema::hasTable('pages')) {
            $pages = Page::query()
                ->select(['id', 'title', 'slug', 'updated_at'])
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->where(function ($q) {
                    $q->where('status', 'published')
                      ->orWhere('status', 'active')
                      ->orWhere('status', '1')
                      ->orWhere('status', 1)
                      ->orWhereNull('status');
                })
                ->orderByDesc('updated_at')->orderBy('id')
                ->offset($offset)->limit($limit)
                ->get();

            foreach ($pages as $page) {
                $slug = ltrim(trim((string) $page->slug), '/');
                if ($slug === '') {
                    continue;
                }
                $items[] = [
                    'label' => (string) ($page->title ?: $slug),
                    'path' => '/p/' . $slug,
                    'lastmod' => $page->updated_at ? $page->updated_at->toIso8601String() : null,
                    'changefreq' => 'monthly',
                    'priority' => '0.5',
                ];
            }

            return $items;
        }

        return $items;
    }

    private function buildCategorySlugTrail($category, $allCategories): array
    {
        $trail = [];
        $visited = [];
        $current = $category;

        while ($current) {
            if (isset($visited[$current->id])) {
                break;
            }
            $visited[$current->id] = true;
            $slug = trim((string) ($current->slug ?? ''));
            if ($slug !== '') {
                array_unshift($trail, $slug);
            }
            $parentId = $current->parent_id ?? null;
            $current = ($parentId && $allCategories->has($parentId)) ? $allCategories->get($parentId) : null;
        }

        return $trail;
    }

    /**
     * Force-regenerate sitemap cache for the current tenant and update timestamp.
     */
    public function regenerate(string $baseUrl): array
    {
        $this->clearCache();

        $nowIso = now()->toIso8601String();
        SiteSetting::updateOrCreate(
            ['key' => 'last_xml_sync', 'group' => 'sitemap'],
            ['value' => $nowIso, 'type' => 'text']
        );

        return $this->getSitemapIndexData($baseUrl);
    }

    /**
     * Default robots.txt rule groups for a tenant without saved rules.
     */
    public function getDefaultRobotGroups(): array
    {
        return [
            [
                'id' => 'group-default',
                'userAgent' => '*',
                'allow' => ['/', '/products', '/blog'],
                'disallow' => [
                    '/admin',
                    '/cart',
                    '/checkout',
                    '/my-account',
                    '/account',
                    '/login',
                    '/register',
                    '/api/',
                    '/search?*',
                ],
                'crawlDelay' => '',
            ],
            [
                'id' => 'group-ai',
                'userAgent' => 'GPTBot',
                'allow' => [],
                'disallow' => ['/checkout', '/my-account', '/account'],
                'crawlDelay' => '5',
            ],
        ];
    }

    /**
     * Serialize rule groups + auto sitemap directives into a valid robots.txt string.
     */
    public function serializeRobotsTxt(array $groups, array $sitemaps): string
    {
        $lines = [];

        foreach (array_values($groups) as $idx => $group) {
            if ($idx > 0) {
                $lines[] = '';
            }
            $ua = trim((string) ($group['userAgent'] ?? '*')) ?: '*';
            $lines[] = "User-agent: {$ua}";

            foreach ((array) ($group['allow'] ?? []) as $path) {
                $p = trim((string) $path);
                if ($p !== '') {
                    $lines[] = "Allow: {$p}";
                }
            }

            foreach ((array) ($group['disallow'] ?? []) as $path) {
                $p = trim((string) $path);
                if ($p !== '') {
                    $lines[] = "Disallow: {$p}";
                }
            }

            $delay = trim((string) ($group['crawlDelay'] ?? ''));
            if ($delay !== '') {
                $lines[] = "Crawl-delay: {$delay}";
            }
        }

        $validSitemaps = array_values(array_filter(array_map(
            fn ($s) => trim((string) $s),
            $sitemaps
        )));

        if (!empty($validSitemaps)) {
            $lines[] = '';
            foreach ($validSitemaps as $url) {
                $lines[] = "Sitemap: {$url}";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Load robots.txt config for the current tenant, with live auto-generated Sitemap directives.
     */
    public function getRobotsConfig(string $baseUrl): array
    {
        $raw = SiteSetting::where('group', 'robots')
            ->get()
            ->pluck('value', 'key')
            ->toArray();

        $mode = ($raw['mode'] ?? 'visual') === 'raw' ? 'raw' : 'visual';
        $groups = is_array($raw['groups'] ?? null) && !empty($raw['groups'])
            ? $raw['groups']
            : $this->getDefaultRobotGroups();

        // Always auto-generate Sitemap directives from enabled XML sitemaps for this tenant
        $autoSitemaps = $this->getAutoSitemapDirectiveUrls($baseUrl);

        if ($mode === 'raw' && is_string($raw['raw_text'] ?? null) && trim($raw['raw_text']) !== '') {
            $rawText = $this->syncAutoSitemapsIntoRawText($raw['raw_text'], $autoSitemaps);
        } else {
            $rawText = $this->serializeRobotsTxt($groups, $autoSitemaps);
        }

        return [
            'mode' => $mode,
            'groups' => $groups,
            'sitemaps' => $autoSitemaps,
            'raw_text' => $rawText,
            'storefront_url' => rtrim($baseUrl, '/'),
        ];
    }

    /**
     * Strip any old/stale Sitemap: lines from raw_text and append the live tenant auto Sitemap: directives.
     */
    public function syncAutoSitemapsIntoRawText(string $rawText, array $autoSitemaps): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $rawText) ?: [];
        $filtered = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*Sitemap\s*:/i', $line)) {
                continue;
            }
            $filtered[] = $line;
        }

        // Trim trailing blank lines
        while (!empty($filtered) && trim((string) end($filtered)) === '') {
            array_pop($filtered);
        }

        if (!empty($autoSitemaps)) {
            if (!empty($filtered)) {
                $filtered[] = '';
            }
            foreach ($autoSitemaps as $url) {
                $filtered[] = "Sitemap: {$url}";
            }
        }

        return implode("\n", $filtered);
    }

    /**
     * Save robots.txt settings to current tenant's site_settings table.
     */
    public function saveRobotsConfig(array $input, string $baseUrl): array
    {
        $mode = ($input['mode'] ?? 'visual') === 'raw' ? 'raw' : 'visual';
        $groups = is_array($input['groups'] ?? null) && !empty($input['groups'])
            ? $input['groups']
            : $this->getDefaultRobotGroups();

        $autoSitemaps = $this->getAutoSitemapDirectiveUrls($baseUrl);

        $rawText = $mode === 'raw' && is_string($input['raw_text'] ?? null)
            ? $this->syncAutoSitemapsIntoRawText($input['raw_text'], $autoSitemaps)
            : $this->serializeRobotsTxt($groups, $autoSitemaps);

        $payload = [
            'mode' => $mode,
            'groups' => $groups,
            'raw_text' => $rawText,
        ];

        foreach ($payload as $key => $value) {
            SiteSetting::updateOrCreate(
                ['key' => $key, 'group' => 'robots'],
                ['value' => $value, 'type' => is_array($value) ? 'json' : 'text']
            );
        }

        $this->clearCache();

        return $this->getRobotsConfig($baseUrl);
    }
}
