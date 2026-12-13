<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_endpoint_returns_ok_after_db_ping(): void
    {
        $response = $this->getJson('/health');

        $response->assertStatus(200);
        $response->assertExactJson(['status' => 'ok']);
    }
}
