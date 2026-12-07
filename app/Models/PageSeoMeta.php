<?php

namespace App\Models;

use App\Services\TenantDatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PageSeoMeta extends Model
{
    protected $table = 'page_seo_metas';

    protected $fillable = [
        'path',
        'name',
        'category',
        'source_type',
        'source_id',
        'meta_title',
        'meta_description',
        'keywords',
        'canonical_url',
        'robots',
        'og_title',
        'og_description',
        'og_image',
        'schema_type',
        'schema_mode',
        'custom_json_ld',
        'is_customized',
        'is_active',
    ];

    protected $casts = [
        'source_id' => 'integer',
        'is_customized' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Normalize any URL or path string into a clean route path (e.g. "/", "/products", "/p/about").
     */
    public static function normalizePath(?string $raw): string
    {
        if (!is_string($raw)) {
            return '/';
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '/';
        }

        if (preg_match('#^https?://#i', $trimmed)) {
            $parsedPath = parse_url($trimmed, PHP_URL_PATH);
            $trimmed = is_string($parsedPath) ? $parsedPath : '/';
        }

        // Strip query string and fragment if passed
        $trimmed = explode('?', $trimmed, 2)[0];
        $trimmed = explode('#', $trimmed, 2)[0];
        $trimmed = preg_replace('#/+#', '/', $trimmed) ?? '/';

        if (!str_starts_with($trimmed, '/')) {
            $trimmed = '/' . $trimmed;
        }

        if ($trimmed !== '/') {
            $trimmed = rtrim($trimmed, '/');
        }

        return $trimmed === '' ? '/' : $trimmed;
    }

    /**
     * Build a tenant-scoped cache key for a normalized path.
     */
    public static function cacheKeyForPath(string $path): string
    {
        $db = TenantDatabaseManager::currentDatabase();
        $normalized = self::normalizePath($path);

        return "page_meta:{$db}:" . md5($normalized);
    }

    /**
     * Clear the cached SEO meta entry for a path on the active tenant.
     */
    public static function clearCacheForPath(string $path): void
    {
        try {
            Cache::forget(self::cacheKeyForPath($path));
        } catch (\Throwable $e) {
            // Ignore cache errors cleanly
        }
    }
}
