<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('admins', 'role')) {
            Schema::table('admins', function (Blueprint $table) {
                // Existing admins keep full access; new admins get an explicit
                // role at creation time (see AdminAuthController::register).
                $table->string('role', 20)->default('super_admin')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('admins', 'role')) {
            // Drop the index first, in its own call: SQLite refuses to drop
            // an indexed column, and MySQL rollback must be clean too.
            Schema::table('admins', function (Blueprint $table) {
                $table->dropIndex(['role']);
            });
            Schema::table('admins', function (Blueprint $table) {
                $table->dropColumn('role');
            });
        }
    }
};
