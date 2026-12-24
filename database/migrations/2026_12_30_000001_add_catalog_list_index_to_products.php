<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lets the storefront product list count and sort without reading every product row. */
return new class extends Migration
{
    private const NAME = 'products_catalog_list_index';

    public function up(): void
    {
        if (!Schema::hasIndex('products', self::NAME)) {
            Schema::table('products', fn (Blueprint $t) => $t->index(['status', 'deleted_at', 'stock_quantity', 'continue_selling'], self::NAME));
        }
        // Without fresh statistics the filtered lists can get slower.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::select('ANALYZE TABLE products');
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('products', self::NAME)) {
            Schema::table('products', fn (Blueprint $t) => $t->dropIndex(self::NAME));
        }
    }
};
