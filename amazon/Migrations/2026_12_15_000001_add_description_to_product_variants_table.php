<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_variants') && !Schema::hasColumn('product_variants', 'description')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->longText('description')->nullable()->after('title');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_variants') && Schema::hasColumn('product_variants', 'description')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->dropColumn('description');
            });
        }
    }
};
