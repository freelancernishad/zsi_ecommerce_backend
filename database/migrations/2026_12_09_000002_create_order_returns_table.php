<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('order_returns')) {
            Schema::create('order_returns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->constrained('orders')->onDelete('cascade');
                $table->foreignId('order_item_id')->constrained('order_items')->onDelete('cascade');
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->string('reason');
                $table->text('details')->nullable();
                $table->string('status')->default('pending')->index();
                $table->text('admin_note')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'order_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_returns');
    }
};
