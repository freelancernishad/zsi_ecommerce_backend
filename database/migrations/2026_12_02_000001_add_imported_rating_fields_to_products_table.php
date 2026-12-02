<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'imported_rating')) {
                $table->decimal('imported_rating', 3, 2)->default(0)->after('review_count');
            }
            if (!Schema::hasColumn('products', 'imported_review_count')) {
                $table->unsignedInteger('imported_review_count')->default(0)->after('imported_rating');
            }
        });

        DB::statement("
            UPDATE products
            SET imported_rating = COALESCE(rating, 0),
                imported_review_count = COALESCE(review_count, 0)
            WHERE (is_amazon_product = 1 OR is_aliexpress_product = 1 OR is_cj_product = 1)
              AND imported_review_count = 0
              AND imported_rating = 0
              AND (COALESCE(rating, 0) > 0 OR COALESCE(review_count, 0) > 0)
              AND NOT EXISTS (
                  SELECT 1 FROM reviews WHERE reviews.product_id = products.id
              )
        ");
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'imported_review_count')) {
                $table->dropColumn('imported_review_count');
            }
            if (Schema::hasColumn('products', 'imported_rating')) {
                $table->dropColumn('imported_rating');
            }
        });
    }
};
