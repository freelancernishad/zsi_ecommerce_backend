<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('coupon_associations') || !Schema::hasColumn('coupon_associations', 'item_type')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(
                "ALTER TABLE `coupon_associations` MODIFY `item_type` ENUM('user','package','service','plan','product') NOT NULL"
            );
            return;
        }

        // SQLite / PostgreSQL: enum is varchar + CHECK constraint; change() rebuilds it.
        Schema::table('coupon_associations', function (Blueprint $table) {
            $table->enum('item_type', ['user', 'package', 'service', 'plan', 'product'])->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('coupon_associations') || !Schema::hasColumn('coupon_associations', 'item_type')) {
            return;
        }

        // Guard: never silently drop/truncate product associations on rollback.
        $productRows = DB::table('coupon_associations')->where('item_type', 'product')->count();
        if ($productRows > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$productRows} coupon_associations row(s) use item_type='product'. "
                . 'Delete or reassign those associations first, then run rollback again. No schema was changed.'
            );
        }

        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(
                "ALTER TABLE `coupon_associations` MODIFY `item_type` ENUM('user','package','service','plan') NOT NULL"
            );
            return;
        }

        Schema::table('coupon_associations', function (Blueprint $table) {
            $table->enum('item_type', ['user', 'package', 'service', 'plan'])->change();
        });
    }
};
