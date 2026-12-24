<?php

namespace App\Http\Controllers\Auth\User;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Mail\PasswordResetMail;
use App\Mail\OtpNotification;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Auth\SendResetLinkRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;

class UserPasswordResetController extends Controller
{
    /**
     * Send a password reset link to the user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */


    public function sendResetLinkEmail(SendResetLinkRequest $request)
    {
        // Reset URL only from the store's own URL (#17) — never trust request redirect_url
        $resetUrlBase = rtrim(\App\Providers\AppServiceProvider::resolveEmailBranding()['storeUrl'], '/') . '/reset-password';

        try {
            Password::sendResetLink(
                $request->only('email'),
                function ($user, $token) use ($resetUrlBase) {
                    $resetUrl = "{$resetUrlBase}?token={$token}&email=" . urlencode($user->email);
                    Mail::to($user->email)->send(new PasswordResetMail($user, $resetUrl));
                }
            );
        } catch (\Throwable $e) {
            Log::error('Failed to send password reset link email: ' . $e->getMessage());
        }

        // Generic response — do not reveal whether the email exists or mail transport failed (F1, F14)
        return response()->json([
            'message' => 'If an account exists with that email, a reset link has been sent.',
        ], 200);
    }



    /**
     * Reset the user password.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function reset(ResetPasswordRequest $request)
    {

        $response = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->password = Hash::make($password);
                $user->password_changed_at = now();
                $user->otp = null;
                $user->otp_expires_at = null;
                $user->otp_purpose = null;
                $user->save();

                event(new PasswordReset($user));
            }
        );

        return $response == Password::PASSWORD_RESET
            ? response()->json(['message' => 'Password has been reset successfully.'])
            : response()->json(['error' => 'Invalid or expired reset token.'], 400);
    }

    /**
     * Send a 6-digit OTP to the user for password reset.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'redirect_url' => 'nullable|url',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $email = $request->input('email');
        $user = User::where('email', strtolower(trim((string) $email)))->first();

        // Always return generic response to prevent account enumeration (#63)
        if (!$user) {
            return response()->json([
                'message' => 'If an account exists with that email, an OTP and reset link have been sent.',
                'email' => $email,
            ], 200);
        }

        // Build reset URL strictly from the store's own URL (#17)
        $branding = \App\Providers\AppServiceProvider::resolveEmailBranding();
        $redirectUrlBase = rtrim((string) ($branding['storeUrl'] ?? config('app.frontend_url', 'http://localhost:3000')), '/') . '/reset-password';

        // Generate a password reset token
        $token = Password::createToken($user);
        $resetUrl = "{$redirectUrlBase}?token={$token}&email=" . urlencode($user->email);

        // Generate a 6-digit OTP
        $otp = random_int(100000, 999999);

        $user->otp = Hash::make($otp);
        $user->otp_expires_at = now()->addMinutes(10);
        $user->otp_purpose = 'password_reset';
        $user->save();
        \Illuminate\Support\Facades\Cache::forget('otp_attempts:' . strtolower($user->email));

        // Send OTP & Link email (generic message to prevent account enumeration, F1/F14)
        try {
            Mail::to($user->email)->send(new PasswordResetMail($user, $resetUrl, $otp));
        } catch (\Throwable $e) {
            Log::error('Failed to send password reset OTP & link email: ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'If an account exists with that email, an OTP and reset link have been sent.',
            'email' => $email,
        ], 200);
    }

    /**
     * Validate email and 6-digit OTP against the user record without consuming the OTP.
     *
     * @return array{user?: \App\Models\User, errorResponse?: \Illuminate\Http\JsonResponse}
     */
    private function validateOtpForUser(Request $request, array $extraRules = []): array
    {
        $validator = Validator::make($request->all(), array_merge([
            'email' => 'required|email',
            'otp' => 'required|digits:6',
        ], $extraRules));

        if ($validator->fails()) {
            return ['errorResponse' => response()->json(['error' => $validator->errors()->first()], 422)];
        }

        $user = User::where('email', strtolower(trim((string) $request->input('email'))))->first();

        if (!$user) {
            return ['errorResponse' => response()->json(['error' => 'Invalid or expired OTP code.'], 400)];
        }

        if (($user->otp_purpose ?? null) !== 'password_reset'
            || !$user->otp || !$user->otp_expires_at || $user->otp_expires_at < now()) {
            return ['errorResponse' => response()->json(['error' => 'Invalid or expired OTP code.'], 400)];
        }

        if (!Hash::check($request->otp, $user->otp)) {
            $attemptKey = 'otp_attempts:' . strtolower($user->email);
            $attempts = (int) \Illuminate\Support\Facades\Cache::increment($attemptKey);
            \Illuminate\Support\Facades\Cache::put($attemptKey, $attempts, now()->addMinutes(15));
            if ($attempts >= 5) {
                $user->otp = null;
                $user->otp_expires_at = null;
                $user->otp_purpose = null;
                $user->save();
                \Illuminate\Support\Facades\Cache::forget($attemptKey);
            }
            // Same answer as an unknown email, or accounts can be enumerated (#63).
            return ['errorResponse' => response()->json(['error' => 'Invalid or expired OTP code.'], 400)];
        }

        \Illuminate\Support\Facades\Cache::forget('otp_attempts:' . strtolower($user->email));

        return ['user' => $user];
    }

    /**
     * Verify a 6-digit OTP for password reset before showing the password form.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyOtp(Request $request)
    {
        $check = $this->validateOtpForUser($request);
        if (isset($check['errorResponse'])) {
            return $check['errorResponse'];
        }

        return response()->json([
            'message' => 'OTP verified successfully.',
            'verified' => true,
        ], 200);
    }

    /**
     * Verify OTP and reset the user's password.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function verifyOtpAndReset(Request $request)
    {
        $check = $this->validateOtpForUser($request, [
            'password' => 'required|min:8|max:128|confirmed',
        ]);
        if (isset($check['errorResponse'])) {
            return $check['errorResponse'];
        }

        $user = $check['user'];

        // Reset password
        $user->password = Hash::make($request->password);
        $user->password_changed_at = now();
        $user->otp = null;
        $user->otp_expires_at = null;
        $user->otp_purpose = null;
        $user->save();
        // The emailed reset link dies with the OTP reset too.
        try { \Illuminate\Support\Facades\DB::table('password_reset_tokens')->where('email', $user->email)->delete(); } catch (\Throwable $e) {}

        return response()->json([
            'message' => 'Your password has been reset successfully.'
        ], 200);
    }
}
