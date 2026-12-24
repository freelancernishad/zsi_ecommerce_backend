<?php

namespace App\Http\Controllers\Auth\User;

use App\Models\User;
use App\Mail\VerifyEmail;
use App\Support\AuthCookie;
use Illuminate\Http\Request;

use App\Mail\OtpNotification;
use Tymon\JWTAuth\Facades\JWTAuth;
use App\Utils\LogAction;


use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Services\Login\AppleAuthService;
use App\Http\Resources\LoginRegisterUserResource;
use App\Services\Login\GoogleAuthService;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Exceptions\JWTException;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ChangePasswordRequest;

class AuthUserController extends Controller
{
    /**
     * Register a new user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
public function register(RegisterRequest $request)
{

    // Create the user
    $user = User::create([
        'name' => $request->name,
        'email' => $request->email,
        'password' => Hash::make($request->password),
        'last_login_at' => now(),
        'is_blocked' => false,
        'is_active' => true,
        'role' => 'user',
    ]);
    // Log user registration
    LogAction::record(
        userId: $user->id,
        action: 'registration',
        description: 'User Registration',
        metadata: ['method' => 'register endpoint'],
        category: 'Authentication',
        isSuccess: true
    );

    // Generate a JWT token
    try {
        $token = JWTAuth::customClaims([
            'guard' => 'user',
            'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
        ])->fromUser($user);
    } catch (JWTException $e) {
        LogAction::record(
            userId: $user->id,
            action: 'jwt_token_failed',
            description: 'JWT Token Generation Failed',
            metadata: ['error' => $e->getMessage()],
            category: 'Authentication',
            isSuccess: false
        );
        return response()->json(['error' => 'Could not create token'], 500);
    }

    // Email verification handling — always force store host (#61b)
    $verify_url = null;
    if ($request->filled('verify_url')) {
        $branding = \App\Providers\AppServiceProvider::resolveEmailBranding();
        $storeUrl = rtrim((string) ($branding['storeUrl'] ?? config('app.frontend_url', 'http://localhost:3000')), '/');
        $verify_url = $storeUrl . \App\Support\SafeUrl::safePath((string) $request->verify_url);
        $plainVerifyToken = \Illuminate\Support\Str::random(60);
        $user->email_verification_hash = hash('sha256', $plainVerifyToken);
        $user->email_verification_sent_at = now();
        $user->save();
    }
    $emailSent = true;
    $emailMessage = '';

    if ($verify_url) {
        try {
            Mail::to($user->email)->send(new VerifyEmail($user, $verify_url, $plainVerifyToken ?? null));
            $emailMessage = 'Registration successful. Verification email has been sent.';
        } catch (\Exception $e) {
            $emailSent = false;
            $emailMessage = 'Registration successful, but we could not send the verification email. Please try again later.';
            Log::error('User verification email failed: ' . $e->getMessage());
            LogAction::record(
                userId: $user->id,
                action: 'email_verification_failed',
                description: 'Email Verification Failed',
                metadata: ['error' => $e->getMessage()],
                category: 'Email',
                isSuccess: false
            );
        }
    } else {
        $otpResult = $this->sendOtp($user, $request, 'Registration');
        $emailSent = $otpResult['emailSent'];
        $emailMessage = $otpResult['emailMessage'];
    }

    return AuthCookie::attachFresh(
        response()->json(new LoginRegisterUserResource($user, $token, $emailMessage, !$emailSent), 201),
        'user_token',
        $token,
        AuthCookie::userMinutes()
    );
}



    /**
     * Log in a user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
public function login(LoginRequest $request)
{
    // Handle Apple login first so Apple's authorization code isn't routed to Google (#38)
    if ($request->identity_token || $request->provider === 'apple') {
        $appleAuthService = new AppleAuthService();
        return $appleAuthService->login($request);
    }

    // Handle Google login only when it is actually a Google attempt:
    // an access_token field must not hijack a normal email/password login.
    if ($request->provider === 'google'
        || (($request->access_token || $request->code) && !$request->filled('email'))) {
        $googleAuthService = new GoogleAuthService();
        return $googleAuthService->login($request);
    }

    $credentials = ['email' => strtolower(trim((string) $request->email)), 'password' => $request->password];
    $user = User::where('email', $credentials['email'])->first();

    // Verify password with a dummy hash when user doesn't exist to prevent enumeration (F1)
    $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $passwordValid = Hash::check((string) $request->password, $user ? $user->password : $dummyHash);

    if (!$user || !$passwordValid) {
        if ($user) {
            LogAction::record(
                userId: $user->id,
                action: 'login_failed',
                description: 'Login Failed',
                metadata: ['reason' => 'Invalid credentials'],
                category: 'Authentication',
                isSuccess: false
            );
        }

        return response()->json(['message' => 'Invalid credentials'], 401);
    }

    // Check if user is blocked (only after password verification so attackers can't enumerate status)
    if ($user->is_blocked) {
        LogAction::record(
            userId: $user->id,
            action: 'login_blocked',
            description: 'Login Blocked',
            metadata: ['reason' => 'User is blocked'],
            category: 'Authentication',
            isSuccess: false
        );

        return response()->json(['message' => 'Your account is blocked. Contact support.'], 403);
    }

    // Check if user is active
    if (!$user->is_active) {
        LogAction::record(
            userId: $user->id,
            action: 'login_inactive',
            description: 'Login Inactive',
            metadata: ['reason' => 'User account is inactive'],
            category: 'Authentication',
            isSuccess: false
        );

        return response()->json(['message' => 'Your account is not active.'], 403);
    }

    // Attempt authentication
    if (Auth::attempt($credentials)) {
        $user = Auth::user();

        // Check if email is verified
        if (!$user->hasVerifiedEmail()) {
            $otpResult = $this->sendOtp($user, $request, 'Login');

            LogAction::record(
                userId: $user->id,
                action: 'login_failed_unverified',
                description: 'Login Failed - Unverified',
                metadata: ['reason' => 'Email not verified, OTP sent'],
                category: 'Authentication',
                isSuccess: false
            );

            return response()->json([
                'message' => 'Email is not verified. ' . $otpResult['emailMessage'],
                'requires_verification' => true,
                'email' => $user->email,
                'emailSent' => $otpResult['emailSent']
            ], 403);
        }

       $user->last_login_at = now();
        $user->save();

        try {
            $token = JWTAuth::customClaims([
                'guard' => 'user',
                'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
            ])->fromUser($user);
        } catch (JWTException $e) {
            LogAction::record(
                userId: $user->id,
                action: 'login_token_failed',
                description: 'Login Token Failed',
                metadata: ['reason' => 'JWT token generation failed'],
                category: 'Authentication',
                isSuccess: false
            );

            return response()->json(['error' => 'Could not create token'], 500);
        }

        // Log successful login
        LogAction::record(
            userId: $user->id,
            action: 'login_success',
            description: 'Login Successful',
            category: 'Authentication',
            isSuccess: true
        );



        return AuthCookie::attachFresh(
            response()->json(new LoginRegisterUserResource($user, $token), 200),
            'user_token',
            $token,
            AuthCookie::userMinutes()
        );
    }

    // Log failed login
    LogAction::record(
        userId: $user->id,
        action: 'login_failed',
        description: 'Login Failed',
        metadata: ['reason' => 'Invalid credentials'],
        category: 'Authentication',
        isSuccess: false
    );

    return response()->json(['message' => 'Invalid credentials'], 401);
}



    /**
     * Get the authenticated user.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function me(Request $request)
    {
        $user = Auth::user();
        $user->load(['planSubscriptions' => function ($query) {
            $query->where('status', 'active')->latest('start_date')->limit(1)->with('plan');
        }]);
        
        $user->active_plan = $user->planSubscriptions->first();
        unset($user->planSubscriptions); // Clean up response
        $user->email_verified = $user->hasVerifiedEmail();

        return response()->json($user);
    }

    /**
     * Log out the authenticated user.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout(Request $request)
    {
        try {
            $token = JWTAuth::getToken();
            if ($token) {
                LogAction::record(
                    userId: Auth::id(),
                    action: 'logout',
                    description: 'User Logout',
                    metadata: [],
                    category: 'Authentication',
                    isSuccess: true
                );
                if (config('jwt.blacklist_enabled')) {
                    JWTAuth::invalidate($token);
                }
                try {
                    if (\Illuminate\Support\Facades\Schema::hasTable('token_blacklists')) {
                        \App\Models\TokenBlacklist::firstOrCreate(['token' => (string) $token]);
                    }
                } catch (\Throwable $e) {
                    // Ignore if token_blacklists table is unavailable
                }
            }
        } catch (JWTException $e) {
            // Already invalid/expired — still clear the cookie below.
            LogAction::record(
                userId: Auth::id() ?? null,
                action: 'logout_failed',
                description: 'Logout Failed',
                metadata: ['error' => $e->getMessage()],
                category: 'Authentication',
                isSuccess: false
            );
        }

        return AuthCookie::detachAll(response()->json([
            'success' => true,
            'message' => 'Logged out successfully.'
        ], 200), 'user_token');
    }


  /**
     * Change the password of the authenticated user.
     */
  public function changePassword(ChangePasswordRequest $request)
{

    $authUser = Auth::user();
    $user = User::find($authUser->id);

    // Check if the current password matches
    if (!Hash::check($request->current_password, $user->password)) {
        LogAction::record(
            userId: $user->id,
            action: 'password_change_failed',
            description: 'Password Change Failed (Wrong Current Password)',
            metadata: ['reason' => 'Current password mismatch'],
            category: 'Account',
            isSuccess: false
        );

        return response()->json(['message' => 'Current password is incorrect.'], 400);
    }

    // Update the password
    $user->password = Hash::make($request->new_password);
    $user->password_changed_at = now();
    $user->save();

    LogAction::record(
        userId: $user->id,
        action: 'password_changed',
        description: 'Password Changed Successfully',
        category: 'Account',
        isSuccess: true
    );

    // Older sessions end here; this browser gets a fresh one so the customer
    // is not signed out right after changing the password.
    $token = JWTAuth::customClaims([
        'guard' => 'user',
        'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
    ])->fromUser($user);

    return AuthCookie::attachFresh(
        response()->json(['message' => 'Password updated successfully.']),
        'user_token',
        $token,
        AuthCookie::userMinutes()
    );
}


