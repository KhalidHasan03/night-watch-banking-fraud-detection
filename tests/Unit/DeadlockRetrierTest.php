<?php

namespace Tests\Unit;

use App\Support\DeadlockRetrier;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;

class DeadlockRetrierTest extends TestCase
{
    public function test_retries_deadlock_then_succeeds(): void
    {
        $attempts = 0;

        $result = DeadlockRetrier::run(function () use (&$attempts): string {
            $attempts++;
            if ($attempts < 3) {
                throw $this->queryException(['40001', 1213, 'Deadlock found']);
            }

            return 'ok';
        }, 3);

        $this->assertSame('ok', $result);
        $this->assertSame(3, $attempts);
    }

    public function test_gives_up_after_configured_attempts(): void
    {
        $attempts = 0;

        try {
            DeadlockRetrier::run(function () use (&$attempts): void {
                $attempts++;
                throw $this->queryException(['40001', 1213, 'Deadlock found']);
            }, 2);
            $this->fail('Expected QueryException');
        } catch (QueryException) {
            $this->assertSame(2, $attempts);
        }
    }

    public function test_does_not_retry_non_lock_error(): void
    {
        $attempts = 0;

        try {
            DeadlockRetrier::run(function () use (&$attempts): void {
                $attempts++;
                throw $this->queryException(['23000', 1062, 'Duplicate entry']);
            }, 3);
            $this->fail('Expected QueryException');
        } catch (QueryException) {
            $this->assertSame(1, $attempts);
        }
    }

    /**
     * @param array{0:string,1:int,2:string} $errorInfo
     */
    private function queryException(array $errorInfo): QueryException
    {
        $previous = new \PDOException('driver error');
        $previous->errorInfo = $errorInfo;

        return new QueryException('mysql', 'select 1', [], $previous);
    }
}
