<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_variants')) {
            return;
        }

        if (!Schema::hasColumn('product_variants', 'last_synced_at')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->timestamp('last_synced_at')->nullable()->index()->after('updated_at');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('product_variants')) {
            return;
        }

        if (Schema::hasColumn('product_variants', 'last_synced_at')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->dropIndex(['last_synced_at']);
                $table->dropColumn('last_synced_at');
            });
        }
    }
};
