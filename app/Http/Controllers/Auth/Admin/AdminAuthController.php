<?php

namespace App\Http\Controllers\Auth\Admin;

use App\Models\Admin;

use App\Mail\VerifyEmail;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Mail\OtpNotification;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Exceptions\JWTException;
use App\Http\Requests\Auth\Admin\AdminRegisterRequest;
use App\Http\Requests\Auth\Admin\AdminLoginRequest;
use App\Http\Requests\Auth\Admin\AdminChangePasswordRequest;

class AdminAuthController extends Controller
{
 /**
     * Register a new admin with OTP/email verification.
     */
public function register(AdminRegisterRequest $request)
{

    $admin = Admin::create([
        'name' => $request->name,
        'email' => $request->email,
        'password' => Hash::make($request->password),
    ]);

    // Generate JWT token
    try {
        $token = JWTAuth::customClaims([
            'guard' => 'admin',
            'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
        ])->fromUser($admin);
    } catch (JWTException $e) {
        return response()->json(['error' => 'Could not create token'], 500);
    }

    $emailSent = true;
    $emailMessage = '';

    if ($request->verify_url) {
        $verificationToken = Str::random(60);
        $admin->email_verification_hash = $verificationToken;
        $admin->save();

        try {
            Mail::to($admin->email)->send(new VerifyEmail($admin, $request->verify_url));
            $emailMessage = 'Registration successful. Verification email has been sent.';
        } catch (\Exception $e) {
            $emailSent = false;
            $emailMessage = 'Registration successful, but we could not send the verification email. Please contact support or try again later.';
            Log::error('Verification email failed: ' . $e->getMessage());
        }
    } else {
        $otp = random_int(100000, 999999);
        $admin->otp = Hash::make($otp);
        $admin->otp_expires_at = now()->addMinutes(5);
        $admin->save();

        try {
            Mail::to($admin->email)->send(new OtpNotification($otp));
            $emailMessage = 'Registration successful. OTP has been sent to your email.';
        } catch (\Exception $e) {
            $emailSent = false;
            $emailMessage = 'Registration successful, but we could not send the OTP. Please contact support or try again later.';
            Log::error('OTP email failed: ' . $e->getMessage());
        }
    }

    return response()->json([
        'token' => $token,
        'admin' => [
            'email' => $admin->email,
            'name' => $admin->name,
            'email_verified' => !is_null($admin->email_verified_at),
        ],
        'message' => $emailMessage,
    ], 201);
}

    /**
     * Log in an admin.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(AdminLoginRequest $request)
    {
        $credentials = $request->only('email', 'password');
        
        Log::info('Admin Login Attempt', [
            'email' => $credentials['email'],
            'ip' => $request->ip(),
            'ua' => $request->userAgent(),
        ]);

        try {
            // In JWT guard, attempt() returns the token string on success or false on failure.
            if ($token = Auth::guard('admin')->claims([
                'guard' => 'admin',
                'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
            ])->attempt($credentials)) {
                $admin = Auth::guard('admin')->user();

                Log::info('Admin Login Success', ['email' => $admin->email]);

                $payload = [
                    'email' => $admin->email,
                    'name' => $admin->name,
                    'email_verified' => !is_null($admin->email_verified_at),
                ];

                return response()->json([
                    'token' => $token,
                    'admin' => $payload,
                ], 200);
            }
        } catch (JWTException $e) {
            Log::error('JWT Login Error: ' . $e->getMessage());
            return response()->json(['error' => 'Could not create token'], 500);
        } catch (\Exception $e) {
            Log::error('General Login Error: ' . $e->getMessage());
            return response()->json(['error' => 'An unexpected error occurred during login.'], 500);
        }

        Log::warning('Admin Login Failed: Invalid Credentials', ['email' => $credentials['email']]);
        return response()->json(['message' => 'Invalid credentials'], 401);
    }

    /**
     * Get the authenticated admin.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function me(Request $request)
    {
        return response()->json(Auth::guard('admin')->user());
    }

    /**
     * Update the authenticated admin's profile information.
     */
    public function updateProfile(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $admin = Auth::guard('admin')->user();
        if (!$admin instanceof \App\Models\Admin) {
            $admin = \App\Models\Admin::find($admin->id);
        }

        $admin->name = trim((string) $request->name);
        $admin->save();

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => $admin,
        ], 200);
    }

    /**
     * Log out the authenticated admin.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout(Request $request)
{
    try {
        $token = JWTAuth::getToken();
        if (!$token) {
            return response()->json([
                'success' => false,
                'message' => 'Token not provided.'
            ], 401);
        }

        JWTAuth::invalidate($token);

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.'
        ], 200);
    } catch (JWTException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Failed to logout, token invalidation failed: ' . $e->getMessage()
        ], 500);
    }
}
     /**
     * Change the password of the authenticated admin.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function changePassword(AdminChangePasswordRequest $request)
    {

        // Get the currently authenticated admin
        $admin = Auth::guard('admin')->user();

        // Ensure $admin is an Eloquent model instance
        if (!$admin instanceof \App\Models\Admin) {
            $admin = \App\Models\Admin::find($admin->id);
        }

        // Check if the current password matches
        if (!Hash::check($request->current_password, $admin->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Current password is incorrect.'
            ], 400);
        }

        // Update the password
        $admin->password = Hash::make($request->new_password);
        $admin->save();

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.'
        ], 200);
    }




    /**
     * Check if a JWT token is valid.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkToken(Request $request)
    {
        $token = $request->bearerToken(); // Get the token from the Authorization header

        if (!$token) {
            return response()->json(['message' => 'Token not provided.'], 400);
        }

        try {
            $admin = JWTAuth::setToken($token)->authenticate();

            if (!$admin) {
                return response()->json(['message' => 'Token is invalid or admin not found.'], 401);
            }

            return response()->json(["message"=>"Token is valid"], 200);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return response()->json(['message' => 'Token has expired.'], 401);
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return response()->json(['message' => 'Token is invalid.'], 401);
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return response()->json(['message' => 'Token is missing or invalid.'], 401);
        }
    }

}
