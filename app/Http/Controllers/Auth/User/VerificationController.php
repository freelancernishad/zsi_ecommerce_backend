<?php

namespace App\Http\Controllers\Auth\User;

use App\Models\User;
use App\Mail\VerifyEmail;
use Illuminate\Support\Str;

use App\Support\AuthCookie;
use Illuminate\Http\Request;
use App\Mail\OtpNotification;
use Illuminate\Routing\Controller;
use Tymon\JWTAuth\Facades\JWTAuth;
use App\Helpers\NotificationHelper;
use Illuminate\Support\Facades\Log;

use App\Mail\RegistrationSuccessful;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Http\Requests\Auth\ResendVerificationRequest;

class VerificationController extends Controller
{

    public function verifyEmail(Request $request, $hash)
    {
        // Find the user by the hash
        $user = User::where('email_verification_hash', hash('sha256', (string) $hash))->first();

        if (!$user) {
            return response()->json(['error' => 'Invalid or expired verification link.'], 400);
        }
        $sentAt = $user->email_verification_sent_at ?? null;
        if (!$sentAt || \Illuminate\Support\Carbon::parse($sentAt)->lt(now()->subHours(48))) {
            $user->email_verification_hash = null;
            $user->email_verification_sent_at = null;
            $user->save();
            return response()->json(['error' => 'Verification link has expired. Please request a new one.'], 400);
        }

        // Check if the email is already verified
        if ($user->hasVerifiedEmail()) {
            $user->email_verification_hash = null;
            $user->email_verification_sent_at = null;
            $user->save();

            return response()->json([
                'message' => 'Email already verified. Please log in.',
            ], 400);
        }

        // If not verified, verify the user's email and invalidate one-time hash
        $user->markEmailAsVerified();
        $user->email_verification_hash = null;
        $user->email_verification_sent_at = null;
        $user->save();

        // Generate a new token for the user after verification
        $token = JWTAuth::customClaims([
            'guard' => 'user',
            'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
        ])->fromUser($user);

        return AuthCookie::attachFresh(response()->json([
            'message' => 'Email verified successfully.',
            'user' => [
                'email' => $user->email,
                'name' => $user->name,
                'username' => $user->username,
                'step' => $user->step,
                'email_verified' => true,
            ],
        ], 200), 'user_token', $token, AuthCookie::userMinutes());
    }




