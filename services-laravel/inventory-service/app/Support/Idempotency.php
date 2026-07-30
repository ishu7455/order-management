<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Runs a closure at most once per idempotency key, ever - even across
 * retries, timeouts, or concurrent requests from multiple coordinator
 * instances. If the key was already processed, the previously stored
 * result is returned instead of re-running the closure.
 *
 * Mirrors services/*-service/src/idempotency.js: MySQL's UNIQUE key on
 * idem_key is the source of truth; a static in-process cache only ever
 * speeds up repeat lookups within a single PHP process and is safe to lose.
 */
class Idempotency
{
    private static array $cache = [];
    private const MAX_CACHE_SIZE = 50000;

    public static function withIdempotency(string $idemKey, string $orderId, string $action, \Closure $work): array
    {
        if (array_key_exists($idemKey, self::$cache)) {
            return ['result' => self::$cache[$idemKey], 'replayed' => true];
        }

        $row = DB::table('idempotency_keys')->where('idem_key', $idemKey)->first();
        if ($row) {
            $result = json_decode($row->result, true);
            self::cacheSet($idemKey, $result);
            return ['result' => $result, 'replayed' => true];
        }

        $result = $work();

        try {
            DB::table('idempotency_keys')->insert([
                'idem_key' => $idemKey,
                'order_id' => $orderId,
                'action' => $action,
                'result' => json_encode($result),
                'created_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ((int) $e->errorInfo[1] === 1062) {
                // Another concurrent request won the race and already inserted -
                // defer to its result so the action is still only applied once.
                $winner = DB::table('idempotency_keys')->where('idem_key', $idemKey)->first();
                $winnerResult = json_decode($winner->result, true);
                self::cacheSet($idemKey, $winnerResult);
                return ['result' => $winnerResult, 'replayed' => true];
            }
            throw $e;
        }

        self::cacheSet($idemKey, $result);
        return ['result' => $result, 'replayed' => false];
    }

    private static function cacheSet(string $key, $value): void
    {
        if (count(self::$cache) >= self::MAX_CACHE_SIZE) {
            array_shift(self::$cache);
        }
        self::$cache[$key] = $value;
    }
}
