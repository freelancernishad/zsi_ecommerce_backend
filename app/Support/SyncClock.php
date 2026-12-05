<?php

namespace App\Support;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncClock
{
    private static array $offsetCache = [];

    public static function resetCache(): void
    {
        self::$offsetCache = [];
    }

    public static function dbOffsetMinutes(?string $connection = null): int
    {
        $connName = $connection ?: config('database.default');
        $dbName = config("database.connections.{$connName}.database", '');
        $cacheKey = "{$connName}:{$dbName}";

        if (array_key_exists($cacheKey, self::$offsetCache)) {
            return self::$offsetCache[$cacheKey];
        }

        try {
            $row = DB::connection($connection)->selectOne(
                'SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW()) AS offset_minutes'
            );
            $offset = (int) round((float) ($row->offset_minutes ?? 0));
        } catch (Throwable) {
            $offset = 0;
        }

        self::$offsetCache[$cacheKey] = $offset;

        return $offset;
    }

    public static function dbTimezone(?string $connection = null): string
    {
        $minutes = self::dbOffsetMinutes($connection);
        $sign = $minutes < 0 ? '-' : '+';
        $abs = abs($minutes);
        $hours = intdiv($abs, 60);
        $mins = $abs % 60;

        return sprintf('%s%02d:%02d', $sign, $hours, $mins);
    }

    public static function nowForDb(?string $connection = null): string
    {
        return Carbon::now('UTC')
            ->setTimezone(self::dbTimezone($connection))
            ->format('Y-m-d H:i:s');
    }

    public static function cutoffForDb(int $hours, ?string $connection = null): string
    {
        return Carbon::now('UTC')
            ->subHours($hours)
            ->setTimezone(self::dbTimezone($connection))
            ->format('Y-m-d H:i:s');
    }

    public static function parseFromDb($rawValue, ?string $connection = null): ?Carbon
    {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        if ($rawValue instanceof DateTimeInterface) {
            return Carbon::instance($rawValue)->copy()->utc();
        }

        $str = trim((string) $rawValue);
        if ($str === '') {
            return null;
        }

        if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $str) === 1) {
            return Carbon::parse($str)->utc();
        }

        return Carbon::parse($str, self::dbTimezone($connection))->utc();
    }

    public static function isFresh($rawValue, int $cooldownHours, ?string $connection = null): bool
    {
        $utc = self::parseFromDb($rawValue, $connection);

        return $utc !== null && $utc->gt(Carbon::now('UTC')->subHours($cooldownHours));
    }

    public static function hoursSince($rawValue, ?string $connection = null): ?int
    {
        $utc = self::parseFromDb($rawValue, $connection);

        return $utc ? (int) $utc->diffInHours(Carbon::now('UTC'), false) : null;
    }

    public static function toIsoUtc($rawValue, ?string $connection = null): ?string
    {
        $utc = self::parseFromDb($rawValue, $connection);

        return $utc ? $utc->toIso8601String() : null;
    }

    public static function diffForHumansUtc($rawValue, ?string $connection = null): ?string
    {
        $utc = self::parseFromDb($rawValue, $connection);

        return $utc ? $utc->diffForHumans(Carbon::now('UTC')) : null;
    }
}
