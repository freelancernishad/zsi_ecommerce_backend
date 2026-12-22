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
        $user = User::where('email_verification_hash', $hash)->first();

        if (!$user) {
            return response()->json(['error' => 'Invalid or expired verification link.'], 400);
        }

        // Check if the email is already verified
        if ($user->hasVerifiedEmail()) {
            $user->email_verification_hash = null;
            $user->save();

            return response()->json([
                'message' => 'Email already verified. Please log in.',
            ], 400);
        }

        // If not verified, verify the user's email and invalidate one-time hash
        $user->markEmailAsVerified();
        $user->email_verification_hash = null;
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
            : User::where('email', $request->input('email'))->first();

        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Check if the OTP has expired
        if (!$user->otp_expires_at || $user->otp_expires_at < now()) {
            return response()->json(['error' => 'OTP has expired'], 400);
        }

        $attemptKey = 'verify_otp_attempts:' . strtolower((string) $user->email);
        $attempts = (int) \Illuminate\Support\Facades\Cache::get($attemptKey, 0);
        if ($attempts >= 5) {
            $user->otp = null;
            $user->otp_expires_at = null;
            $user->save();
            \Illuminate\Support\Facades\Cache::forget($attemptKey);
            return response()->json(['error' => 'Too many invalid attempts. Please request a new OTP.'], 429);
        }

        // Check if the provided OTP matches the stored OTP
        if (Hash::check($request->otp, $user->otp)) {
            \Illuminate\Support\Facades\Cache::forget($attemptKey);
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
            $user->otp = null;
            $user->otp_expires_at = null;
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

        \Illuminate\Support\Facades\Cache::put($attemptKey, $attempts + 1, now()->addMinutes(15));
        return response()->json(['error' => 'Invalid OTP'], 400);
    }



    public function resendVerificationLink(ResendVerificationRequest $request)
    {

        // Find the user by email
        $user = User::where('email', $request->email)->first();

        // Check if the user exists and if the email is not already verified
        if (!$user || $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email is either already verified or user does not exist.'], 400);
        }

        // Generate a new verification token
        $verificationToken = Str::random(60); // Generate a unique token
        $user->email_verification_hash = $verificationToken;
        $user->save();

        // Build the new verification URL — always force store host (#61b)
        $branding = \App\Providers\AppServiceProvider::resolveEmailBranding();
        $storeUrl = rtrim((string) ($branding['storeUrl'] ?? config('app.frontend_url', 'http://localhost:3000')), '/');
        $clientPath = parse_url((string) $request->verify_url, PHP_URL_PATH) ?: '/verify-email';
        $clientQuery = parse_url((string) $request->verify_url, PHP_URL_QUERY);
        $verify_url = $storeUrl . $clientPath . ($clientQuery ? '?' . $clientQuery : '');

        // Resend the verification email
        Mail::to($user->email)->send(new VerifyEmail($user, $verify_url));
    //    return response()->json($emailstatus);
        return response()->json(['message' => 'Verification link has been sent.'], 200);
    }


    public function resendOtp(Request $request)
    {

        $AuthUser = Auth::user();
        $user = $AuthUser
            ? User::find($AuthUser->id)
            : User::where('email', $request->input('email'))->first();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Check if the user exists and if the email is not already verified
        if (!$user || $user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email is either already verified or user does not exist.'], 400);
        }

        // Generate a new 6-digit numeric OTP
        $otp = random_int(100000, 999999); // Generates a random integer between 100000 and 999999
        $user->otp = Hash::make($otp); // Store hashed OTP
        $user->otp_expires_at = now()->addMinutes(5); // Set expiration time
        $user->save();

        // Send the new OTP via email
        Mail::to($user->email)->send(new OtpNotification($otp));

        return response()->json(['message' => 'A new OTP has been sent to your email.'], 200);
    }




}
