<?php

namespace Tests\Unit;

use App\Domain\Evaluation\FactResolver;
use PHPUnit\Framework\TestCase;

class FactResolverTest extends TestCase
{
    private FactResolver $facts;

    protected function setUp(): void
    {
        $this->facts = new FactResolver();
    }

    public function test_reads_event_paths_and_returns_null_when_absent(): void
    {
        $event = ['type' => 'TRANSFER', 'counterparty' => ['account_id' => 'X-771', 'first_seen' => null]];

        $this->assertSame('X-771', $this->facts->resolve('event.counterparty.account_id', $event, []));
        $this->assertNull($this->facts->resolve('event.counterparty.first_seen', $event, []));
        $this->assertNull($this->facts->resolve('event.missing.path', $event, []));
        $this->assertNull($this->facts->resolve('__unsupported:risk score', $event, []));
    }

    public function test_account_balance_and_context_facts(): void
    {
        $context = [
            'available_balance' => 65000,
            'counterparty_confirmed_fraud' => true,
            'mins_since_beneficiary_add' => 12,
        ];

        $this->assertSame(65000, $this->facts->resolve('account.balance', [], $context));
        $this->assertTrue($this->facts->resolve('counterparty.confirmed_fraud', [], $context));
        $this->assertSame(12, $this->facts->resolve('counterparty.mins_since_beneficiary_add', [], $context));
        $this->assertNull($this->facts->resolve('account.balance', [], []));
    }

    public function test_txn_hour_uses_dhaka_clock_across_midnight(): void
    {
        $this->assertSame(23, $this->facts->resolve('txn.hour', ['ts' => '2026-12-10T23:59:59+06:00'], []));
        $this->assertSame(0, $this->facts->resolve('txn.hour', ['ts' => '2026-12-11T00:00:00+06:00'], []));
        $this->assertNull($this->facts->resolve('txn.hour', ['ts' => 'not-a-time'], []));
        $this->assertNull($this->facts->resolve('txn.hour', [], []));
    }

    public function test_geo_is_home(): void
    {
        $home = ['geo' => 'Rajshahi', 'customer' => ['home_geo' => 'Rajshahi']];
        $away = ['geo' => 'Dhaka', 'customer' => ['home_geo' => 'Rajshahi']];

        $this->assertTrue($this->facts->resolve('txn.geo_is_home', $home, []));
        $this->assertFalse($this->facts->resolve('txn.geo_is_home', $away, []));
        $this->assertNull($this->facts->resolve('txn.geo_is_home', ['geo' => 'Dhaka'], []));
    }

    public function test_amount_pct_of_monthly_avg_handles_zero_average(): void
    {
        $event = ['amount' => 10000, 'customer' => ['avg_monthly_out' => 30000]];
        $this->assertSame(33, $this->facts->resolve('txn.amount_pct_of_monthly_avg', $event, []));

        $zeroAvg = ['amount' => 10000, 'customer' => ['avg_monthly_out' => 0]];
        $this->assertSame(1000000, $this->facts->resolve('txn.amount_pct_of_monthly_avg', $zeroAvg, []));

        $nonInt = ['amount' => '10000', 'customer' => ['avg_monthly_out' => 30000]];
        $this->assertNull($this->facts->resolve('txn.amount_pct_of_monthly_avg', $nonInt, []));
    }

    public function test_counterparty_is_new_only_for_transfers(): void
    {
        $new = ['type' => 'TRANSFER', 'counterparty' => ['first_seen' => null]];
        $known = ['type' => 'TRANSFER', 'counterparty' => ['first_seen' => '2026-12-01']];
        $missing = ['type' => 'TRANSFER', 'counterparty' => ['account_id' => 'X-771']];
        $notTransfer = ['type' => 'LOGIN', 'counterparty' => ['first_seen' => null]];

        $this->assertTrue($this->facts->resolve('counterparty.is_new', $new, []));
        $this->assertFalse($this->facts->resolve('counterparty.is_new', $known, []));
        $this->assertNull($this->facts->resolve('counterparty.is_new', $missing, []));
        $this->assertNull($this->facts->resolve('counterparty.is_new', $notTransfer, []));
    }

    public function test_first_seen_days_uses_dhaka_calendar(): void
    {
        $event = [
            'type' => 'TRANSFER', 'ts' => '2026-12-10T23:20:00+06:00',
            'counterparty' => ['account_id' => 'X-771', 'first_seen' => '2026-12-01'],
        ];
        $this->assertSame(9, $this->facts->resolve('counterparty.first_seen_days', $event, []));

        $event['counterparty']['first_seen'] = null;
        $this->assertNull($this->facts->resolve('counterparty.first_seen_days', $event, []));
    }

    public function test_unknown_fact_returns_null(): void
    {
        $this->assertNull($this->facts->resolve('risk.score', [], []));
    }
}