    /**
     * Check if a JWT token is valid.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    /**
     * Exchange a still-refreshable token (cookie or Bearer) for a fresh one.
     */
    public function refresh(Request $request)
    {
        try {
            $token = $request->bearerToken() ?? $request->cookie('user_token');
            if (!$token) {
                return response()->json(['message' => 'Token not provided.'], 401);
            }
            // Refresh-flow decode returns the payload even past exp
            // (signature is still verified); getPayload() would throw on
            // exactly the expired tokens refresh exists for.
            $payload = JWTAuth::manager()->setRefreshFlow()
                ->decode(new \Tymon\JWTAuth\Token($token));
            $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();
            if ($payload->get('guard') !== 'user' || $payload->get('impersonation')
                || !$payload->get('tenant_db') || ($currentDb && $payload->get('tenant_db') !== $currentDb)) {
                // Wrong-guard (admin) token or impersonation session:
                // refuse WITHOUT blacklisting the real session.
                if ($payload->get('impersonation')) {
                    try {
                        JWTAuth::setToken($token)->invalidate();
                    } catch (JWTException $e) {
                        // already invalid — cookie detach below is enough
                    }
                }
                return AuthCookie::detachAll(
                    response()->json(['message' => 'Session expired. Please log in again.'], 401),
                    'user_token'
                );
            }
            $newToken = JWTAuth::setToken($token)->refresh();
            return AuthCookie::attachFresh(
                response()->json(['success' => true], 200),
                'user_token',
                $newToken,
                AuthCookie::userMinutes()
            );
        } catch (JWTException $e) {
            return AuthCookie::detachAll(
                response()->json(['message' => 'Session expired. Please log in again.'], 401),
                'user_token'
            );
        }
    }

