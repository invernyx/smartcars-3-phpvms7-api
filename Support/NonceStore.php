<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The nonces of the signed requests this site accepted, each kept while its request could still be
 * accepted, so the same request is refused a second time.
 */
class NonceStore
{
    public const TABLE = 'sc_signed_request_nonces';

    private const INTEGRITY_VIOLATION_SQLSTATE_CLASS = '23';

    /**
     * True only when the nonce was stored and had not been seen. A nonce that cannot be stored (the
     * migration has not run, the database is away) answers false like one seen before: a request is
     * never accepted without its nonce on record.
     */
    public static function record(string $nonce, int $keepUntil): bool
    {
        try {
            return DB::table(self::TABLE)->insert(['nonce' => $nonce, 'keep_until' => $keepUntil]) === true;
        } catch (\Throwable $e) {
            if (!self::isDuplicate($e)) {
                // The class only: a query exception's message carries the statement and its values.
                Log::error('smartCARS request nonce not stored: '.get_class($e));
            }

            return false;
        }
    }

    public static function deleteExpired(int $now): int
    {
        return DB::table(self::TABLE)->where('keep_until', '<', $now)->delete();
    }

    private static function isDuplicate(\Throwable $e): bool
    {
        return $e instanceof QueryException
            && str_starts_with((string) $e->getCode(), self::INTEGRITY_VIOLATION_SQLSTATE_CLASS);
    }
}
