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
            if (!Schema::hasColumn('products', 'alibaba_product_id')) {
                $table->string('alibaba_product_id')->nullable()->index();
            }
            if (!Schema::hasColumn('products', 'alibaba_url')) {
                $table->text('alibaba_url')->nullable();
            }
            if (!Schema::hasColumn('products', 'is_alibaba_product')) {
                $table->boolean('is_alibaba_product')->default(false);
            }
            if (!Schema::hasColumn('products', 'alibaba_synced_at')) {
                $table->timestamp('alibaba_synced_at')->nullable();
            }
            if (!Schema::hasColumn('products', 'alibaba_supplier_name')) {
                $table->string('alibaba_supplier_name')->nullable();
            }
            if (!Schema::hasColumn('products', 'alibaba_moq')) {
                $table->integer('alibaba_moq')->nullable();
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'alibaba_sku_id')) {
                $table->string('alibaba_sku_id')->nullable();
            }
            if (!Schema::hasColumn('product_variants', 'alibaba_variant_sku')) {
                $table->string('alibaba_variant_sku')->nullable();
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'alibaba_order_id')) {
                $table->string('alibaba_order_id')->nullable()->index();
            }
            if (!Schema::hasColumn('orders', 'alibaba_order_status')) {
                $table->string('alibaba_order_status')->nullable();
            }
            if (!Schema::hasColumn('orders', 'alibaba_tracking_number')) {
                $table->string('alibaba_tracking_number')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $cols = array_filter([
                'alibaba_product_id',
                'alibaba_url',
                'is_alibaba_product',
                'alibaba_synced_at',
                'alibaba_supplier_name',
                'alibaba_moq',
            ], fn ($c) => Schema::hasColumn('products', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $cols = array_filter(['alibaba_sku_id', 'alibaba_variant_sku'], fn ($c) => Schema::hasColumn('product_variants', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            $cols = array_filter(['alibaba_order_id', 'alibaba_order_status', 'alibaba_tracking_number'], fn ($c) => Schema::hasColumn('orders', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });
    }
};
