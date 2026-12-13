<?php

namespace App\Console\Commands;

use App\Support\HttpBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class StressCommand extends Command
{
    protected $signature = 'stress:run
        {scenario : rush|multi-night|ooo|dropped-late|coalesce|mismatch|lease-recovery}
        {--base-url=http://127.0.0.1:8000 : Base URL of the running service}
        {--peer-urls= : Comma-separated extra base URLs to spread concurrent waves across separate workers (local multi-process validation)}
        {--sessions=5 : Number of concurrent sessions (multi-night)}
        {--count=30 : Requests per session (rush / multi-night)}
        {--reset : Delete all existing sessions before running}';

    protected $description = 'Run concurrency, out-of-order, idempotency and recovery stress scenarios against a running service.';

    private const LATENCY_BUDGET_MS = 8000;

    private HttpBatch $http;

    /** @var list<string> */
    private array $peers = [];

    private int $failures = 0;

    public function handle(): int
    {
        $this->http = new HttpBatch();
        $scenario = (string) $this->argument('scenario');
        $baseUrl = rtrim((string) $this->option('base-url'), '/');
        $this->peers = $this->resolvePeers($baseUrl);

        if ($this->option('reset')) {
            DB::table('night_sessions')->delete();
            $this->line('Reset: all sessions deleted.');
        }

        $this->info("Running scenario '{$scenario}' against {$baseUrl}");

        $ok = match ($scenario) {
            'rush' => $this->rush($baseUrl),
            'multi-night' => $this->multiNight($baseUrl),
            'ooo' => $this->ooo($baseUrl),
            'dropped-late' => $this->droppedLate($baseUrl),
            'coalesce' => $this->coalesce($baseUrl),
            'mismatch' => $this->mismatch($baseUrl),
            'lease-recovery' => $this->leaseRecovery($baseUrl),
            default => $this->unknown($scenario),
        };

        if ($ok && $this->failures === 0) {
            $this->info("Scenario '{$scenario}' PASSED.");

            return self::SUCCESS;
        }

        $this->error("Scenario '{$scenario}' FAILED ({$this->failures} failed check(s)).");

        return self::FAILURE;
    }

    private function rush(string $baseUrl): bool
    {
        $sid = $this->sessionId('RUSH');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 100000)), 200, 'SESSION_START');

        $count = max(1, (int) $this->option('count'));
        $requests = [];
        for ($i = 0; $i < $count; $i++) {
            $requests[] = ['body' => $this->transfer($sid, 2 + $i, 10000)];
        }

        $results = $this->http->send($baseUrl, $requests);
        $expectedApprove = min($count, 10);

        $approve = 0;
        $insufficient = 0;
        $other = 0;
        foreach ($results as $result) {
            $this->checkLatency($result);
            $decision = $result['body']['decision'] ?? null;
            $reasons = $result['body']['reason_codes'] ?? [];
            if ($result['error'] !== '') {
                $other++;
            } elseif ($decision === 'APPROVE') {
                $approve++;
            } elseif (in_array('INSUFFICIENT_FUNDS', $reasons, true)) {
                $insufficient++;
            } else {
                $other++;
            }
        }

        $this->check($approve === $expectedApprove, "approved exactly {$expectedApprove} (got {$approve})");
        $this->check($insufficient === $count - $expectedApprove, 'declined for insufficient funds: '.($count - $expectedApprove)." (got {$insufficient})");
        $this->check($other === 0, "no error/other responses (got {$other})");

        $available = (int) DB::table('session_accounts')->where('session_id', $sid)->where('account_id', 'A-113')->value('available_balance');
        $reserved = (int) DB::table('session_accounts')->where('session_id', $sid)->where('account_id', 'A-113')->value('reserved_balance');
        $this->check($available >= 0, "available balance is non-negative ({$available})");
        $this->check($reserved === 0, "no leftover reservations ({$reserved})");
        $this->check($available === 100000 - $approve * 10000, 'balance reconciles with approved debits');

        return $this->failures === 0;
    }

    private function multiNight(string $baseUrl): bool
    {
        $sessions = max(1, (int) $this->option('sessions'));
        $count = max(1, (int) $this->option('count'));

        $sessionIds = [];
        for ($s = 0; $s < $sessions; $s++) {
            $sid = $this->sessionId('NIGHT');
            $sessionIds[] = $sid;
            $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 100000)), 200, "SESSION_START {$sid}");
        }

        $expectedApprove = min($count, 10);
        for ($i = 0; $i < $count; $i++) {
            $requests = [];
            foreach ($sessionIds as $sid) {
                $requests[] = ['body' => $this->transfer($sid, 2 + $i, 10000)];
            }

            $results = $this->http->send($baseUrl, $requests);
            foreach ($results as $result) {
                $this->checkLatency($result);
                $status = (int) ($result['status'] ?? 0);
                $suffix = ($result['error'] ?? '') !== '' ? ' ('.$result['error'].')' : '';
                $this->check($status === 200, 'seq '.(2 + $i)." delivery: expected 200, got {$status}{$suffix}");
            }
        }

        foreach ($sessionIds as $sid) {
            $approve = (int) DB::table('session_events')
                ->where('session_id', $sid)
                ->where('status', 'COMPLETED')
                ->where('decision', 'APPROVE')
                ->count();
            $available = (int) DB::table('session_accounts')->where('session_id', $sid)->where('account_id', 'A-113')->value('available_balance');
            $this->check($approve === $expectedApprove, "{$sid}: approved {$expectedApprove} transfers (got {$approve})");
            $this->check($available >= 0, "{$sid}: non-negative balance ({$available})");
        }

        return $this->failures === 0;
    }

    private function ooo(string $baseUrl): bool
    {
        $sid = $this->sessionId('OOO');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 80000)), 200, 'SESSION_START');
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 2, false)), 200, 'seq 2 in order');

        $wave = [$this->login($sid, 4, false), $this->login($sid, 3, false)];
        $results = $this->sendWave($wave);
        foreach ($results as $result) {
            $this->checkStatus($result, 200, 'wave [4,3] delivery');
        }
        $this->check($this->eventStatus($sid, 3) === 'COMPLETED', 'wave [4,3]: seq 3 completed');
        $this->check($this->eventStatus($sid, 4) === 'COMPLETED', 'wave [4,3]: seq 4 completed');
        $this->check($this->nextSeq($sid) === 5, 'wave [4,3]: cursor advanced to 5');

        $sid2 = $this->sessionId('OOO');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid2, 80000)), 200, 'SESSION_START (wave 2)');
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid2, 2, false)), 200, 'seq 2 in order (wave 2)');

        $wave2 = [$this->login($sid2, 6, false), $this->login($sid2, 4, false), $this->login($sid2, 5, false), $this->login($sid2, 3, false)];
        $results2 = $this->sendWave($wave2);
        foreach ($results2 as $result) {
            $this->checkStatus($result, 200, 'wave [6,4,5,3] delivery');
        }
        foreach ([3, 4, 5, 6] as $seq) {
            $this->check($this->eventStatus($sid2, $seq) === 'COMPLETED', "wave [6,4,5,3]: seq {$seq} completed");
        }
        $this->check($this->nextSeq($sid2) === 7, 'wave [6,4,5,3]: cursor advanced to 7');

        return $this->failures === 0;
    }

    private function droppedLate(string $baseUrl): bool
    {
        $sid = $this->sessionId('DROP');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 80000, 1500)), 200, 'SESSION_START (gap 1500)');
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 2, false)), 200, 'seq 2 in order');

        $lateArrival = $this->sendOne($baseUrl, $this->login($sid, 4, false));
        $this->checkStatus($lateArrival, 200, 'seq 4 after gap timeout');
        $this->check(($lateArrival['latency_ms'] ?? 0) >= 1200, 'seq 4 waited for the 1500ms gap (got '.($lateArrival['latency_ms'] ?? 0).'ms)');
        $this->check($this->eventStatus($sid, 3) === 'GIVEN_UP', 'missing seq 3 given up');
        $this->check($this->eventStatus($sid, 4) === 'COMPLETED', 'seq 4 completed');
        $this->check($this->nextSeq($sid) === 5, 'cursor advanced to 5');

        sleep(4);
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 3, false)), 409, 'late seq 3 is stale');

        return $this->failures === 0;
    }

    private function coalesce(string $baseUrl): bool
    {
        $sid = $this->sessionId('JOIN');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 80000, 500)), 200, 'SESSION_START (gap 500)');
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 2, false)), 200, 'seq 2 in order');

        $duplicate = $this->login($sid, 4, false);
        $results = $this->sendWave([$duplicate, $duplicate]);

        foreach ($results as $result) {
            $this->checkStatus($result, 200, 'concurrent duplicate seq 4');
            $this->checkLatency($result);
        }
        $this->check(($results[0]['body'] ?? null) == ($results[1]['body'] ?? null), 'both duplicates returned identical bodies');
        $this->check($this->eventStatus($sid, 3) === 'GIVEN_UP', 'missing seq 3 given up');
        $this->check($this->eventStatus($sid, 4) === 'COMPLETED', 'seq 4 completed once');

        return $this->failures === 0;
    }

    private function mismatch(string $baseUrl): bool
    {
        $sid = $this->sessionId('MISMATCH');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 80000)), 200, 'SESSION_START');
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 2, false)), 200, 'seq 2 in order');

        $altered = $this->login($sid, 2, true);
        $this->checkStatus($this->sendOne($baseUrl, $altered), 409, 'altered replay of seq 2');

        $bad = $this->login($sid, 3, false);
        $bad['type'] = 'BOGUS';
        $this->checkStatus($this->sendOne($baseUrl, $bad), 400, 'invalid seq 3 rejected');
        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 3, false)), 200, 'valid seq 3 accepted after 400');
        $this->check($this->nextSeq($sid) === 4, 'cursor advanced to 4');

        return $this->failures === 0;
    }

    private function leaseRecovery(string $baseUrl): bool
    {
        $sid = $this->sessionId('LEASE');
        $this->checkStatus($this->sendOne($baseUrl, $this->startEvent($sid, 80000, 50)), 200, 'SESSION_START');

        $now = (int) floor(microtime(true) * 1000);
        DB::table('session_events')->insert([
            'session_id' => $sid,
            'seq' => 2,
            'event_type' => 'LOGIN',
            'payload_hash' => 'crashedworker',
            'status' => 'WAITING',
            'first_seen_at_ms' => $now - 5000,
            'lease_expires_at_ms' => $now - 1000,
        ]);

        $this->checkStatus($this->sendOne($baseUrl, $this->login($sid, 3, false)), 200, 'seq 3 after crashed head');
        $this->check($this->eventStatus($sid, 2) === 'GIVEN_UP', 'crashed head seq 2 resolved as given up');
        $this->check($this->eventStatus($sid, 3) === 'COMPLETED', 'seq 3 completed');
        $this->check($this->nextSeq($sid) === 4, 'cursor advanced to 4');

        return $this->failures === 0;
    }

    private function unknown(string $scenario): bool
    {
        $this->error("Unknown scenario: {$scenario}");

        return false;
    }

    /**
     * @param array{status?:int, body?:mixed, latency_ms?:int, error?:string} $result
     */
    private function checkStatus(array $result, int $expected, string $label): void
    {
        $actual = (int) ($result['status'] ?? 0);
        $suffix = ($result['error'] ?? '') !== '' ? ' ('.$result['error'].')' : '';

        $this->check($actual === $expected, "{$label}: expected {$expected}, got {$actual}{$suffix}");
    }

    /**
     * @param array{latency_ms?:int, error?:string} $result
     */
    private function checkLatency(array $result): void
    {
        $latency = (int) ($result['latency_ms'] ?? 0);
        $budget = self::LATENCY_BUDGET_MS;
        $this->check($latency <= $budget, "response within {$budget}ms budget ({$latency}ms)");
    }

    private function check(bool $condition, string $message): void
    {
        if ($condition) {
            $this->line("  <fg=green>PASS</> {$message}");

            return;
        }

        $this->line("  <fg=red>FAIL</> {$message}");
        $this->failures++;
    }

    /**
     * @param array<string,mixed> $event
     * @return array{status?:int, body?:mixed, latency_ms?:int, error?:string}
     */
    private function sendOne(string $baseUrl, array $event): array
    {
        $results = $this->http->send($baseUrl, [['body' => $event]]);

        return $results[0] ?? ['status' => 0, 'body' => null, 'latency_ms' => 0, 'error' => 'no response'];
    }

    /**
     * Send a concurrent wave, spreading each request across a distinct peer when
     * extra URLs are supplied. Production passes one URL (FPM provides workers);
     * for local validation run several `php artisan serve` processes on one DB.
     *
     * @param list<array<string,mixed>> $events
     * @return list<array{index:int,status:int,body:mixed,raw:string,latency_ms:int,error:string}>
     */
    private function sendWave(array $events): array
    {
        $peers = count($this->peers);
        $requests = [];
        foreach ($events as $index => $event) {
            $request = ['body' => $event];
            if ($peers > 1) {
                $request['url'] = $this->peers[$index % $peers].'/decide';
            }
            $requests[] = $request;
        }

        return $this->http->send($this->peers[0], $requests);
    }

    /** @return list<string> */
    private function resolvePeers(string $baseUrl): array
    {
        $peers = [$baseUrl];
        $extra = trim((string) $this->option('peer-urls'));
        if ($extra !== '') {
            foreach (explode(',', $extra) as $url) {
                $url = rtrim(trim($url), '/');
                if ($url !== '' && ! in_array($url, $peers, true)) {
                    $peers[] = $url;
                }
            }
        }

        return $peers;
    }

    private function eventStatus(string $sessionId, int $seq): ?string
    {
        $status = DB::table('session_events')->where('session_id', $sessionId)->where('seq', $seq)->value('status');

        return is_string($status) ? $status : null;
    }

    private function nextSeq(string $sessionId): int
    {
        return (int) DB::table('night_sessions')->where('session_id', $sessionId)->value('next_expected_seq');
    }

    private function sessionId(string $prefix): string
    {
        return $prefix.'-'.bin2hex(random_bytes(6));
    }

    /** @return array<string,mixed> */
    private function customer(): array
    {
        return [
            'id' => 'C-113', 'segment' => 'SALARIED', 'age_band' => '26-35',
            'avg_monthly_out' => 30000, 'home_geo' => 'Rajshahi', 'account_age_days' => 1460, 'last_active_days' => 1,
        ];
    }

    /** @return array<string,mixed> */
    private function startEvent(string $sessionId, int $balance, int $gapTimeoutMs = 1500): array
    {
        return [
            'session_id' => $sessionId, 'seq' => 1,
            'received_at' => '2026-12-10T22:30:00+06:00', 'ts' => '2026-12-10T22:30:00+06:00',
            'type' => 'SESSION_START',
            'config' => [
                'night_start' => '2026-12-10T22:30:00+06:00',
                'night_end' => '2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour' => 5,
                'gap_timeout_ms' => $gapTimeoutMs,
                'accounts' => [['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => $balance]],
                'rules' => ['version' => 'R-1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function transfer(string $sessionId, int $seq, int $amount): array
    {
        return [
            'session_id' => $sessionId, 'seq' => $seq,
            'received_at' => '2026-12-10T23:20:00+06:00', 'ts' => '2026-12-10T23:20:00+06:00',
            'type' => 'TRANSFER', 'customer' => $this->customer(),
            'account_id' => 'A-113', 'rail' => 'NPSB', 'device_id' => 'D-ff02', 'geo' => 'Dhaka',
            'counterparty' => ['account_id' => 'X-771', 'bank' => 'Eastern Bank', 'name' => 'Rakib Traders', 'first_seen' => null],
            'amount' => $amount, 'memo' => 'stress',
        ];
    }

    /** @return array<string,mixed> */
    private function login(string $sessionId, int $seq, bool $success): array
    {
        return [
            'session_id' => $sessionId, 'seq' => $seq,
            'received_at' => '2026-12-10T22:40:02+06:00', 'ts' => '2026-12-10T22:40:00+06:00',
            'type' => 'LOGIN', 'customer' => $this->customer(),
            'device_id' => 'D-ff02', 'geo' => 'Dhaka', 'success' => $success,
        ];
    }
}
