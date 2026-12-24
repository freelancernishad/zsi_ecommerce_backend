<?php

namespace App\Http\Controllers\Ecommerce;

use App\Http\Controllers\Controller;
use App\Models\PageSeoMeta;
use App\Services\PageSeoSyncService;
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
        $rawPath = (string) $request->query('path', '/');
        $path = PageSeoMeta::normalizePath($rawPath);

        try {
            if (!Schema::hasTable('page_seo_metas')) {
                return response()->json([
                    'success' => true,
                    'data' => null,
                ]);
            }

            $cacheKey = PageSeoMeta::cacheKeyForPath($path);
            $record = Cache::remember($cacheKey, 300, function () use ($path) {
                $row = PageSeoMeta::where('path', $path)
                    ->where('is_active', true)
                    ->first();

                return $row ? $row->toArray() : null;
            });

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

            // This endpoint is public: stop invented paths from filling the table.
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
}
