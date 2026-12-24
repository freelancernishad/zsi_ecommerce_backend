<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adversarial-round auth columns (run per tenant DB):
 *  - otp_purpose: an OTP minted for password reset must never verify an
 *    email / log in, and vice versa. Legacy OTPs have NULL purpose and are
 *    rejected (they expire within 5-10 minutes anyway).
 *  - password_changed_at: JWTs issued before the last password change or
 *    reset are rejected, so a stolen 30-day token dies with the password.
 */
return new class extends Migration {
    public function up(): void {
        foreach (['users', 'admins'] as $tbl) {
            if (!Schema::hasTable($tbl)) {
                continue;
            }
            if (!Schema::hasColumn($tbl, 'otp_purpose')) {
                Schema::table($tbl, fn (Blueprint $t) => $t->string('otp_purpose', 32)->nullable());
            }
            if (!Schema::hasColumn($tbl, 'password_changed_at')) {
                Schema::table($tbl, fn (Blueprint $t) => $t->timestamp('password_changed_at')->nullable());
            }
        }
    }

    public function down(): void {
        foreach (['users', 'admins'] as $tbl) {
            if (!Schema::hasTable($tbl)) {
                continue;
            }
            foreach (['otp_purpose', 'password_changed_at'] as $col) {
                if (Schema::hasColumn($tbl, $col)) {
                    Schema::table($tbl, fn (Blueprint $t) => $t->dropColumn($col));
                }
            }
        }
    }
};
