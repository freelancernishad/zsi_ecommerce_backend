<?php

namespace App\Http\Controllers\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\PageSeoMeta;
use App\Services\PageSeoSyncService;
use App\Services\TenantDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class EcommercePageSeoController extends Controller
{
    private const MAX_AUTO_DISCOVERED = 500;

    /**
     * Fetch SEO & Schema metadata for a normalized route path on the active tenant.
     */
    public function showByPath(Request $request)
    {
        $rawPath = $request->query('path', '/');
        $path = PageSeoMeta::normalizePath(is_string($rawPath) ? $rawPath : '/');

        try {
            if (!Schema::hasTable('page_seo_metas')) {
                return response()->json([
                    'success' => true,
                    'data' => null,
                ]);
            }

            $cacheKey = PageSeoMeta::cacheKeyForPath($path);
            $record = Cache::get($cacheKey);
            if (!$record) {
                $record = PageSeoMeta::where('path', $path)
                    ->where('is_active', true)
                    ->first()?->toArray();
                // Unknown paths are not saved: anybody can ask for any path here.
                if ($record) {
                    Cache::put($cacheKey, $record, 300);
                }
            }

            return response()->json([
                'success' => true,
                'data' => $record,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => true,
                'data' => null,
            ]);
        }
    }

    /**
     * Runtime auto-discovery: register a newly created static Next.js route if missing.
     */
    public function autoDiscover(Request $request)
    {
        $rawPath = $request->input('path');
        if (!is_string($rawPath) || trim($rawPath) === '') {
            return response()->json(['success' => false, 'registered' => false], 422);
        }

        if (str_contains($rawPath, '?') || str_contains($rawPath, '#')) {
            return response()->json(['success' => false, 'registered' => false], 422);
        }

        $path = PageSeoMeta::normalizePath($rawPath);
        if (strlen($path) > 200 || !preg_match('#^/[A-Za-z0-9/_\-]*$#', $path)) {
            return response()->json(['success' => false, 'registered' => false], 422);
        }

        // Reject API, Next internals, file extensions, and dynamic entity prefixes
        $blockedPrefixes = ['/api', '/_next', '/products/', '/p/', '/blog/', '/my-account/orders/', '/checkout/success/'];
        foreach ($blockedPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return response()->json(['success' => true, 'registered' => false]);
            }
        }
        if (preg_match('/\.[a-zA-Z0-9]{1,8}$/', $path)) {
            return response()->json(['success' => true, 'registered' => false]);
        }

        try {
            if (!Schema::hasTable('page_seo_metas')) {
                return response()->json(['success' => true, 'registered' => false]);
            }

            if (PageSeoMeta::where('path', $path)->exists()) {
                return response()->json(['success' => true, 'registered' => false]);
            }

            // This endpoint is public: only pages that the storefront really has are saved.
            if (!in_array($path, $this->storefrontPaths(), true)) {
                return response()->json(['success' => true, 'registered' => false]);
            }
            if (PageSeoMeta::where('source_type', 'auto_discovered')->count() >= self::MAX_AUTO_DISCOVERED) {
                return response()->json(['success' => true, 'registered' => false]);
            }

            $name = PageSeoSyncService::humanizePath($path);

            PageSeoMeta::firstOrCreate(
                ['path' => $path],
                [
                    'name' => $name,
                    'category' => PageSeoSyncService::inferCategoryFromPath($path),
                    'source_type' => 'auto_discovered',
                    'meta_title' => $name,
                    'robots' => PageSeoSyncService::inferRobotsFromPath($path),
                    'schema_type' => 'WebPage',
                    'schema_mode' => 'default',
                    'is_customized' => false,
                    'is_active' => true,
                ]
            );

            PageSeoMeta::clearCacheForPath($path);

            return response()->json(['success' => true, 'registered' => true]);
        } catch (\Throwable $e) {
            return response()->json(['success' => true, 'registered' => false]);
        }
    }

    /** Paths of the built-in pages and of the storefront's own page list (asked at most every 10 minutes). */
    private function storefrontPaths(): array
    {
        return Cache::remember('storefront_paths:' . TenantDatabaseManager::currentDatabase(), 600, function () {
            $branding = PageSeoSyncService::resolveTenantBranding();
            $routes = array_merge(
                array_column(PageSeoSyncService::getDefaultStaticPages(''), 'path'),
                array_map(fn ($route) => is_array($route) ? ($route['path'] ?? null) : $route, PageSeoSyncService::fetchStorefrontRoutes($branding['storeUrl']))
            );

            return array_values(array_unique(array_map(
                fn ($path) => PageSeoMeta::normalizePath($path),
                array_filter($routes, 'is_string')
            )));
        });
    }
}
