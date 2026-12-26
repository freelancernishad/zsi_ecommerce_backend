<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One payment may pay only one order. The code checks this too; the index closes the gap between two requests. */
return new class extends Migration
{
    private const INDEX = 'orders_transaction_id_unique';

    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'transaction_id') || Schema::hasIndex('orders', self::INDEX)) {
            return;
        }

        DB::table('orders')->where('transaction_id', '')->update(['transaction_id' => null]);

        // Old data is never changed here: a person has to look at orders that share a payment.
        $shared = DB::table('orders')->whereNotNull('transaction_id')
            ->groupBy('transaction_id')->havingRaw('COUNT(*) > 1')->pluck('transaction_id');
        if ($shared->isNotEmpty()) {
            $orders = DB::table('orders')->whereIn('transaction_id', $shared)->orderBy('id')->pluck('order_number')->implode(', ');
            throw new RuntimeException(
                "These orders share a payment number with another order: {$orders}. "
                . 'Check in Stripe or ZSI Pay which order was really paid, clear transaction_id on the others and run the migration again.'
            );
        }

        Schema::table('orders', fn (Blueprint $table) => $table->unique('transaction_id', self::INDEX));
    }

    public function down(): void
    {
        if (Schema::hasIndex('orders', self::INDEX)) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }
    }
};
