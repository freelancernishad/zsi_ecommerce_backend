<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An admin without a role used to count as super_admin. Existing ones keep
 * exactly that role, now written down; new rows start with the lowest one.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('admins', 'role')) {
            return;
        }
        DB::table('admins')->where(fn ($q) => $q->whereNull('role')->orWhere('role', ''))->update(['role' => 'super_admin']);
        Schema::table('admins', function (Blueprint $table) {
            $table->string('role', 20)->default('cashier')->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('admins', 'role')) {
            return;
        }
        Schema::table('admins', function (Blueprint $table) {
            $table->string('role', 20)->default('super_admin')->change();
        });
    }
};
