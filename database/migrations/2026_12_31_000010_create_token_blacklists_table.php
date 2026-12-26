<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Logins that were ended by a logout or replaced by a newer one (see App\Support\JwtBlacklistStorage). */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('token_blacklists')) {
            return;
        }
        Schema::create('token_blacklists', function (Blueprint $table) {
            $table->id();
            $table->string('jti', 64)->unique();
            $table->text('value');
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('token_blacklists');
    }
};
