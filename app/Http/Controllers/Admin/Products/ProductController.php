<?php

namespace App\Http\Controllers\Admin\Products;

use App\Exports\ProductsExport;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Services\CategoryMismatchDetector;
use App\Services\FileSystem\FileUploadService;
use App\Services\InventorySyncService;
use App\Services\ProductVariantSyncService;
use App\Support\SyncClock;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\TenantDatabaseManager;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ProductController extends Controller
{
    protected $fileUploadService;
    protected ProductVariantSyncService $variantSyncService;

    public function __construct(
        FileUploadService $fileUploadService,
        ProductVariantSyncService $variantSyncService
    ) {
        $this->fileUploadService = $fileUploadService;
        $this->variantSyncService = $variantSyncService;
    }

    protected function clearHomePublicCache(): void
    {
        $cacheKey = 'home_public_v4_' . (TenantDatabaseManager::currentDatabase() ?: 'default');
        Cache::store('file')->forget($cacheKey);
    }

    // Admin needs cost/supplier fields visible; mirror of Product::$hidden (#20)
    private const ADMIN_VISIBLE_PRODUCT_FIELDS = [
        'cost_per_item', 'sync_markup_type', 'sync_markup_value',
        'supplier_unavailable_supplier', 'supplier_unavailable_reason',
        'amazon_asin', 'amazon_url', 'aliexpress_product_id', 'aliexpress_url',
        'aliexpress_store_name', 'cj_product_id', 'cj_spu',
        'walmart_item_id', 'walmart_product_url', 'walmart_upc',
        'alibaba_product_id', 'alibaba_url', 'alibaba_supplier_name',
        'alibaba_moq', 'supplier_shipping_cost',
    ];

    private const ADMIN_VISIBLE_VARIANT_FIELDS = [
        'cj_vid', 'cj_variant_sku', 'cj_weight',
        'amazon_asin', 'amazon_variant_sku',
        'aliexpress_sku_id', 'aliexpress_variant_sku',
        'walmart_variant_id', 'walmart_variant_sku',
        'alibaba_sku_id', 'alibaba_variant_sku',
        'supplier_shipping_cost',
    ];

    protected function revealProductForAdmin(Product $product): Product
    {
        $product->makeVisible(self::ADMIN_VISIBLE_PRODUCT_FIELDS);
        if ($product->relationLoaded('variants')) {
            $product->variants->each(
                fn ($variant) => $variant->makeVisible(self::ADMIN_VISIBLE_VARIANT_FIELDS)
            );
        }
        return $product;
    }

    public function index(Request $request)
    {
        $perPage = max(1, min(100, (int) $request->get('per_page', 8)));

        $query = $this->buildFilteredProductsQuery($request, [
            'category:id,name,slug,parent_id',
            'category.parent:id,name,slug,parent_id',
            'category.parent.parent:id,name,slug,parent_id',
            'category.parent.parent.parent:id,name,slug,parent_id',
            'images',
        ]);

        $products = $query->paginate($perPage);

        $cooldownHours = InventorySyncService::DETAIL_VIEW_COOLDOWN_HOURS;
        $nowUtc = Carbon::now('UTC');

        $products->getCollection()->transform(function ($product) use ($cooldownHours, $nowUtc) {
            $product->total_sale = (int) ($product->order_items_sum_quantity ?? 0);
            $product->revenue    = (float) ($product->revenue ?? 0);
            unset($product->order_items_sum_quantity);

            $syncSupplier = null;
            $rawSyncedAt = null;
            if ($product->is_amazon_product && !empty($product->amazon_asin)) {
                $syncSupplier = 'amazon';
                $rawSyncedAt = $product->amazon_synced_at;
            } elseif ($product->is_cj_product && !empty($product->cj_product_id)) {
                $syncSupplier = 'cjdropshipping';
                $rawSyncedAt = $product->cj_synced_at;
            } elseif ($product->is_aliexpress_product && !empty($product->aliexpress_product_id)) {
                $syncSupplier = 'aliexpress';
                $rawSyncedAt = $product->aliexpress_synced_at;
            } elseif ($product->is_alibaba_product && !empty($product->alibaba_product_id)) {
                $syncSupplier = 'alibaba';
                $rawSyncedAt = $product->alibaba_synced_at;
            } elseif ($product->is_walmart_product && !empty($product->walmart_item_id)) {
                $syncSupplier = 'walmart';
                $rawSyncedAt = $product->walmart_synced_at;
            }

            $syncedCarbon = SyncClock::parseFromDb($rawSyncedAt);
            $nextSyncCarbon = $syncedCarbon ? $syncedCarbon->copy()->addHours($cooldownHours) : null;

            $product->sync_supplier = $syncSupplier;
            $product->sync_cooldown_hours = $cooldownHours;
            $product->last_synced_at = $syncedCarbon ? $syncedCarbon->toIso8601String() : null;
            $product->last_synced_ago = $syncedCarbon ? $syncedCarbon->diffForHumans($nowUtc) : null;
            $product->next_sync_at = $nextSyncCarbon ? $nextSyncCarbon->toIso8601String() : null;
            $product->next_sync_in_seconds = $syncSupplier !== null
                ? ($nextSyncCarbon ? max(0, $nowUtc->diffInSeconds($nextSyncCarbon, false)) : 0)
                : null;
            $product->can_auto_sync_now = $syncSupplier !== null
                ? ($nextSyncCarbon === null || $nextSyncCarbon->lte($nowUtc))
                : false;

            $mismatch = CategoryMismatchDetector::detectForProduct((int) $product->id);
            $product->category_mismatch = $mismatch['is_mismatch'];
            $product->suggested_category = $mismatch['suggested_category'];
            $product->suggested_category_id = $mismatch['suggested_category_id'];

            return $this->revealProductForAdmin($product);
        });

        return response()->json([
            'Message' => 'Success',
            'data'    => $products,
        ]);
    }

    public function export(Request $request)
    {
        $validColumnKeys = array_keys(ProductsExport::AVAILABLE_COLUMNS);

        $validated = $request->validate([
            'columns'       => 'required|array|min:1',
            'columns.*'     => 'string|in:' . implode(',', $validColumnKeys),
            'scope'         => 'nullable|string|in:filtered,selected,all',
            'product_ids'   => 'nullable|array',
            'product_ids.*' => 'integer',
        ]);

        $columns = array_values(array_unique($validated['columns']));
        $scope   = $validated['scope'] ?? 'filtered';

        $relations = [];
        if (array_intersect(['category', 'category_slug', 'all_categories'], $columns)) {
            $relations[] = 'category:id,name,slug';
        }
        if (in_array('all_categories', $columns, true)) {
            $relations[] = 'categories:id,name';
        }
        if (in_array('sub_category', $columns, true)) {
            $relations[] = 'subCategory:id,name';
        }
        if (in_array('sub_sub_category', $columns, true)) {
            $relations[] = 'subSubCategory:id,name';
        }
        if (array_intersect(['brand', 'brand_slug'], $columns)) {
            $relations[] = 'brand:id,name,slug';
        }
        if (array_intersect(['primary_image', 'all_images'], $columns)) {
            $relations[] = 'images:id,product_id,image_path,is_primary';
        }
        if (array_intersect([
            'variant_skus',
            'variant_labels',
            'variant_colors',
            'variant_sizes',
            'variant_price_range',
            'variant_total_stock',
        ], $columns)) {
            $relations[] = 'variants:id,product_id,sku,combination_label,color,size,price,discount_price,available_quantity,stock';
        }

        $withCounts = [];
        if (in_array('images_count', $columns, true)) {
            $withCounts[] = 'images';
        }
        if (in_array('variants_count', $columns, true)) {
            $withCounts[] = 'variants';
        }
        if (in_array('local_reviews_count', $columns, true)) {
            $withCounts[] = 'reviews';
        }
        if (in_array('orders_count', $columns, true)) {
            $withCounts[] = 'orderItems';
        }

        $includeSalesAggregates = in_array('total_sale', $columns, true)
            || in_array('revenue', $columns, true)
            || in_array($request->input('sort_by'), ['total_sale', 'revenue'], true);

        if ($scope === 'all') {
            $query = $this->buildFilteredProductsQuery(
                new Request([
                    'sort_by'    => $request->input('sort_by', 'created_at'),
                    'sort_order' => $request->input('sort_order', 'desc'),
                ]),
                $relations,
                $includeSalesAggregates
            );
        } elseif ($scope === 'selected') {
            $ids = array_values(array_unique(array_map('intval', $validated['product_ids'] ?? [])));
            if (empty($ids)) {
                return response()->json([
                    'Message' => 'No products selected for export.',
                    'isError' => true,
                ], 422);
            }

            $query = $this->buildFilteredProductsQuery(
                new Request([
                    'sort_by'    => $request->input('sort_by', 'created_at'),
                    'sort_order' => $request->input('sort_order', 'desc'),
                ]),
                $relations,
                $includeSalesAggregates
            )->whereIn('products.id', $ids);
        } else {
            $query = $this->buildFilteredProductsQuery($request, $relations, $includeSalesAggregates);
        }

        if (!empty($withCounts)) {
            $query->withCount($withCounts);
        }

        $scopeLabel = match ($scope) {
            'all'      => 'All Products',
            'selected' => 'Selected Products',
            default    => 'Current Filter',
        };

        $filename = 'products-export-' . now()->format('Y-m-d_His') . '.xlsx';

        return Excel::download(
            new ProductsExport($query, $columns, $scopeLabel),
            $filename,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    /**
     * Bulk update ONLY Meta Title, Meta Description (synced to SEO Title/Description),
     * and optionally Slug (from Meta Title) by re-uploading an exported Excel/CSV file.
     * No other product columns are modified.
     */
    public function importSeo(Request $request)
    {
        $request->validate([
            'file'        => 'required|file|mimes:xlsx,xls,csv,txt|max:20480',
            'update_slug' => 'nullable|boolean',
        ]);

        $updateSlug = $request->boolean('update_slug', false);
        $file = $request->file('file');

        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray(null, true, true, false);
        } catch (\Throwable $e) {
            return response()->json([
                'Message' => 'Could not read the uploaded spreadsheet. Please upload a valid .xlsx, .xls, or .csv file.',
                'isError' => true,
            ], 422);
        }

        if (empty($rows)) {
            return response()->json([
                'Message' => 'The uploaded spreadsheet is empty.',
                'isError' => true,
            ], 422);
        }

        // Auto-detect header row (supports both our 4-row styled export and plain 1-row sheets)
        $headerRowIdx = null;
        $colMap = [];
        $maxScan = min(10, count($rows));

        for ($i = 0; $i < $maxScan; $i++) {
            $candidate = [];
            foreach ($rows[$i] as $colIdx => $cell) {
                $norm = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $cell)));
                if ($norm === '') {
                    continue;
                }
                if (in_array($norm, ['product id', 'id'], true) && !isset($candidate['id'])) {
                    $candidate['id'] = $colIdx;
                } elseif ($norm === 'sku' && !isset($candidate['sku'])) {
                    $candidate['sku'] = $colIdx;
                } elseif (in_array($norm, ['meta title', 'meta_title'], true) && !isset($candidate['meta_title'])) {
                    $candidate['meta_title'] = $colIdx;
                } elseif (in_array($norm, ['meta description', 'meta_description'], true) && !isset($candidate['meta_description'])) {
                    $candidate['meta_description'] = $colIdx;
                } elseif (in_array($norm, ['seo title', 'seo_title'], true) && !isset($candidate['seo_title'])) {
                    $candidate['seo_title'] = $colIdx;
                } elseif (in_array($norm, ['seo description', 'seo_description'], true) && !isset($candidate['seo_description'])) {
                    $candidate['seo_description'] = $colIdx;
                }
            }

            $hasIdentifier = isset($candidate['id']) || isset($candidate['sku']);
            $hasSeoCol = isset($candidate['meta_title'])
                || isset($candidate['meta_description'])
                || isset($candidate['seo_title'])
                || isset($candidate['seo_description']);

            if ($hasIdentifier && $hasSeoCol) {
                $headerRowIdx = $i;
                $colMap = $candidate;
                break;
            }
        }

        if ($headerRowIdx === null) {
            return response()->json([
                'Message' => 'Required columns not found. Make sure your Excel file includes "Product ID" (or "SKU") and at least "Meta Title" or "Meta Description".',
                'isError' => true,
            ], 422);
        }

        $totalRows = 0;
        $updated = 0;
        $slugsUpdated = 0;
        $skipped = 0;
        $notFound = 0;
        $updatedSamples = [];
        $notFoundSamples = [];

        // Preload existing slugs map when slug updates are requested to guarantee uniqueness
        $existingSlugs = [];
        if ($updateSlug) {
            $existingSlugs = Product::withTrashed()
                ->pluck('id', 'slug')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        DB::transaction(function () use (
            $rows,
            $headerRowIdx,
            $colMap,
            $updateSlug,
            &$totalRows,
            &$updated,
            &$slugsUpdated,
            &$skipped,
            &$notFound,
            &$updatedSamples,
            &$notFoundSamples,
            &$existingSlugs
        ) {
            $rowCount = count($rows);

            for ($r = $headerRowIdx + 1; $r < $rowCount; $r++) {
                $row = $rows[$r];

                // Skip completely blank rows
                $hasAnyValue = false;
                foreach ($row as $cell) {
                    if (trim((string) ($cell ?? '')) !== '') {
                        $hasAnyValue = true;
                        break;
                    }
                }
                if (!$hasAnyValue) {
                    continue;
                }

                $totalRows++;

                $rawId = isset($colMap['id']) ? trim((string) ($row[$colMap['id']] ?? '')) : '';
                $rawId = ltrim($rawId, '#');
                $rawSku = isset($colMap['sku']) ? trim((string) ($row[$colMap['sku']] ?? '')) : '';

                $product = null;
                if ($rawId !== '' && ctype_digit($rawId)) {
                    $product = Product::find((int) $rawId);
                }
                if (!$product && $rawSku !== '') {
                    $product = Product::where('sku', $rawSku)->first();
                }

                if (!$product) {
                    $notFound++;
                    if (count($notFoundSamples) < 10) {
                        $notFoundSamples[] = [
                            'row' => $r + 1,
                            'id'  => $rawId !== '' ? $rawId : null,
                            'sku' => $rawSku !== '' ? $rawSku : null,
                        ];
                    }
                    continue;
                }

                $metaTitle = isset($colMap['meta_title']) ? trim((string) ($row[$colMap['meta_title']] ?? '')) : '';
                $seoTitle = isset($colMap['seo_title']) ? trim((string) ($row[$colMap['seo_title']] ?? '')) : '';
                $effectiveTitle = $metaTitle !== '' ? $metaTitle : $seoTitle;

                $metaDesc = isset($colMap['meta_description']) ? trim((string) ($row[$colMap['meta_description']] ?? '')) : '';
                $seoDesc = isset($colMap['seo_description']) ? trim((string) ($row[$colMap['seo_description']] ?? '')) : '';
                $effectiveDesc = $metaDesc !== '' ? $metaDesc : $seoDesc;

                $updates = [];

                if ($effectiveTitle !== '') {
                    if ($product->meta_title !== $effectiveTitle) {
                        $updates['meta_title'] = $effectiveTitle;
                    }
                    if ($product->seo_title !== $effectiveTitle) {
                        $updates['seo_title'] = $effectiveTitle;
                    }
                }

                if ($effectiveDesc !== '') {
                    if ($product->meta_description !== $effectiveDesc) {
                        $updates['meta_description'] = $effectiveDesc;
                    }
                    if ($product->seo_description !== $effectiveDesc) {
                        $updates['seo_description'] = $effectiveDesc;
                    }
                }

                $newSlug = null;
                if ($updateSlug && $effectiveTitle !== '') {
                    $baseSlug = Str::slug($effectiveTitle);
                    if ($baseSlug !== '') {
                        $candidateSlug = $baseSlug;
                        $suffix = 2;
                        while (
                            isset($existingSlugs[$candidateSlug])
                            && $existingSlugs[$candidateSlug] !== (int) $product->id
                        ) {
                            $candidateSlug = "{$baseSlug}-{$suffix}";
                            $suffix++;
                        }

                        if ($product->slug !== $candidateSlug) {
                            // Release old slug and reserve new slug in memory map
                            if (!empty($product->slug) && ($existingSlugs[$product->slug] ?? null) === (int) $product->id) {
                                unset($existingSlugs[$product->slug]);
                            }
                            $existingSlugs[$candidateSlug] = (int) $product->id;
                            $updates['slug'] = $candidateSlug;
                            $newSlug = $candidateSlug;
                        }
                    }
                }

                if (empty($updates)) {
                    $skipped++;
                    continue;
                }

                $product->forceFill($updates)->save();
                $updated++;
                if ($newSlug !== null) {
                    $slugsUpdated++;
                }

                if (count($updatedSamples) < 10) {
                    $updatedSamples[] = [
                        'id'               => $product->id,
                        'name'             => $product->name,
                        'meta_title'       => $product->meta_title,
                        'meta_description' => $product->meta_description,
                        'slug'             => $product->slug,
                        'slug_changed'     => $newSlug !== null,
                    ];
                }
            }
        });

        return response()->json([
            'Message' => "SEO import complete: {$updated} product(s) updated.",
            'isError' => false,
            'data'    => [
                'total_rows'        => $totalRows,
                'updated'           => $updated,
                'slugs_updated'     => $slugsUpdated,
                'skipped'           => $skipped,
                'not_found'         => $notFound,
                'updated_samples'   => $updatedSamples,
                'not_found_samples' => $notFoundSamples,
            ],
        ]);
    }

    protected function buildFilteredProductsQuery(
        Request $request,
        array $relations = [
            'category:id,name,slug,parent_id',
            'category.parent:id,name,slug,parent_id',
            'category.parent.parent:id,name,slug,parent_id',
            'category.parent.parent.parent:id,name,slug,parent_id',
            'images',
        ],
        bool $includeSalesAggregates = true
    ): Builder {
        $status    = $request->get('status');
        $search    = $request->get('search');
        $sortBy    = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');

        // Whitelist of sortable columns (maps frontend key → DB column)
        $allowedSorts = [
            'name'           => 'name',
            'price'          => 'price',
            'sale_price'     => 'sale_price',
            'stock_quantity' => 'stock_quantity',
            'sku'            => 'sku',
            'status'         => 'status',
            'created_at'     => 'created_at',
            'total_sale'     => 'order_items_sum_quantity', // withSum alias
            'revenue'        => 'revenue',                  // Select alias
        ];

        $sortColumn = $allowedSorts[$sortBy] ?? 'created_at';
        $sortDir    = in_array(strtolower((string) $sortOrder), ['asc', 'desc'], true) ? $sortOrder : 'desc';

        $query = Product::query();
        if (!empty($relations)) {
            $query->with($relations);
        }

        if ($includeSalesAggregates) {
            $query->withSum('orderItems', 'quantity')
                ->addSelect([
                    'revenue' => DB::table('order_items')
                        ->selectRaw('COALESCE(SUM(quantity * price), 0)')
                        ->whereColumn('product_id', 'products.id')
                ]);
        }
        // NOTE: No explicit ->select() here!
        // withSum() appends its subquery to SELECT *. Calling ->select() after withSum
        // overwrites and removes the aggregate subquery, causing total_sale to always be 0.

        // Sorting — aggregate values need correlated subqueries
        if ($sortBy === 'total_sale') {
            $query->orderByRaw(
                "(SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.product_id = products.id) $sortDir"
            );
        } elseif ($sortBy === 'revenue') {
            $query->orderByRaw(
                "(SELECT COALESCE(SUM(oi.quantity * oi.price), 0) FROM order_items oi WHERE oi.product_id = products.id) $sortDir"
            );
        } elseif ($sortBy === 'profit_margin') {
            $marginExpr = "CASE
                WHEN sync_markup_type = 'percentage' AND sync_markup_value IS NOT NULL THEN CAST(sync_markup_value AS DECIMAL(12,4))
                WHEN sync_markup_type = 'fixed' AND sync_markup_value IS NOT NULL AND cost_per_item > 0 THEN (CAST(sync_markup_value AS DECIMAL(12,4)) / cost_per_item) * 100
                WHEN cost_per_item > 0 AND price > 0 THEN ((price - cost_per_item) / cost_per_item) * 100
                ELSE NULL
            END";
            $query->orderByRaw("($marginExpr) IS NULL ASC")
                  ->orderByRaw("($marginExpr) $sortDir");
        } else {
            $query->orderBy($sortColumn, $sortDir);
        }

        $isTrashedQuery = in_array((string) $status, ['trashed', 'deleted'], true)
            || $request->boolean('only_trashed');

        if ($isTrashedQuery) {
            $query->onlyTrashed();
        } elseif ($status === 'supplier_unavailable') {
            // Auto-unpublished because the supplier removed the product.
            if (Product::hasSupplierUnavailableColumns()) {
                $query->supplierUnavailable();
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->has('is_campaign') && $request->get('is_campaign') !== '' && $request->get('is_campaign') !== null) {
            $rawCampaign = strtolower((string) $request->get('is_campaign'));
            if (in_array($rawCampaign, ['1', 'true', 'yes'], true)) {
                $query->where('is_campaign', true);
            } elseif (in_array($rawCampaign, ['0', 'false', 'no'], true)) {
                $query->where('is_campaign', false);
            }
        }

        $importSource = $request->get('import_source') ?: $request->get('source');
        if ($importSource && $importSource !== 'all') {
            if ($importSource === 'amazon') {
                $query->where(function ($q) {
                    $q->where('import_source', 'amazon')
                      ->orWhere('is_amazon_product', 1)
                      ->orWhereNotNull('amazon_asin');
                });
            } elseif ($importSource === 'cj' || $importSource === 'cjdropshipping') {
                $query->where(function ($q) {
                    $q->where('import_source', 'cj')
                      ->orWhere('is_cj_product', 1)
                      ->orWhereNotNull('cj_product_id');
                });
            } elseif ($importSource === 'aliexpress') {
                $query->where(function ($q) {
                    $q->where('import_source', 'aliexpress')
                      ->orWhere('is_aliexpress_product', 1)
                      ->orWhereNotNull('aliexpress_product_id')
                      ->orWhere('sku', 'LIKE', 'ALI-%');
                });
            } elseif ($importSource === 'alibaba') {
                $query->where(function ($q) {
                    $q->where('import_source', 'alibaba')
                      ->orWhere('is_alibaba_product', 1)
                      ->orWhereNotNull('alibaba_product_id')
                      ->orWhere('sku', 'LIKE', 'ALB-%');
                });
            } elseif ($importSource === 'walmart') {
                $query->where(function ($q) {
                    $q->where('import_source', 'walmart')
                      ->orWhere('is_walmart_product', 1)
                      ->orWhereNotNull('walmart_item_id')
                      ->orWhere('sku', 'LIKE', 'WMT-%');
                });
            } elseif ($importSource === 'shopify') {
                $query->where(function ($q) {
                    $q->where('import_source', 'shopify')
                      ->orWhere(function ($sq) {
                          $sq->whereNotNull('url_handle')
                            ->where('url_handle', '!=', '')
                            ->where(function ($qq) {
                                $qq->where('is_cj_product', 0)
                                  ->orWhereNull('is_cj_product');
                            });
                      });
                });
            } elseif ($importSource === 'manual' || $importSource === 'store') {
                $query->where(function ($q) {
                    $q->where('import_source', 'manual')
                      ->orWhere(function ($sq) {
                          $sq->whereNull('import_source')
                            ->where(function ($c) {
                                $c->where('is_cj_product', 0)
                                  ->orWhereNull('is_cj_product');
                            })
                            ->where(function ($a) {
                                $a->where('is_amazon_product', 0)
                                  ->orWhereNull('is_amazon_product');
                            })
                            ->where(function ($al) {
                                $al->where('is_aliexpress_product', 0)
                                  ->orWhereNull('is_aliexpress_product');
                            })
                            ->where(function ($ab) {
                                $ab->where('is_alibaba_product', 0)
                                  ->orWhereNull('is_alibaba_product');
                            })
                            ->where(function ($w) {
                                $w->where('is_walmart_product', 0)
                                  ->orWhereNull('is_walmart_product');
                            })
                            ->where(function ($u) {
                                $u->whereNull('url_handle')
                                  ->orWhere('url_handle', '');
                            });
                      });
                });
            }
        }

        if ($request->has('category_id') && $request->get('category_id') !== null && $request->get('category_id') !== '') {
            $catId = $request->get('category_id');
            if (in_array((string) $catId, ['uncategorized', 'none', '0'], true)) {
                $query->where(function ($q) {
                    $q->whereNull('category_id')
                      ->orWhere('category_id', 0)
                      ->orWhereDoesntHave('category');
                })->whereDoesntHave('categories');
            } else {
                $query->where(function ($q) use ($catId) {
                    $q->where('category_id', $catId)
                      ->orWhereHas('categories', function ($sq) use ($catId) {
                          $sq->where('categories.id', $catId);
                      });
                });
            }
        }

        if ($search !== null && trim((string) $search) !== '') {
            $searchTerm = trim((string) $search);
            $numericId = preg_match('/^#?(\d+)$/', $searchTerm, $idMatch) ? (int) $idMatch[1] : null;

            $query->where(function ($q) use ($searchTerm, $numericId) {
                $q->where('products.name', 'like', "%{$searchTerm}%")
                    ->orWhere('products.sku', 'like', "%{$searchTerm}%")
                    ->orWhere('products.barcode', 'like', "%{$searchTerm}%")
                    ->orWhere('products.amazon_asin', 'like', "%{$searchTerm}%")
                    ->orWhereHas('variants', function ($vq) use ($searchTerm) {
                        $vq->where('sku', 'like', "%{$searchTerm}%")
                            ->orWhere('amazon_asin', 'like', "%{$searchTerm}%")
                            ->orWhere('amazon_variant_sku', 'like', "%{$searchTerm}%")
                            ->orWhere('cj_variant_sku', 'like', "%{$searchTerm}%")
                            ->orWhere('aliexpress_variant_sku', 'like', "%{$searchTerm}%")
                            ->orWhere('walmart_variant_sku', 'like', "%{$searchTerm}%")
                            ->orWhere('alibaba_variant_sku', 'like', "%{$searchTerm}%")
                            ->orWhere('title', 'like', "%{$searchTerm}%")
                            ->orWhere('combination_label', 'like', "%{$searchTerm}%");
                    });

                if ($numericId !== null && $numericId > 0) {
                    $q->orWhere('products.id', $numericId);
                }
            });
        }

        if ($request->boolean('category_mismatch')) {
            CategoryMismatchDetector::applyMismatchFilter($query);
        }

        return $query;
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0|lte:price',
            'original_price' => 'nullable|numeric|min:0',
            'cost_per_item' => 'nullable|numeric|min:0',
            'quantity' => 'nullable|integer|min:0',
            'stock_quantity' => 'nullable|integer|min:0',
            'category_id' => 'required|exists:categories,id',
            'images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'variant_images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:4096',
            'variant_combinations.*.image_file' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:4096',
            'sub_category_id' => 'nullable|exists:categories,id',
            'sub_sub_category_id' => 'nullable|exists:categories,id',
            'size_guide' => 'nullable|string',
            'shipping_policy' => 'nullable|string',
            'return_policy' => 'nullable|string',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|exists:categories,id',
        ]);

        return DB::transaction(function () use ($request) {
            $product = Product::create([
                'name'                  => $request->name,
                'slug'                  => Str::slug($request->name) . '-' . time(),
                'description'           => \App\Services\HtmlSanitizer::clean($request->description, $request->name),
                'short_description'      => \App\Services\HtmlSanitizer::clean($request->short_description),
                'price'                 => $request->price,
                'sale_price'            => $request->sale_price,
                'original_price'        => $request->original_price ?? ($request->sale_price && $request->sale_price < $request->price ? $request->price : null),
                'cost_per_item'         => $request->cost_per_item,
                'stock_quantity'        => $request->has('quantity') ? $request->quantity : ($request->stock_quantity ?? 0),
                'sku'                   => $request->sku,
                'barcode'               => $request->barcode,
                'category_id'           => $request->category_id,
                'sub_category_id'       => $request->sub_category_id,
                'sub_sub_category_id'   => $request->sub_sub_category_id,
                'brand_id'              => $request->brand_id ?: null,
                'status'                => in_array($request->status, ['published','draft','archived'], true) ? $request->status : 'draft',
                'weight'                => $request->weight,
                'weight_unit'           => $request->weight_unit ?? 'kg',
                'height'                => $request->height,
                'height_unit'           => $request->height_unit ?? 'ft',
                'width'                 => $request->width,
                'width_unit'            => $request->width_unit ?? 'ft',
                'seo_title'             => $request->seo_title,
                'seo_description'       => $request->seo_description,
                'url_handle'            => $request->url_handle,
                'continue_selling'      => $request->continue_selling ?? false,
                'is_physical'           => $request->is_physical ?? true,
                'charge_tax'            => $request->charge_tax ?? true,
                'tags'                  => $request->has('tags') ? array_values($request->tags) : [],
                'variant_options'       => $request->has('variant_options') ? json_decode($request->variant_options, true) : null,
                'size_guide'            => \App\Services\HtmlSanitizer::clean($request->size_guide),
                'shipping_policy'       => \App\Services\HtmlSanitizer::clean($request->shipping_policy),
                'return_policy'         => \App\Services\HtmlSanitizer::clean($request->return_policy),
                'import_source'         => 'manual',
            ]);

            // Handle Images
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $index => $image) {
                    $path = $this->fileUploadService->uploadFileToS3($image, 'products/images');
                    ProductImage::create([
                        'product_id' => $product->id,
                        'image_path' => $path,
                        'is_primary' => $index === 0,
                    ]);
                }
            }

            // Handle Dynamic / Nested Variant Combinations using shared import-grade sync logic
            $variantInput = $this->extractVariantSyncInput($request);
            if ($variantInput !== null) {
                $this->variantSyncService->syncVariants(
                    $product,
                    $variantInput['variants'],
                    $variantInput['files'],
                    $variantInput['options']
                );
            }

            // Sync categories
            $allCategoryIds = [];
            if ($request->category_id) $allCategoryIds[] = (int)$request->category_id;
            if ($request->sub_category_id) $allCategoryIds[] = (int)$request->sub_category_id;
            if ($request->sub_sub_category_id) $allCategoryIds[] = (int)$request->sub_sub_category_id;
            if ($request->has('category_ids') && is_array($request->category_ids)) {
                $allCategoryIds = array_merge($allCategoryIds, array_map('intval', $request->category_ids));
            }
            $allCategoryIds = array_unique($allCategoryIds);
            
            $product->categories()->sync($allCategoryIds);

            return response()->json(['status' => 'success', 'data' => $this->revealProductForAdmin($product->load(['images', 'variants', 'categories']))]);
        });
    }

    public function show($id)
    {
        $product = Product::with(['category.parent.parent.parent', 'categories', 'images', 'variants', 'reviews.user'])->findOrFail($id);
        return response()->json(['status' => 'success', 'data' => $this->revealProductForAdmin($product)]);
    }

    public function update(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $request->validate([
            'price' => 'sometimes|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0',
            'original_price' => 'nullable|numeric|min:0',
            'cost_per_item' => 'nullable|numeric|min:0',
            'quantity' => 'nullable|integer|min:0',
            'stock_quantity' => 'nullable|integer|min:0',
            'images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'deleted_image_ids' => 'nullable|array|max:200',
            'deleted_image_ids.*' => 'integer',
            'primary_image_id' => 'nullable|integer',
            'primary_new_image' => 'nullable|integer|min:0',
            'variant_images.*' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:4096',
            'variant_combinations.*.image_file' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:4096',
        ]);

        // L14: sale price must not exceed the effective price on update either.
        $effectivePrice = $request->has('price') ? (float) $request->price : (float) $product->price;
        $effectiveSale = $request->has('sale_price') ? $request->sale_price : $product->sale_price;
        if ($effectiveSale !== null && $effectiveSale !== '' && (float) $effectiveSale > $effectivePrice + 0.005) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'sale_price' => ['Sale price cannot be greater than the price.'],
            ]);
        }

        return DB::transaction(function () use ($request, $product) {
            $data = $request->except([
                'images',
                'deleted_image_ids',
                'primary_image_id',
                'primary_new_image',
                'variant_combinations',
                'variant_combinations_json',
                'variant_images',
                'sync_variants',
                'variant_options',
                'size_guide',
                // Sync-owned stamps; never settable from an admin payload.
                'keep_offline',
                'sync_hidden_at',
                'supplier_unavailable_at',
                'supplier_unavailable_supplier',
                'supplier_unavailable_reason',
            ]);

            foreach (['description','short_description','shipping_policy','return_policy'] as $richField) {
                if (array_key_exists($richField, $data)) $data[$richField] = \App\Services\HtmlSanitizer::clean($data[$richField], $richField === 'description' ? (string) ($data['name'] ?? $product->name) : null);
            }
            if (!array_key_exists('status', $data) || $data['status'] === '' || $data['status'] === null) {
                unset($data['status']); // preserve existing (incl. draft)
            } elseif (!in_array($data['status'], ['published','draft','archived'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['status' => ['Invalid product status.']]);
            }
            $newStatus = $data['status'] ?? $product->status;
            $newPrice = array_key_exists('price', $data) ? (float) $data['price'] : (float) $product->price;
            if ($newStatus === 'published' && $newPrice <= 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['price' => ['A published product must have a price above zero.']]);
            }
            if (array_key_exists('brand_id', $data)) {
                $data['brand_id'] = $data['brand_id'] ?: null;
            }

            // Safety belt (#20): empty string means unchanged, never wipe cost/markup
            foreach (['cost_per_item', 'sync_markup_type', 'sync_markup_value'] as $costField) {
                if (array_key_exists($costField, $data) && $data[$costField] === '') {
                    unset($data[$costField]);
                }
            }

            // Map frontend 'quantity' to 'stock_quantity' for mass assignment
            if ($request->has('quantity')) {
                $data['stock_quantity'] = $request->quantity;
                unset($data['quantity']);
            }
            
            if ($request->has('tags')) {
                $data['tags'] = is_array($request->tags) ? array_values($request->tags) : [];
            } else {
                unset($data['tags']); // absent means unchanged, not clear
            }

            // Ensure booleans fallbacks if not sent in the payload
            if ($request->has('continue_selling')) $data['continue_selling'] = $request->continue_selling;
            if ($request->has('is_physical')) $data['is_physical'] = $request->is_physical;
            if ($request->has('charge_tax')) $data['charge_tax'] = $request->charge_tax;

            $variantInput = $this->extractVariantSyncInput($request);
            if ($variantInput === null && $request->has('variant_options')) {
                $rawOpts = $request->variant_options;
                $product->variant_options = is_string($rawOpts) ? json_decode($rawOpts, true) : $rawOpts;
            }

            if ($request->has('size_guide')) {
                $product->size_guide = \App\Services\HtmlSanitizer::clean($request->size_guide);
            }

            $product->update($data);

            // "Save to Draft" on a product that a sync has already hidden: the status does not change,
            // but from now on the admin keeps it offline and no sync may publish it again.
            if ($request->boolean('keep_offline') && $newStatus !== 'published') {
                if (Product::hasSyncHiddenColumn()) {
                    $product->sync_hidden_at = null;
                }
                $product->save();
                $product->clearSupplierUnavailable();
            }

            // Manual republish overrides a supplier-unavailable stamp.
            if ($newStatus === 'published' && !empty($product->supplier_unavailable_at)) {
                $product->clearSupplierUnavailable();
            }

            if ($request->has('name')) {
                // Only update slug if name actually changed significantly
                if (Str::slug($request->name) !== Str::slug($product->name)) {
                    $product->slug = Str::slug($request->name) . '-' . time();
                    $product->save();
                }
            }

            $this->syncImages($request, $product);

            // Handle Dynamic / Nested Variant Combinations using shared import-grade sync logic
            if ($variantInput !== null) {
                $this->variantSyncService->syncVariants(
                    $product,
                    $variantInput['variants'],
                    $variantInput['files'],
                    $variantInput['options']
                );
            }

            if ($product->variants()->exists()) {
                $product->stock_quantity = (int) $product->variants()->sum('available_quantity');
                $product->save();
            }
            // Sync categories on update
            if ($request->has('category_ids') || $request->has('category_id') || $request->has('sub_category_id') || $request->has('sub_sub_category_id')) {
                $allCategoryIds = [];
                $primaryCatId = $request->has('category_id') ? $request->category_id : $product->category_id;
                $subCatId = $request->has('sub_category_id') ? $request->sub_category_id : $product->sub_category_id;
                $subSubCatId = $request->has('sub_sub_category_id') ? $request->sub_sub_category_id : $product->sub_sub_category_id;
                
                if ($primaryCatId) $allCategoryIds[] = (int)$primaryCatId;
                if ($subCatId) $allCategoryIds[] = (int)$subCatId;
                if ($subSubCatId) $allCategoryIds[] = (int)$subSubCatId;
                
                if ($request->has('category_ids') && is_array($request->category_ids)) {
                    $allCategoryIds = array_merge($allCategoryIds, array_map('intval', $request->category_ids));
                }
                
                $allCategoryIds = array_unique($allCategoryIds);
                $product->categories()->sync($allCategoryIds);
            }

            return response()->json(['status' => 'success', 'data' => $this->revealProductForAdmin($product->load(['images', 'variants', 'categories']))]);
        });
    }

    /** Removes, adds and chooses the main photo. Ids of other products are ignored. */
    private function syncImages(Request $request, Product $product): void
    {
        $deleted = (array) $request->input('deleted_image_ids', []);
        if ($deleted) {
            $product->images()->whereIn('id', $deleted)->delete();
        }

        $primaryId = $request->filled('primary_image_id')
            ? $product->images()->whereKey($request->input('primary_image_id'))->value('id')
            : null;

        foreach ((array) $request->file('images', []) as $index => $image) {
            $created = ProductImage::create([
                'product_id' => $product->id,
                'image_path' => $this->fileUploadService->uploadFileToS3($image, 'products/images'),
                'is_primary' => false,
            ]);
            if ($request->filled('primary_new_image') && (int) $request->input('primary_new_image') === (int) $index) {
                $primaryId = $created->id;
            }
        }

        // A product with photos always has exactly one main photo.
        $primaryId ??= $product->images()->orderByDesc('is_primary')->orderBy('id')->value('id');
        if ($primaryId) {
            $product->images()->whereKeyNot($primaryId)->where('is_primary', true)->update(['is_primary' => false]);
            $product->images()->whereKey($primaryId)->update(['is_primary' => true]);
        }
    }

    private function extractVariantSyncInput(Request $request): ?array
    {
        if (
            !$request->has('variant_combinations_json') &&
            !$request->has('variant_combinations') &&
            !$request->boolean('sync_variants')
        ) {
            return null;
        }

        $variants = [];
        if ($request->has('variant_combinations_json')) {
            $decoded = json_decode((string) $request->input('variant_combinations_json'), true);
            if (is_array($decoded)) {
                $variants = $decoded;
            }
        } elseif (is_array($request->input('variant_combinations'))) {
            $variants = $request->input('variant_combinations');
        }

        $options = [];
        if ($request->has('variant_options')) {
            $rawOptions = $request->input('variant_options');
            if (is_string($rawOptions)) {
                $decodedOpts = json_decode($rawOptions, true);
                if (is_array($decodedOpts)) {
                    $options = $decodedOpts;
                }
            } elseif (is_array($rawOptions)) {
                $options = $rawOptions;
            }
        }

        $files = $request->file('variant_images', []);
        if (!is_array($files)) {
            $files = [];
        }
        foreach ($variants as $i => $row) {
            if (!isset($files[$i]) && $request->hasFile("variant_combinations.{$i}.image_file")) {
                $files[$i] = $request->file("variant_combinations.{$i}.image_file");
            }
        }

        // L14: reject negative variant stock/price and discount above price.
        foreach ($variants as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['qty', 'available_quantity', 'stock'] as $qtyKey) {
                if (isset($row[$qtyKey]) && is_numeric($row[$qtyKey]) && (float) $row[$qtyKey] < 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "variant_combinations.{$i}.{$qtyKey}" => ['Variant stock cannot be negative.'],
                    ]);
                }
            }
            $rowPrice = isset($row['price']) && is_numeric($row['price']) ? (float) $row['price'] : null;
            if ($rowPrice !== null && $rowPrice < 0) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "variant_combinations.{$i}.price" => ['Variant price cannot be negative.'],
                ]);
            }
            $rowDiscount = $row['discount_price'] ?? ($row['discount'] ?? null);
            if ($rowPrice !== null && is_numeric($rowDiscount) && (float) $rowDiscount > $rowPrice + 0.005) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "variant_combinations.{$i}.discount_price" => ['Variant discount price cannot exceed the variant price.'],
                ]);
            }
        }

        return [
            'variants' => $variants,
            'files' => $files,
            'options' => $options,
        ];
    }

    public function destroy($id)
    {
        $product = Product::findOrFail($id);

        DB::transaction(function () use ($product) {
            $variantIds = $product->variants()->withTrashed()->pluck('id')->all();
            \App\Models\Cart::where('product_id', $product->id)
                ->when(!empty($variantIds), function ($q) use ($variantIds) {
                    $q->orWhereIn('variant_id', $variantIds);
                })
                ->delete();

            $product->delete();
        });
        $this->clearHomePublicCache();

        return response()->json(['status' => 'success', 'message' => 'Product moved to trash successfully']);
    }

    public function restore($id)
    {
        $product = Product::onlyTrashed()->findOrFail($id);

        DB::transaction(function () use ($product) {
            $product->restore();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Product restored successfully',
            'data' => $product->fresh(),
        ]);
    }

    public function forceDestroy($id)
    {
        $product = Product::withTrashed()->findOrFail($id);

        DB::transaction(function () use ($product) {
            $variantIds = $product->variants()->withTrashed()->pluck('id')->all();
            \App\Models\Cart::where('product_id', $product->id)
                ->when(!empty($variantIds), function ($q) use ($variantIds) {
                    $q->orWhereIn('variant_id', $variantIds);
                })
                ->delete();

            $product->forceDelete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Product permanently deleted successfully',
        ]);
    }

    public function bulkUpdateCampaign(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
            'is_campaign' => 'required|boolean',
        ]);

        $isCampaign = $request->boolean('is_campaign');
        $updatedCount = Product::whereIn('id', $request->product_ids)->update([
            'is_campaign' => $isCampaign,
        ]);
        $this->clearHomePublicCache();

        return response()->json([
            'status' => 'success',
            'updated_count' => $updatedCount,
            'is_campaign' => $isCampaign,
            'message' => $isCampaign
                ? "{$updatedCount} product(s) added to campaign successfully."
                : "{$updatedCount} product(s) removed from campaign successfully.",
        ]);
    }

    public function bulkUpdateStatus(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array',
            'product_ids.*' => 'integer|exists:products,id',
            'status' => 'required|in:published,draft,archived',
        ]);

        if ($request->status === 'published') {
                $bulkUpdate = ['status' => 'published'];
                if (Product::hasSupplierUnavailableColumns()) {
                    // Manual republish overrides a supplier-unavailable stamp.
                    $bulkUpdate['supplier_unavailable_at'] = null;
                    $bulkUpdate['supplier_unavailable_supplier'] = null;
                    $bulkUpdate['supplier_unavailable_reason'] = null;
                }
                if (Product::hasSyncHiddenColumn()) {
                    $bulkUpdate['sync_hidden_at'] = null;
                }
                Product::whereIn('id', $request->product_ids)->where('price', '>', 0)->update($bulkUpdate);
            } else {
                // The admin takes the product offline: no stamp may let a later sync publish it again.
                $bulkUpdate = ['status' => $request->status];
                if (Product::hasSupplierUnavailableColumns()) {
                    $bulkUpdate['supplier_unavailable_at'] = null;
                }
                if (Product::hasSyncHiddenColumn()) {
                    $bulkUpdate['sync_hidden_at'] = null;
                }
                Product::whereIn('id', $request->product_ids)->update($bulkUpdate);
            }
        $this->clearHomePublicCache();

        return response()->json([
            'status' => 'success',
            'message' => count($request->product_ids) . ' products moved to ' . $request->status
        ]);
    }

    public function bulkDestroy(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
        ]);

        DB::transaction(function () use ($request) {
            $variantIds = ProductVariant::withTrashed()
                ->whereIn('product_id', $request->product_ids)
                ->pluck('id')
                ->all();

            \App\Models\Cart::whereIn('product_id', $request->product_ids)
                ->when(!empty($variantIds), function ($q) use ($variantIds) {
                    $q->orWhereIn('variant_id', $variantIds);
                })
                ->delete();

            Product::destroy($request->product_ids);
        });
        $this->clearHomePublicCache();

        return response()->json([
            'status' => 'success',
            'message' => count($request->product_ids) . ' product(s) moved to trash successfully'
        ]);
    }

    public function bulkRestore(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer',
        ]);

        $restoredCount = 0;

        DB::transaction(function () use ($request, &$restoredCount) {
            $products = Product::onlyTrashed()->whereIn('id', $request->product_ids)->get();
            foreach ($products as $product) {
                $product->restore();
                $restoredCount++;
            }
        });

        return response()->json([
            'status' => 'success',
            'restored_count' => $restoredCount,
            'message' => "{$restoredCount} product(s) restored successfully.",
        ]);
    }

    public function bulkForceDestroy(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer',
        ]);

        $deletedCount = 0;

        DB::transaction(function () use ($request, &$deletedCount) {
            $products = Product::withTrashed()->whereIn('id', $request->product_ids)->get();
            $productIds = $products->pluck('id')->all();

            if (!empty($productIds)) {
                $variantIds = ProductVariant::withTrashed()
                    ->whereIn('product_id', $productIds)
                    ->pluck('id')
                    ->all();

                \App\Models\Cart::whereIn('product_id', $productIds)
                    ->when(!empty($variantIds), function ($q) use ($variantIds) {
                        $q->orWhereIn('variant_id', $variantIds);
                    })
                    ->delete();

                foreach ($products as $product) {
                    $product->forceDelete();
                    $deletedCount++;
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'deleted_count' => $deletedCount,
            'message' => "{$deletedCount} product(s) permanently deleted.",
        ]);
    }

    public function bulkAssignCategory(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array',
            'product_ids.*' => 'integer|exists:products,id',
            'category_id' => 'nullable|integer|exists:categories,id',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|exists:categories,id',
        ]);

        $categoryIds = [];
        if ($request->has('category_ids') && is_array($request->category_ids)) {
            $categoryIds = array_map('intval', $request->category_ids);
        } elseif ($request->category_id) {
            $categoryIds = [(int)$request->category_id];
        }

        if (empty($categoryIds)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No categories provided.'
            ], 422);
        }

        $primaryCategoryId = $categoryIds[0];

        DB::transaction(function () use ($request, $categoryIds, $primaryCategoryId) {
            Product::whereIn('id', $request->product_ids)->update([
                'category_id' => $primaryCategoryId,
                'sub_category_id' => null,
                'sub_sub_category_id' => null,
            ]);

            foreach ($request->product_ids as $productId) {
                $product = Product::find($productId);
                if ($product) {
                    $product->categories()->sync($categoryIds);
                }
            }
        });

        CategoryMismatchDetector::clearCache();

        return response()->json([
            'status' => 'success',
            'message' => count($request->product_ids) . ' products assigned to categories successfully.'
        ]);
    }

    public function bulkFixSuggestedCategories(Request $request)
    {
        $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
        ]);

        $updatedCount = 0;

        DB::transaction(function () use ($request, &$updatedCount) {
            foreach ($request->product_ids as $productId) {
                $pid = (int) $productId;
                $mismatch = CategoryMismatchDetector::detectForProduct($pid);
                $targetCategoryId = $mismatch['suggested_category_id'] ?? null;

                if (!$targetCategoryId) {
                    continue;
                }

                $product = Product::find($pid);
                if (!$product) {
                    continue;
                }

                $product->update([
                    'category_id' => $targetCategoryId,
                    'sub_category_id' => null,
                    'sub_sub_category_id' => null,
                ]);
                $product->categories()->sync([$targetCategoryId]);
                $updatedCount++;
            }
        });

        CategoryMismatchDetector::clearCache();

        return response()->json([
            'status' => 'success',
            'updated_count' => $updatedCount,
            'message' => $updatedCount . ' product(s) moved to their suggested categories.',
        ]);
    }

    public function bulkUpdateProfitMargin(Request $request)
    {
        $validated = $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
            'markup_type' => 'required|in:percentage,fixed',
            'markup_value' => 'required|numeric|min:-10000|max:10000',
        ]);

        $type = $validated['markup_type'];
        $value = (float) $validated['markup_value'];

        if ($type === 'percentage' && $value < -99) {
            return response()->json([
                'status' => 'error',
                'message' => 'Percentage margin cannot be less than -99%.',
            ], 422);
        }

        $updatedCount = 0;

        DB::transaction(function () use ($validated, $type, $value, &$updatedCount) {
            $products = Product::with('variants')->whereIn('id', $validated['product_ids'])->get();

            foreach ($products as $product) {
                $oldPrice = (float) ($product->price ?? 0);
                $cost = (float) ($product->cost_per_item ?? 0);
                $oldMarkupType = $product->sync_markup_type;
                $oldMarkupValue = $product->sync_markup_value !== null ? (float) $product->sync_markup_value : null;

                if ($cost <= 0 && $oldPrice > 0) {
                    $cost = $oldPrice;
                    $product->cost_per_item = $cost;
                }

                $product->sync_markup_type = $type;
                $product->sync_markup_value = $value;

                if ($cost > 0) {
                    $newPrice = max(0.01, $type === 'fixed'
                        ? round($cost + $value, 2)
                        : round($cost * (1 + ($value / 100)), 2));

                    $oldOriginal = (float) ($product->original_price ?? 0);
                    $product->price = $newPrice;
                    if ($oldOriginal <= 0 || abs($oldOriginal - $oldPrice) < 0.01 || $newPrice > $oldOriginal) {
                        $product->original_price = $newPrice;
                    }

                    if ($product->variants->isNotEmpty()) {
                        foreach ($product->variants as $variant) {
                            $oldVarPrice = (float) ($variant->price ?? 0);
                            if ($oldVarPrice <= 0) {
                                $varCost = $cost;
                            } elseif ($oldMarkupType === 'fixed' && $oldMarkupValue !== null && ($oldVarPrice - $oldMarkupValue) > 0) {
                                $varCost = round($oldVarPrice - $oldMarkupValue, 4);
                            } elseif ($oldPrice > 0) {
                                $varCost = $oldVarPrice * ($cost / $oldPrice);
                            } else {
                                $varCost = $oldVarPrice;
                            }

                            $newVarPrice = $type === 'fixed'
                                ? round($varCost + $value, 2)
                                : round($varCost * (1 + ($value / 100)), 2);

                            $variant->price = max(0.01, $newVarPrice);
                            $variant->save();
                        }
                    }
                }

                $product->save();
                if ($product->variants->isNotEmpty()) {
                    $product->syncLowestVariantPrice();
                }
                $updatedCount++;
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => "{$updatedCount} product(s) profit margin updated successfully.",
            'data' => [
                'updated_count' => $updatedCount,
                'markup_type' => $type,
                'markup_value' => $value,
            ],
        ]);
    }
}
