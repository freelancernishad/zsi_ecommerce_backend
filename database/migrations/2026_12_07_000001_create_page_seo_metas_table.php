<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('page_seo_metas')) {
            return;
        }

        Schema::create('page_seo_metas', function (Blueprint $table) {
            $table->id();
            $table->string('path', 500)->unique();
            $table->string('name', 255);
            $table->string('category', 64)->default('Core Storefront')->index();
            $table->string('source_type', 32)->default('static');
            $table->unsignedBigInteger('source_id')->nullable()->index();
            $table->string('meta_title', 255)->nullable();
            $table->text('meta_description')->nullable();
            $table->text('keywords')->nullable();
            $table->string('canonical_url', 500)->nullable();
            $table->string('robots', 64)->default('index, follow');
            $table->string('og_title', 255)->nullable();
            $table->text('og_description')->nullable();
            $table->string('og_image', 500)->nullable();
            $table->string('schema_type', 64)->default('WebPage');
            $table->string('schema_mode', 16)->default('default');
            $table->longText('custom_json_ld')->nullable();
            $table->boolean('is_customized')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['source_type', 'source_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('page_seo_metas');
    }
};
