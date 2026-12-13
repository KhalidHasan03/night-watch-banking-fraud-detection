<?php

namespace App\Domain\Sessions;

use App\Domain\Rules\RuleCompilationException;
use App\Domain\Rules\RuleCompiler;
use App\Support\DhakaClock;
use Illuminate\Support\Facades\DB;

final class SessionLifecycleService
{
    /**
     * @param array<string,mixed> $event
     * @return array{http_status:int,body:array<string,mixed>}
     */
    public function start(array $event, string $hash, RuleCompiler $compiler): array
    {
        $config = $event['config'];
        $sessionId = $event['session_id'];
        $compileError = null;
        $compiled = null;
        try {
            $compiled = $compiler->compileRuleset($config['rules']);
        } catch (RuleCompilationException $e) {
            $compileError = $e->getMessage();
        }

        DB::transaction(function () use ($config, $sessionId, $event, $hash, $compileError, $compiled): void {
            DB::table('night_sessions')->insert([
                'session_id' => $sessionId,
                'night_start_epoch' => DhakaClock::toEpochSeconds($config['night_start']),
                'night_end_epoch' => DhakaClock::toEpochSeconds($config['night_end']),
                'hold_capacity_per_hour' => $config['hold_capacity_per_hour'],
                'gap_timeout_ms' => $config['gap_timeout_ms'],
                'next_expected_seq' => 2,
                'active_ruleset_id' => null,
                'default_decision' => $config['rules']['default']['decision'] ?? 'APPROVE',
                'default_reason' => $config['rules']['default']['reason'] ?? 'NONE',
                'status' => 'ACTIVE',
            ]);

            foreach ($config['accounts'] as $account) {
                DB::table('session_accounts')->insert([
                    'session_id' => $sessionId,
                    'account_id' => $account['account_id'],
                    'customer_id' => $account['customer_id'],
                    'opening_balance' => $account['balance'],
                    'available_balance' => $account['balance'],
                    'reserved_balance' => 0,
                    'is_frozen' => 0,
                    'frozen_at_seq' => null,
                ]);
            }

            $body = $this->ack();
            $httpStatus = 200;
            $status = 'COMPLETED';
            $decision = 'ACK';

            if ($compileError !== null) {
                DB::table('rulesets')->insert([
                    'session_id' => $sessionId,
                    'seq' => (int) $event['seq'],
                    'version' => (string) ($config['rules']['version'] ?? ''),
                    'default_decision' => (string) ($config['rules']['default']['decision'] ?? 'APPROVE'),
                    'default_reason' => (string) ($config['rules']['default']['reason'] ?? 'NONE'),
                    'compiled_rules_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'required_facts_json' => json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'compilation_status' => 'FAILED',
                    'error_detail' => $compileError,
                ]);
                $body = ['error' => 'COMPILATION_FAILED'];
                $httpStatus = 422;
                $status = 'FAILED_COMPILATION';
                $decision = null;
            } else {
                $rulesetId = DB::table('rulesets')->insertGetId([
                    'session_id' => $sessionId,
                    'seq' => (int) $event['seq'],
                    'version' => (string) ($config['rules']['version'] ?? ''),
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
                ]);
            }

            DB::table('session_events')->insert($this->baseEventRow($sessionId, $event, $hash) + [
                'status' => $status,
                'http_status' => $httpStatus,
                'response_json' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'decision' => $decision,
            ]);
        });

        $row = DB::table('session_events')->where('session_id', $sessionId)->where('seq', $event['seq'])->first();
        $body = $row ? json_decode((string) $row->response_json, true) : $this->ack();
        return ['http_status' => $row ? (int) $row->http_status : 200, 'body' => is_array($body) ? $body : $this->ack()];
    }

    /**
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    private function baseEventRow(string $sessionId, array $event, string $hash): array
    {
        return [
            'session_id' => $sessionId,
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
        ];
    }

    /** @return array<string,mixed> */
    public function ack(): array
    {
        return [
            'decision' => 'ACK',
            'reason_codes' => ['NONE'],
            'matched_rules' => [],
            'actions' => [],
        ];
    }
}