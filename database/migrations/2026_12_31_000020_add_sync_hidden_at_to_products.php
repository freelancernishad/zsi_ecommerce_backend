<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Set when a supplier sync hid a sold-out product. Only such a product is published again by a later sync. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('products') && !Schema::hasColumn('products', 'sync_hidden_at')) {
            Schema::table('products', fn (Blueprint $t) => $t->timestamp('sync_hidden_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'sync_hidden_at')) {
            Schema::table('products', fn (Blueprint $t) => $t->dropColumn('sync_hidden_at'));
        }
    }
};
