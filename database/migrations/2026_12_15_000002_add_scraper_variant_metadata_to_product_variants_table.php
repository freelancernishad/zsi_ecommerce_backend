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

        Schema::table('product_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('product_variants', 'description')) {
                $table->longText('description')->nullable()->after('title');
            }
            if (!Schema::hasColumn('product_variants', 'aplus_description')) {
                $table->longText('aplus_description')->nullable()->after('description');
            }
            if (!Schema::hasColumn('product_variants', 'rating')) {
                $table->decimal('rating', 3, 2)->nullable()->after('available_quantity');
            }
            if (!Schema::hasColumn('product_variants', 'review_count')) {
                $table->unsignedInteger('review_count')->nullable()->after('rating');
            }
            if (!Schema::hasColumn('product_variants', 'rating_scope')) {
                $table->string('rating_scope', 16)->nullable()->after('review_count');
            }
            if (!Schema::hasColumn('product_variants', 'availability_text')) {
                $table->string('availability_text', 255)->nullable()->after('rating_scope');
            }
            if (!Schema::hasColumn('product_variants', 'weight')) {
                $table->string('weight', 64)->nullable()->after('availability_text');
            }
            if (!Schema::hasColumn('product_variants', 'dimensions')) {
                $table->string('dimensions', 128)->nullable()->after('weight');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('product_variants')) {
            return;
        }

        Schema::table('product_variants', function (Blueprint $table) {
            $cols = ['aplus_description', 'rating', 'review_count', 'rating_scope', 'availability_text', 'weight', 'dimensions'];
            foreach ($cols as $col) {
                if (Schema::hasColumn('product_variants', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
