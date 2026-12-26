<?php

namespace App\Http\Controllers\Auth\Admin;

use App\Models\Admin;

use App\Mail\VerifyEmail;
use Illuminate\Support\Str;
use App\Support\AuthCookie;
use App\Support\LoginToken;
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
        // Explicit role; default 'admin', never silently super_admin (M22).
        'role' => $request->input('role', 'admin'),
    ]);

    // Generate JWT token
    try {
        JWTAuth::factory()->setTTL(LoginToken::minutes('admin'));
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
        $admin->email_verification_hash = hash('sha256', $verificationToken);
        $admin->email_verification_sent_at = now();
        $admin->save();
        $branding = \App\Providers\AppServiceProvider::resolveEmailBranding();
        $storeUrl = rtrim((string) ($branding['storeUrl'] ?? (config('app.frontend_url') ?: 'http://localhost:3000')), '/');
        $safeVerifyUrl = $storeUrl . \App\Support\SafeUrl::safePath((string) $request->verify_url);
        try {
            Mail::to($admin->email)->send(new VerifyEmail($admin, $safeVerifyUrl, $verificationToken));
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
        $admin->otp_purpose = 'email_verification';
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

    return AuthCookie::attachFresh(response()->json([
        'admin' => [
            'email' => $admin->email,
            'name' => $admin->name,
            'role' => $admin->roleName(),
            'email_verified' => !is_null($admin->email_verified_at),
        ],
        'message' => $emailMessage,
    ], 201), 'admin_token', $token, AuthCookie::adminMinutes());
}

    /**
     * Log in an admin.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(AdminLoginRequest $request)
    {
        $credentials = ['email' => strtolower(trim((string) $request->email)), 'password' => $request->password];
        
        Log::info('Admin Login Attempt', [
            'email' => $credentials['email'],
            'ip' => $request->ip(),
            'ua' => $request->userAgent(),
        ]);

        try {
            // In JWT guard, attempt() returns the token string on success or false on failure.
            if ($token = Auth::guard('admin')->setTTL(LoginToken::minutes('admin'))->claims([
                'guard' => 'admin',
                'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
            ])->attempt($credentials)) {
                $admin = Auth::guard('admin')->user();

                Log::info('Admin Login Success', ['email' => $admin->email]);

                $payload = [
                    'email' => $admin->email,
                    'name' => $admin->name,
                    'role' => $admin->roleName(),
                    'email_verified' => !is_null($admin->email_verified_at),
                ];

                return AuthCookie::attachFresh(response()->json([
                    'admin' => $payload,
                ], 200), 'admin_token', $token, AuthCookie::adminMinutes());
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
        return LoginToken::renewCookie($request, response()->json(Auth::guard('admin')->user()), 'admin');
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
            LoginToken::end($request->bearerToken() ?? $request->cookie('admin_token'));
        } catch (\Throwable $e) {
            Log::error('Admin logout failed: ' . $e->getMessage());

            return AuthCookie::detachAll(response()->json([
                'success' => false,
                'message' => 'You are signed out in this browser, but the login could not be ended on the server. Please try again.'
            ], 500), 'admin_token');
        }

        return AuthCookie::detachAll(response()->json([
            'success' => true,
            'message' => 'Logged out successfully.'
        ], 200), 'admin_token');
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
        $admin->password_changed_at = now();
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
    /**
     * Exchange a still-refreshable admin token (cookie or Bearer) for a fresh one.
     */
    public function refresh(Request $request)
    {
        try {
            $token = $request->bearerToken() ?? $request->cookie('admin_token');
            if (!$token) {
                return response()->json(['message' => 'Token not provided.'], 401);
            }
            $payload = LoginToken::decodeForRefresh($token);
            $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();
            if ($payload->get('guard') !== 'admin' || $payload->get('impersonation')
                || !$payload->get('tenant_db') || ($currentDb && $payload->get('tenant_db') !== $currentDb)) {
                return AuthCookie::detachAll(
                    response()->json(['message' => 'Session expired. Please log in again.'], 401),
                    'admin_token'
                );
            }
            $newToken = LoginToken::refresh($token, 'admin');
            return AuthCookie::attachFresh(
                response()->json(['success' => true], 200),
                'admin_token',
                $newToken,
                AuthCookie::adminMinutes()
            );
        } catch (JWTException $e) {
            return AuthCookie::detachAll(
                response()->json(['message' => 'Session expired. Please log in again.'], 401),
                'admin_token'
            );
        }
    }

    /**
     * One-time migration: turn a legacy Bearer token into the HttpOnly cookie.
     */
    public function sessionCookie(Request $request)
    {
        $token = $request->bearerToken();
        if (!$token) {
            return response()->json(['message' => 'Token not provided.'], 401);
        }
        return AuthCookie::attachFresh(
            response()->json(['success' => true], 200),
            'admin_token',
            $token,
            AuthCookie::adminMinutes()
        );
    }

    public function checkToken(Request $request)
    {
        $token = $request->bearerToken() ?? $request->cookie('admin_token');

        if (!$token) {
            return response()->json(['message' => 'Token not provided.'], 400);
        }

        try {
            // AuthenticateAdmin middleware already verified this token against
            // the admin guard. JWTAuth::authenticate() would use the DEFAULT
            // (web/user) guard and look the admin's id up in the users table,
            // returning 401 whenever no customer shares that id.
            $admin = Auth::guard('admin')->user();

            if (!$admin) {
                return AuthCookie::detachAll(
                    response()->json(['message' => 'Token is invalid or admin not found.'], 401),
                    'admin_token'
                );
            }

            return response()->json([
                "message" => "Token is valid",
                "role" => $admin->roleName(),
            ], 200);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return AuthCookie::detachAll(
                response()->json(['message' => 'Token has expired.'], 401),
                'admin_token'
            );
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return AuthCookie::detachAll(
                response()->json(['message' => 'Token is invalid.'], 401),
                'admin_token'
            );
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return AuthCookie::detachAll(
                response()->json(['message' => 'Token is missing or invalid.'], 401),
                'admin_token'
            );
        }
    }

}
