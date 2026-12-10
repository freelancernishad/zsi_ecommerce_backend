<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add missing indexes on hot lookup and filter columns.
     */
    public function up(): void
    {
        $indexes = [
            'orders' => [
                ['column' => 'status', 'name' => 'orders_status_index'],
                ['column' => 'payment_status', 'name' => 'orders_payment_status_index'],
                ['column' => 'fulfillment_status', 'name' => 'orders_fulfillment_status_index'],
                ['column' => 'delivery_status', 'name' => 'orders_delivery_status_index'],
                ['column' => 'tracking_number', 'name' => 'orders_tracking_number_index'],
                ['column' => 'pos_cashier_id', 'name' => 'orders_pos_cashier_id_index'],
            ],
            'products' => [
                ['column' => 'status', 'name' => 'products_status_index'],
            ],
            'product_variants' => [
                ['column' => 'sku', 'name' => 'product_variants_sku_index'],
            ],
            'quick_payments' => [
                ['column' => 'email', 'name' => 'quick_payments_email_index'],
                ['column' => 'status', 'name' => 'quick_payments_status_index'],
                ['column' => 'transaction_id', 'name' => 'quick_payments_transaction_id_index'],
            ],
            'email_logs' => [
                ['column' => 'status', 'name' => 'email_logs_status_index'],
            ],
            'stripe_logs' => [
                ['column' => 'status', 'name' => 'stripe_logs_status_index'],
            ],
        ];

        foreach ($indexes as $tableName => $tableIndexes) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($tableIndexes as $idx) {
                if (Schema::hasColumn($tableName, $idx['column']) && !Schema::hasIndex($tableName, $idx['name'])) {
                    Schema::table($tableName, function (Blueprint $table) use ($idx) {
                        $table->index($idx['column'], $idx['name']);
                    });
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $indexes = [
            'orders' => [
                'orders_status_index',
                'orders_payment_status_index',
                'orders_fulfillment_status_index',
                'orders_delivery_status_index',
                'orders_tracking_number_index',
                'orders_pos_cashier_id_index',
            ],
            'products' => ['products_status_index'],
            'product_variants' => ['product_variants_sku_index'],
            'quick_payments' => [
                'quick_payments_email_index',
                'quick_payments_status_index',
                'quick_payments_transaction_id_index',
            ],
            'email_logs' => ['email_logs_status_index'],
            'stripe_logs' => ['stripe_logs_status_index'],
        ];

        foreach ($indexes as $tableName => $indexNames) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($indexNames as $indexName) {
                if (Schema::hasIndex($tableName, $indexName)) {
                    Schema::table($tableName, function (Blueprint $table) use ($indexName) {
                        $table->dropIndex($indexName);
                    });
                }
            }
        }
    }
};
