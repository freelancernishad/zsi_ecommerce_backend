<?php

namespace App\Http\Controllers\Auth\Admin;

use App\Models\Admin;
use App\Mail\VerifyEmail;
use Illuminate\Support\Str;
use App\Support\AuthCookie;
use Illuminate\Http\Request;
use App\Mail\OtpNotification;
use Illuminate\Routing\Controller;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Log;
use App\Mail\RegistrationSuccessful;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Auth\Admin\AdminResendVerificationRequest;

class AdminVerificationController extends Controller
{
    public function verifyEmail(Request $request, $hash)
    {
        $admin = Admin::where('email_verification_hash', hash('sha256', (string) $hash))->first();

        if (!$admin) {
            return response()->json(['error' => 'Invalid or expired verification link.'], 400);
        }
        $sentAt = $admin->email_verification_sent_at ?? null;
        if (!$sentAt || \Illuminate\Support\Carbon::parse($sentAt)->lt(now()->subHours(48))) {
            $admin->email_verification_hash = null;
            $admin->email_verification_sent_at = null;
            $admin->save();
            return response()->json(['error' => 'Verification link has expired. Please request a new one.'], 400);
        }

        if ($admin->hasVerifiedEmail()) {
            $admin->email_verification_hash = null;
            $admin->email_verification_sent_at = null;
            $admin->save();

            return response()->json([
                'message' => 'Email already verified. Please log in.',
            ], 400);
        }

        $admin->markEmailAsVerified();
        $admin->email_verification_hash = null;
        $admin->email_verification_sent_at = null;
        $admin->save();

        JWTAuth::factory()->setTTL(\App\Support\LoginToken::minutes('admin'));
        $token = JWTAuth::customClaims([
            'guard' => 'admin',
            'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
        ])->fromUser($admin);

        return AuthCookie::attachFresh(response()->json([
            'message' => 'Email verified successfully.',
            'admin' => [
                'email' => $admin->email,
                'name' => $admin->name,
                'username' => $admin->username ?? null,
                'email_verified' => true,
            ],
        ], 200), 'admin_token', $token, AuthCookie::adminMinutes());
    }

    /**
     * Validate email + OTP for an admin without requiring a session (L12).
     * Mirrors the customer password-OTP rules: expiry + attempt limit.
     */
    private function validateAdminOtp(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'otp' => 'required|digits:6',
        ]);

        if ($validator->fails()) {
            return ['errorResponse' => response()->json(['error' => $validator->errors()->first()], 422)];
        }

        $admin = Admin::where('email', strtolower(trim((string) $request->input('email'))))->first();

        if (!$admin || ($admin->otp_purpose ?? null) !== 'email_verification' || !$admin->otp || !$admin->otp_expires_at || $admin->otp_expires_at < now()) {
            return ['errorResponse' => response()->json(['error' => 'Invalid or expired OTP code.'], 400)];
        }

        if (!\App\Support\OtpLimiter::mayGuess('admin_verification', $admin->email)) {
            return ['errorResponse' => response()->json(['error' => 'Too many failed attempts. Please try again later.'], 429)];
        }

        if (!Hash::check($request->otp, $admin->otp)) {
            if (\App\Support\OtpLimiter::wrong('admin_verification', $admin->email)) {
                $admin->otp = null;
                $admin->otp_expires_at = null;
                $admin->otp_purpose = null;
                $admin->save();
                return ['errorResponse' => response()->json(['error' => 'Too many failed attempts. Please request a new OTP.'], 429)];
            }
            return ['errorResponse' => response()->json(['error' => 'Invalid OTP code.'], 400)];
        }

        \App\Support\OtpLimiter::right('admin_verification', $admin->email);

        return ['admin' => $admin];
    }

    public function verifyOtp(Request $request)
    {
        $check = $this->validateAdminOtp($request);
        if (isset($check['errorResponse'])) {
            return $check['errorResponse'];
        }

        $admin = $check['admin'];
        $admin->markEmailAsVerified();
        $admin->otp = null;
        $admin->otp_expires_at = null;
        $admin->otp_purpose = null;
        $admin->save();

        JWTAuth::factory()->setTTL(\App\Support\LoginToken::minutes('admin'));
        $token = JWTAuth::customClaims([
            'guard' => 'admin',
            'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
        ])->fromUser($admin);

        return AuthCookie::attachFresh(response()->json([
            'message' => 'Email verified successfully.',
            'admin' => [
                'email' => $admin->email,
                'name' => $admin->name,
                'username' => $admin->username ?? null,
                'role' => $admin->roleName(),
                'email_verified' => true,
            ],
        ], 200), 'admin_token', $token, AuthCookie::adminMinutes());
    }

    public function resendVerificationLink(AdminResendVerificationRequest $request)
    {

        $admin = Admin::where('email', strtolower(trim((string) $request->email)))->first();

        if (!$admin || $admin->hasVerifiedEmail()) {
            return response()->json(['message' => 'If an account exists with that email and is not verified, a verification link has been sent.'], 200);
        }

        $verificationToken = Str::random(60);
        $admin->email_verification_hash = hash('sha256', $verificationToken);
        $admin->email_verification_sent_at = now();
        $admin->save();

        $branding = \App\Providers\AppServiceProvider::resolveEmailBranding();
        $storeUrl = rtrim((string) ($branding['storeUrl'] ?? (config('app.frontend_url') ?: 'http://localhost:3000')), '/');
        $verify_url = $storeUrl . \App\Support\SafeUrl::safePath($request->verify_url);
        Mail::to($admin->email)->send(new VerifyEmail($admin, $verify_url, $verificationToken));
        return response()->json(['message' => 'If an account exists with that email and is not verified, a verification link has been sent.'], 200);
    }

    public function resendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        $admin = Admin::where('email', strtolower(trim((string) $request->input('email'))))->first();

        if ($admin && !$admin->hasVerifiedEmail() && \App\Support\OtpLimiter::mayIssue('admin_verification', $admin->email)) {
            $otp = random_int(100000, 999999);
            $admin->otp = Hash::make($otp);
            $admin->otp_expires_at = now()->addMinutes(5);
            $admin->otp_purpose = 'email_verification';
            $admin->save();
            try {
                Mail::to($admin->email)->send(new OtpNotification($otp));
            } catch (\Throwable $e) {
                Log::error('Failed to resend admin OTP: ' . $e->getMessage());
            }
        }

        // Generic response — do not reveal whether the admin exists.
        return response()->json([
            'message' => 'If an account exists with that email, a new OTP has been sent.',
        ], 200);
    }


}
