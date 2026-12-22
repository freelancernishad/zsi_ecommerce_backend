<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('coupon_usages')) {
            return;
        }

        Schema::table('coupon_usages', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();

            if (!Schema::hasColumn('coupon_usages', 'order_id')) {
                $table->unsignedBigInteger('order_id')->nullable()->after('user_id');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('coupon_usages')) {
            return;
        }

        // Guard BEFORE any DDL: guest usage rows (user_id IS NULL) cannot survive
        // user_id NOT NULL. Stop cleanly instead of half-rolling-back and losing order_id.
        $guestRows = DB::table('coupon_usages')->whereNull('user_id')->count();
        if ($guestRows > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$guestRows} guest coupon_usages row(s) have user_id = NULL. "
                . 'Delete or reassign those rows first, then run rollback again. No schema or data was changed.'
            );
        }

        Schema::table('coupon_usages', function (Blueprint $table) {
            if (Schema::hasColumn('coupon_usages', 'order_id')) {
                $table->dropColumn('order_id');
            }

            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
