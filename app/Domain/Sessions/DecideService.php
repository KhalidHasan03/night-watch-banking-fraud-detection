<?php

namespace App\Domain\Sessions;

use App\Domain\Banking\AnalystVerdictService;
use App\Domain\Banking\DecisionPipeline;
use App\Domain\Rules\RuleCompilationException;
use App\Domain\Rules\RuleCompiler;
use App\Domain\Validation\EventValidationException;
use App\Domain\Validation\EventValidator;
use App\Support\CanonicalJson;
use App\Support\DeadlockRetrier;
use App\Support\DhakaClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class DecideService
{
    private const MONEY_IN = ['SALARY_CREDIT', 'REMITTANCE_IN'];
    private const MONEY_OUT = ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'];

    public function __construct(
        private readonly EventValidator $validator,
        private readonly SessionLifecycleService $lifecycle,
        private readonly RuleCompiler $compiler,
        private readonly DecisionPipeline $pipeline,
        private readonly AnalystVerdictService $verdicts,
    ) {
    }

    /**
     * @return array{http_status:int,body:array<string,mixed>}
     */
    public function handle(string $rawBody): array
    {
        $probe = $this->probeEnvelope($rawBody);
        $sessionExists = false;
        $accountExists = null;
        if (is_array($probe) && isset($probe['session_id']) && is_string($probe['session_id'])) {
            $sessionExists = DB::table('night_sessions')->where('session_id', $probe['session_id'])->exists();
            $accountExists = function (string $accountId) use ($probe): bool {
                return DB::table('session_accounts')
                    ->where('session_id', $probe['session_id'])
                    ->where('account_id', $accountId)
                    ->exists();
            };
        }

        $event = $this->validator->parseAndValidate($rawBody, $sessionExists, $accountExists);
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];
        $type = (string) $event['type'];

        if ($type === 'SESSION_START') {
            return $this->handleSessionStart($event);
        }

        $session = DB::table('night_sessions')->where('session_id', $sessionId)->first();
        if ($session === null) {
            throw new EventValidationException('UNKNOWN_SESSION');
        }

        $hash = CanonicalJson::sha256($event);
        $gapTimeoutMs = (int) $session->gap_timeout_ms;

        $existing = $this->findEvent($sessionId, $seq);
        if ($existing !== null) {
            $takenOver = $this->tryTakeOverLease($existing, $sessionId, $seq, $hash, (int) $session->next_expected_seq);
            if (! $takenOver) {
                return $this->handleExisting($existing, $hash, $gapTimeoutMs);
            }
        } else {
            if ($seq < (int) $session->next_expected_seq) {
                return ['http_status' => 409, 'body' => ['error' => 'STALE_SEQ']];
            }

            if (!$this->registerWaiting($event, $hash)) {
                $existing = $this->findEvent($sessionId, $seq);
                if ($existing === null) {
                    return ['http_status' => 409, 'body' => ['error' => 'STALE_SEQ']];
                }
                return $this->handleExisting($existing, $hash, $gapTimeoutMs);
            }
        }

        try {
            $this->waitForTurn($sessionId, $seq, $gapTimeoutMs);

            $session = DB::table('night_sessions')->where('session_id', $sessionId)->first();
            if ($session === null) {
                throw new EventValidationException('UNKNOWN_SESSION');
            }
            if ($seq < (int) $session->next_expected_seq) {
                $this->abandon($sessionId, $seq);
                return ['http_status' => 409, 'body' => ['error' => 'STALE_SEQ']];
            }

            return $this->dispatch($event, $hash);
        } catch (\Throwable $e) {
            $this->abandon($sessionId, $seq);
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function dispatch(array $event, string $hash): array
    {
        $type = (string) $event['type'];

        if ($type === 'RULES_UPDATE') {
            return $this->handleRulesUpdate($event, $hash);
        }
        if ($type === 'ANALYST_VERDICT') {
            return $this->executeVerdict($event, $hash);
        }
        if (in_array($type, self::MONEY_IN, true)) {
            return $this->executeMoneyIn($event, $hash);
        }
        if (in_array($type, self::MONEY_OUT, true)) {
            return $this->executeMoneyOut($event, $hash);
        }

        return $this->executeSimple($event, $hash, $type === 'SESSION_END');
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function handleSessionStart(array $event): array
    {
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];
        $hash = CanonicalJson::sha256($event);
        $gapTimeoutMs = (int) ($event['config']['gap_timeout_ms'] ?? 0);
        $existing = $this->findEvent($sessionId, $seq);
        if ($existing !== null) {
            return $this->handleExisting($existing, $hash, $gapTimeoutMs);
        }

        try {
            return $this->lifecycle->start($event, $hash, $this->compiler);
        } catch (QueryException) {
            $existing = $this->findEvent($sessionId, $seq);
            if ($existing !== null) {
                return $this->handleExisting($existing, $hash, $gapTimeoutMs);
            }
            throw new EventValidationException('UNKNOWN_SESSION');
        }
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function executeVerdict(array $event, string $hash): array
    {
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];

        return $this->executeInTurn($sessionId, $seq, $hash, function (object $locked) use ($event, $hash): array {
            $this->verdicts->apply(
                (string) $event['session_id'],
                (int) $event['seq'],
                (int) $event['ref_seq'],
                (string) $event['verdict'],
            );

            $body = $this->lifecycle->ack();
            $this->finalizeEvent($event, $hash, 'ACK', $body);
            $this->advance($locked, (int) $event['seq']);

            return ['http_status' => 200, 'body' => $body];
        });
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function executeMoneyIn(array $event, string $hash): array
    {
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];

        return $this->executeInTurn($sessionId, $seq, $hash, function (object $locked) use ($event, $hash): array {
            $body = $this->pipeline->processMoneyIn((string) $event['session_id'], $event);
            $this->finalizeEvent($event, $hash, (string) $body['decision'], $body);
            $this->advance($locked, (int) $event['seq']);

            return ['http_status' => 200, 'body' => $body];
        });
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function executeMoneyOut(array $event, string $hash): array
    {
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];

        return $this->executeInTurn($sessionId, $seq, $hash, function (object $locked) use ($event, $hash): array {
            $body = $this->pipeline->processMoneyOut((string) $event['session_id'], $event, $locked);
            $this->finalizeEvent($event, $hash, (string) $body['decision'], $body);
            $this->advance($locked, (int) $event['seq']);

            return ['http_status' => 200, 'body' => $body];
        });
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function executeSimple(array $event, string $hash, bool $endSession): array
    {
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];

        return $this->executeInTurn($sessionId, $seq, $hash, function (object $locked) use ($event, $hash, $endSession): array {
            $body = $this->lifecycle->ack();
            $this->finalizeEvent($event, $hash, 'ACK', $body);

            $updates = ['next_expected_seq' => max((int) $locked->next_expected_seq, (int) $event['seq'] + 1)];
            if ($endSession) {
                $updates['status'] = 'ENDED';
            }
            DB::table('night_sessions')
                ->where('session_id', (string) $event['session_id'])
                ->update($updates);

            return ['http_status' => 200, 'body' => $body];
        });
    }

    /**
     * @param callable(object):array{http_status:int,body:array<string,mixed>} $handler
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function executeInTurn(string $sessionId, int $seq, string $requestHash, callable $handler): array
    {
        return DeadlockRetrier::run(
            fn (): array => DB::transaction(function () use ($sessionId, $seq, $handler): array {
                $locked = DB::table('night_sessions')->where('session_id', $sessionId)->lockForUpdate()->first();
                if ($locked === null) {
                    throw new EventValidationException('UNKNOWN_SESSION');
                }
                if ($seq !== (int) $locked->next_expected_seq) {
                    $this->abandon($sessionId, $seq);
                    return ['http_status' => 409, 'body' => ['error' => 'STALE_SEQ']];
                }

                return $handler($locked);
            }),
            (int) config('nightwatch.deadlock_retries', 3),
        );
    }

    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function handleRulesUpdate(array $event, string $hash): array
    {
        $sessionId = (string) $event['session_id'];
        $seq = (int) $event['seq'];
        $ack = $this->lifecycle->ack();
        $compileError = null;
        $compiled = null;
        try {
            $compiled = $this->compiler->compileRuleset($event['rules']);
        } catch (RuleCompilationException $e) {
            $compileError = $e->getMessage();
        }

        return $this->executeInTurn($sessionId, $seq, $hash, function (object $locked) use ($event, $hash, $ack, $compileError, $compiled, $sessionId, $seq): array {
            if ($compileError !== null) {
                DB::table('rulesets')->insert([
                    'session_id' => $sessionId,
                    'seq' => $seq,
                    'version' => (string) ($event['rules']['version'] ?? ''),
                    'default_decision' => (string) ($event['rules']['default']['decision'] ?? 'APPROVE'),
                    'default_reason' => (string) ($event['rules']['default']['reason'] ?? 'NONE'),
                    'compiled_rules_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'required_facts_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'compilation_status' => 'FAILED',
                    'error_detail' => $compileError,
                ]);

                $body = ['error' => 'COMPILATION_FAILED'];
                $this->finalizeEvent($event, $hash, null, $body, 422, 'FAILED_COMPILATION');
                $this->advance($locked, $seq);

                return ['http_status' => 422, 'body' => $body];
            }

            $rulesetId = DB::table('rulesets')->insertGetId([
                'session_id' => $sessionId,
                'seq' => $seq,
                'version' => (string) ($event['rules']['version'] ?? ''),
                'default_decision' => $compiled['default_decision'],
                'default_reason' => $compiled['default_reason'],
                'compiled_rules_json' => json_encode($compiled['compiled_rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'required_facts_json' => json_encode(array_values($compiled['required_facts']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'compilation_status' => 'COMPILED',
                'error_detail' => null,
            ]);

            DB::table('night_sessions')->where('session_id', $sessionId)->update([
                'active_ruleset_id' => $rulesetId,
                'default_decision' => $compiled['default_decision'],
                'default_reason' => $compiled['default_reason'],
                'next_expected_seq' => max((int) $locked->next_expected_seq, $seq + 1),
            ]);

            $this->finalizeEvent($event, $hash, 'ACK', $ack);

            return ['http_status' => 200, 'body' => $ack];
        });
    }

    private function advance(object $locked, int $seq): void
    {
        DB::table('night_sessions')
            ->where('session_id', (string) $locked->session_id)
            ->update(['next_expected_seq' => max((int) $locked->next_expected_seq, $seq + 1)]);
    }

    /**
     * @param array<string,mixed> $event
     * @param array<string,mixed> $body
     */
    private function finalizeEvent(array $event, string $hash, ?string $decision, array $body, int $httpStatus = 200, string $status = 'COMPLETED'): void
    {
        $data = [
            'status' => $status,
            'http_status' => $httpStatus,
            'response_json' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'decision' => $decision,
            'lease_expires_at_ms' => null,
        ] + $this->extractedColumns($event);

        $affected = DB::table('session_events')
            ->where('session_id', (string) $event['session_id'])
            ->where('seq', (int) $event['seq'])
            ->where('status', 'WAITING')
            ->update($data);

        if ($affected === 0) {
            $exists = DB::table('session_events')
                ->where('session_id', (string) $event['session_id'])
                ->where('seq', (int) $event['seq'])
                ->exists();
            if (! $exists) {
                DB::table('session_events')->insertOrIgnore($this->baseEventRow($event, $hash) + $data);
            }
        }
    }

    private function findEvent(string $sessionId, int $seq): ?object
    {
        return DB::table('session_events')->where('session_id', $sessionId)->where('seq', $seq)->first();
    }

    /**
     * @return array{http_status:int,body:array<string,mixed>}
     */
    private function handleExisting(object $existing, string $hash, int $gapTimeoutMs): array
    {
        if ($existing->status === 'GIVEN_UP') {
            return ['http_status' => 409, 'body' => ['error' => 'STALE_SEQ']];
        }

        if ((string) $existing->payload_hash !== $hash) {
            return ['http_status' => 409, 'body' => ['error' => 'PAYLOAD_MISMATCH']];
        }

        if ($existing->status === 'WAITING') {
            $existing = $this->coalesce($existing, $gapTimeoutMs);
            if ($existing === null || $existing->status === 'GIVEN_UP') {
                return ['http_status' => 409, 'body' => ['error' => 'STALE_SEQ']];
            }
            if ((string) $existing->payload_hash !== $hash) {
                return ['http_status' => 409, 'body' => ['error' => 'PAYLOAD_MISMATCH']];
            }
        }

        $body = json_decode((string) $existing->response_json, true);

        return [
            'http_status' => $existing->http_status === null ? 200 : (int) $existing->http_status,
            'body' => is_array($body) ? $body : $this->lifecycle->ack(),
        ];
    }

    private function coalesce(object $waiting, int $gapTimeoutMs): ?object
    {
        $deadline = (((int) $waiting->first_seen_at_ms) + max(0, $gapTimeoutMs) + 5000) / 1000;
        $sessionId = (string) $waiting->session_id;
        $seq = (int) $waiting->seq;

        while (microtime(true) < $deadline) {
            usleep(30000);
            $fresh = $this->findEvent($sessionId, $seq);
            if ($fresh === null) {
                return null;
            }
            if ($fresh->status !== 'WAITING') {
                return $fresh;
            }
        }

        return null;
    }

    private function waitForTurn(string $sessionId, int $seq, int $gapTimeoutMs): void
    {
        $pollMin = max(1, (int) config('nightwatch.poll_min_us', 25000));
        $pollMax = max($pollMin, (int) config('nightwatch.poll_max_us', 40000));
        $gapTimeoutMs = max(0, $gapTimeoutMs);

        while (true) {
            $next = DB::table('night_sessions')->where('session_id', $sessionId)->value('next_expected_seq');
            if ($next === null) {
                throw new EventValidationException('UNKNOWN_SESSION');
            }
            $next = (int) $next;
            if ($next >= $seq) {
                return;
            }

            $head = DB::table('session_events')
                ->where('session_id', $sessionId)
                ->where('status', 'WAITING')
                ->orderBy('seq')
                ->first(['seq', 'first_seen_at_ms', 'lease_expires_at_ms']);
            if ($head === null) {
                return;
            }

            $headSeq = (int) $head->seq;
            $nowMs = $this->nowMs();
            $leaseExpired = $head->lease_expires_at_ms === null || (int) $head->lease_expires_at_ms < $nowMs;

            if ($headSeq === $next) {
                if ($leaseExpired) {
                    $this->giveUpHead($sessionId, $headSeq);
                    continue;
                }
                usleep(random_int($pollMin, $pollMax));
                continue;
            }

            $deadlineMs = (int) $head->first_seen_at_ms + $gapTimeoutMs;
            if ($nowMs >= $deadlineMs) {
                $this->giveUpMissing($sessionId, $headSeq);
                continue;
            }

            usleep(random_int($pollMin, $pollMax));
        }
    }

    /**
     * Attempt to take over a hung WAITING row left behind by a crashed worker.
     */
    private function tryTakeOverLease(object $existing, string $sessionId, int $seq, string $hash, int $nextExpected): bool
    {
        if ($existing->status !== 'WAITING' || $seq !== $nextExpected) {
            return false;
        }
        if ((string) $existing->payload_hash !== $hash) {
            return false;
        }

        $nowMs = $this->nowMs();
        if ($existing->lease_expires_at_ms !== null && (int) $existing->lease_expires_at_ms >= $nowMs) {
            return false;
        }

        return DB::table('session_events')
            ->where('session_id', $sessionId)
            ->where('seq', $seq)
            ->where('status', 'WAITING')
            ->where('payload_hash', $hash)
            ->where(function ($query) use ($nowMs): void {
                $query->whereNull('lease_expires_at_ms')
                    ->orWhere('lease_expires_at_ms', '<', $nowMs);
            })
            ->update(['lease_expires_at_ms' => $nowMs + $this->leaseTtlMs()]) === 1;
    }

    /**
     * Resolve a crashed head-of-line WAITING row and advance the cursor past it.
     */
    private function giveUpHead(string $sessionId, int $headSeq): void
    {
        $nowMs = $this->nowMs();

        DB::transaction(function () use ($sessionId, $headSeq, $nowMs): void {
            $locked = DB::table('night_sessions')->where('session_id', $sessionId)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            if ((int) $locked->next_expected_seq > $headSeq) {
                return;
            }

            $affected = DB::table('session_events')
                ->where('session_id', $sessionId)
                ->where('seq', $headSeq)
                ->where('status', 'WAITING')
                ->where(function ($query) use ($nowMs): void {
                    $query->whereNull('lease_expires_at_ms')
                        ->orWhere('lease_expires_at_ms', '<', $nowMs);
                })
                ->update(['status' => 'GIVEN_UP', 'lease_expires_at_ms' => null]);

            if ($affected !== 1) {
                return;
            }

            DB::table('night_sessions')
                ->where('session_id', $sessionId)
                ->where('next_expected_seq', '<', $headSeq + 1)
                ->update(['next_expected_seq' => $headSeq + 1]);
        });
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private function leaseTtlMs(): int
    {
        return max(1, (int) config('nightwatch.lease_ttl_ms', 15000));
    }

    private function giveUpMissing(string $sessionId, int $upToSeq): void
    {
        DB::transaction(function () use ($sessionId, $upToSeq): void {
            $locked = DB::table('night_sessions')->where('session_id', $sessionId)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $next = (int) $locked->next_expected_seq;
            if ($next >= $upToSeq) {
                return;
            }

            for ($missing = $next; $missing < $upToSeq; $missing++) {
                DB::table('session_events')->insertOrIgnore([
                    'session_id' => $sessionId,
                    'seq' => $missing,
                    'event_type' => 'MISSING',
                    'ts_epoch' => null,
                    'ts_iso' => null,
                    'dhaka_date' => null,
                    'dhaka_hour_bucket' => null,
                    'payload_hash' => '',
                    'status' => 'GIVEN_UP',
                    'first_seen_at_ms' => (int) floor(microtime(true) * 1000),
                    'lease_expires_at_ms' => null,
                    'http_status' => null,
                    'response_json' => null,
                    'decision' => null,
                    'raw_payload_json' => null,
                ]);
            }

            DB::table('night_sessions')
                ->where('session_id', $sessionId)
                ->where('next_expected_seq', '<', $upToSeq)
                ->update(['next_expected_seq' => $upToSeq]);
        });
    }

    private function abandon(string $sessionId, int $seq): void
    {
        try {
            DB::table('session_events')
                ->where('session_id', $sessionId)
                ->where('seq', $seq)
                ->where('status', 'WAITING')
                ->delete();
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<string,mixed> $event
     */
    private function registerWaiting(array $event, string $hash): bool
    {
        return DB::table('session_events')->insertOrIgnore([
            'session_id' => (string) $event['session_id'],
            'seq' => (int) $event['seq'],
            'event_type' => (string) $event['type'],
            'ts_epoch' => DhakaClock::toEpochSeconds((string) $event['ts']),
            'ts_iso' => (string) $event['ts'],
            'dhaka_date' => DhakaClock::dateString((string) $event['ts']),
            'dhaka_hour_bucket' => DhakaClock::hourBucket((string) $event['ts']),
            'payload_hash' => $hash,
            'status' => 'WAITING',
            'first_seen_at_ms' => $this->nowMs(),
            'lease_expires_at_ms' => $this->nowMs() + $this->leaseTtlMs(),
            'http_status' => null,
            'response_json' => null,
            'decision' => null,
            'raw_payload_json' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]) === 1;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function probeEnvelope(string $rawBody): ?array
    {
        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    /**
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    private function baseEventRow(array $event, string $hash): array
    {
        return [
            'session_id' => $event['session_id'],
            'seq' => $event['seq'],
            'event_type' => $event['type'],
            'ts_epoch' => DhakaClock::toEpochSeconds($event['ts']),
            'ts_iso' => $event['ts'],
            'dhaka_date' => DhakaClock::dateString($event['ts']),
            'dhaka_hour_bucket' => DhakaClock::hourBucket($event['ts']),
            'payload_hash' => $hash,
            'first_seen_at_ms' => (int) floor(microtime(true) * 1000),
            'lease_expires_at_ms' => null,
            'raw_payload_json' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ] + $this->extractedColumns($event);
    }

    /**
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    private function extractedColumns(array $event): array
    {
        $type = $event['type'] ?? null;

        $counterpartyFirstSeenNull = null;
        if ($type === 'TRANSFER') {
            $counterpartyFirstSeenNull = (($event['counterparty']['first_seen'] ?? null) === null) ? 1 : 0;
        }

        $loginSuccess = null;
        if ($type === 'LOGIN' && isset($event['success']) && is_bool($event['success'])) {
            $loginSuccess = $event['success'] ? 1 : 0;
        }

        return [
            'customer_id' => $event['customer']['id'] ?? null,
            'account_id' => $event['account_id'] ?? null,
            'amount' => is_int($event['amount'] ?? null) ? $event['amount'] : null,
            'rail' => $event['rail'] ?? null,
            'device_id' => $event['device_id'] ?? null,
            'card_id' => $event['card_id'] ?? null,
            'agent_id' => $event['agent_id'] ?? null,
            'counterparty_account_id' => $event['counterparty']['account_id'] ?? null,
            'counterparty_first_seen_null' => $counterpartyFirstSeenNull,
            'login_success' => $loginSuccess,
            'memo' => $event['memo'] ?? null,
            'reset_method' => $event['method'] ?? null,
            'new_device_id' => $event['new_device_id'] ?? null,
            'beneficiary_account_id' => $event['beneficiary']['account_id'] ?? null,
        ];
    }
}
