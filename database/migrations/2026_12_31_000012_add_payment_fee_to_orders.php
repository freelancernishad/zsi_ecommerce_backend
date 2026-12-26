<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Cash on Delivery fee the customer was charged; part of orders.total. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'payment_fee')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('payment_fee', 10, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'payment_fee')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('payment_fee');
            });
        }
    }
};
