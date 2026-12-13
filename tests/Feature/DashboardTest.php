<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_empty_state(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Overview')
            ->assertSee('No events yet');
    }

    public function test_sessions_index_lists_a_created_session(): void
    {
        $this->postJson('/decide', $this->start('S-DASH'))->assertStatus(200);

        $this->get('/sessions')
            ->assertOk()
            ->assertSee('S-DASH');
    }

    public function test_session_detail_renders_for_existing_session(): void
    {
        $this->postJson('/decide', $this->start('S-DETAIL'))->assertStatus(200);

        $this->get('/sessions/S-DETAIL')
            ->assertOk()
            ->assertSee('S-DETAIL')
            ->assertSee('SESSION_START');
    }

    public function test_session_detail_is_404_for_unknown_session(): void
    {
        $this->get('/sessions/S-MISSING')->assertNotFound();
    }

    public function test_simulator_page_renders_presets(): void
    {
        $this->get('/simulator')
            ->assertOk()
            ->assertSee('Run Night 0')
            ->assertSee('TRANSFER');
    }

    public function test_auxiliary_pages_render(): void
    {
        $this->get('/rulesets')->assertOk();
        $this->get('/holds')->assertOk();
        $this->get('/fraud')->assertOk();
        $this->get('/ledger')->assertOk();
    }

    /** @return array<string,mixed> */
    private function start(string $sessionId): array
    {
        return [
            'session_id' => $sessionId, 'seq' => 1,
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
    }
}
