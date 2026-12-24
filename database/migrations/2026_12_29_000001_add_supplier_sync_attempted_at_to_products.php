<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /** Last time a background supplier sync TRIED this product, even if it failed. */
    public function up(): void
    {
        if (Schema::hasTable('products') && !Schema::hasColumn('products', 'supplier_sync_attempted_at')) {
            Schema::table('products', fn (Blueprint $t) => $t->timestamp('supplier_sync_attempted_at')->nullable()->index());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'supplier_sync_attempted_at')) {
            Schema::table('products', function (Blueprint $t) {
                $t->dropIndex(['supplier_sync_attempted_at']);
                $t->dropColumn('supplier_sync_attempted_at');
            });
        }
    }
};
