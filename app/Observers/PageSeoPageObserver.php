<?php

namespace App\Observers;

use App\Models\Page;
use App\Services\PageSeoSyncService;

class PageSeoPageObserver
{
    public function created(Page $page): void
    {
        try {
            PageSeoSyncService::syncCmsPage($page);
        } catch (\Throwable $e) {
            // Never block page creation if SEO sync fails or table is not yet migrated
        }
    }

    public function updated(Page $page): void
    {
        try {
            PageSeoSyncService::syncCmsPage($page);
        } catch (\Throwable $e) {
            // Never block page updates
        }
    }

    public function deleted(Page $page): void
    {
        try {
            PageSeoSyncService::deleteCmsPage($page);
        } catch (\Throwable $e) {
            // Never block page deletion
        }
    }
}
