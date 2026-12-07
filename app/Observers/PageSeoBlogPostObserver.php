<?php

namespace App\Observers;

use App\Models\Blog\BlogPost;
use App\Services\PageSeoSyncService;

class PageSeoBlogPostObserver
{
    public function created(BlogPost $post): void
    {
        try {
            PageSeoSyncService::syncBlogPost($post);
        } catch (\Throwable $e) {
            // Never block blog creation if SEO sync fails or table is not yet migrated
        }
    }

    public function updated(BlogPost $post): void
    {
        try {
            PageSeoSyncService::syncBlogPost($post);
        } catch (\Throwable $e) {
            // Never block blog updates
        }
    }

    public function deleted(BlogPost $post): void
    {
        try {
            PageSeoSyncService::deleteBlogPost($post);
        } catch (\Throwable $e) {
            // Never block blog deletion
        }
    }
}
