<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_required_tables_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasTable('night_sessions'));
        $this->assertTrue(Schema::hasTable('session_accounts'));
        $this->assertTrue(Schema::hasTable('rulesets'));
        $this->assertTrue(Schema::hasTable('session_events'));
        $this->assertTrue(Schema::hasTable('account_holds'));
        $this->assertTrue(Schema::hasTable('hold_hour_usage'));
        $this->assertTrue(Schema::hasTable('confirmed_fraud_counterparties'));
        $this->assertTrue(Schema::hasTable('ledger_entries'));

        $this->assertTrue(Schema::hasColumns('night_sessions', [
            'session_id', 'night_start_epoch', 'night_end_epoch', 'hold_capacity_per_hour', 'gap_timeout_ms',
            'next_expected_seq', 'active_ruleset_id', 'default_decision', 'default_reason', 'status', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('session_events', [
            'id', 'session_id', 'seq', 'event_type', 'ts_epoch', 'ts_iso', 'dhaka_date', 'dhaka_hour_bucket',
            'payload_hash', 'status', 'first_seen_at_ms', 'lease_expires_at_ms', 'http_status', 'response_json',
            'decision', 'customer_id', 'account_id', 'amount', 'rail', 'device_id', 'card_id', 'agent_id',
            'counterparty_account_id', 'counterparty_first_seen_null', 'login_success', 'memo', 'reset_method',
            'new_device_id', 'beneficiary_account_id', 'raw_payload_json',
        ]));

        $this->assertTrue(Schema::hasColumns('session_accounts', [
            'session_id', 'account_id', 'customer_id', 'opening_balance', 'available_balance', 'reserved_balance', 'is_frozen', 'frozen_at_seq',
        ]));
        $this->assertTrue(Schema::hasColumns('rulesets', [
            'id', 'session_id', 'seq', 'version', 'default_decision', 'default_reason', 'compiled_rules_json', 'required_facts_json', 'compilation_status', 'error_detail',
        ]));
        $this->assertTrue(Schema::hasColumns('account_holds', [
            'session_id', 'seq', 'account_id', 'event_type', 'rail', 'counterparty_account_id', 'amount', 'dhaka_hour_bucket', 'status', 'resolved_by_seq',
        ]));
        $this->assertTrue(Schema::hasColumns('hold_hour_usage', ['session_id', 'dhaka_hour_bucket', 'used_count']));
        $this->assertTrue(Schema::hasColumns('confirmed_fraud_counterparties', ['session_id', 'counterparty_account_id', 'confirmed_by_seq']));
        $this->assertTrue(Schema::hasColumns('ledger_entries', [
            'id', 'session_id', 'seq', 'account_id', 'entry_type', 'amount', 'available_balance_after', 'created_at',
        ]));
    }

    public function test_expected_indexes_exist(): void
    {
        $indexes = fn (string $table) => collect(DB::select("SHOW INDEX FROM `{$table}`"))
            ->pluck('Key_name')
            ->unique()
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(['PRIMARY', 'idx_accounts_session_customer'], $indexes('session_accounts'));
        $this->assertEqualsCanonicalizing(['PRIMARY', 'uk_rulesets_session_seq'], $indexes('rulesets'));
        $this->assertContains('uk_session_seq', $indexes('session_events'));
        $this->assertContains('idx_seq_status', $indexes('session_events'));
        $this->assertContains('idx_feat_account', $indexes('session_events'));
        $this->assertContains('idx_feat_customer', $indexes('session_events'));
        $this->assertContains('idx_feat_card', $indexes('session_events'));
        $this->assertContains('idx_feat_device', $indexes('session_events'));
        $this->assertContains('idx_feat_cp', $indexes('session_events'));
        $this->assertContains('idx_ledger_session_acc', $indexes('ledger_entries'));
        $this->assertContains('idx_ledger_session_seq', $indexes('ledger_entries'));
    }

    public function test_foreign_keys_and_types_are_enforced(): void
    {
        DB::table('night_sessions')->insert([
            'session_id' => 'S-001',
            'night_start_epoch' => 1796863800,
            'night_end_epoch' => 1796883600,
            'hold_capacity_per_hour' => 5,
            'gap_timeout_ms' => 1500,
            'next_expected_seq' => 1,
            'active_ruleset_id' => null,
            'default_decision' => 'APPROVE',
            'default_reason' => 'NONE',
            'status' => 'ACTIVE',
        ]);

        DB::table('session_accounts')->insert([
            'session_id' => 'S-001',
            'account_id' => 'A-113',
            'customer_id' => 'C-113',
            'opening_balance' => 80000,
            'available_balance' => 80000,
            'reserved_balance' => 0,
            'is_frozen' => 0,
            'frozen_at_seq' => null,
        ]);

        $rulesetId = DB::table('rulesets')->insertGetId([
            'session_id' => 'S-001',
            'seq' => 1,
            'version' => 'R-1',
            'default_decision' => 'APPROVE',
            'default_reason' => 'NONE',
            'compiled_rules_json' => json_encode([]),
            'required_facts_json' => json_encode([]),
            'compilation_status' => 'COMPILED',
            'error_detail' => null,
        ]);

        DB::table('night_sessions')->where('session_id', 'S-001')->update(['active_ruleset_id' => $rulesetId]);
        DB::table('session_events')->insert([
            'session_id' => 'S-001',
            'seq' => 1,
            'event_type' => 'SESSION_START',
            'ts_epoch' => 1796863800,
            'ts_iso' => '2026-12-10T22:30:00+06:00',
            'dhaka_date' => '2026-12-10',
            'dhaka_hour_bucket' => '2026-12-10T22',
            'payload_hash' => str_repeat('a', 64),
            'status' => 'COMPLETED',
            'first_seen_at_ms' => 1796863800000,
            'lease_expires_at_ms' => null,
            'http_status' => 200,
            'response_json' => json_encode(['decision' => 'ACK']),
            'decision' => 'ACK',
            'raw_payload_json' => json_encode(['type' => 'SESSION_START']),
        ]);

        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-001', 'active_ruleset_id' => $rulesetId]);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-001', 'seq' => 1, 'status' => 'COMPLETED']);
        $column = collect(DB::select("SHOW COLUMNS FROM `session_events` LIKE 'response_json'"))->first();
        $this->assertNotNull($column);
        $this->assertSame('mediumblob', strtolower((string) $column->Type));

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('session_accounts')->insert([
            'session_id' => 'NOPE',
            'account_id' => 'A-X',
            'customer_id' => 'C-X',
            'opening_balance' => 1,
            'available_balance' => 1,
            'reserved_balance' => 0,
            'is_frozen' => 0,
            'frozen_at_seq' => null,
        ]);
    }
}
