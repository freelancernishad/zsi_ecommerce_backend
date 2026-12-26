<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',  // This loads routes with custom prefix defined in `api.php`
        commands: __DIR__ . '/../routes/console.php',
        health: '/up'
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(\App\Http\Middleware\SwitchTenantDatabase::class);
        // HttpOnly cookie (user_token/admin_token) -> Bearer header.
        $middleware->append(\App\Http\Middleware\AttachJwtFromCookie::class);
        // CSRF guard for cookie-authenticated mutating requests (Origin check).
        $middleware->append(\App\Http\Middleware\VerifyCookieAuthOrigin::class);
        $middleware->append(\App\Http\Middleware\ApiResponse::class);
        $middleware->append(\App\Http\Middleware\CachePublicApiResponse::class);
        $middleware->append(\App\Http\Middleware\CompressionMiddleware::class);
        $middleware->validateCsrfTokens(except: [
            'api/stripe/webhook',
            'api/payment/stripe/webhook',
            '/api/stripe/webhook',
            '/api/payment/stripe/webhook', // Exclude Stripe webhook variations
        ]);
        $middleware->encryptCookies(except: [
            'admin_token',
            'user_token',
        ]);
        // Behind Cloudflare the socket address is Cloudflare's, so without this
        // all shoppers share one rate limit. Only the client IP header is
        // trusted, and only from Cloudflare (https://www.cloudflare.com/ips/)
        // or a proxy on this server.
        $middleware->trustProxies(at: [
            '127.0.0.1', '::1',
            '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '104.16.0.0/13',
            '104.24.0.0/14', '108.162.192.0/18', '131.0.72.0/22', '141.101.64.0/18',
            '162.158.0.0/15', '172.64.0.0/13', '173.245.48.0/20', '188.114.96.0/20',
            '190.93.240.0/20', '197.234.240.0/22', '198.41.128.0/17',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
            '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ], headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR);
        // The login comes before the record is looked up: a visitor cannot learn which ids exist.
        foreach ([\App\Http\Middleware\AuthenticateAdmin::class, \App\Http\Middleware\AuthenticateUser::class] as $login) {
            $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, $login);
        }

        $middleware->alias([
            'throttle' => \App\Http\Middleware\ThrottleRequestsPerRoute::class,
            'admin.role' => \App\Http\Middleware\RequireAdminRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'errors' => $e->errors(),
                    'message' => $e->getMessage(),
                ], 422);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'The requested resource was not found.',
                ], 404);
            }
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Unauthenticated.',
                ], 401);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'The ' . $request->getMethod() . ' method is not supported for this route. Supported methods: ' . (method_exists($e, 'getAllowedMethods') ? implode(', ', $e->getAllowedMethods()) : 'N/A') . '.',
                ], 405);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'Request failed.',
                ], $e->getStatusCode(), $e->getHeaders());
            }
        });

        $exceptions->render(function (\Throwable $e, $request) {
            if ($request->is('api/*')) {
                if ($e instanceof \Illuminate\Database\QueryException) {
                    // Never leak SQL / DB paths to API clients, even with debug on.
                    \Illuminate\Support\Facades\Log::error('Database error: ' . $e->getMessage());
                    return response()->json(['message' => 'Server Error'], 500);
                }
                return response()->json([
                    'message' => config('app.debug') ? ($e->getMessage() ?: 'Server Error') : 'Server Error',
                ], 500);
            }
        });

        $exceptions->shouldRenderJsonWhen(function ($request, $e) {
            if ($request->is('api/*')) {
                return true;
            }

            return $request->expectsJson();
        });
    });

return $app->create();
