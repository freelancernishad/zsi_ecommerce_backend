<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FrontendRevalidateService
{
    /**
     * Ask the storefront to drop a tagged cache entry (e.g. 'categories', 'settings').
     * Best-effort only: failures must never break the admin save that triggered it.
     */
    public function revalidate(string $tag): void
    {
        $secret = (string) config('services.revalidate.secret');
        $base = rtrim((string) (config('services.revalidate.frontend_url') ?: config('app.frontend_url')), '/');

        if ($secret === '' || $base === '') {
            Log::warning('Frontend revalidate skipped: REVALIDATE_SECRET or FRONTEND_URL is not configured.', [
                'tag' => $tag,
            ]);
            return;
        }

        try {
            $response = Http::timeout(3)
                ->withHeaders(['x-revalidate-secret' => $secret])
                ->post($base . '/api/revalidate?tag=' . urlencode($tag));

            if (!$response->successful()) {
                Log::warning('Frontend revalidate failed.', [
                    'tag' => $tag,
                    'status' => $response->status(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Frontend revalidate error: ' . $e->getMessage(), ['tag' => $tag]);
        }
    }
}
