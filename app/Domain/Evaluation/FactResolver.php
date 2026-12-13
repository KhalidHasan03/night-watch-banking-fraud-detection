<?php

namespace App\Domain\Evaluation;

final class FactResolver
{
    /**
     * @param array<string,mixed> $event
     * @return mixed
     */
    public function getEventValue(array $event, string $path): mixed
    {
        $parts = explode('.', $path);
        $cur = $event;
        foreach ($parts as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return null;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }

    /**
     * @param array<string,mixed> $event
     * @param array<string,mixed> $context
     */
    public function resolve(string $fact, array $event, array $context): mixed
    {
        if (str_starts_with($fact, 'event.')) {
            return $this->getEventValue($event, substr($fact, 6));
        }
        if (str_starts_with($fact, '__unsupported:')) {
            return null;
        }

        return match ($fact) {
            'account.balance' => $context['available_balance'] ?? null,
            'txn.hour' => $this->txnHour($event),
            'txn.geo_is_home' => $this->geoIsHome($event),
            'txn.amount_pct_of_monthly_avg' => $this->amountPct($event),
            'counterparty.is_new' => $this->counterpartyIsNew($event),
            'counterparty.first_seen_days' => $this->firstSeenDays($event),
            'counterparty.confirmed_fraud' => $context['counterparty_confirmed_fraud'] ?? null,
            'counterparty.mins_since_beneficiary_add' => $context['mins_since_beneficiary_add'] ?? null,
            default => null,
        };
    }

    /** @param array<string,mixed> $event */
    private function txnHour(array $event): mixed
    {
        $ts = $event['ts'] ?? null;
        if (!is_string($ts)) return null;
        try { return (int) \App\Support\DhakaClock::parse($ts)->format('G'); } catch (\Throwable) { return null; }
    }

    /** @param array<string,mixed> $event */
    private function geoIsHome(array $event): mixed
    {
        $geo = $event['geo'] ?? null;
        $home = $event['customer']['home_geo'] ?? null;
        if (!is_string($geo) || !is_string($home)) return null;
        return $geo === $home;
    }

    /** @param array<string,mixed> $event */
    private function amountPct(array $event): mixed
    {
        $amount = $event['amount'] ?? null;
        $avg = $event['customer']['avg_monthly_out'] ?? null;
        if (!is_int($amount) || !is_int($avg)) return null;
        $den = max(1, $avg);
        return intdiv($amount * 100, $den);
    }

    /** @param array<string,mixed> $event */
    private function counterpartyIsNew(array $event): mixed
    {
        if (($event['type'] ?? null) !== 'TRANSFER') return null;
        $cp = $event['counterparty'] ?? null;
        if (!is_array($cp) || !array_key_exists('first_seen', $cp)) return null;
        return $cp['first_seen'] === null;
    }

    /** @param array<string,mixed> $event */
    private function firstSeenDays(array $event): mixed
    {
        if (($event['type'] ?? null) !== 'TRANSFER') return null;
        $cp = $event['counterparty'] ?? null;
        $ts = $event['ts'] ?? null;
        if (!is_array($cp) || !is_string($ts)) return null;
        $firstSeen = $cp['first_seen'] ?? null;
        if ($firstSeen === null) return null;
        if (!is_string($firstSeen)) return null;
        try { return \App\Support\DhakaClock::calendarDateDiffDays($ts, $firstSeen); } catch (\Throwable) { return null; }
    }
}