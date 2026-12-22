<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'stock_deducted')) {
                $table->boolean('stock_deducted')->default(false)->after('payment_status');
            }
            if (!Schema::hasColumn('orders', 'restocked_at')) {
                $table->timestamp('restocked_at')->nullable()->after('stock_deducted');
            }
        });

        // Backfill ONLY orders whose stock was certainly deducted:
        // COD (deducted at placeOrder), Stripe-paid, POS-paid.
        // ZSI-paid and admin-manual-paid never deducted -> leave false.
        DB::table('orders')
            ->where('stock_deducted', false)
            ->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(payment_method, '')) IN ('cod', 'cash_on_delivery', 'cash')")
                    ->orWhere(function ($paid) {
                        $paid->where('payment_status', 'paid')
                            ->where(function ($src) {
                                $src->where('payment_gateway', 'stripe')
                                    ->orWhere('order_type', 'pos')
                                    ->orWhere('transaction_id', 'like', 'pi_%');
                            });
                    });
            })
            ->update(['stock_deducted' => true]);

        // Already-cancelled/refunded deducted orders were already restocked
        // by the old code path; stamp them so they can never restock again.
        DB::table('orders')
            ->where('stock_deducted', true)
            ->whereNull('restocked_at')
            ->where(function ($q) {
                $q->whereIn('status', ['cancelled', 'refunded'])
                    ->orWhereIn('delivery_status', ['cancelled', 'refunded'])
                    ->orWhere('payment_status', 'refunded');
            })
            ->update(['restocked_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'restocked_at')) {
                $table->dropColumn('restocked_at');
            }
            if (Schema::hasColumn('orders', 'stock_deducted')) {
                $table->dropColumn('stock_deducted');
            }
        });
    }
};
