<?php

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits for the 6-digit codes, counted per account and not per visitor address.
 * A new code does not give new guesses: the hourly count stays until a code was right.
 */
class OtpLimiter
{
    public const CODES_PER_HOUR = 5;
    public const GUESSES_PER_CODE = 5;
    public const GUESSES_PER_HOUR = 10;

    /** Count one code to be sent. False: this account got enough codes for now, send nothing. */
    public static function mayIssue(string $kind, ?string $email): bool
    {
        $key = self::key($kind, $email);
        if (RateLimiter::hit("$key:codes", 3600) > self::CODES_PER_HOUR) {
            return false;
        }
        RateLimiter::clear("$key:code");

        return true;
    }

    /** Count one guess, before the code is compared (so many requests at once do not get extra guesses). */
    public static function mayGuess(string $kind, ?string $email): bool
    {
        return RateLimiter::hit(self::key($kind, $email) . ':hour', 3600) <= self::GUESSES_PER_HOUR;
    }

    /** Count a wrong guess. True: this code had its last guess and must be thrown away. */
    public static function wrong(string $kind, ?string $email): bool
    {
        return RateLimiter::hit(self::key($kind, $email) . ':code', 900) >= self::GUESSES_PER_CODE;
    }

    public static function right(string $kind, ?string $email): void
    {
        $key = self::key($kind, $email);
        foreach (['hour', 'code', 'codes'] as $part) {
            RateLimiter::clear("$key:$part");
        }
    }

    private static function key(string $kind, ?string $email): string
    {
        // The same address can be a customer of two stores.
        return "otp:$kind:" . sha1(\App\Services\TenantDatabaseManager::currentDatabase() . '|' . strtolower(trim((string) $email)));
    }
}
