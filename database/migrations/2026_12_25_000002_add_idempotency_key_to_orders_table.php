<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'idempotency_key')) {
                $table->string('idempotency_key', 128)->nullable()->unique()->after('order_number');
            }
            if (!Schema::hasColumn('orders', 'idempotency_payload_hash')) {
                $table->string('idempotency_payload_hash', 64)->nullable()->after('idempotency_key');
            }
        });
    }

    public function down(): void
    {
        // Drop the unique index before its column: SQLite refuses to drop
        // a column that an index still references, and MySQL is fine with
        // the explicit order too. Guards keep rollback idempotent.
        if (Schema::hasColumn('orders', 'idempotency_key')
            && Schema::hasIndex('orders', 'orders_idempotency_key_unique')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropUnique(['idempotency_key']);
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'idempotency_payload_hash')) {
                $table->dropColumn('idempotency_payload_hash');
            }
            if (Schema::hasColumn('orders', 'idempotency_key')) {
                $table->dropColumn('idempotency_key');
            }
        });
    }
};
