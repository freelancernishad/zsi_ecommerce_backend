<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier-removed imported products (run per tenant DB):
 * when a background/detail supplier sync definitively reports the source
 * product is gone (404 / removed / delisted), the product is unpublished
 * (status=draft, never deleted) and stamped here. The stamp is what lets
 * the storefront detail page show an "unavailable" state with similar
 * products instead of a 404, while ordinary admin drafts stay hidden.
 * Cleared automatically when a later sync finds the product again, or
 * when an admin manually republishes.
 */
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('products')) {
            return;
        }
        if (!Schema::hasColumn('products', 'supplier_unavailable_at')) {
            Schema::table('products', fn (Blueprint $t) => $t->timestamp('supplier_unavailable_at')->nullable()->index());
        }
        if (!Schema::hasColumn('products', 'supplier_unavailable_supplier')) {
            Schema::table('products', fn (Blueprint $t) => $t->string('supplier_unavailable_supplier', 32)->nullable());
        }
        if (!Schema::hasColumn('products', 'supplier_unavailable_reason')) {
            Schema::table('products', fn (Blueprint $t) => $t->string('supplier_unavailable_reason', 255)->nullable());
        }
    }

    public function down(): void {
        if (!Schema::hasTable('products')) {
            return;
        }
        foreach (['supplier_unavailable_at', 'supplier_unavailable_supplier', 'supplier_unavailable_reason'] as $col) {
            if (Schema::hasColumn('products', $col)) {
                Schema::table('products', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
