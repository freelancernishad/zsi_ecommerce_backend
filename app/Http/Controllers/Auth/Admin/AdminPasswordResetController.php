<?php

namespace App\Http\Controllers\Auth\Admin;

use App\Models\Admin;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Mail\PasswordResetMail;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Auth\Admin\AdminSendResetLinkRequest;
use App\Http\Requests\Auth\Admin\AdminResetPasswordRequest;

class AdminPasswordResetController extends Controller
{
    /**
     * Send a password reset link to the admin.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendResetLinkEmail(AdminSendResetLinkRequest $request)
    {
        // Reset URL only from the admin panel's own URL — never trust redirect_url.
        $resetUrlBase = rtrim(\App\Providers\AppServiceProvider::resolveEmailBranding()['adminUrl'], '/') . '/reset-password';

        try {
            Password::broker('admins')->sendResetLink(
                $request->only('email'),
                function ($admin, $token) use ($resetUrlBase) {
                    $resetUrl = "{$resetUrlBase}?token={$token}&email=" . urlencode($admin->email);
                    Mail::to($admin->email)->send(new PasswordResetMail($admin, $resetUrl));
                }
            );
        } catch (\Throwable $e) {
            Log::error('Failed to send admin password reset link email: ' . $e->getMessage());
        }

        // Generic response — do not reveal whether the email exists or mail failed.
        return response()->json([
            'message' => 'If an account exists with that email, a reset link has been sent.',
        ], 200);
    }

    /**
     * Reset the admin password.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function reset(AdminResetPasswordRequest $request)
    {

        $response = Password::broker('admins')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($admin, $password) {
                $admin->password = Hash::make($password);
                $admin->password_changed_at = now();
                $admin->otp = null;
                $admin->otp_expires_at = null;
                $admin->otp_purpose = null;
                $admin->save();

                event(new PasswordReset($admin));
            }
        );

        return $response == Password::PASSWORD_RESET
            ? response()->json(['message' => 'Password has been reset successfully.'])
            : response()->json(['error' => 'Invalid or expired reset token.'], 400);
    }
}
