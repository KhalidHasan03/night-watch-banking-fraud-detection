<?php

namespace App\Support;

final class ReplayPlan
{
    /**
     * Build ordered execution steps from a Night payload.
     *
     * Each step is `['deliveries' => list<array>]`. A step with more than one
     * delivery must be sent concurrently; single-delivery steps are sent in
     * sequence. `wave = "ooo"` deliveries sharing a `block` are grouped into a
     * single concurrent step, ordered by the matching `waves[].order` list.
     *
     * @param array<string,mixed> $document
     * @return list<array{deliveries:list<array<string,mixed>>}>
     */
    public static function fromArray(array $document): array
    {
        $deliveries = $document['deliveries'] ?? [];
        $blockOrders = self::blockOrders($document['waves'] ?? []);

        $blocks = [];
        foreach ($deliveries as $index => $delivery) {
            $block = $delivery['block'] ?? null;
            if (($delivery['wave'] ?? 'seq') === 'ooo' && is_int($block)) {
                $blocks[$block][] = $index;
            }
        }

        $emitted = [];
        $steps = [];

        foreach ($deliveries as $index => $delivery) {
            $wave = $delivery['wave'] ?? 'seq';
            $block = $delivery['block'] ?? null;

            if ($wave === 'ooo' && is_int($block) && isset($blocks[$block])) {
                if (isset($emitted[$block])) {
                    continue;
                }
                $emitted[$block] = true;
                $steps[] = ['deliveries' => self::orderBlock($blocks[$block], $deliveries, $blockOrders[$block] ?? [])];

                continue;
            }

            $steps[] = ['deliveries' => [$delivery]];
        }

        return $steps;
    }

    /**
     * @return list<array{deliveries:list<array<string,mixed>>}>
     */
    public static function fromFile(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Unable to read replay file: {$path}");
        }

        /** @var array<string,mixed> $document */
        $document = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return self::fromArray($document);
    }

    /**
     * @param array<int,mixed> $waves
     * @return array<int,list<int>>
     */
    private static function blockOrders(array $waves): array
    {
        $orders = [];
        foreach ($waves as $wave) {
            if (($wave['kind'] ?? null) !== 'ooo') {
                continue;
            }
            $order = $wave['order'] ?? [];
            $orders[count($orders)] = array_values(array_map('intval', $order));
        }

        return $orders;
    }

    /**
     * @param list<int> $indices
     * @param list<array<string,mixed>> $deliveries
     * @param list<int> $order
     * @return list<array<string,mixed>>
     */
    private static function orderBlock(array $indices, array $deliveries, array $order): array
    {
        $position = array_flip($order);
        $rank = static function (array $delivery) use ($position): int {
            $seq = (int) ($delivery['event']['seq'] ?? 0);

            return $position[$seq] ?? PHP_INT_MAX;
        };

        usort($indices, static function (int $a, int $b) use ($deliveries, $rank): int {
            $cmp = $rank($deliveries[$a]) <=> $rank($deliveries[$b]);

            return $cmp !== 0 ? $cmp : $a <=> $b;
        });

        return array_map(static fn (int $index): array => $deliveries[$index], $indices);
    }
}
