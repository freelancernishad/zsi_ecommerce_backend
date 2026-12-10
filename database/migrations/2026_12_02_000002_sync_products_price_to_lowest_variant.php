<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite' || !Schema::hasTable('products') || !Schema::hasTable('product_variants')) {
            return;
        }

        $hasSyncMarkupCols = Schema::hasColumn('products', 'sync_markup_type')
            && Schema::hasColumn('products', 'sync_markup_value');
        $hasVariantDeletedAt = Schema::hasColumn('product_variants', 'deleted_at');
        $hasProductDeletedAt = Schema::hasColumn('products', 'deleted_at');

        $variantWhere = $hasVariantDeletedAt ? 'WHERE pv.deleted_at IS NULL' : '';
        $productDeletedFilter = $hasProductDeletedAt ? 'p.deleted_at IS NULL AND ' : '';

        $costUpdateExpr = $hasSyncMarkupCols
            ? "CASE
                WHEN p.cost_per_item IS NOT NULL AND p.cost_per_item > 0 THEN
                    CASE
                        WHEN p.sync_markup_type = 'fixed'
                             AND p.sync_markup_value IS NOT NULL
                             AND (ROUND(v.lowest_price, 2) - p.sync_markup_value) > 0
                        THEN ROUND(ROUND(v.lowest_price, 2) - p.sync_markup_value, 2)
                        WHEN p.sync_markup_type = 'percentage'
                             AND p.sync_markup_value IS NOT NULL
                             AND (1 + (p.sync_markup_value / 100)) > 0
                        THEN ROUND(ROUND(v.lowest_price, 2) / (1 + (p.sync_markup_value / 100)), 2)
                        WHEN p.price IS NOT NULL AND p.price > 0
                        THEN ROUND(ROUND(v.lowest_price, 2) * (p.cost_per_item / p.price), 2)
                        ELSE p.cost_per_item
                    END
                ELSE p.cost_per_item
            END"
            : "CASE
                WHEN p.cost_per_item IS NOT NULL AND p.cost_per_item > 0 AND p.price IS NOT NULL AND p.price > 0
                THEN ROUND(ROUND(v.lowest_price, 2) * (p.cost_per_item / p.price), 2)
                ELSE p.cost_per_item
            END";

        // IMPORTANT: In MySQL, UPDATE SET clauses evaluate left-to-right.
        // Assign p.cost_per_item first (referencing old p.price) and p.price last.
        DB::statement("
            UPDATE products p
            INNER JOIN (
                SELECT
                    pv.product_id,
                    COALESCE(
                        MIN(
                            CASE
                                WHEN (COALESCE(pv.available_quantity, 0) > 0 OR COALESCE(pv.stock, 0) > 0)
                                     AND (CASE WHEN pv.discount_price IS NOT NULL AND pv.discount_price > 0 THEN pv.discount_price ELSE pv.price END) > 0
                                THEN (CASE WHEN pv.discount_price IS NOT NULL AND pv.discount_price > 0 THEN pv.discount_price ELSE pv.price END)
                                ELSE NULL
                            END
                        ),
                        MIN(
                            CASE
                                WHEN (CASE WHEN pv.discount_price IS NOT NULL AND pv.discount_price > 0 THEN pv.discount_price ELSE pv.price END) > 0
                                THEN (CASE WHEN pv.discount_price IS NOT NULL AND pv.discount_price > 0 THEN pv.discount_price ELSE pv.price END)
                                ELSE NULL
                            END
                        )
                    ) AS lowest_price
                FROM product_variants pv
                {$variantWhere}
                GROUP BY pv.product_id
            ) v ON v.product_id = p.id
            SET
                p.cost_per_item = {$costUpdateExpr},
                p.original_price = CASE
                    WHEN p.original_price IS NOT NULL AND p.original_price > 0 AND p.original_price < ROUND(v.lowest_price, 2)
                    THEN ROUND(v.lowest_price, 2)
                    ELSE p.original_price
                END,
                p.price = ROUND(v.lowest_price, 2)
            WHERE {$productDeletedFilter}
                  v.lowest_price IS NOT NULL
              AND v.lowest_price > 0
              AND ABS(COALESCE(p.price, 0) - ROUND(v.lowest_price, 2)) > 0.001
        ");
    }

    public function down(): void
    {
        // Data backfill migration: prior parent prices cannot be reconstructed from variant prices.
    }
};
