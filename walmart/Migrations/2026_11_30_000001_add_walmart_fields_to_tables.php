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
            if (!Schema::hasColumn('products', 'walmart_item_id')) {
                $table->string('walmart_item_id')->nullable()->index();
            }
            if (!Schema::hasColumn('products', 'walmart_product_url')) {
                $table->text('walmart_product_url')->nullable();
            }
            if (!Schema::hasColumn('products', 'walmart_synced_at')) {
                $table->timestamp('walmart_synced_at')->nullable();
            }
            if (!Schema::hasColumn('products', 'is_walmart_product')) {
                $table->boolean('is_walmart_product')->default(false)->index();
            }
            if (!Schema::hasColumn('products', 'walmart_upc')) {
                $table->string('walmart_upc')->nullable()->index();
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'walmart_variant_id')) {
                $table->string('walmart_variant_id')->nullable()->index();
            }
            if (!Schema::hasColumn('product_variants', 'walmart_variant_sku')) {
                $table->string('walmart_variant_sku')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'walmart_item_id',
                'walmart_product_url',
                'walmart_synced_at',
                'is_walmart_product',
                'walmart_upc',
            ], fn (string $c) => Schema::hasColumn('products', $c)));

            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'walmart_variant_id',
                'walmart_variant_sku',
            ], fn (string $c) => Schema::hasColumn('product_variants', $c)));

            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
