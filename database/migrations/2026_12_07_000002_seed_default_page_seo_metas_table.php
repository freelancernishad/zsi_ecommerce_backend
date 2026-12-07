<?php

use App\Models\PageSeoMeta;
use App\Services\PageSeoSyncService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('page_seo_metas')) {
            return;
        }

        $activeDb = (string) Config::get('database.connections.mysql.database');
        if ($activeDb !== '') {
            Config::set('tenants.current_database', $activeDb);
        }

        PageSeoSyncService::ensureDefaultsAndSync([], false);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('page_seo_metas')) {
            return;
        }

        PageSeoMeta::where('is_customized', false)->delete();
    }
};
