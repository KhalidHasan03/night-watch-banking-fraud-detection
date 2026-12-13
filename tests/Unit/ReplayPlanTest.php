<?php

namespace Tests\Unit;

use App\Support\ReplayPlan;
use PHPUnit\Framework\TestCase;

class ReplayPlanTest extends TestCase
{
    public function test_night_zero_plan_preserves_wave_order(): void
    {
        $steps = ReplayPlan::fromFile(dirname(__DIR__, 2).'/docs/Night_Watch_Night_0.json');

        $sequences = array_map(
            static fn (array $step): array => array_map(
                static fn (array $delivery): int => (int) $delivery['event']['seq'],
                $step['deliveries'],
            ),
            $steps,
        );

        $this->assertSame([
            [1],
            [2],
            [4, 3],
            [5],
            [6],
            [7],
        ], $sequences);
    }

    public function test_ooo_block_is_ordered_by_declared_wave_order(): void
    {
        $document = [
            'waves' => [
                ['kind' => 'ooo', 'order' => [5, 3, 4]],
            ],
            'deliveries' => [
                ['wave' => 'seq', 'event' => ['seq' => 1], 'status' => 200, 'body' => []],
                ['wave' => 'ooo', 'block' => 0, 'event' => ['seq' => 3], 'status' => 200, 'body' => []],
                ['wave' => 'ooo', 'block' => 0, 'event' => ['seq' => 4], 'status' => 200, 'body' => []],
                ['wave' => 'ooo', 'block' => 0, 'event' => ['seq' => 5], 'status' => 200, 'body' => []],
            ],
        ];

        $steps = ReplayPlan::fromArray($document);

        $this->assertCount(2, $steps);
        $this->assertSame([1], array_map(static fn (array $d): int => $d['event']['seq'], $steps[0]['deliveries']));
        $this->assertSame([5, 3, 4], array_map(static fn (array $d): int => $d['event']['seq'], $steps[1]['deliveries']));
    }
}
