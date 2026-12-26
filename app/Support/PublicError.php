<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Error text for customers: the details go to the log only, both carry the same reference number. */
class PublicError
{
    public static function text(\Throwable $e, string $message): string
    {
        // Stripe writes these for the card owner ("Your card was declined.").
        if ($e instanceof \Stripe\Exception\CardException) {
            return $e->getMessage();
        }

        $reference = strtoupper(Str::random(8));
        Log::error("{$message} [{$reference}] {$e->getMessage()}", ['exception' => $e]);

        return "{$message} (Reference: {$reference})";
    }
}
