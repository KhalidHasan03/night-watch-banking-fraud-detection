<?php

namespace App\Support;

use Illuminate\Database\QueryException;

final class DeadlockRetrier
{
    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public static function run(callable $operation, int $attempts = 3): mixed
    {
        $attempts = max(1, $attempts);
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                return $operation();
            } catch (QueryException $e) {
                if ($attempt >= $attempts || ! self::isRetryable($e)) {
                    throw $e;
                }
                usleep(random_int(5000, 20000) * $attempt);
            }
        }
    }

    public static function isRetryable(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '40001' || in_array($driverCode, [1213, 1205], true);
    }
}
