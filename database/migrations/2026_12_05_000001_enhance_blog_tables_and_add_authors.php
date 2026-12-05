<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('blog_authors')) {
            Schema::create('blog_authors', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('role')->nullable();
                $table->text('description')->nullable();
                $table->string('avatar_url', 2048)->nullable();
                $table->json('socials')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('blog_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('blog_categories', 'description')) {
                $table->longText('description')->nullable()->after('slug');
            }
        });

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->longText('content')->nullable()->change();

            if (!Schema::hasColumn('blog_posts', 'excerpt')) {
                $table->text('excerpt')->nullable()->after('slug');
            }
            if (!Schema::hasColumn('blog_posts', 'author_id')) {
                $table->foreignId('author_id')
                    ->nullable()
                    ->after('banner_image')
                    ->constrained('blog_authors')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('blog_posts', 'published_at')) {
                $table->date('published_at')->nullable()->after('status');
            }
            if (!Schema::hasColumn('blog_posts', 'tags')) {
                $table->text('tags')->nullable()->after('published_at');
            }
            if (!Schema::hasColumn('blog_posts', 'views')) {
                $table->unsignedBigInteger('views')->default(0)->after('tags');
            }
            if (!Schema::hasColumn('blog_posts', 'focus_keyword')) {
                $table->string('focus_keyword')->nullable()->after('views');
            }
            if (!Schema::hasColumn('blog_posts', 'meta_title')) {
                $table->string('meta_title')->nullable()->after('focus_keyword');
            }
            if (!Schema::hasColumn('blog_posts', 'meta_description')) {
                $table->text('meta_description')->nullable()->after('meta_title');
            }
            if (!Schema::hasColumn('blog_posts', 'canonical_url')) {
                $table->string('canonical_url', 2048)->nullable()->after('meta_description');
            }
        });
    }

    public function down(): void
    {
        Schema::table('blog_posts', function (Blueprint $table) {
            if (Schema::hasColumn('blog_posts', 'author_id')) {
                $table->dropForeign(['author_id']);
            }
            $columnsToDrop = array_values(array_filter([
                'excerpt',
                'author_id',
                'published_at',
                'tags',
                'views',
                'focus_keyword',
                'meta_title',
                'meta_description',
                'canonical_url',
            ], fn (string $col) => Schema::hasColumn('blog_posts', $col)));

            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });

        Schema::table('blog_categories', function (Blueprint $table) {
            if (Schema::hasColumn('blog_categories', 'description')) {
                $table->dropColumn('description');
            }
        });

        Schema::dropIfExists('blog_authors');
    }
};
