<?php

namespace App\Services\Login;

use App\Models\User;
use Illuminate\Support\Str;
use App\Support\AuthCookie;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Tymon\JWTAuth\Exceptions\JWTException;

class AppleAuthService
{
    public function login(Request $request)
    {
        try {
            $appleAuthEnabled = \App\Models\SiteSetting::getValue('apple_auth_enabled') ?? \App\Models\SystemSetting::getValue('apple_auth_enabled', '1');
            if (strval($appleAuthEnabled) === '0' || strval($appleAuthEnabled) === 'false') {
                return response()->json([
                    'error' => 'Apple authentication is currently disabled by administrator.',
                ], 403);
            }

            $identityToken = $request->identity_token;
            $name = $request->name;

            // Decode the Apple Identity Token
            $appleUserInfo = $this->decodeAppleIdentityToken($identityToken);

            if (!$appleUserInfo || !isset($appleUserInfo['email'])) {
                return response()->json([
                    'error' => 'Invalid or expired Apple identity token.',
                ], 400);
            }

            // Check if the user already exists
            $user = User::where('email', $appleUserInfo['email'])->first();

            if (!$user) {
                $user = User::create([
                    'name' => $name ?? explode('@', $appleUserInfo['email'])[0],
                    'email' => $appleUserInfo['email'],
                    'password' => Hash::make(Str::random(16)),
                    'email_verified_at' => now(),
                    'profile_completion' => 10,
                ]);
            } else {
                $user->update(['email_verified_at' => now()]);
            }

            // Authenticate the user
            Auth::login($user);

            // Generate JWT
            try {
                $token = JWTAuth::customClaims([
                    'guard' => 'user',
                    'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
                ])->fromUser($user);
            } catch (JWTException $e) {
                return response()->json([
                    'error' => 'Could not generate JWT token for Apple login.',
                ], 500);
            }

            return AuthCookie::attachFresh(response()->json([
                'success' => true,
                'user' => $user,
                'profile_completion' => $user->profile_completion,
                'message' => 'Login successful via Apple',
            ], 200), 'user_token', $token, AuthCookie::userMinutes());

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Apple Login failed due to an internal error.',
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Verify Apple Identity Token signature (RS256) and claims via Apple JWKS (#38).
     */
    private function decodeAppleIdentityToken($identityToken)
    {
        if (!is_string($identityToken) || $identityToken === '') {
            return null;
        }
        try {
            if (!class_exists(\Firebase\JWT\JWT::class) || !class_exists(\Firebase\JWT\JWK::class)) {
                return null;
            }
            $jwks = \Illuminate\Support\Facades\Cache::remember('apple_jwks', now()->addHours(12), function () {
                return \Illuminate\Support\Facades\Http::timeout(10)->get('https://appleid.apple.com/auth/keys')->json();
            });
            if (!is_array($jwks) || empty($jwks['keys'])) {
                return null;
            }
            $claims = (array) \Firebase\JWT\JWT::decode($identityToken, \Firebase\JWT\JWK::parseKeySet($jwks));
            if (($claims['iss'] ?? '') !== 'https://appleid.apple.com') {
                return null;
            }
            // Fail-closed aud verification (#38)
            // Env wins; fall back to the admin-panel Services ID the frontend used.
            $expectedAud = config('services.apple.client_id')
                ?: \App\Models\SiteSetting::getValue('apple_client_id')
                ?: \App\Models\SystemSetting::getValue('apple_client_id');
            $expectedAud = is_string($expectedAud) ? trim($expectedAud) : $expectedAud;
            if (!$expectedAud || ($claims['aud'] ?? '') !== $expectedAud) {
                return null;
            }
            if (empty($claims['email'])) {
                return null;
            }
            $verified = $claims['email_verified'] ?? false;
            if (!($verified === true || $verified === 'true')) {
                return null;
            }
            return $claims;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