    public function verifyOtp(VerifyOtpRequest $request)
    {
        $AuthUser = Auth::user();
        $user = $AuthUser
            ? User::find($AuthUser->id)
            : User::where('email', strtolower(trim((string) $request->input('email'))))->first();

        // Generic error: unknown email, wrong purpose, expired and wrong
        // code are indistinguishable (no account enumeration).
        if (!$user || ($user->otp_purpose ?? null) !== 'email_verification'
            || !$user->otp || !$user->otp_expires_at || $user->otp_expires_at < now()) {
            return response()->json(['error' => 'Invalid or expired OTP'], 400);
        }
        if ($user->is_blocked || !$user->is_active) {
            return response()->json(['error' => 'Invalid or expired OTP'], 400);
        }

        if (!\App\Support\OtpLimiter::mayGuess('email_verification', $user->email)) {
            return response()->json(['error' => 'Too many invalid attempts. Please try again later.'], 429);
        }

        if (!Hash::check($request->otp, $user->otp) && \App\Support\OtpLimiter::wrong('email_verification', $user->email)) {
            $user->otp = null;
            $user->otp_expires_at = null;
            $user->otp_purpose = null;
            $user->save();
            return response()->json(['error' => 'Too many invalid attempts. Please request a new OTP.'], 429);
        }

        // Check if the provided OTP matches the stored OTP
        if (Hash::check($request->otp, $user->otp)) {
            \App\Support\OtpLimiter::right('email_verification', $user->email);
            // One-time: burn the OTP in every branch (already-verified too),
            // so it can never be replayed as a login code.
            $user->otp = null;
            $user->otp_expires_at = null;
            $user->otp_purpose = null;
            $user->save();
            $claims = [
                'guard' => 'user',
                'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
            ];
            // Check if the email is already verified
            if ($user->hasVerifiedEmail()) {
                $token = JWTAuth::customClaims($claims)->fromUser($user);

                return AuthCookie::attachFresh(response()->json([
                    'message' => 'Email already verified.',
                    'user' => [
                        'email' => $user->email,
                        'name' => $user->name,
                        'username' => $user->username,
                        'step' => $user->step,
                        'email_verified' => true,
                    ],
                ], 200), 'user_token', $token, AuthCookie::userMinutes());
            }

            $user->markEmailAsVerified();
            $user->save();

            $token = JWTAuth::customClaims($claims)->fromUser($user);


            NotificationHelper::sendUserNotification(
                $user, // যাকে নোটিফিকেশন পাঠানো হবে
                "Congratulations {$user->name}, your registration was successful.", // ✅ message
                'Registration Successful', // ✅ subject
                'User', // ✅ notifiable_type (model type)
                $user->id, // ✅ notifiable_id (model ID)
                'emails.registration.success', // ✅ Blade view path
                [
                    'name' => $user->name, // ✅ view-এ পাঠানো ডাটা
                ]
            );


            return AuthCookie::attachFresh(response()->json([
                'message' => 'Email verified successfully.',
                'user' => [
                    'email' => $user->email,
                    'name' => $user->name,
                    'username' => $user->username,
                    'step' => $user->step,
                    'email_verified' => true, // Email was verified
                ],
            ], 200), 'user_token', $token, AuthCookie::userMinutes());
        }

        return response()->json(['error' => 'Invalid OTP'], 400);
    }



    public function resendVerificationLink(ResendVerificationRequest $request)
    {

        // Find the user by email
        $user = User::where('email', strtolower(trim((string) $request->email)))->first();

        // Check if the user exists and if the email is not already verified
        if (!$user || $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'If an account exists with that email and is not verified, a verification link has been sent.'], 200);
        }

        // Generate a new verification token
        $verificationToken = Str::random(60);
        $user->email_verification_hash = hash('sha256', $verificationToken);
        $user->email_verification_sent_at = now();
        $user->save();

        // Build the new verification URL — always force store host (#61b)
        $branding = \App\Providers\AppServiceProvider::resolveEmailBranding();
        $storeUrl = rtrim((string) ($branding['storeUrl'] ?? (config('app.frontend_url') ?: 'http://localhost:3000')), '/');
        $verify_url = $storeUrl . \App\Support\SafeUrl::safePath($request->verify_url);

        // Resend the verification email
        Mail::to($user->email)->send(new VerifyEmail($user, $verify_url, $verificationToken));
    //    return response()->json($emailstatus);
        return response()->json(['message' => 'If an account exists with that email and is not verified, a verification link has been sent.'], 200);
    }


    public function resendOtp(Request $request)
    {

        $AuthUser = Auth::user();
        $user = $AuthUser
            ? User::find($AuthUser->id)
            : User::where('email', strtolower(trim((string) $request->input('email'))))->first();
        if (!$user || $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'If an account exists with that email and is not verified, a new OTP has been sent.'], 200);
        }

        if (!\App\Support\OtpLimiter::mayIssue('email_verification', $user->email)) {
            return response()->json(['message' => 'If an account exists with that email and is not verified, a new OTP has been sent.'], 200);
        }

        // Generate a new 6-digit numeric OTP
        $otp = random_int(100000, 999999);
        $user->otp = Hash::make($otp);
        $user->otp_expires_at = now()->addMinutes(5);
        $user->otp_purpose = 'email_verification';
        $user->save();

        // Send the new OTP via email
        Mail::to($user->email)->send(new OtpNotification($otp));

        return response()->json(['message' => 'If an account exists with that email and is not verified, a new OTP has been sent.'], 200);
    }




}
