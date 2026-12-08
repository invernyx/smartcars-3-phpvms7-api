<?php

namespace Modules\SmartCARS3phpVMS7Api\Support;

use Illuminate\Database\QueryException;

/**
 * What a log line may say of a failure: the class of the error and, for a database error, its
 * SQLSTATE. Never its message: a query exception's carries the statement and its values, an email
 * address, an API key or a hash among them.
 */
class FailureLog
{
    public static function sqlStateOf(\Throwable $e): ?string
    {
        return $e instanceof QueryException ? (string) $e->getCode() : null;
    }

    public static function describe(\Throwable $e): string
    {
        $sqlState = self::sqlStateOf($e);

        return get_class($e).($sqlState === null ? '' : ' '.$sqlState);
    }
}
