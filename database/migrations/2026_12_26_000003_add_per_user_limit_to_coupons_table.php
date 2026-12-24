<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('coupons', 'per_user_limit')) {
            Schema::table('coupons', function (Blueprint $table) {
                // Null = no per-user limit (previous behaviour).
                $table->unsignedInteger('per_user_limit')->nullable()->after('usage_limit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('coupons', 'per_user_limit')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->dropColumn('per_user_limit');
            });
        }
    }
};
