<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_night_zero_replay_holds_transfer(): void
    {
        $this->postJson('/decide', $this->nightZeroStart())->assertStatus(200)->assertExactJson($this->ack());

        $login2 = [
            'session_id' => 'S-014', 'seq' => 2,
            'received_at' => '2026-12-10T22:40:02+06:00', 'ts' => '2026-12-10T22:40:00+06:00',
            'type' => 'LOGIN', 'customer' => $this->customer(),
            'device_id' => 'D-ff02', 'geo' => 'Dhaka', 'success' => false,
        ];
        $this->postJson('/decide', $login2)->assertStatus(200)->assertExactJson($this->ack());

        $login3 = $login2;
        $login3['seq'] = 3;
        $login3['received_at'] = '2026-12-10T23:06:10+06:00';
        $login3['ts'] = '2026-12-10T23:03:00+06:00';
        $this->postJson('/decide', $login3)->assertStatus(200)->assertExactJson($this->ack());

        $this->postJson('/decide', [
            'session_id' => 'S-014', 'seq' => 4,
            'received_at' => '2026-12-10T23:05:04+06:00', 'ts' => '2026-12-10T23:05:00+06:00',
            'type' => 'SIM_SWAP', 'customer' => $this->customer(),
        ])->assertStatus(200)->assertExactJson($this->ack());

        $this->postJson('/decide', [
            'session_id' => 'S-014', 'seq' => 5,
            'received_at' => '2026-12-10T23:10:00+06:00', 'ts' => '2026-12-10T23:10:00+06:00',
            'type' => 'RULES_UPDATE', 'rules' => $this->nightZeroR2(),
        ])->assertStatus(200)->assertExactJson($this->ack());

        $this->postJson('/decide', $this->nightZeroTransfer())->assertStatus(200)->assertExactJson([
            'decision' => 'HOLD',
            'reason_codes' => ['ACCOUNT_TAKEOVER'],
            'matched_rules' => ['R-ATO-03'],
            'actions' => [],
            'balance_after' => 65000,
            'facts' => [
                'f.mins_since_sim_swap' => 15,
                'counterparty.is_new' => true,
                'f.out_count_10m' => 0,
                'f.failed_logins_45m' => 2,
            ],
            'explanation' => 'HOLD by R-ATO-03 (ACCOUNT_TAKEOVER); facts: f.mins_since_sim_swap=15, counterparty.is_new=true, f.out_count_10m=0, f.failed_logins_45m=2.',
        ]);

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-014', 'seq' => 6, 'status' => 'COMPLETED', 'decision' => 'HOLD']);
        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-014', 'account_id' => 'A-113', 'available_balance' => 65000, 'reserved_balance' => 15000,
        ]);
        $this->assertDatabaseHas('account_holds', [
            'session_id' => 'S-014', 'seq' => 6, 'amount' => 15000, 'status' => 'OPEN',
        ]);
        $this->assertDatabaseHas('ledger_entries', ['session_id' => 'S-014', 'seq' => 6, 'entry_type' => 'HOLD_RESERVE', 'amount' => 15000]);
        $this->assertDatabaseHas('hold_hour_usage', ['session_id' => 'S-014', 'dhaka_hour_bucket' => '2026-12-10T23', 'used_count' => 1]);

        $this->postJson('/decide', [
            'session_id' => 'S-014', 'seq' => 7,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'SESSION_END',
        ])->assertStatus(200)->assertExactJson($this->ack());
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-014', 'status' => 'ENDED']);
    }

    public function test_salary_credit_approves_and_credits_balance(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules()))->assertStatus(200);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 2,
            'received_at' => '2026-12-10T22:40:00+06:00', 'ts' => '2026-12-10T22:40:00+06:00',
            'type' => 'SALARY_CREDIT', 'customer' => $this->customer(),
            'account_id' => 'A-113', 'amount' => 10000, 'source' => 'ACME',
        ])->assertStatus(200)->assertJson(['decision' => 'APPROVE', 'balance_after' => 90000]);

        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 90000]);
        $this->assertDatabaseHas('ledger_entries', ['session_id' => 'S-1', 'seq' => 2, 'entry_type' => 'CREDIT', 'amount' => 10000]);
    }

    public function test_decline_freezes_account_and_subsequent_money_out_is_frozen(): void
    {
        $rules = $this->rules([[
            'id' => 'R-DECL', 'priority' => 10, 'enabled' => true,
            'text' => "If the amount is at least 5000 Taka, then decline it as account takeover, freeze the account, and don't check any further rules.",
        ]]);
        $this->postJson('/decide', $this->start('S-1', $rules))->assertStatus(200);

        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))->assertStatus(200)->assertExactJson([
            'decision' => 'DECLINE',
            'reason_codes' => ['ACCOUNT_TAKEOVER'],
            'matched_rules' => ['R-DECL'],
            'actions' => [['type' => 'FREEZE', 'account_id' => 'A-113']],
            'balance_after' => 80000,
            'facts' => [],
            'explanation' => 'DECLINE by R-DECL (ACCOUNT_TAKEOVER); facts: .',
        ]);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'is_frozen' => 1, 'frozen_at_seq' => 2]);

        $this->postJson('/decide', $this->transfer('S-1', 3, 1000, 'NPSB'))->assertStatus(200)->assertJson([
            'decision' => 'DECLINE', 'reason_codes' => ['ACCOUNT_FROZEN'], 'balance_after' => 80000,
        ]);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 80000]);
    }

    public function test_insufficient_funds_declines_without_moving_money(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules(), [['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => 1000]]))
            ->assertStatus(200);

        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))->assertStatus(200)->assertJson([
            'decision' => 'DECLINE', 'reason_codes' => ['INSUFFICIENT_FUNDS'], 'balance_after' => 1000,
        ]);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 1000]);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_hold_capacity_exceeded_overrides_hold_to_approve(): void
    {
        $rules = $this->rules([[
            'id' => 'H1', 'priority' => 10, 'enabled' => true,
            'text' => 'Hold it as mule activity when the amount is at least 1000 Taka. Keep checking the rest.',
        ]]);
        $this->postJson('/decide', $this->start('S-1', $rules, null, 1))->assertStatus(200);

        $this->postJson('/decide', $this->transfer('S-1', 2, 15000, 'NPSB', '2026-12-10T23:20:00+06:00'))
            ->assertStatus(200)->assertJson(['decision' => 'HOLD', 'reason_codes' => ['MULE_ACTIVITY'], 'balance_after' => 65000]);

        $this->postJson('/decide', $this->transfer('S-1', 3, 15000, 'NPSB', '2026-12-10T23:21:00+06:00'))
            ->assertStatus(200)->assertJson(['decision' => 'APPROVE', 'reason_codes' => ['HOLD_CAPACITY_EXCEEDED'], 'balance_after' => 50000]);

        $this->assertDatabaseHas('hold_hour_usage', ['session_id' => 'S-1', 'dhaka_hour_bucket' => '2026-12-10T23', 'used_count' => 1]);
        $this->assertDatabaseCount('account_holds', 1);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 50000]);
    }

    public function test_fraud_verdict_releases_a_held_transaction(): void
    {
        $rules = $this->rules([[
            'id' => 'H1', 'priority' => 10, 'enabled' => true,
            'text' => 'Hold it as mule activity when the amount is at least 1000 Taka. Keep checking the rest.',
        ]]);
        $this->postJson('/decide', $this->start('S-1', $rules))->assertStatus(200);

        $this->postJson('/decide', $this->transfer('S-1', 2, 15000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'HOLD']);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 65000, 'reserved_balance' => 15000]);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 3,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'ANALYST_VERDICT', 'ref_seq' => 2, 'verdict' => 'FRAUD',
        ])->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 80000, 'reserved_balance' => 0]);
        $this->assertDatabaseHas('account_holds', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'RELEASED_FRAUD', 'resolved_by_seq' => 3]);
        $this->assertDatabaseHas('ledger_entries', ['session_id' => 'S-1', 'seq' => 3, 'entry_type' => 'HOLD_RELEASE', 'amount' => 15000]);
    }

    public function test_legit_verdict_captures_internal_transfer_to_receiver(): void
    {
        $rules = $this->rules([[
            'id' => 'H1', 'priority' => 10, 'enabled' => true,
            'text' => 'Hold it as mule activity when the amount is at least 1000 Taka. Keep checking the rest.',
        ]]);
        $accounts = [
            ['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => 80000],
            ['account_id' => 'A-114', 'customer_id' => 'C-114', 'balance' => 1000],
        ];
        $this->postJson('/decide', $this->start('S-1', $rules, $accounts))->assertStatus(200);

        $this->postJson('/decide', $this->transfer('S-1', 2, 15000, 'INTERNAL', '2026-12-10T23:20:00+06:00', 'A-114'))
            ->assertStatus(200)->assertJson(['decision' => 'HOLD', 'balance_after' => 65000]);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 3,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'ANALYST_VERDICT', 'ref_seq' => 2, 'verdict' => 'LEGIT',
        ])->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 65000, 'reserved_balance' => 0]);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-114', 'available_balance' => 16000]);
        $this->assertDatabaseHas('account_holds', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'CAPTURED_LEGIT', 'resolved_by_seq' => 3]);
        $this->assertDatabaseHas('ledger_entries', ['session_id' => 'S-1', 'seq' => 3, 'account_id' => 'A-114', 'entry_type' => 'CREDIT', 'amount' => 15000]);
    }

    public function test_duplicate_event_replays_without_double_settlement(): void
    {
        $rules = $this->rules([[
            'id' => 'H1', 'priority' => 10, 'enabled' => true,
            'text' => 'Hold it as mule activity when the amount is at least 1000 Taka. Keep checking the rest.',
        ]]);
        $this->postJson('/decide', $this->start('S-1', $rules))->assertStatus(200);

        $transfer = $this->transfer('S-1', 2, 15000, 'NPSB');
        $this->postJson('/decide', $transfer)->assertStatus(200)->assertJson(['decision' => 'HOLD', 'balance_after' => 65000]);
        $this->postJson('/decide', $transfer)->assertStatus(200)->assertJson(['decision' => 'HOLD', 'balance_after' => 65000]);

        $this->assertDatabaseCount('account_holds', 1);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 65000, 'reserved_balance' => 15000]);
        $this->assertDatabaseHas('hold_hour_usage', ['session_id' => 'S-1', 'dhaka_hour_bucket' => '2026-12-10T23', 'used_count' => 1]);
        $this->assertDatabaseCount('session_events', 2);
    }

    public function test_payload_mismatch_for_same_seq_returns_409(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules()))->assertStatus(200);

        $this->postJson('/decide', $this->login('S-1', 2, false))->assertStatus(200)->assertExactJson($this->ack());
        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))
            ->assertStatus(409)->assertExactJson(['error' => 'PAYLOAD_MISMATCH']);

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'decision' => 'ACK']);
        $this->assertDatabaseCount('session_events', 2);
    }

    public function test_late_event_after_gap_timeout_is_stale(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules(), null, 5, 30))->assertStatus(200);

        $this->postJson('/decide', $this->login('S-1', 3, false))->assertStatus(200)->assertExactJson($this->ack());
        $this->postJson('/decide', $this->login('S-1', 2, false))
            ->assertStatus(409)->assertExactJson(['error' => 'STALE_SEQ']);

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'GIVEN_UP']);
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-1', 'next_expected_seq' => 4]);
    }

    public function test_multi_gap_give_up_advances_cursor_and_processes_waiter(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules(), null, 5, 30))->assertStatus(200);

        $this->postJson('/decide', $this->login('S-1', 4, false))->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'GIVEN_UP']);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 3, 'status' => 'GIVEN_UP']);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 4, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-1', 'next_expected_seq' => 5]);

        $this->postJson('/decide', $this->login('S-1', 5, true))->assertStatus(200)->assertExactJson($this->ack());
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 5, 'status' => 'COMPLETED']);
    }

    public function test_money_in_credits_even_when_account_is_frozen(): void
    {
        $rules = $this->rules([[
            'id' => 'R-DECL', 'priority' => 10, 'enabled' => true,
            'text' => "If the amount is at least 5000 Taka, then decline it as account takeover, freeze the account, and don't check any further rules.",
        ]]);
        $this->postJson('/decide', $this->start('S-1', $rules))->assertStatus(200);

        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'DECLINE', 'reason_codes' => ['ACCOUNT_TAKEOVER']]);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'is_frozen' => 1]);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 3,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'SALARY_CREDIT', 'customer' => $this->customer(),
            'account_id' => 'A-113', 'amount' => 10000, 'source' => 'ACME',
        ])->assertStatus(200)->assertJson([
            'decision' => 'APPROVE', 'reason_codes' => ['NONE'], 'balance_after' => 90000,
        ]);

        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 90000, 'is_frozen' => 1,
        ]);
    }

    public function test_failed_rules_update_keeps_prior_ruleset_and_consumes_seq(): void
    {
        $rules = $this->rules([[
            'id' => 'R-DECL', 'priority' => 10, 'enabled' => true,
            'text' => "If the amount is at least 5000 Taka, then decline it as account takeover, freeze the account, and don't check any further rules.",
        ]]);
        $this->postJson('/decide', $this->start('S-1', $rules))->assertStatus(200);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 2,
            'received_at' => '2026-12-10T22:50:00+06:00', 'ts' => '2026-12-10T22:50:00+06:00',
            'type' => 'RULES_UPDATE',
            'rules' => $this->rules([[
                'id' => 'BAD', 'priority' => 1, 'enabled' => true,
                'text' => 'If the amount is at least 1000 Taka',
            ]]),
        ])->assertStatus(422)->assertExactJson(['error' => 'COMPILATION_FAILED']);

        $this->assertDatabaseHas('session_events', ['session_id' => 'S-1', 'seq' => 2, 'status' => 'FAILED_COMPILATION']);
        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-1', 'next_expected_seq' => 3]);

        // The prior (decline + freeze) ruleset is still active.
        $this->postJson('/decide', $this->transfer('S-1', 3, 5000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'DECLINE', 'reason_codes' => ['ACCOUNT_TAKEOVER']]);
    }

    public function test_failed_session_start_creates_default_only_session(): void
    {
        $badRules = $this->rules([[
            'id' => 'BAD', 'priority' => 1, 'enabled' => true,
            'text' => 'If the amount is at least 1000 Taka',
        ]]);

        $this->postJson('/decide', $this->start('S-1', $badRules))
            ->assertStatus(422)->assertExactJson(['error' => 'COMPILATION_FAILED']);

        $this->assertDatabaseHas('night_sessions', [
            'session_id' => 'S-1', 'active_ruleset_id' => null, 'default_decision' => 'APPROVE',
        ]);

        // Only the ruleset default applies.
        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'APPROVE', 'balance_after' => 75000]);
        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 75000,
        ]);
    }

    public function test_fraud_verdict_on_approved_transfer_flags_counterparty_without_moving_money(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules()))->assertStatus(200);
        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'APPROVE', 'balance_after' => 75000]);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 3,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'ANALYST_VERDICT', 'ref_seq' => 2, 'verdict' => 'FRAUD',
        ])->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 75000, 'reserved_balance' => 0,
        ]);
        $this->assertDatabaseHas('confirmed_fraud_counterparties', [
            'session_id' => 'S-1', 'counterparty_account_id' => 'X-771', 'confirmed_by_seq' => 3,
        ]);
        $this->assertDatabaseCount('account_holds', 0);
    }

    public function test_analyst_verdict_with_missing_ref_seq_is_a_noop(): void
    {
        $this->postJson('/decide', $this->start('S-1', $this->noRules()))->assertStatus(200);
        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))->assertStatus(200);

        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 3,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'ANALYST_VERDICT', 'ref_seq' => 99, 'verdict' => 'FRAUD',
        ])->assertStatus(200)->assertExactJson($this->ack());

        $this->assertDatabaseHas('session_accounts', [
            'session_id' => 'S-1', 'account_id' => 'A-113', 'available_balance' => 75000, 'reserved_balance' => 0,
        ]);
        $this->assertDatabaseCount('confirmed_fraud_counterparties', 0);
        $this->assertDatabaseCount('account_holds', 0);
    }

    public function test_sessions_are_isolated_for_freeze_and_fraud_flags(): void
    {
        $freezeRules = $this->rules([[
            'id' => 'R-DECL', 'priority' => 10, 'enabled' => true,
            'text' => "If the amount is at least 5000 Taka, then decline it as account takeover, freeze the account, and don't check any further rules.",
        ]]);

        $this->postJson('/decide', $this->start('S-1', $freezeRules))->assertStatus(200);
        $this->postJson('/decide', $this->transfer('S-1', 2, 5000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'DECLINE']);
        $this->postJson('/decide', [
            'session_id' => 'S-1', 'seq' => 3,
            'received_at' => '2026-12-10T23:30:00+06:00', 'ts' => '2026-12-10T23:30:00+06:00',
            'type' => 'ANALYST_VERDICT', 'ref_seq' => 2, 'verdict' => 'FRAUD',
        ])->assertStatus(200)->assertExactJson($this->ack());

        // Same account/customer/payee in another session must be untouched.
        $this->postJson('/decide', $this->start('S-2', $this->noRules()))->assertStatus(200);
        $this->postJson('/decide', $this->transfer('S-2', 2, 5000, 'NPSB'))
            ->assertStatus(200)->assertJson(['decision' => 'APPROVE', 'balance_after' => 75000]);

        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-1', 'account_id' => 'A-113', 'is_frozen' => 1]);
        $this->assertDatabaseHas('session_accounts', ['session_id' => 'S-2', 'account_id' => 'A-113', 'is_frozen' => 0, 'available_balance' => 75000]);
        $this->assertDatabaseHas('confirmed_fraud_counterparties', ['session_id' => 'S-1', 'counterparty_account_id' => 'X-771']);
        $this->assertDatabaseMissing('confirmed_fraud_counterparties', ['session_id' => 'S-2', 'counterparty_account_id' => 'X-771']);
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
     * @param list<array<string,mixed>> $rules
     * @return array<string,mixed>
     */
    private function rules(array $rules): array
    {
        return ['version' => 'R-1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => $rules];
    }

    /**
     * @param array<string,mixed> $rules
     * @param list<array<string,mixed>>|null $accounts
     * @return array<string,mixed>
     */
    private function start(string $sessionId, array $rules, ?array $accounts = null, int $holdCapacity = 5, int $gapTimeoutMs = 1500): array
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
                'accounts' => $accounts ?? [['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => 80000]],
                'rules' => $rules,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function transfer(string $sessionId, int $seq, int $amount, string $rail, string $ts = '2026-12-10T23:20:00+06:00', string $counterparty = 'X-771'): array
    {
        return [
            'session_id' => $sessionId, 'seq' => $seq,
            'received_at' => $ts, 'ts' => $ts,
            'type' => 'TRANSFER', 'customer' => $this->customer(),
            'account_id' => 'A-113', 'rail' => $rail, 'device_id' => 'D-ff02', 'geo' => 'Dhaka',
            'counterparty' => ['account_id' => $counterparty, 'bank' => 'Eastern Bank', 'name' => 'Rakib Traders', 'first_seen' => null],
            'amount' => $amount, 'memo' => 'invest bonus',
        ];
    }

    /** @return array<string,mixed> */
    private function nightZeroStart(): array
    {
        return $this->start('S-014', [
            'version' => 'R-1',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [[
                'id' => 'R-ATO-02', 'priority' => 10, 'enabled' => true,
                'text' => "If the customer's SIM was swapped 60 minutes ago or less, and it's a transfer to a payee they have never paid before, and on top of both of those either the amount is 50000 Taka or more or the account has already sent 1 or more outgoing payments (transfers, MFS cash-outs, card payments or bill payments) in the 10 minutes before this one, then decline it as an account takeover, freeze the account, and don't check any further rules.",
            ]],
        ]);
    }

    /** @return array<string,mixed> */
    private function nightZeroR2(): array
    {
        return [
            'version' => 'R-2',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [
                [
                    'id' => 'R-ATO-02', 'priority' => 10, 'enabled' => true,
                    'text' => "Decline it as an account takeover and freeze the account when three things come together: the customer's latest SIM swap was 60 minutes ago or less, it's a transfer to a payee this customer has never paid before, and either the amount is at least 50000 Taka or this account already made at least 1 outgoing payment (a transfer, MFS cash-out, card payment or bill payment) in the 10 minutes before this one. Once that matches, don't check any further rules.",
                ],
                [
                    'id' => 'R-ATO-03', 'priority' => 20, 'enabled' => true,
                    'text' => "If the customer has failed to log in 2 or more times in the 45 minutes before this event, and their SIM was swapped 60 minutes ago or less, hold it for the analysts as an account takeover, and keep checking the rest.",
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function nightZeroTransfer(): array
    {
        return [
            'session_id' => 'S-014', 'seq' => 6,
            'received_at' => '2026-12-10T23:20:03+06:00', 'ts' => '2026-12-10T23:20:00+06:00',
            'type' => 'TRANSFER', 'customer' => $this->customer(),
            'account_id' => 'A-113', 'rail' => 'NPSB', 'device_id' => 'D-ff02', 'geo' => 'Dhaka',
            'counterparty' => ['account_id' => 'X-771', 'bank' => 'Eastern Bank', 'name' => 'Rakib Traders', 'first_seen' => null],
            'amount' => 15000, 'memo' => 'invest bonus',
        ];
    }
}
