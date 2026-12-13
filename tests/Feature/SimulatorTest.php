<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SimulatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_event_is_processed_through_the_simulator(): void
    {
        $event = [
            'session_id' => 'S-SIM', 'seq' => 1,
            'received_at' => '2026-12-10T22:30:00+06:00', 'ts' => '2026-12-10T22:30:00+06:00',
            'type' => 'SESSION_START',
            'config' => [
                'night_start' => '2026-12-10T22:30:00+06:00',
                'night_end' => '2026-12-11T04:00:00+06:00',
                'hold_capacity_per_hour' => 5,
                'gap_timeout_ms' => 1500,
                'accounts' => [['account_id' => 'A-113', 'customer_id' => 'C-113', 'balance' => 80000]],
                'rules' => ['version' => 'R-1', 'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'], 'rules' => []],
            ],
        ];

        $this->post(route('simulator.event'), ['payload' => json_encode($event)])
            ->assertRedirect(route('simulator.index'))
            ->assertSessionHas('sim_result');

        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-SIM', 'status' => 'ACTIVE']);
        $this->assertDatabaseHas('session_events', ['session_id' => 'S-SIM', 'seq' => 1, 'status' => 'COMPLETED']);
    }

    public function test_invalid_payload_reports_error_result(): void
    {
        $this->post(route('simulator.event'), ['payload' => '{"session_id":"S-BAD","seq":1,"type":"NOPE"}'])
            ->assertRedirect(route('simulator.index'))
            ->assertSessionHas('sim_result');

        $this->assertDatabaseCount('night_sessions', 0);
    }

    public function test_run_night0_replays_every_delivery(): void
    {
        $this->post(route('simulator.night0'), ['session_id' => 'S-TEST'])
            ->assertRedirect(route('simulator.index'))
            ->assertSessionHas('sim_result');

        $this->assertDatabaseHas('night_sessions', ['session_id' => 'S-TEST']);
        $this->assertSame(7, DB::table('session_events')->where('session_id', 'S-TEST')->count());
        $this->assertDatabaseHas('session_events', [
            'session_id' => 'S-TEST', 'seq' => 6, 'status' => 'COMPLETED', 'decision' => 'HOLD',
        ]);
        $this->assertDatabaseHas('account_holds', ['session_id' => 'S-TEST', 'seq' => 6, 'status' => 'OPEN']);

        $this->get('/sessions/S-TEST')->assertOk()->assertSee('S-TEST');
    }
}
