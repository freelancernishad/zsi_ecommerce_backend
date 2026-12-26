<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $casts = [
        'tags' => 'json',
        'variant_options' => 'json',
        'is_campaign' => 'boolean',
        'supplier_unavailable_at' => 'datetime',
    ];

    /** Every place a product can come from; each has its own tax switch in Admin > Tax Rates. */
    public const TAX_SOURCES = ['manual', 'cj', 'shopify', 'amazon', 'walmart', 'aliexpress', 'alibaba'];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'short_description',
        'price',
        'sale_price',
        'original_price',
        'cost_per_item',
        'sync_markup_type',
        'sync_markup_value',
        'stock_quantity',
        'sku',
        'barcode',
        'category_id',
        'sub_category_id',
        'sub_sub_category_id',
        'brand_id',
        'status',
        'is_campaign',
        'weight',
        'weight_unit',
        'height',
        'height_unit',
        'width',
        'width_unit',
        'seo_title',
        'seo_description',
        'meta_title',
        'meta_description',
        'url_handle',
        'continue_selling',
        'is_physical',
        'charge_tax',
        'rating',
        'review_count',
        'imported_rating',
        'imported_review_count',
        'tags',
        'variant_options',
        'size_guide',
        'shipping_policy',
        'return_policy',
        'cj_product_id',
        'cj_spu',
        'is_cj_product',
        'cj_delivery_cycle',
        'cj_synced_at',
        'amazon_asin',
        'amazon_url',
        'is_amazon_product',
        'amazon_synced_at',
        'import_source',
        'aliexpress_product_id',
        'aliexpress_url',
        'is_aliexpress_product',
        'aliexpress_synced_at',
        'aliexpress_store_name',
        'walmart_item_id',
        'walmart_product_url',
        'walmart_synced_at',
        'is_walmart_product',
        'walmart_upc',
        'alibaba_product_id',
        'alibaba_url',
        'is_alibaba_product',
        'alibaba_synced_at',
        'alibaba_supplier_name',
        'alibaba_moq',
        'supplier_shipping_cost',
        'supplier_unavailable_at',
        'supplier_unavailable_supplier',
        'supplier_unavailable_reason',
    ];

    protected $hidden = [
        'supplier_sync_attempted_at',
        'sync_hidden_at',
        'cost_per_item',
        'sync_markup_type',
        'sync_markup_value',
        'amazon_asin',
        'amazon_url',
        'aliexpress_product_id',
        'aliexpress_url',
        'aliexpress_store_name',
        'cj_product_id',
        'cj_spu',
        'walmart_item_id',
        'walmart_product_url',
        'walmart_upc',
        'alibaba_product_id',
        'alibaba_url',
        'alibaba_supplier_name',
        'alibaba_moq',
        'supplier_shipping_cost',
        // Supplier identity/reason are admin-only; the storefront only ever
        // receives a generic is_unavailable flag on the detail payload.
        'supplier_unavailable_supplier',
        'supplier_unavailable_reason',
    ];

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function subCategory()
    {
        return $this->belongsTo(Category::class, 'sub_category_id');
    }

    public function subSubCategory()
    {
        return $this->belongsTo(Category::class, 'sub_sub_category_id');
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Recalculate combined rating and review_count from imported baseline + local customer reviews.
     */
    public function recalculateRatingStats(): void
    {
        $importedCount = max(0, (int) ($this->imported_review_count ?? 0));
        $importedRating = min(5.0, max(0.0, (float) ($this->imported_rating ?? 0.0)));

        $localStats = $this->reviews()->where('status', 'active')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(rating), 0) as total_rating')
            ->first();

        $localCount = max(0, (int) ($localStats->cnt ?? 0));
        $localSum = (float) ($localStats->total_rating ?? 0.0);

        $totalCount = $importedCount + $localCount;
        if ($totalCount > 0) {
            $weightedSum = ($importedRating * $importedCount) + $localSum;
            $combinedRating = min(5.0, max(0.0, round($weightedSum / $totalCount, 2)));
        } elseif ($importedRating > 0) {
            $combinedRating = round($importedRating, 2);
        } else {
            $combinedRating = 0.0;
        }

        $this->update([
            'rating' => $combinedRating,
            'review_count' => $totalCount,
        ]);
    }

    /** The stock of a product with options is the sum of its options. Call this after every change of an option's stock. */
    public static function refreshStockTotals(iterable $productIds): void
    {
        $totals = ProductVariant::whereIn('product_id', collect($productIds)->filter()->unique()->values())
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(CASE WHEN available_quantity > 0 THEN available_quantity ELSE 0 END) as total')
            ->pluck('total', 'product_id');

        foreach ($totals as $productId => $total) {
            static::query()->whereKey($productId)->toBase()->update(['stock_quantity' => (int) $total]);
        }
    }

    /**
     * Sync parent product price to the lowest in-stock variant effective price
     * (falling back to the lowest variant effective price if all are out of stock),
     * while preserving markup semantics and valid higher original_price.
     */
    public function syncLowestVariantPrice(): void
    {
        $variants = $this->variants()->get(['price', 'discount_price', 'available_quantity', 'stock']);
        if ($variants->isEmpty()) {
            return;
        }

        $minAnyPrice = null;
        $minInStockPrice = null;

        foreach ($variants as $variant) {
            $discount = (float) ($variant->discount_price ?? 0);
            $effectivePrice = $discount > 0 ? $discount : (float) ($variant->price ?? 0);
            if ($effectivePrice <= 0) {
                continue;
            }

            if ($minAnyPrice === null || $effectivePrice < $minAnyPrice) {
                $minAnyPrice = $effectivePrice;
            }

            $inStock = ((int) ($variant->available_quantity ?? 0) > 0) || ((int) ($variant->stock ?? 0) > 0);
            if ($inStock && ($minInStockPrice === null || $effectivePrice < $minInStockPrice)) {
                $minInStockPrice = $effectivePrice;
            }
        }

        $targetPrice = $minInStockPrice ?? $minAnyPrice;
        if ($targetPrice === null || $targetPrice <= 0) {
            return;
        }

        $targetPrice = round($targetPrice, 2);
        $oldPrice = (float) ($this->price ?? 0);
        $oldCost = (float) ($this->cost_per_item ?? 0);
        $oldOriginal = (float) ($this->original_price ?? 0);
        $markupType = $this->sync_markup_type;
        $markupValue = $this->sync_markup_value !== null ? (float) $this->sync_markup_value : null;

        $update = [];
        if (abs($oldPrice - $targetPrice) > 0.001) {
            $update['price'] = $targetPrice;
        }

        $resolvedCost = $oldCost;
        if ($oldCost > 0 || ($markupType !== null && $markupValue !== null)) {
            if ($markupType === 'fixed' && $markupValue !== null && ($targetPrice - $markupValue) > 0) {
                $resolvedCost = round($targetPrice - $markupValue, 2);
            } elseif ($markupType === 'percentage' && $markupValue !== null && (1 + ($markupValue / 100)) > 0) {
                $resolvedCost = round($targetPrice / (1 + ($markupValue / 100)), 2);
            } elseif ($oldPrice > 0 && $oldCost > 0) {
                $resolvedCost = round($targetPrice * ($oldCost / $oldPrice), 2);
            }
            if ($resolvedCost > 0 && abs($resolvedCost - $oldCost) > 0.001) {
                $update['cost_per_item'] = $resolvedCost;
            }
        }

        // Ensure Regular/Compare-at price (original_price) is consistent with the lowest variant:
        // 1. Never below Store Price or Amazon Cost (e.g. fixed -$1.00: price=$13.96, cost=$14.96 -> original_price=$14.96).
        // 2. When parent price was lowered from a heavier/pricier base variant (e.g. 30lb $66.97 / list $74.49 -> 5lb $13.96),
        //    do not keep the base variant's list price ($74.49) on the cheapest variant ($13.96).
        $minOriginal = round(max($targetPrice, $resolvedCost), 2);
        $priceDroppedToCheaperVariant = $oldPrice > $targetPrice + 0.01;
        if ($oldOriginal <= 0 || $oldOriginal < $minOriginal - 0.001 || ($priceDroppedToCheaperVariant && $oldOriginal > $minOriginal + 0.01)) {
            $update['original_price'] = $minOriginal;
        }

        if (!empty($update)) {
            $this->update($update);
        }
    }

    public function orderItems()
    {
        return $this->hasMany(\App\Models\OrderItem::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class, 'category_product');
    }

    /** Whether the supplier-unavailable columns exist (pre-migration safety). */
    public static function hasSupplierUnavailableColumns(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasColumn('products', 'supplier_unavailable_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether the stamp of a sync that hid the product exists (pre-migration safety). */
    public static function hasSyncHiddenColumn(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasColumn('products', 'sync_hidden_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Read the status and its stamps again. A sync loads its products first and then waits for the supplier,
     * sometimes for minutes; an admin may have hidden or archived the product in the meantime.
     */
    public function refreshVisibility(): void
    {
        $columns = array_merge(['status'],
            self::hasSupplierUnavailableColumns() ? ['supplier_unavailable_at'] : [],
            self::hasSyncHiddenColumn() ? ['sync_hidden_at'] : []);
        $row = static::withTrashed()->whereKey($this->getKey())->toBase()->first($columns);
        foreach ((array) $row as $column => $value) {
            $this->attributes[$column] = $value;
            $this->syncOriginalAttribute($column);
        }
    }

    /**
     * Visibility after a supplier sync. A sync only publishes what a sync has hidden;
     * a draft or archived product of an admin stays as it is. Call it before the unavailable stamp is cleared.
     */
    public function statusAfterSync(bool $inStock, bool $hideWhenSoldOut, bool $autoRestock, bool $mayPublish = true): string
    {
        $this->refreshVisibility();
        $status = (string) $this->status;
        $wasUnavailable = !empty($this->supplier_unavailable_at);

        if (!$inStock && $hideWhenSoldOut) {
            if (($status === 'published' || ($status === 'draft' && $wasUnavailable)) && self::hasSyncHiddenColumn()) {
                $this->sync_hidden_at = now();
            }
            return $status === 'published' ? 'draft' : $status;
        }
        if ($status === 'draft' && $mayPublish
            && ($wasUnavailable || ($inStock && $autoRestock && !empty($this->sync_hidden_at)))) {
            return 'published';
        }

        return $status;
    }

    /** Whether the sync-attempt column exists (pre-migration safety). */
    public static function hasSupplierSyncAttemptColumn(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasColumn('products', 'supplier_sync_attempted_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Fair background-sync order: never-attempted first, then the longest
     * waiting. Failed products move to the back, so removed supplier items
     * can never block the rest of the queue.
     */
    public function scopeSupplierSyncOrder($query, string $syncedColumn)
    {
        if (static::hasSupplierSyncAttemptColumn()) {
            $query->orderBy('supplier_sync_attempted_at', 'asc');
        }

        return $query->orderBy($syncedColumn, 'asc')->orderBy('id', 'asc');
    }

    /** Stamp a sync attempt without touching updated_at or model events. */
    public function markSupplierSyncAttempt(): void
    {
        if (static::hasSupplierSyncAttemptColumn()) {
            static::query()->whereKey($this->getKey())->toBase()
                ->update(['supplier_sync_attempted_at' => now()]);
        }
    }

    public function isSupplierUnavailable(): bool
    {
        return $this->status !== 'published'
            && !empty($this->supplier_unavailable_at);
    }

    public function scopeSupplierUnavailable($query)
    {
        return $query->where('status', '!=', 'published')
            ->whereNotNull('supplier_unavailable_at');
    }

    /**
     * Supplier definitively removed this imported product: unpublish it
     * (draft, never delete — it stays visible in admin) and stamp why.
     * Ordinary admin drafts are never stamped, so they stay fully hidden
     * from the storefront instead of leaking as "unavailable" pages.
     * Returns true when this call transitioned the product.
     */
    public function markSupplierUnavailable(string $supplier, ?string $reason = null): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($supplier, $reason) {
            $fresh = static::query()->lockForUpdate()->find($this->id);
            if (!$fresh || $fresh->status !== 'published') {
                return false;
            }
            $update = [
                'status' => 'draft',
                'stock_quantity' => 0,
            ];
            if (static::hasSupplierUnavailableColumns()) {
                $update['supplier_unavailable_at'] = now();
                $update['supplier_unavailable_supplier'] = mb_substr($supplier, 0, 32);
                $update['supplier_unavailable_reason'] = $reason !== null
                    ? mb_substr(trim($reason), 0, 255)
                    : null;
            }
            $fresh->update($update);
            $fresh->variants()->update(['available_quantity' => 0, 'stock' => 0]);
            $this->forceFill($fresh->getAttributes());
            return true;
        });
    }

    /**
     * Supplier has the product again (or an admin republishes manually):
     * clear the unavailable stamp. Status is left to the caller/sync
     * restock logic unless $republish is requested.
     */
    public function clearSupplierUnavailable(bool $republish = false): void
    {
        if (!static::hasSupplierUnavailableColumns() && !$republish) {
            return;
        }
        $update = [];
        if (static::hasSupplierUnavailableColumns()) {
            $update['supplier_unavailable_at'] = null;
            $update['supplier_unavailable_supplier'] = null;
            $update['supplier_unavailable_reason'] = null;
        }
        if ($republish) {
            $update['status'] = 'published';
        }
        if (!empty($update)) {
            $this->update($update);
        }
    }

    protected static function booted()
    {
        // A published product can never carry a supplier-unavailable stamp:
        // any path that (re)publishes — admin, sync restore, re-import —
        // clears it, so a later stock-out draft cannot resurrect a stale
        // unavailable page.
        static::saving(function ($product) {
            // Whoever changes the status decides: an older stamp of a sync no longer counts.
            if ($product->isDirty('status') && !empty($product->sync_hidden_at) && !$product->isDirty('sync_hidden_at')) {
                $product->sync_hidden_at = null;
            }
            if ($product->exists && $product->isDirty('status')
                && !empty($product->supplier_unavailable_at) && !$product->isDirty('supplier_unavailable_at')) {
                $product->supplier_unavailable_at = null;
                $product->supplier_unavailable_supplier = null;
                $product->supplier_unavailable_reason = null;
            }
            if ($product->status === 'published'
                && !empty($product->supplier_unavailable_at)
                && self::hasSupplierUnavailableColumns()) {
                $product->supplier_unavailable_at = null;
                $product->supplier_unavailable_supplier = null;
                $product->supplier_unavailable_reason = null;
            }
        });

        static::deleting(function ($product) {
            $variantIds = $product->variants()->withTrashed()->pluck('id')->all();
            Cart::where('product_id', $product->id)
                ->when(!empty($variantIds), function ($q) use ($variantIds) {
                    $q->orWhereIn('variant_id', $variantIds);
                })
                ->delete();
        });

        static::deleted(function ($product) {
            if ($product->isForceDeleting()) {
                $product->variants()->withTrashed()->forceDelete();
            } else {
                $product->variants()->delete();
            }
        });

        static::restored(function ($product) {
            $product->variants()->withTrashed()->restore();
        });
    }
}