    /**
     * Exchange a one-time impersonation code (from admin) for a short-lived HttpOnly user cookie.
     */
    public function impersonationExchange(Request $request)
    {
        if (!config('auth_cookie.impersonation_enabled', true)) {
            return response()->json(['message' => 'Impersonation is disabled.'], 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'min:32', 'max:128'],
        ]);

        // Atomic single-use read + delete.
        $entry = Cache::pull('impersonate:' . hash('sha256', $validated['code']));
        $currentDb = \App\Services\TenantDatabaseManager::currentDatabase();

        if (!is_array($entry) || empty($entry['user_id']) || ($entry['tenant_db'] ?? null) !== $currentDb) {
            return response()->json(['message' => 'Invalid or expired impersonation code.'], 401);
        }

        $user = User::find($entry['user_id']);
        if (!$user || !$user->is_active || $user->is_blocked) {
            return response()->json(['message' => 'Target user is unavailable.'], 403);
        }

        $minutes = max(5, min(120, (int) config('auth_cookie.impersonation_minutes', 60)));
        $token = auth('user')->setTTL($minutes)->claims([
            'guard' => 'user',
            'tenant_db' => $currentDb,
            'impersonated_by' => $entry['admin_id'] ?? null,
            'impersonation' => true,
        ])->login($user);

