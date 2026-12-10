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
