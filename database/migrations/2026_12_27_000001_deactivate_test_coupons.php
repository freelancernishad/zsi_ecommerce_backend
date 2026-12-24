<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('coupons')) return;
        DB::table('coupons')->where(function ($q) {
            $q->whereRaw('UPPER(TRIM(code)) IN (?, ?, ?)', ['MAX95','TEST94','SIHABTEST'])
              ->orWhere(fn ($q2) => $q2->where('type','percentage')->where('value','>',90));
        })->update(['is_active' => false]);
    }
    public function down(): void { /* Never reactivate test coupons. */ }
};
