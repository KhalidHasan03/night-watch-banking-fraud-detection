<?php

namespace App\Console\Commands;

use App\Support\HttpBatch;
use App\Support\ReplayPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class Night0ReplayCommand extends Command
{
    protected $signature = 'night0:replay
        {--file=docs/Night_Watch_Night_0.json : Path to the Night payload}
        {--base-url=http://127.0.0.1:8000 : Base URL of the running service}
        {--peer-urls= : Comma-separated extra base URLs to spread a wave across separate workers (local multi-process validation)}
        {--no-reset : Do not delete existing sessions before replaying}';

    protected $description = 'Replay the Night 0 payload preserving wave / out-of-order timing and assert every graded field.';

    public function handle(): int
    {
        $path = (string) $this->option('file');
        $baseUrl = rtrim((string) $this->option('base-url'), '/');

        if (! is_file($path)) {
            $this->error("Replay file not found: {$path}");

            return self::FAILURE;
        }

        $steps = ReplayPlan::fromFile($path);
        $peers = $this->resolvePeers($baseUrl);

        if (! $this->option('no-reset')) {
            $this->resetSessions($steps);
        }

        $this->info(sprintf('Replaying %d wave(s) against %s', count($steps), $baseUrl));

        $failures = 0;
        foreach ($steps as $step) {
            $ok = $this->sendBatch($step['deliveries'], $baseUrl, $peers);
            $failures += $ok ? 0 : 1;
        }

        if ($failures > 0) {
            $this->error("Night 0 replay FAILED ({$failures} wave(s) with mismatches).");

            return self::FAILURE;
        }

        $this->info('Night 0 replay PASSED — every graded field matched.');

        return self::SUCCESS;
    }

    /**
     * @param list<array{deliveries:list<array<string,mixed>>}> $steps
     */
    private function resetSessions(array $steps): void
    {
        $sessionIds = [];
        foreach ($steps as $step) {
            foreach ($step['deliveries'] as $delivery) {
                $id = $delivery['event']['session_id'] ?? null;
                if (is_string($id)) {
                    $sessionIds[$id] = true;
                }
            }
        }

        if ($sessionIds === []) {
            return;
        }

        DB::table('night_sessions')->whereIn('session_id', array_keys($sessionIds))->delete();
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

    /**
     * @param list<array<string,mixed>> $deliveries
     * @param list<string> $peers
     */
    private function sendBatch(array $deliveries, string $baseUrl, array $peers): bool
    {
        $peerCount = count($peers);
        $requests = [];
        foreach ($deliveries as $index => $delivery) {
            $request = ['body' => $delivery['event']];
            if ($peerCount > 1) {
                $request['url'] = $peers[$index % $peerCount].'/decide';
            }
            $requests[] = $request;
        }

        $results = (new HttpBatch())->send($baseUrl, $requests);
        $byIndex = [];
        foreach ($results as $result) {
            $byIndex[$result['index']] = $result;
        }

        $ok = true;
        foreach ($deliveries as $index => $delivery) {
            $result = $byIndex[$index] ?? null;
            if ($result === null) {
                $seq = $delivery['event']['seq'] ?? '?';
                $this->line("  <fg=red>FAIL</> seq {$seq}: no response");
                $ok = false;

                continue;
            }
            $ok = $this->assertDelivery($delivery, $result['status'], $result['raw'], $result['error']) && $ok;
        }

        return $ok;
    }

    /**
     * @param array<string,mixed> $delivery
     */
    private function assertDelivery(array $delivery, int $http, string $raw, string $error): bool
    {
        $seq = $delivery['event']['seq'] ?? '?';
        $expectedStatus = (int) ($delivery['status'] ?? 200);
        $expectedBody = $delivery['body'] ?? [];

        if ($error !== '') {
            $this->line("  <fg=red>FAIL</> seq {$seq}: transport error: {$error}");

            return false;
        }

        if ($http !== $expectedStatus) {
            $this->line("  <fg=red>FAIL</> seq {$seq}: expected HTTP {$expectedStatus}, got {$http} ({$raw})");

            return false;
        }

        $actual = json_decode($raw, true);
        if (! is_array($actual) || $actual != $expectedBody) {
            $this->line("  <fg=red>FAIL</> seq {$seq}: body mismatch");
            $this->line('    expected: '.json_encode($expectedBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line('    actual:   '.json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return false;
        }

        $this->line("  <fg=green>PASS</> seq {$seq}");

        return true;
    }
}
