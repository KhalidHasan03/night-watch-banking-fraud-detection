<?php

namespace Tests\Feature;

use App\Domain\Evaluation\FeatureCalculator;
use App\Support\DhakaClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeatureCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private int $tsEpoch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tsEpoch = DhakaClock::toEpochSeconds('2026-12-10T22:30:00+06:00');
        $this->makeSession('S-1');
    }

    public function test_window_edges_are_inclusive_and_scope_to_session_account_type_and_completed(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 1800, ['account_id' => 'A-1']);
        $this->event('S-1', 2, 'TRANSFER', $this->tsEpoch - 1801, ['account_id' => 'A-1']);
        $this->event('S-1', 3, 'MFS_CASHOUT', $this->tsEpoch, ['account_id' => 'A-1']);
        $this->event('S-1', 4, 'TRANSFER', $this->tsEpoch + 1, ['account_id' => 'A-1']);
        $this->event('S-1', 5, 'LOGIN', $this->tsEpoch - 10, ['account_id' => 'A-1']);
        $this->event('S-1', 6, 'TRANSFER', $this->tsEpoch - 10, ['account_id' => 'A-2']);
        $this->event('S-1', 7, 'TRANSFER', $this->tsEpoch - 10, ['account_id' => 'A-1', 'status' => 'WAITING']);
        $this->makeSession('S-2');
        $this->event('S-2', 8, 'TRANSFER', $this->tsEpoch - 10, ['account_id' => 'A-1']);

        $out = $this->calc($this->currentEvent(), ['f.out_count_30m']);

        $this->assertSame(2, $out['f.out_count_30m']);
    }

    public function test_include_current_sum_only_adds_matching_current_event(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 60, ['account_id' => 'A-1', 'amount' => 2000]);
        $this->event('S-1', 2, 'MFS_CASHOUT', $this->tsEpoch - 30, ['account_id' => 'A-1', 'amount' => 500]);

        $out = $this->calc($this->currentEvent(['amount' => 1000]), ['f.out_sum_30m', 'f.out_sum_30m_inc']);
        $this->assertSame(2500, $out['f.out_sum_30m']);
        $this->assertSame(3500, $out['f.out_sum_30m_inc']);

        $wrongType = $this->calc(
            $this->currentEvent(['amount' => 1000, 'type' => 'LOGIN']),
            ['f.out_sum_30m_inc']
        );
        $this->assertSame(2500, $wrongType['f.out_sum_30m_inc']);
    }

    public function test_card_max_includes_current_only_when_requested(): void
    {
        $this->event('S-1', 1, 'CARD_TXN', $this->tsEpoch - 60, ['card_id' => 'C-1', 'amount' => 5000]);
        $this->event('S-1', 2, 'CARD_TXN', $this->tsEpoch - 30, ['card_id' => 'C-1', 'amount' => 9000]);

        $event = $this->currentEvent(['type' => 'CARD_TXN', 'card_id' => 'C-1', 'amount' => 12000]);
        $out = $this->calc($event, ['f.card_max_120m', 'f.card_max_30m']);

        $this->assertSame(12000, $out['f.card_max_120m']);
        $this->assertSame(9000, $out['f.card_max_30m']);
    }

    public function test_distinct_counterparty_senders_includes_current_when_requested(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 100, ['counterparty_account_id' => 'CP-1', 'account_id' => 'A-x']);
        $this->event('S-1', 2, 'TRANSFER', $this->tsEpoch - 90, ['counterparty_account_id' => 'CP-1', 'account_id' => 'A-x']);
        $this->event('S-1', 3, 'TRANSFER', $this->tsEpoch - 80, ['counterparty_account_id' => 'CP-1', 'account_id' => 'A-y']);
        $this->event('S-1', 4, 'TRANSFER', $this->tsEpoch - 70, ['counterparty_account_id' => 'CP-2', 'account_id' => 'A-z']);

        $event = $this->currentEvent(['account_id' => 'A-w', 'counterparty' => ['account_id' => 'CP-1']]);
        $out = $this->calc($event, ['f.senders_to_cp_60m', 'f.payers_60m', 'f.senders_15m']);

        $this->assertSame(3, $out['f.senders_to_cp_60m']);
        $this->assertSame(2, $out['f.payers_60m']);
        $this->assertSame(3, $out['f.senders_15m']);
    }

    public function test_last_field_features_pick_highest_seq_matching_type(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 100, ['account_id' => 'A-1', 'memo' => 'first']);
        $this->event('S-1', 2, 'TRANSFER', $this->tsEpoch - 90, ['account_id' => 'A-1', 'memo' => 'second']);
        $this->event('S-1', 3, 'MFS_CASHOUT', $this->tsEpoch - 80, ['account_id' => 'A-1', 'memo' => 'cash']);
        $this->event('S-1', 4, 'CARD_TXN', $this->tsEpoch - 70, ['account_id' => 'A-1', 'memo' => 'card']);
        $this->event('S-1', 5, 'PASSWORD_RESET', $this->tsEpoch - 60, ['customer_id' => 'C-1', 'reset_method' => 'otp']);
        $this->event('S-1', 6, 'PASSWORD_RESET', $this->tsEpoch - 50, ['customer_id' => 'C-1', 'reset_method' => 'security_question']);
        $this->event('S-1', 7, 'DEVICE_CHANGE', $this->tsEpoch - 40, ['customer_id' => 'C-1', 'new_device_id' => 'D-1']);
        $this->event('S-1', 8, 'DEVICE_CHANGE', $this->tsEpoch - 30, ['customer_id' => 'C-1', 'new_device_id' => 'D-2']);

        $event = $this->currentEvent(['account_id' => 'A-1', 'customer' => ['id' => 'C-1']]);
        $out = $this->calc($event, ['f.last_memo', 'f.last_out_memo', 'f.last_reset_method', 'f.new_device']);

        $this->assertSame('second', $out['f.last_memo']);
        $this->assertSame('cash', $out['f.last_out_memo']);
        $this->assertSame('security_question', $out['f.last_reset_method']);
        $this->assertSame('D-2', $out['f.new_device']);
    }

    public function test_last_memo_returns_null_when_latest_transfer_has_no_memo(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 100, ['account_id' => 'A-1', 'memo' => 'old']);
        $this->event('S-1', 2, 'TRANSFER', $this->tsEpoch - 90, ['account_id' => 'A-1', 'memo' => null]);

        $out = $this->calc($this->currentEvent(['account_id' => 'A-1']), ['f.last_memo']);

        $this->assertNull($out['f.last_memo']);
    }

    public function test_mins_since_out_floors_positive_and_orders_by_seq(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 125, ['account_id' => 'A-1']);
        $out = $this->calc($this->currentEvent(['account_id' => 'A-1']), ['f.mins_since_out']);
        $this->assertSame(2, $out['f.mins_since_out']);

        $this->event('S-1', 5, 'TRANSFER', $this->tsEpoch - 300, ['account_id' => 'A-1']);
        $out2 = $this->calc($this->currentEvent(['account_id' => 'A-1']), ['f.mins_since_out']);
        $this->assertSame(5, $out2['f.mins_since_out']);
    }

    public function test_mins_since_out_rounds_negative_differences_up_in_magnitude(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 600, ['account_id' => 'A-1']);
        $this->event('S-1', 2, 'TRANSFER', $this->tsEpoch + 90, ['account_id' => 'A-1']);

        $out = $this->calc($this->currentEvent(['account_id' => 'A-1']), ['f.mins_since_out']);

        $this->assertSame(-2, $out['f.mins_since_out']);
    }

    public function test_extra_filters_narrow_amount_and_success_predicates(): void
    {
        $this->event('S-1', 1, 'TRANSFER', $this->tsEpoch - 100, ['account_id' => 'A-1', 'amount' => 1000, 'counterparty_first_seen_null' => 1]);
        $this->event('S-1', 2, 'TRANSFER', $this->tsEpoch - 90, ['account_id' => 'A-1', 'amount' => 5000, 'counterparty_first_seen_null' => 0]);
        $this->event('S-1', 3, 'MFS_CASHOUT', $this->tsEpoch - 80, ['account_id' => 'A-1', 'amount' => 700, 'counterparty_first_seen_null' => 1]);

        $this->event('S-1', 4, 'LOGIN', $this->tsEpoch - 70, ['device_id' => 'D-1', 'login_success' => 0]);
        $this->event('S-1', 5, 'LOGIN', $this->tsEpoch - 60, ['device_id' => 'D-1', 'login_success' => 1]);
        $this->event('S-1', 6, 'LOGIN', $this->tsEpoch - 50, ['device_id' => 'D-2', 'login_success' => 0]);

        $this->event('S-1', 7, 'CARD_TXN', $this->tsEpoch - 40, ['card_id' => 'C-1', 'amount' => 100]);
        $this->event('S-1', 8, 'CARD_TXN', $this->tsEpoch - 30, ['card_id' => 'C-1', 'amount' => 101]);
        $this->event('S-1', 9, 'CARD_TXN', $this->tsEpoch - 20, ['card_id' => 'C-1', 'amount' => 50]);

        $event = $this->currentEvent(['account_id' => 'A-1', 'device_id' => 'D-1', 'card_id' => 'C-1']);
        $out = $this->calc($event, ['f.out_new_sum_90m', 'f.dev_fail_30m', 'f.small_card_10m']);

        $this->assertSame(1000, $out['f.out_new_sum_90m']);
        $this->assertSame(1, $out['f.dev_fail_30m']);
        $this->assertSame(2, $out['f.small_card_10m']);
    }

    public function test_entity_features_return_null_when_key_column_missing(): void
    {
        $out = $this->calc(
            $this->currentEvent(['account_id' => null]),
            ['f.out_count_30m', 'f.agents_90m', 'f.mins_since_out']
        );
        $this->assertSame(['f.out_count_30m' => null, 'f.agents_90m' => null, 'f.mins_since_out' => null], $out);

        $out2 = $this->calc(
            $this->currentEvent(['customer' => []]),
            ['f.failed_logins_20m', 'f.devices_60m']
        );
        $this->assertSame(['f.failed_logins_20m' => null, 'f.devices_60m' => null], $out2);

        $out3 = $this->calc($this->currentEvent(['card_id' => null]), ['f.card_30m']);
        $this->assertSame(['f.card_30m' => null], $out3);
    }

    public function test_collects_only_f_prefixed_unique_features_and_returns_null_without_context(): void
    {
        $out = $this->calc(
            $this->currentEvent(),
            ['not.a.feature', 'f.out_count_30m', 'f.out_count_30m', 'f.unknown_feature']
        );
        $this->assertArrayHasKey('f.out_count_30m', $out);
        $this->assertArrayHasKey('f.unknown_feature', $out);
        $this->assertNull($out['f.unknown_feature']);
        $this->assertArrayNotHasKey('not.a.feature', $out);
        $this->assertCount(2, $out);

        $missing = $this->calc(['type' => 'TRANSFER'], ['f.out_count_30m']);
        $this->assertSame(['f.out_count_30m' => null], $missing);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function currentEvent(array $overrides = []): array
    {
        return array_merge([
            'session_id' => 'S-1',
            'seq' => 100,
            'ts' => '2026-12-10T22:30:00+06:00',
            'type' => 'TRANSFER',
            'account_id' => 'A-1',
        ], $overrides);
    }

    /** @param array<string,mixed> $event @param list<string> $features @return array<string,mixed> */
    private function calc(array $event, array $features): array
    {
        return (new FeatureCalculator())->compute($event, $features);
    }

    private function makeSession(string $sessionId): void
    {
        if (DB::table('night_sessions')->where('session_id', $sessionId)->exists()) {
            return;
        }

        DB::table('night_sessions')->insert([
            'session_id' => $sessionId,
            'night_start_epoch' => $this->tsEpoch - 3600,
            'night_end_epoch' => $this->tsEpoch + 3600,
            'hold_capacity_per_hour' => 5,
            'gap_timeout_ms' => 1500,
            'next_expected_seq' => 1,
            'active_ruleset_id' => null,
            'default_decision' => 'APPROVE',
            'default_reason' => 'NONE',
            'status' => 'ACTIVE',
        ]);
    }

    /** @param array<string,mixed> $columns */
    private function event(string $sessionId, int $seq, string $type, int $tsEpoch, array $columns = []): void
    {
        $this->makeSession($sessionId);

        DB::table('session_events')->insert(array_merge([
            'session_id' => $sessionId,
            'seq' => $seq,
            'event_type' => $type,
            'ts_epoch' => $tsEpoch,
            'payload_hash' => hash('sha256', $sessionId . ':' . $seq),
            'status' => 'COMPLETED',
            'first_seen_at_ms' => 0,
        ], $columns));
    }
}
