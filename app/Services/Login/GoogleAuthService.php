<?php

namespace App\Services\Login;

use App\Support\AuthCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use App\Models\User;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;
use Illuminate\Support\Facades\Validator;

class GoogleAuthService
{
    public function login(Request $request)
    {
        try {
            $googleAuthEnabled = \App\Models\SiteSetting::getValue('google_auth_enabled') ?? \App\Models\SystemSetting::getValue('google_auth_enabled', '1');
            if (strval($googleAuthEnabled) === '0' || strval($googleAuthEnabled) === 'false') {
                return response()->json([
                    'error' => 'Google authentication is currently disabled by administrator.',
                ], 403);
            }

            $accessToken = $request->access_token;
            $code = $request->code;

            // If we have a code (from redirect flow), exchange it for an access token
            if ($code) {
                $clientId = \App\Models\SiteSetting::getValue('google_client_id') ?? \App\Models\SystemSetting::getValue('google_client_id');
                $clientSecret = \App\Models\SiteSetting::getValue('google_client_secret') ?? \App\Models\SystemSetting::getValue('google_client_secret');
                
                // Use the redirect_uri from request, or fallback to frontend origin
                $redirectUri = $request->redirect_uri;
                
                if (!$redirectUri) {
                    $frontendUrl = config('app.frontend_url') ?: 'http://localhost:3001';
                    $path = $request->header('referer') ? parse_url($request->header('referer'), PHP_URL_PATH) : '/register';
                    $redirectUri = rtrim($frontendUrl, '/') . $path;
                }

                // Google's token endpoint requires form encoding; short timeouts
                // so a hung upstream cannot hang the login request (M20).
                $tokenResponse = Http::asForm()
                    ->connectTimeout(3)
                    ->timeout(5)
                    ->post('https://oauth2.googleapis.com/token', [
                        'code' => $code,
                        'client_id' => $clientId,
                        'client_secret' => $clientSecret,
                        'redirect_uri' => $redirectUri,
                        'grant_type' => 'authorization_code',
                    ]);

                $accessToken = $tokenResponse->json('access_token');
                if ($tokenResponse->failed() || !$accessToken) {
                    return response()->json([
                        'error' => 'Invalid Google credentials.',
                    ], 401);
                }
            }

            if (!$accessToken) {
                return response()->json([
                    'error' => 'Invalid Google credentials.',
                ], 401);
            }

            // Fetch user data from Google API (token in header, not query string)
            $response = Http::withToken($accessToken)
                ->connectTimeout(3)
                ->timeout(5)
                ->get('https://www.googleapis.com/oauth2/v3/userinfo');

            if ($response->failed() || !isset($response['email'])) {
                return response()->json([
                    'error' => 'Invalid Google credentials.',
                ], 401);
            }

            $userData = $response->json();
            $user = User::where('email', $userData['email'])->first();

            if (!$user) {
                // Register the user if they don't exist
                $user = User::create([
                    'name' => $userData['name'] ?? explode('@', $userData['email'])[0],
                    'email' => $userData['email'],
                    'password' => Hash::make(Str::random(16)), // Random password
                    'email_verified_at' => now(),
                ]);
            } else {
                $user->update(['email_verified_at'=> now()]);
            }

            // Authenticate the user
            Auth::login($user);

            // Payload for JWT (can be used for additional claims if needed)
            $userPayload = [
                'id' => $user->id,
                'email' => $user->email,
                'name' => $user->name,
                'category' => $user->category ?? 'default',
                'email_verified' => $user->hasVerifiedEmail(),
            ];

            try {
                $token = JWTAuth::customClaims([
                    'guard' => 'user',
                    'tenant_db' => \App\Services\TenantDatabaseManager::currentDatabase(),
                ])->fromUser($user);
            } catch (JWTException $e) {
                return response()->json([
                    'error' => 'Could not create JWT token',
                ], 500);
            }

            return AuthCookie::attachFresh(response()->json([
                'success' => true,
                'user' => $userPayload,
            ], 200), 'user_token', $token, AuthCookie::userMinutes());

        } catch (\Throwable $e) {
            // Log server-side only; never leak transport/DB details to the client.
            \Illuminate\Support\Facades\Log::error('Google authentication failed: ' . $e->getMessage());
            return response()->json([
                'error' => 'Invalid Google credentials.',
            ], 401);
        }
    }
}
