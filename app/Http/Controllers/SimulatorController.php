<?php

namespace App\Http\Controllers;

use App\Domain\Sessions\DecideService;
use App\Domain\Validation\EventValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SimulatorController
{
    public function __construct(private readonly DecideService $service)
    {
    }

    public function index(Request $request)
    {
        $night0 = $this->night0();
        $presets = $this->presets($night0);
        $payload = $this->initialPayload($presets, $request->query('preset'));
        $result = session('sim_result');
        $sessions = DB::table('night_sessions')
            ->orderByDesc('created_at')
            ->limit(15)
            ->get(['session_id', 'status', 'next_expected_seq', 'default_decision', 'created_at']);

        return view('simulator.index', compact('night0', 'presets', 'payload', 'result', 'sessions'));
    }

    public function runEvent(Request $request)
    {
        $request->validate(['payload' => ['required', 'string']]);
        $raw = (string) $request->input('payload', '');

        [$ok, $status, $body, $error] = $this->execute($raw);
        $decoded = json_decode($raw, true);

        return redirect()->route('simulator.index')->with('sim_result', [
            'mode' => 'single',
            'ok' => $ok,
            'status' => $status,
            'body' => $body,
            'error' => $error,
            'session_id' => is_array($decoded) && isset($decoded['session_id']) ? (string) $decoded['session_id'] : null,
            'seq' => is_array($decoded) && isset($decoded['seq']) ? $decoded['seq'] : null,
            'type' => is_array($decoded) && isset($decoded['type']) ? (string) $decoded['type'] : null,
        ]);
    }

    public function runNight0(Request $request)
    {
        $request->validate(['session_id' => ['nullable', 'string', 'max:64']]);

        $night0 = $this->night0();
        if ($night0 === null) {
            return redirect()->route('simulator.index')->with('sim_result', [
                'mode' => 'night0',
                'ok' => false,
                'error' => 'docs/Night_Watch_Night_0.json was not found.',
            ]);
        }

        $sessionId = trim((string) $request->input('session_id', ''));
        if ($sessionId === '') {
            $sessionId = 'S-DEMO-' . now()->timezone('Asia/Dhaka')->format('mdHis') . '-' . random_int(100, 999);
        }

        $results = [];
        foreach ($night0['deliveries'] as $delivery) {
            $event = $delivery['event'];
            $event['session_id'] = $sessionId;
            [$ok, $status, $body, $error] = $this->execute(
                json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            $results[] = [
                'seq' => $event['seq'] ?? null,
                'type' => $event['type'] ?? null,
                'ok' => $ok,
                'status' => $status,
                'body' => $body,
                'error' => $error,
            ];
            if (!$ok) {
                break;
            }
        }

        $allOk = $results !== [] && $results[count($results) - 1]['ok'];

        return redirect()->route('simulator.index')->with('sim_result', [
            'mode' => 'night0',
            'ok' => $allOk,
            'session_id' => $sessionId,
            'results' => $results,
        ]);
    }

    /** @return array{0:bool,1:int,2:array<string,mixed>,3:?string} */
    private function execute(string $raw): array
    {
        try {
            $out = $this->service->handle($raw);
            return [true, (int) $out['http_status'], $out['body'], null];
        } catch (EventValidationException $e) {
            return [false, 400, ['error' => $e->errorCode], $e->errorCode];
        } catch (\Throwable $e) {
            return [false, 500, ['error' => 'INTERNAL'], $e->getMessage()];
        }
    }

    /** @return array<string,mixed>|null */
    private function night0(): ?array
    {
        $path = base_path('docs/Night_Watch_Night_0.json');
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !isset($decoded['deliveries']) || !is_array($decoded['deliveries'])) {
            return null;
        }
        return $decoded;
    }

    /**
     * @param array<string,mixed>|null $night0
     * @return list<array{seq:int,type:string,json:string}>
     */
    private function presets(?array $night0): array
    {
        if ($night0 === null) {
            return [];
        }
        $presets = [];
        foreach ($night0['deliveries'] as $delivery) {
            $event = $delivery['event'] ?? null;
            if (!is_array($event)) {
                continue;
            }
            $presets[] = [
                'seq' => (int) ($event['seq'] ?? 0),
                'type' => (string) ($event['type'] ?? ''),
                'json' => json_encode($event, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
        }
        return $presets;
    }

    /** @param list<array{seq:int,type:string,json:string}> $presets */
    private function initialPayload(array $presets, mixed $preset): string
    {
        if ($presets !== [] && $preset !== null && $preset !== '') {
            foreach ($presets as $item) {
                if ((string) $item['seq'] === (string) $preset) {
                    return $item['json'];
                }
            }
        }
        if ($presets !== []) {
            return $presets[0]['json'];
        }
        return json_encode([
            'session_id' => 'S-1',
            'seq' => 1,
            'received_at' => '2026-12-10T22:30:00+06:00',
            'ts' => '2026-12-10T22:30:00+06:00',
            'type' => 'LOGIN',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
