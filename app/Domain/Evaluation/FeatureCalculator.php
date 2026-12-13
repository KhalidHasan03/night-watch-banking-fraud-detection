<?php

namespace App\Domain\Evaluation;

use App\Support\DhakaClock;
use Illuminate\Support\Facades\DB;

final class FeatureCalculator
{
    /**
     * @param array<string,mixed> $event
     * @param list<string> $features
     * @return array<string,mixed>
     */
    public function compute(array $event, array $features): array
    {
        $out = [];
        foreach (array_values(array_unique($features)) as $feature) {
            if (!is_string($feature) || !str_starts_with($feature, 'f.')) {
                continue;
            }
            $out[$feature] = $this->computeOne($feature, $event);
        }
        return $out;
    }

    /** @param array<string,mixed> $event */
    private function computeOne(string $feature, array $event): mixed
    {
        $sessionId = $event['session_id'] ?? null;
        $seq = $event['seq'] ?? null;
        $ts = $event['ts'] ?? null;
        if (!is_string($sessionId) || !is_int($seq) || !is_string($ts)) {
            return null;
        }
        $tsEpoch = DhakaClock::toEpochSeconds($ts);

        return match ($feature) {
            'f.agents_90m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 90, 'account_id', $event['account_id'] ?? null, ['MFS_CASHOUT'], 'agent_id', true, $event),
            'f.bills_20m' => $this->countRows($sessionId, $seq, $tsEpoch, 20, 'account_id', $event['account_id'] ?? null, ['BILL_PAY'], null, false),
            'f.card_30m' => $this->countRows($sessionId, $seq, $tsEpoch, 30, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], null, false),
            'f.card_cnt_5m' => $this->countRows($sessionId, $seq, $tsEpoch, 5, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], null, false),
            'f.card_count_10m' => $this->countRows($sessionId, $seq, $tsEpoch, 10, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], null, false),
            'f.card_max_120m' => $this->maxAmount($sessionId, $seq, $tsEpoch, 120, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], true, $event),
            'f.card_max_30m' => $this->maxAmount($sessionId, $seq, $tsEpoch, 30, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], false),
            'f.card_txn_15m' => $this->countRows($sessionId, $seq, $tsEpoch, 15, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], null, false),
            'f.cash_count_60m' => $this->countRows($sessionId, $seq, $tsEpoch, 60, 'customer_id', $event['customer']['id'] ?? null, ['MFS_CASHOUT'], null, false),
            'f.cash_max_45m' => $this->maxAmount($sessionId, $seq, $tsEpoch, 45, 'account_id', $event['account_id'] ?? null, ['MFS_CASHOUT'], false),
            'f.cashouts_10m' => $this->countRows($sessionId, $seq, $tsEpoch, 10, 'account_id', $event['account_id'] ?? null, ['MFS_CASHOUT'], null, false),
            'f.cp_senders_30m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 30, 'counterparty_account_id', $event['counterparty']['account_id'] ?? null, ['TRANSFER'], 'account_id', true, $event),
            'f.cust_amt_60m' => $this->sumAmount($sessionId, $seq, $tsEpoch, 60, 'customer_id', $event['customer']['id'] ?? null, ['TRANSFER', 'LOGIN'], null, false, true),
            'f.dev_big_60m' => $this->countRows($sessionId, $seq, $tsEpoch, 60, 'device_id', $event['device_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT'], null, false, 10000),
            'f.dev_fail_30m' => $this->countRows($sessionId, $seq, $tsEpoch, 30, 'device_id', $event['device_id'] ?? null, ['LOGIN'], null, false, null, ['login_success' => 0]),
            'f.dev_people_60m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 60, 'device_id', $event['device_id'] ?? null, ['LOGIN', 'TRANSFER'], 'customer_id', false),
            'f.devices_60m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 60, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], 'device_id', false),
            'f.failed_25m' => $this->countRows($sessionId, $seq, $tsEpoch, 25, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], null, false, null, ['login_success' => 0]),
            'f.failed_logins_20m' => $this->countRows($sessionId, $seq, $tsEpoch, 20, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], null, false, null, ['login_success' => 0]),
            'f.failed_logins_30m' => $this->countRows($sessionId, $seq, $tsEpoch, 30, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], null, false, null, ['login_success' => 0]),
            'f.failed_logins_45m' => $this->countRows($sessionId, $seq, $tsEpoch, 45, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], null, false, null, ['login_success' => 0]),
            'f.failed_logins_60m' => $this->countRows($sessionId, $seq, $tsEpoch, 60, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], null, false, null, ['login_success' => 0]),
            'f.last_memo' => $this->lastField($sessionId, $seq, 'account_id', $event['account_id'] ?? null, ['TRANSFER'], 'memo'),
            'f.last_out_memo' => $this->lastField($sessionId, $seq, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT'], 'memo'),
            'f.last_reset_method' => $this->lastField($sessionId, $seq, 'customer_id', $event['customer']['id'] ?? null, ['PASSWORD_RESET'], 'reset_method'),
            'f.mins_since_device_change' => $this->minsSince($sessionId, $seq, $tsEpoch, 'customer_id', $event['customer']['id'] ?? null, ['DEVICE_CHANGE'], null),
            'f.mins_since_fail' => $this->minsSince($sessionId, $seq, $tsEpoch, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], ['login_success' => 0]),
            'f.mins_since_login' => $this->minsSince($sessionId, $seq, $tsEpoch, 'customer_id', $event['customer']['id'] ?? null, ['LOGIN'], ['login_success' => 1]),
            'f.mins_since_out' => $this->minsSince($sessionId, $seq, $tsEpoch, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null),
            'f.mins_since_reset' => $this->minsSince($sessionId, $seq, $tsEpoch, 'customer_id', $event['customer']['id'] ?? null, ['PASSWORD_RESET'], null),
            'f.mins_since_sim_swap' => $this->minsSince($sessionId, $seq, $tsEpoch, 'customer_id', $event['customer']['id'] ?? null, ['SIM_SWAP'], null),
            'f.new_device' => $this->lastField($sessionId, $seq, 'customer_id', $event['customer']['id'] ?? null, ['DEVICE_CHANGE'], 'new_device_id'),
            'f.out_cnt_60m' => $this->countRows($sessionId, $seq, $tsEpoch, 60, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_count_10m' => $this->countRows($sessionId, $seq, $tsEpoch, 10, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_count_15m' => $this->countRows($sessionId, $seq, $tsEpoch, 15, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_count_20m' => $this->countRows($sessionId, $seq, $tsEpoch, 20, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_count_25m' => $this->countRows($sessionId, $seq, $tsEpoch, 25, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_count_30m' => $this->countRows($sessionId, $seq, $tsEpoch, 30, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_new_sum_90m' => $this->sumAmount($sessionId, $seq, $tsEpoch, 90, 'account_id', $event['account_id'] ?? null, ['TRANSFER'], null, false, false, ['counterparty_first_seen_null' => 1]),
            'f.out_sum_15m' => $this->sumAmount($sessionId, $seq, $tsEpoch, 15, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_sum_30m' => $this->sumAmount($sessionId, $seq, $tsEpoch, 30, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_sum_30m_inc' => $this->sumAmount($sessionId, $seq, $tsEpoch, 30, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, true, false, [], $event),
            'f.out_sum_60m' => $this->sumAmount($sessionId, $seq, $tsEpoch, 60, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.out_sum_90m' => $this->sumAmount($sessionId, $seq, $tsEpoch, 90, 'account_id', $event['account_id'] ?? null, ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], null, false),
            'f.payers_60m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 60, 'counterparty_account_id', $event['counterparty']['account_id'] ?? null, ['TRANSFER'], 'account_id', false),
            'f.senders_15m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 15, 'counterparty_account_id', $event['counterparty']['account_id'] ?? null, ['TRANSFER'], 'account_id', true, $event),
            'f.senders_to_cp_60m' => $this->distinctCount($sessionId, $seq, $tsEpoch, 60, 'counterparty_account_id', $event['counterparty']['account_id'] ?? null, ['TRANSFER'], 'account_id', true, $event),
            'f.small_card_10m' => $this->countRows($sessionId, $seq, $tsEpoch, 10, 'card_id', $event['card_id'] ?? null, ['CARD_TXN'], null, false, null, [], 100),
            'f.tr_max_60m' => $this->maxAmount($sessionId, $seq, $tsEpoch, 60, 'account_id', $event['account_id'] ?? null, ['TRANSFER'], false),
            default => null,
        };
    }

    /** @param list<string> $types @param array<string,mixed> $extra */
    private function baseHistoryQuery(string $sessionId, int $seq, string $keyCol, mixed $keyValue, array $types, ?int $minTs, ?int $maxTs, bool $includeCurrent, array $extra = [])
    {
        if (!is_string($keyValue) || $keyValue === '') {
            return null;
        }
        $q = DB::table('session_events')
            ->where('session_id', $sessionId)
            ->where('status', 'COMPLETED')
            ->where($keyCol, $keyValue)
            ->whereIn('event_type', $types);
        if ($includeCurrent) {
            $q->where('seq', '<=', $seq);
        } else {
            $q->where('seq', '<', $seq);
        }
        if ($minTs !== null) $q->where('ts_epoch', '>=', $minTs);
        if ($maxTs !== null) $q->where('ts_epoch', '<=', $maxTs);
        foreach ($extra as $k => $v) {
            $q->where($k, $v);
        }
        return $q;
    }

    /** @param list<string> $types @param array<string,mixed> $extra */
    private function countRows(string $sessionId, int $seq, int $tsEpoch, int $windowMin, string $keyCol, mixed $keyValue, array $types, ?string $distinctCol, bool $includeCurrent, ?int $minAmount = null, array $extra = [], ?int $maxAmount = null, array $currentEvent = []): mixed
    {
        $q = $this->baseHistoryQuery($sessionId, $seq, $keyCol, $keyValue, $types, $tsEpoch - ($windowMin * 60), $tsEpoch, false, $extra);
        if ($q === null) return null;
        if ($minAmount !== null) $q->where('amount', '>=', $minAmount);
        if ($maxAmount !== null) $q->where('amount', '<=', $maxAmount);
        $count = (int) $q->count();
        if ($includeCurrent) {
            $count += $this->currentMatches($currentEvent, $keyCol, $keyValue, $types, $tsEpoch, $windowMin, $extra, $minAmount, $maxAmount) ? 1 : 0;
        }
        return $count;
    }

    /** @param list<string> $types */
    private function distinctCount(string $sessionId, int $seq, int $tsEpoch, int $windowMin, string $keyCol, mixed $keyValue, array $types, string $distinctCol, bool $includeCurrent, array $currentEvent = []): mixed
    {
        $q = $this->baseHistoryQuery($sessionId, $seq, $keyCol, $keyValue, $types, $tsEpoch - ($windowMin * 60), $tsEpoch, false);
        if ($q === null) return null;
        $values = $q->whereNotNull($distinctCol)->distinct()->pluck($distinctCol)->map(fn($v)=>(string)$v)->all();
        $set = array_fill_keys($values, true);
        if ($includeCurrent && $this->currentMatches($currentEvent, $keyCol, $keyValue, $types, $tsEpoch, $windowMin, [], null, null)) {
            $cv = $this->eventKey($currentEvent, $distinctCol);
            if (is_string($cv) && $cv !== '') $set[$cv] = true;
        }
        return count($set);
    }

    /** @param list<string> $types */
    private function maxAmount(string $sessionId, int $seq, int $tsEpoch, int $windowMin, string $keyCol, mixed $keyValue, array $types, bool $includeCurrent, array $currentEvent = []): mixed
    {
        $q = $this->baseHistoryQuery($sessionId, $seq, $keyCol, $keyValue, $types, $tsEpoch - ($windowMin * 60), $tsEpoch, false);
        if ($q === null) return null;
        $val = $q->max('amount');
        $max = $val === null ? null : (int) $val;
        if ($includeCurrent && $this->currentMatches($currentEvent, $keyCol, $keyValue, $types, $tsEpoch, $windowMin, [], null, null)) {
            $amt = $currentEvent['amount'] ?? null;
            if (is_int($amt)) $max = $max === null ? $amt : max($max, $amt);
        }
        return $max;
    }

    /** @param list<string> $types @param array<string,mixed> $extra */
    private function sumAmount(string $sessionId, int $seq, int $tsEpoch, int $windowMin, string $keyCol, mixed $keyValue, array $types, ?string $unused, bool $includeCurrent, bool $skipNullAmountAsZero = false, array $extra = [], array $currentEvent = []): mixed
    {
        $q = $this->baseHistoryQuery($sessionId, $seq, $keyCol, $keyValue, $types, $tsEpoch - ($windowMin * 60), $tsEpoch, false, $extra);
        if ($q === null) return null;
        if ($skipNullAmountAsZero) {
            $q->whereNotNull('amount');
        }
        $sum = (int) $q->sum('amount');
        if ($includeCurrent && $this->currentMatches($currentEvent, $keyCol, $keyValue, $types, $tsEpoch, $windowMin, $extra, null, null)) {
            $amt = $currentEvent['amount'] ?? null;
            if (is_int($amt)) $sum += $amt;
            elseif (!$skipNullAmountAsZero && $amt === null) { /* ignore null */ }
        }
        return $sum;
    }

    /** @param list<string> $types @param array<string,mixed> $extra */
    private function minsSince(string $sessionId, int $seq, int $tsEpoch, string $keyCol, mixed $keyValue, array $types, ?array $extra): mixed
    {
        $q = $this->baseHistoryQuery($sessionId, $seq, $keyCol, $keyValue, $types, null, null, false, $extra ?? []);
        if ($q === null) return null;
        $row = $q->orderByDesc('seq')->first(['ts_epoch']);
        if ($row === null || $row->ts_epoch === null) return null;
        $diff = $tsEpoch - (int) $row->ts_epoch;
        if ($diff >= 0) return intdiv($diff, 60);
        return -intdiv(abs($diff) + 59, 60);
    }

    /** @param list<string> $types */
    private function lastField(string $sessionId, int $seq, string $keyCol, mixed $keyValue, array $types, string $field): mixed
    {
        $q = $this->baseHistoryQuery($sessionId, $seq, $keyCol, $keyValue, $types, null, null, false);
        if ($q === null) return null;
        $row = $q->orderByDesc('seq')->first([$field]);
        if ($row === null) return null;
        return $row->{$field} ?? null;
    }

    /**
     * @param array<string,mixed> $event
     * @param list<string> $types
     * @param array<string,mixed> $extra
     */
    private function currentMatches(array $event, string $keyCol, mixed $keyValue, array $types, int $tsEpoch, int $windowMin, array $extra, ?int $minAmount, ?int $maxAmount): bool
    {
        if ($event === [] || !is_string($keyValue) || $keyValue === '') return false;
        $type = $event['type'] ?? null;
        if (!is_string($type) || !in_array($type, $types, true)) return false;
        $eventKey = $this->eventKey($event, $keyCol);
        if ($eventKey !== $keyValue) return false;
        $eventTs = isset($event['ts']) && is_string($event['ts']) ? \App\Support\DhakaClock::toEpochSeconds($event['ts']) : null;
        if ($eventTs === null) return false;
        if ($eventTs < $tsEpoch - ($windowMin * 60) || $eventTs > $tsEpoch) return false;
        foreach ($extra as $k => $v) {
            $ev = $this->eventKey($event, $k);
            if ($ev != $v) return false; // intentional loose for bool/int
        }
        $amount = $event['amount'] ?? null;
        if ($minAmount !== null && (!is_int($amount) || $amount < $minAmount)) return false;
        if ($maxAmount !== null && (!is_int($amount) || $amount > $maxAmount)) return false;
        return true;
    }

    /**
     * @param array<string,mixed> $event
     */
    private function eventKey(array $event, string $col): mixed
    {
        return match ($col) {
            'account_id' => $event['account_id'] ?? null,
            'customer_id' => $event['customer']['id'] ?? null,
            'card_id' => $event['card_id'] ?? null,
            'device_id' => $event['device_id'] ?? null,
            'counterparty_account_id' => $event['counterparty']['account_id'] ?? null,
            'login_success' => isset($event['success']) && is_bool($event['success']) ? ($event['success'] ? 1 : 0) : null,
            'counterparty_first_seen_null' => (($event['counterparty']['first_seen'] ?? '__missing__') === null) ? 1 : 0,
            default => null,
        };
    }
}
