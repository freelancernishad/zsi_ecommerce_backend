<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Models\Blog\BlogPost;
use App\Models\Page;
use App\Models\PageSeoMeta;
use App\Models\Product;
use App\Services\PageSeoSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class AdminPageSeoMetaController extends Controller
{
    private function computeStatus(PageSeoMeta $row): string
    {
        $title = trim((string) $row->meta_title);
        $desc = trim((string) $row->meta_description);

        if ($title === '' && $desc === '') {
            return 'missing';
        }
        if ($title === '' || $desc === '' || mb_strlen($title) > 65 || mb_strlen($desc) > 165) {
            return 'warning';
        }

        return 'optimized';
    }

    private function computePageStats(): array
    {
        $rows = PageSeoMeta::where('source_type', '!=', 'product')->get();
        $total = $rows->count();
        $optimized = 0;
        $needsAttention = 0;
        $noindex = 0;

        foreach ($rows as $row) {
            if ($this->computeStatus($row) === 'optimized') {
                $optimized++;
            } else {
                $needsAttention++;
            }
            if (str_starts_with(strtolower((string) $row->robots), 'noindex')) {
                $noindex++;
            }
        }

        return [
            'total' => $total,
            'optimized' => $optimized,
            'needs_attention' => $needsAttention,
            'noindex' => $noindex,
        ];
    }

    /**
     * List all tracked page SEO metadata entries for the active tenant.
     */
    public function index(Request $request)
    {
        if (PageSeoMeta::count() === 0) {
            PageSeoSyncService::ensureDefaultsAndSync([], true);
        }

        $query = PageSeoMeta::query();

        if ($request->boolean('only_products')) {
            $query->where('source_type', 'product');
        } elseif (!$request->boolean('include_products')) {
            $query->where('source_type', '!=', 'product');
        }

        if ($request->filled('category') && $request->input('category') !== 'all') {
            $query->where('category', $request->input('category'));
        }

        if ($request->filled('source_type') && $request->input('source_type') !== 'all') {
            $query->where('source_type', $request->input('source_type'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('path', 'like', "%{$search}%")
                    ->orWhere('meta_title', 'like', "%{$search}%");
            });
        }

        $rows = $query
            ->orderByRaw("CASE source_type WHEN 'static' THEN 1 WHEN 'auto_discovered' THEN 2 WHEN 'cms_page' THEN 3 WHEN 'blog' THEN 4 WHEN 'custom' THEN 5 ELSE 6 END")
            ->orderBy('id')
            ->get();

        $statusFilter = $request->input('status', 'all');
        if ($statusFilter === 'optimized' || $statusFilter === 'attention') {
            $rows = $rows->filter(function (PageSeoMeta $row) use ($statusFilter) {
                $status = $this->computeStatus($row);
                return $statusFilter === 'optimized' ? $status === 'optimized' : $status !== 'optimized';
            })->values();
        }

        $branding = PageSeoSyncService::resolveTenantBranding();

        return response()->json([
            'success' => true,
            'tenant_branding' => [
                'store_name' => $branding['storeName'],
                'store_url' => $branding['storeUrl'],
            ],
            'stats' => $this->computePageStats(),
            'data' => $rows,
        ]);
    }

    /**
     * Fetch persisted SEO & Schema overrides for a batch of product IDs or paths.
     */
    public function productOverrides(Request $request)
    {
        $idsRaw = $request->input('ids', '');
        $pathsRaw = $request->input('paths', '');

        $ids = is_array($idsRaw)
            ? array_filter(array_map('intval', $idsRaw))
            : array_filter(array_map('intval', explode(',', (string) $idsRaw)));

        $paths = is_array($pathsRaw)
            ? array_filter(array_map(fn ($p) => PageSeoMeta::normalizePath((string) $p), $pathsRaw))
            : array_filter(array_map(fn ($p) => trim((string) $p) !== '' ? PageSeoMeta::normalizePath((string) $p) : '', explode(',', (string) $pathsRaw)));

        if (empty($ids) && empty($paths)) {
            return response()->json([
                'success' => true,
                'data' => [],
            ]);
        }

        $query = PageSeoMeta::where('source_type', 'product');
        $query->where(function ($q) use ($ids, $paths) {
            if (!empty($ids)) {
                $q->whereIn('source_id', $ids);
            }
            if (!empty($paths)) {
                if (!empty($ids)) {
                    $q->orWhereIn('path', $paths);
                } else {
                    $q->whereIn('path', $paths);
                }
            }
        });

        return response()->json([
            'success' => true,
            'data' => $query->get(),
        ]);
    }

    /**
     * Create or update a PageSeoMeta row (supports both POST upsert and PUT by ID).
     */
    public function upsert(Request $request, $id = null)
    {
        $validator = Validator::make($request->all(), [
            'path' => 'required|string|max:500',
            'name' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:64',
            'source_type' => 'nullable|string|max:32',
            'source_id' => 'nullable|integer',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string',
            'keywords' => 'nullable|string',
            'canonical_url' => 'nullable|string|max:500',
            'robots' => 'nullable|string|max:64',
            'og_title' => 'nullable|string|max:255',
            'og_description' => 'nullable|string',
            'og_image' => 'nullable|string|max:500',
            'schema_type' => 'nullable|string|max:64',
            'schema_mode' => 'nullable|in:default,custom',
            'custom_json_ld' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $schemaMode = $request->input('schema_mode', 'default');
        $customJsonLd = $request->input('custom_json_ld');
        if ($schemaMode === 'custom' && is_string($customJsonLd) && trim($customJsonLd) !== '') {
            json_decode($customJsonLd, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return response()->json([
                    'success' => false,
                    'message' => 'Custom JSON-LD contains invalid JSON: ' . json_last_error_msg(),
                ], 422);
            }
        }

        $normalizedPath = PageSeoMeta::normalizePath((string) $request->input('path'));
        $sourceType = $request->input('source_type');
        $sourceId = $request->filled('source_id') ? (int) $request->input('source_id') : null;

        $record = null;
        if ($id !== null) {
            $record = PageSeoMeta::findOrFail($id);
            $conflict = PageSeoMeta::where('path', $normalizedPath)
                ->where('id', '!=', $record->id)
                ->first();
            if ($conflict) {
                return response()->json([
                    'success' => false,
                    'message' => "Another SEO entry already exists for path {$normalizedPath}.",
                ], 422);
            }
        } else {
            if ($sourceType && $sourceId) {
                $record = PageSeoMeta::where('source_type', $sourceType)
                    ->where('source_id', $sourceId)
                    ->first();
            }
            if (!$record) {
                $record = PageSeoMeta::where('path', $normalizedPath)->first();
            }
        }

        $oldPath = $record?->path;

        $payload = [
            'path' => $normalizedPath,
            'name' => trim((string) ($request->input('name') ?: $record?->name ?: PageSeoSyncService::humanizePath($normalizedPath))),
            'category' => $request->input('category') ?: $record?->category ?: PageSeoSyncService::inferCategoryFromPath($normalizedPath),
            'source_type' => $sourceType ?: $record?->source_type ?: 'custom',
            'source_id' => $sourceId ?? $record?->source_id,
            'meta_title' => $request->exists('meta_title') ? $request->input('meta_title') : $record?->meta_title,
            'meta_description' => $request->exists('meta_description') ? $request->input('meta_description') : $record?->meta_description,
            'keywords' => $request->exists('keywords') ? $request->input('keywords') : $record?->keywords,
            'canonical_url' => $request->exists('canonical_url') ? $request->input('canonical_url') : $record?->canonical_url,
            'robots' => $request->input('robots') ?: $record?->robots ?: 'index, follow',
            'og_title' => $request->exists('og_title') ? $request->input('og_title') : $record?->og_title,
            'og_description' => $request->exists('og_description') ? $request->input('og_description') : $record?->og_description,
            'og_image' => $request->exists('og_image') ? $request->input('og_image') : $record?->og_image,
            'schema_type' => $request->input('schema_type') ?: $record?->schema_type ?: 'WebPage',
            'schema_mode' => $schemaMode ?: $record?->schema_mode ?: 'default',
            'custom_json_ld' => $request->exists('custom_json_ld') ? $customJsonLd : $record?->custom_json_ld,
            'is_customized' => true,
            'is_active' => $request->exists('is_active') ? $request->boolean('is_active') : ($record?->is_active ?? true),
        ];

        if ($record) {
            $record->update($payload);
        } else {
            $record = PageSeoMeta::create($payload);
        }

        // Two-way quiet sync back to underlying CMS Page / Product / BlogPost
        $this->syncBackToEntity($record);

        if ($oldPath && $oldPath !== $record->path) {
            PageSeoMeta::clearCacheForPath($oldPath);
        }
        PageSeoMeta::clearCacheForPath($record->path);

        return response()->json([
            'success' => true,
            'message' => 'Page SEO metadata saved successfully.',
            'data' => $record->fresh(),
        ]);
    }

    /**
     * Sync SEO fields back to CMS Page, Product, or BlogPost silently to avoid observer loops.
     */
    private function syncBackToEntity(PageSeoMeta $record): void
    {
        if (!$record->source_id) {
            return;
        }

        try {
            if ($record->source_type === 'cms_page' && Schema::hasTable('pages')) {
                $page = Page::find($record->source_id);
                if ($page) {
                    $page->meta_title = $record->meta_title;
                    $page->meta_description = $record->meta_description;
                    $page->saveQuietly();
                }
            } elseif ($record->source_type === 'product' && Schema::hasTable('products')) {
                $product = Product::find($record->source_id);
                if ($product) {
                    $product->seo_title = $record->meta_title;
                    $product->seo_description = $record->meta_description;
                    $product->saveQuietly();
                }
            } elseif ($record->source_type === 'blog' && Schema::hasTable('blog_posts')) {
                $post = BlogPost::find($record->source_id);
                if ($post) {
                    $post->meta_title = $record->meta_title;
                    $post->meta_description = $record->meta_description;
                    $post->focus_keyword = $record->keywords;
                    if ($record->canonical_url) {
                        $post->canonical_url = $record->canonical_url;
                    }
                    $post->saveQuietly();
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal if underlying model update fails
        }
    }

    /**
     * Delete a custom or auto-discovered route SEO entry.
     */
    public function destroy(Request $request, $id)
    {
        $record = PageSeoMeta::findOrFail($id);

        if ($record->source_type === 'static' && !$request->boolean('force')) {
            return response()->json([
                'success' => false,
                'message' => 'Core storefront routes cannot be deleted. Set Robots to "noindex, nofollow" instead.',
            ], 422);
        }

        $path = $record->path;
        $record->delete();
        PageSeoMeta::clearCacheForPath($path);

        return response()->json([
            'success' => true,
            'message' => 'Page SEO entry removed.',
        ]);
    }

    /**
     * Sync static pages, CMS pages, blog posts, and newly discovered storefront routes into DB.
     */
    public function sync(Request $request)
    {
        $routes = $request->input('routes', []);
        if (!is_array($routes)) {
            $routes = [];
        }

        $summary = PageSeoSyncService::ensureDefaultsAndSync($routes, empty($routes));
        $branding = PageSeoSyncService::resolveTenantBranding();

        $rows = PageSeoMeta::where('source_type', '!=', 'product')
            ->orderByRaw("CASE source_type WHEN 'static' THEN 1 WHEN 'auto_discovered' THEN 2 WHEN 'cms_page' THEN 3 WHEN 'blog' THEN 4 WHEN 'custom' THEN 5 ELSE 6 END")
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'message' => $summary['created'] > 0
                ? "Synced {$summary['created']} new page(s) to database."
                : 'All storefront & CMS pages are already up to date.',
            'summary' => $summary,
            'tenant_branding' => [
                'store_name' => $branding['storeName'],
                'store_url' => $branding['storeUrl'],
            ],
            'stats' => $this->computePageStats(),
            'data' => $rows,
        ]);
    }
}
