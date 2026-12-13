<?php

namespace Tests\Feature;

use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeaseRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_waiting_head_is_given_up_and_later_event_proceeds(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules(), 5, 50))->assertStatus(200);

        $now = $this->nowMs();
        $this->insertWaiting('S-1', 2, 'deadbeef', $now - 1000, $now - 5000);

        $this->postJson('/decide', $this->login('S-1', 3, false))->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'GIVEN_UP']);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 3, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-1', 'next_expected_seq' => 4]);
    }

    public function test_duplicate_takes_over_expired_waiting_head(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules()))->assertStatus(200);

        $event = $this->login('S-1', 2, false);
        $now = $this->nowMs();
        $this->insertWaiting('S-1', 2, CanonicalJson::sha256($event), $now - 1000, $now - 5000, $event);

        $this->postJson('/decide', $event)->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'COMPLETED', 'decision' => 'ACK']);
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-1', 'next_expected_seq' => 3]);
    }

    public function test_expired_head_with_different_payload_is_payload_mismatch(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules()))->assertStatus(200);

        $now = $this->nowMs();
        $this->insertWaiting('S-1', 2, 'deadbeef', $now - 1000, $now - 5000);

        $this->postJson('/decide', $this->login('S-1', 2, false))
            ->assertStatus(409)
            ->assertExactJson(['error' => 'PAYLOAD_MISMATCH']);
    }

    public function test_head_is_given_up_once_its_lease_expires(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules(), 5, 50))->assertStatus(200);

        $now = $this->nowMs();
        $this->insertWaiting('S-1', 2, 'deadbeef', $now + 250, $now - 5000);

        $this->postJson('/decide', $this->login('S-1', 3, false))->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'GIVEN_UP']);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 3, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-1', 'next_expected_seq' => 4]);
    }

    /**
     * @param array<string,mixed>|null $payload
     */
    private function insertWaiting(string $sessionId, int $seq, string $hash, int $leaseExpiresAtMs, int $firstSeenAtMs, ?array $payload = null): void
    {
        DB::table('session_events')->insert([
            'session_id' => $sessionId,
            'seq' => $seq,
            'event_type' => 'LOGIN',
            'payload_hash' => $hash,
            'status' => 'WAITING',
            'first_seen_at_ms' => $firstSeenAtMs,
            'lease_expires_at_ms' => $leaseExpiresAtMs,
            'raw_payload_json' => $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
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

    /** @return array<string,mixed> */
    private function ack(): array
    {
        return ['decision' => 'ACK', 'reason_codes' => ['NONE'], 'matched_rules' => [], 'actions' => []];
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
    private function noRules(): array
    {
        return ['version' => 'R-1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []];
    }

    /**
     * @param array<string,mixed> $rules
     * @return array<string,mixed>
     */
    private function start(string $sessionId, array $rules, int $holdCapacity = 5, int $gapTimeoutMs = 1500): array
    {
        return [
            'session_id' => $sessionId, 'seq' => 1,
            'received_at' => '2026-12-10T22:30:00+06:00', 'ts' => '2026-12-10T22:30:00+06:00',
            'type' => 'SESSION_START',
            'config' => [
                'night_start' => '2026-12-10T22:30:00+06:00',
                'night_end' => '2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour' => $holdCapacity,
                'gap_timeout_ms' => $gapTimeoutMs,
                'accounts' => [['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => 80000]],
                'rules' => $rules,
            ],
        ];
    }
}
