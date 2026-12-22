<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('coupon_usages') || !Schema::hasTable('orders')) {
            return;
        }

        if (!Schema::hasColumn('coupon_usages', 'order_id')) {
            Schema::table('coupon_usages', function (Blueprint $table) {
                $table->foreignId('order_id')->nullable()->after('user_id')
                    ->constrained('orders')->nullOnDelete();
            });
            return;
        }

        // Orphan cleanup: keep the usage row (it counts toward usage_limit),
        // only clear the dangling order reference so the FK can be added.
        DB::table('coupon_usages')
            ->whereNotNull('order_id')
            ->whereNotIn('order_id', DB::table('orders')->select('id'))
            ->update(['order_id' => null]);

        if ($this->orderIdForeignKeyExists()) {
            return;
        }

        Schema::table('coupon_usages', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('coupon_usages') || !Schema::hasColumn('coupon_usages', 'order_id')) {
            return;
        }

        if ($this->orderIdForeignKeyExists()) {
            Schema::table('coupon_usages', function (Blueprint $table) {
                $table->dropForeign(['order_id']);
            });
        }
        // Column and data are intentionally kept; the earlier migration
        // (2026_12_23_000001) owns dropping order_id, behind its guest-row guard.
    }

    private function orderIdForeignKeyExists(): bool
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            foreach (DB::select("PRAGMA foreign_key_list('coupon_usages')") as $fk) {
                if ($fk->from === 'order_id' && $fk->table === 'orders') {
                    return true;
                }
            }
            return false;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $row = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
                   AND REFERENCED_TABLE_NAME = ?',
                ['coupon_usages', 'order_id', 'orders']
            );
            return $row && (int) $row->c > 0;
        }

        return false;
    }
};
