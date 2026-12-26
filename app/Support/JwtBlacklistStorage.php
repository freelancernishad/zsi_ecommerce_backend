<?php

namespace App\Support;

use App\Services\TenantDatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tymon\JWTAuth\Contracts\Providers\Storage;

/**
 * Keeps ended logins in the store's own database, so emptying the cache does not
 * bring them back. Until the table is migrated the store's cache is used instead.
 */
class JwtBlacklistStorage implements Storage
{
    private const TABLE = 'token_blacklists';

    public function add($key, $value, $minutes)
    {
        $expiresAt = now()->addMinutes((int) $minutes);

        $this->run(function () use ($key, $value, $expiresAt) {
            DB::table(self::TABLE)->upsert(
                [['jti' => $key, 'value' => json_encode($value), 'expires_at' => $expiresAt, 'created_at' => now()]],
                ['jti'],
                ['value', 'expires_at']
            );
            DB::table(self::TABLE)->where('expires_at', '<', now())->delete();
        }, fn () => Cache::put($this->cacheKey($key), $value, $expiresAt));
    }

    public function forever($key, $value)
    {
        // No login can be used or renewed longer than this, so the entry may go afterwards.
        $this->add($key, $value, max((int) config('jwt.ttl'), (int) config('jwt.refresh_ttl'), 43200) + 60);
    }

    public function get($key)
    {
        return $this->run(function () use ($key) {
            $value = DB::table(self::TABLE)->where('jti', $key)->where('expires_at', '>=', now())->value('value');

            return $value === null ? null : json_decode($value, true);
        }, fn () => Cache::get($this->cacheKey($key)));
    }

    public function destroy($key)
    {
        return (bool) $this->run(
            fn () => DB::table(self::TABLE)->where('jti', $key)->delete(),
            fn () => Cache::forget($this->cacheKey($key))
        );
    }

    public function flush()
    {
        $this->run(fn () => DB::table(self::TABLE)->delete(), fn () => null);
    }

    private function run(\Closure $table, \Closure $cache): mixed
    {
        try {
            return $table();
        } catch (QueryException $e) {
            if (Schema::hasTable(self::TABLE)) {
                throw $e;
            }

            return $cache();
        }
    }

    private function cacheKey($key): string
    {
        return 'jwt_blacklist:' . TenantDatabaseManager::currentDatabase() . ':' . $key;
    }
}
