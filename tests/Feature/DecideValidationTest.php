<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DecideValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_malformed_json_returns_400_and_no_state(): void
    {
        $response = $this->call('POST', '/decide', [], [], [], [], '{bad');
        $response->assertStatus(400)->assertExactJson(['error' => 'MALFORMED_JSON']);
        $this->assertDatabaseCount('session_events', 0);
        $this->assertDatabaseCount('night_sessions', 0);
    }

    public function test_unknown_session_returns_400(): void
    {
        $response = $this->postJson('/decide', $this->loginEvent('S-MISSING', 1));
        $response->assertStatus(400)->assertExactJson(['error' => 'UNKNOWN_SESSION']);
        $this->assertDatabaseCount('session_events', 0);
    }

    public function test_unknown_type_returns_400(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-1'))->assertStatus(200);
        $event = $this->loginEvent('S-1', 2);
        $event['type'] = 'NOPE';
        $this->postJson('/decide', $event)->assertStatus(400)->assertExactJson(['error' => 'UNKNOWN_TYPE']);
        $this->assertDatabaseMissing('session_events', ['session_id' => 'S-1', 'seq' => 2]);
    }

    public function test_missing_field_and_invalid_field(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-1'))->assertStatus(200);

        $event = $this->loginEvent('S-1', 2);
        unset($event['device_id']);
        $this->postJson('/decide', $event)->assertStatus(400)->assertExactJson(['error' => 'MISSING_FIELD']);

        $transfer = $this->transferEvent('S-1', 2);
        $transfer['amount'] = '10';
        $this->postJson('/decide', $transfer)->assertStatus(400)->assertExactJson(['error' => 'INVALID_FIELD']);

        $start = $this->sessionStart('S-2');
        unset($start['config']['accounts']);
        $this->postJson('/decide', $start)->assertStatus(400)->assertExactJson(['error' => 'MISSING_FIELD']);
        $this->assertDatabaseMissing('night_sessions', ['session_id' => 'S-2']);
    }

    public function test_session_start_creates_session_and_accounts_and_acks(): void
    {
        $response = $this->postJson('/decide', $this->sessionStart('S-014'));
        $response->assertStatus(200)->assertExactJson($this->ack());
        $this->assertDatabaseHas('night_sessions', [
            'session_id' => 'S-014',
            'next_expected_seq' => 2,
            'default_decision' => 'APPROVE',
            'default_reason' => 'NONE',
            'hold_capacity_per_hour' => 5,
            'gap_timeout_ms' => 1500,
            'status' => 'ACTIVE',
        ]);
        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-014',
            'account_id' => 'A-113',
            'customer_id' => 'C-113',
            'opening_balance' => 80000,
            'available_balance' => 80000,
            'reserved_balance' => 0,
            'is_frozen' => 0,
        ]);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-014', 'seq' => 1, 'status' => 'COMPLETED', 'decision' => 'ACK']);
    }

    public function test_money_unknown_account_returns_400(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-014'))->assertStatus(200);
        $bad = $this->transferEvent('S-014', 2);
        $bad['account_id'] = 'A-NOPE';
        $this->postJson('/decide', $bad)->assertStatus(400)->assertExactJson(['error' => 'UNKNOWN_ACCOUNT']);
        $this->assertDatabaseMissing('session_events', ['session_id' => 'S-014', 'seq' => 2]);
    }

    public function test_internal_transfer_unknown_counterparty_account_returns_400(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-014'))->assertStatus(200);
        $bad = $this->transferEvent('S-014', 2);
        $bad['rail'] = 'INTERNAL';
        $bad['counterparty']['account_id'] = 'A-NOPE';
        $this->postJson('/decide', $bad)->assertStatus(400)->assertExactJson(['error' => 'UNKNOWN_ACCOUNT']);
        $this->assertDatabaseCount('session_events', 1);
    }

    public function test_session_end_returns_ack_and_marks_ended(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-014'))->assertStatus(200);
        $end = [
            'session_id' => 'S-014', 'seq' => 2, 'type' => 'SESSION_END',
            'ts' => '2026-12-10T23:30:00+06:00', 'received_at' => '2026-12-10T23:30:00+06:00',
        ];
        $this->postJson('/decide', $end)->assertStatus(200)->assertExactJson($this->ack());
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-014', 'status' => 'ENDED']);
    }

    public function test_invalid_event_does_not_consume_seq(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-014'))->assertStatus(200);
        $bad = $this->loginEvent('S-014', 2);
        unset($bad['device_id']);
        $this->postJson('/decide', $bad)->assertStatus(400)->assertExactJson(['error' => 'MISSING_FIELD']);
        $this->assertDatabaseMissing('session_events', ['session_id' => 'S-014', 'seq' => 2]);

        $good = $this->loginEvent('S-014', 2);
        $this->postJson('/decide', $good)->assertStatus(200)->assertExactJson($this->ack());
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-014', 'seq' => 2, 'status' => 'COMPLETED']);
    }

    public function test_counterparty_first_seen_key_required_but_null_allowed_and_memo_optional(): void
    {
        $this->postJson('/decide', $this->sessionStart('S-014'))->assertStatus(200);
        $t = $this->transferEvent('S-014', 2);
        unset($t['memo']); // optional
        $t['counterparty']['first_seen'] = null; // key present null allowed
        // should pass validation and settle through the money-out pipeline (APPROVE default)
        $this->postJson('/decide', $t)->assertStatus(200)->assertJson([
            'decision' => 'APPROVE',
            'reason_codes' => ['NONE'],
            'balance_after' => 65000,
        ]);
        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-014',
            'account_id' => 'A-113',
            'available_balance' => 65000,
        ]);

        $this->postJson('/decide', $this->sessionStart('S-015'))->assertStatus(200);
        $t2 = $this->transferEvent('S-015', 2);
        $t2['session_id'] = 'S-015';
        unset($t2['counterparty']['first_seen']); // key absent -> missing
        $this->postJson('/decide', $t2)->assertStatus(400)->assertExactJson(['error' => 'MISSING_FIELD']);
    }

    /** @return array<string,mixed> */
    private function ack(): array
    {
        return ['decision' => 'ACK', 'reason_codes' => ['NONE'], 'matched_rules' => [], 'actions' => []];
    }

    /** @return array<string,mixed> */
    private function sessionStart(string $sessionId): array
    {
        return [
            'session_id' => $sessionId,
            'seq' => 1,
            'received_at' => '2026-12-10T22:30:00+06:00',
            'ts' => '2026-12-10T22:30:00+06:00',
            'type' => 'SESSION_START',
            'config' => [
                'night_start' => '2026-12-10T22:30:00+06:00',
                'night_end' => '2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour' => 5,
                'gap_timeout_ms' => 1500,
                'accounts' => [
                    ['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => 80000],
                ],
                'rules' => [
                    'version' => 'R-1',
                    'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
                    'rules' => [],
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function loginEvent(string $sessionId, int $seq): array
    {
        return [
            'session_id' => $sessionId,
            'seq' => $seq,
            'received_at' => '2026-12-10T22:40:02+06:00',
            'ts' => '2026-12-10T22:40:00+06:00',
            'type' => 'LOGIN',
            'customer' => $this->customer(),
            'device_id' => 'D-ff02',
            'geo' => 'Dhaka',
            'success' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function transferEvent(string $sessionId, int $seq): array
    {
        return [
            'session_id' => $sessionId,
            'seq' => $seq,
            'received_at' => '2026-12-10T23:20:03+06:00',
            'ts' => '2026-12-10T23:20:00+06:00',
            'type' => 'TRANSFER',
            'customer' => $this->customer(),
            'account_id' => 'A-113',
            'rail' => 'NPSB',
            'device_id' => 'D-ff02',
            'geo' => 'Dhaka',
            'counterparty' => [
                'account_id' => 'X-771',
                'bank' => 'Eastern Bank',
                'name' => 'Rakib Traders',
                'first_seen' => null,
            ],
            'amount' => 15000,
            'memo' => 'invest bonus',
        ];
    }

    /** @return array<string,mixed> */
    private function customer(): array
    {
        return [
            'id' => 'C-113',
            'segment' => 'SALARIED',
            'age_band' => '26-35',
            'avg_monthly_out' => 30000,
            'home_geo' => 'Rajshahi',
            'account_age_days' => 1460,
            'last_active_days' => 1,
        ];
    }
}