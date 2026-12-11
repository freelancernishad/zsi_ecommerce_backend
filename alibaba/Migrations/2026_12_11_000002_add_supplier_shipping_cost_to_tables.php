<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'supplier_shipping_cost')) {
                $table->decimal('supplier_shipping_cost', 10, 2)->nullable()->default(null);
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'supplier_shipping_cost')) {
                $table->decimal('supplier_shipping_cost', 10, 2)->nullable()->default(null);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'supplier_shipping_cost')) {
                $table->dropColumn('supplier_shipping_cost');
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (Schema::hasColumn('product_variants', 'supplier_shipping_cost')) {
                $table->dropColumn('supplier_shipping_cost');
            }
        });
    }
};
