<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (Schema::hasTable('addresses') && Schema::hasColumn('addresses','last_name')) {
            Schema::table('addresses', fn (Blueprint $t) => $t->string('last_name')->nullable()->change());
        }
        if (Schema::hasTable('order_items') && !Schema::hasColumn('order_items','restocked_qty')) {
            Schema::table('order_items', fn (Blueprint $t) => $t->unsignedInteger('restocked_qty')->default(0));
        }
        if (Schema::hasTable('users') && !Schema::hasColumn('users','email_verification_hash')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('email_verification_hash')->nullable()->unique());
        }
        foreach (['users','admins'] as $tbl) {
            if (Schema::hasTable($tbl) && !Schema::hasColumn($tbl,'email_verification_sent_at')) {
                Schema::table($tbl, fn (Blueprint $t) => $t->timestamp('email_verification_sent_at')->nullable());
            }
        }
        if (Schema::hasTable('reviews') && Schema::hasColumn('reviews','status')) {
            try { Schema::table('reviews', fn (Blueprint $t) => $t->string('status', 20)->default('pending')->change()); } catch (\Throwable $e) {}
        }
        if (Schema::hasTable('reviews')) {
            // Remove exact duplicates first so the unique index can be created.
            try {
                $dupes = DB::table('reviews')->select('user_id','product_id', DB::raw('MIN(id) as keep_id'), DB::raw('COUNT(*) as c'))
                    ->whereNotNull('user_id')->groupBy('user_id','product_id')->having('c','>',1)->get();
                foreach ($dupes as $d) {
                    DB::table('reviews')->where('user_id',$d->user_id)->where('product_id',$d->product_id)
                        ->where('id','!=',$d->keep_id)->delete();
                }
                Schema::table('reviews', fn (Blueprint $t) => $t->unique(['user_id','product_id'],'reviews_user_product_unique'));
            } catch (\Throwable $e) { /* index may already exist */ }
        }
        if (Schema::hasTable('orders') && !Schema::hasColumn('orders','supplier_order_status')) {
            Schema::table('orders', function (Blueprint $t) {
                $t->string('supplier_order_status')->nullable();
                $t->string('supplier_order_ref')->nullable();
                $t->timestamp('shipped_email_sent_at')->nullable();
            });
        }
    }
    public function down(): void {
        if (Schema::hasTable('order_items') && Schema::hasColumn('order_items','restocked_qty')) {
            Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn('restocked_qty'));
        }
        foreach (['users','admins'] as $tbl) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl,'email_verification_sent_at')) {
                Schema::table($tbl, fn (Blueprint $t) => $t->dropColumn('email_verification_sent_at'));
            }
        }
        if (Schema::hasTable('reviews')) {
            try { Schema::table('reviews', fn (Blueprint $t) => $t->dropUnique('reviews_user_product_unique')); } catch (\Throwable $e) {}
        }
        if (Schema::hasTable('orders') && Schema::hasColumn('orders','supplier_order_status')) {
            Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['supplier_order_status','supplier_order_ref','shipped_email_sent_at']));
        }
        // addresses.last_name stays nullable on rollback (safe).
    }
};