        LogAction::record(
            userId: $user->id,
            action: 'impersonation_exchanged',
            description: 'Impersonation code exchanged for short-lived session cookie',
            metadata: ['admin_id' => $entry['admin_id'] ?? null, 'ttl_minutes' => $minutes],
            category: 'Authentication',
            isSuccess: true
        );

        return AuthCookie::attachFresh(
            response()->json([
                'success' => true,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'email_verified' => $user->hasVerifiedEmail(),
                    'impersonated' => true,
                ],
            ], 200),
            'user_token',
            $token,
            $minutes
        );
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
            'user_token',
            $token,
            AuthCookie::userMinutes()
        );
    }

    public function checkToken(Request $request)
    {
        $token = $request->bearerToken() ?? $request->cookie('user_token');

        if (!$token) {
            return response()->json(['message' => 'Token not provided.'], 400);
        }

        try {
            // Authenticate the token and retrieve the authenticated user
            $user = JWTAuth::setToken($token)->authenticate();

            if (!$user) {
                return response()->json(['message' => 'Token is invalid or user not found.'], 401);
            }

            $payload = [
                'email' => $user->email,
                'name' => $user->name,
                'email_verified' => $user->hasVerifiedEmail(), // Checks verification status
            ];

            return response()->json(['message' => 'Token is valid.','user'=>$payload], 200);
        } catch (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e) {
            return response()->json(['message' => 'Token has expired.'], 401);
        } catch (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e) {
            return response()->json(['message' => 'Token is invalid.'], 401);
        } catch (\Tymon\JWTAuth\Exceptions\JWTException $e) {
            return response()->json(['message' => 'Token is missing or malformed.'], 401);
        }
    }

    /**
     * Helper function to generate and send OTP.
     *
     * @param User $user
     * @param Request $request
     * @param string $context
     * @return array
     */
    private function sendOtp(User $user, Request $request, $context = 'Registration')
    {
        $otp = random_int(100000, 999999);
        $user->otp = Hash::make($otp);
        $user->otp_expires_at = now()->addMinutes(5);
        $user->otp_purpose = 'email_verification';
        $user->save();

        $emailSent = true;
        
        $contextMessage = $context === 'Registration' ? 'Registration successful.' : 'Login attempt.';

        try {
            Mail::to($user->email)->send(new OtpNotification($otp));
            $emailMessage = $contextMessage . ' OTP has been sent to your email.';
        } catch (\Exception $e) {
            $emailSent = false;
            $emailMessage = $contextMessage . ' We could not send the OTP. Please try again later.';
            Log::error('User OTP email failed: ' . $e->getMessage());
            LogAction::record(
                userId: $user->id,
                action: 'otp_email_failed',
                description: 'OTP Email Failed',
                metadata: ['error' => $e->getMessage()],
                category: 'Email',
                isSuccess: false
            );
        }

        return [
            'emailSent' => $emailSent,
            'emailMessage' => $emailMessage
        ];
    }
}
