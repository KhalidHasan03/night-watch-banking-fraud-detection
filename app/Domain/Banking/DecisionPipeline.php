<?php

namespace App\Domain\Banking;

use App\Domain\Evaluation\RuleEvaluator;
use App\Support\DhakaClock;
use Illuminate\Support\Facades\DB;

final class DecisionPipeline
{
    public function __construct(
        private readonly RuleEvaluator $evaluator,
        private readonly LedgerService $ledger,
        private readonly HoldCapacityService $capacity,
    ) {
    }

    /**
     * Executes Step 2-7 of the money-out decision pipeline for one event.
     * Must be called inside an open transaction holding the night_sessions row lock.
     *
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    public function processMoneyOut(string $sessionId, array $event, object $session): array
    {
        $accountId = (string) $event['account_id'];
        $amount = (int) $event['amount'];
        $seq = (int) $event['seq'];

        $account = DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->lockForUpdate()
            ->first();

        if ($account === null) {
            throw new \RuntimeException("Session account {$accountId} not found in {$sessionId}");
        }

        $available = (int) $account->available_balance;

        if ((int) $account->is_frozen === 1) {
            return $this->sysDecline('ACCOUNT_FROZEN', $available);
        }

        if ($available < $amount) {
            return $this->sysDecline('INSUFFICIENT_FUNDS', $available);
        }

        $ruleset = $this->loadRuleset($session);
        if ($ruleset === null) {
            $decision = (string) $session->default_decision;
            $reasonCodes = [(string) ($session->default_reason ?: 'NONE')];
            $matchedRules = [];
            $facts = [];
            $actions = [];
        } else {
            $result = $this->evaluator->evaluate($event, $ruleset, $this->buildContext($sessionId, $event, $available));
            $decision = $result['decision'];
            $reasonCodes = $result['reason_codes'];
            $matchedRules = $result['matched_rules'];
            $facts = $result['facts'];
            $actions = $result['actions'];
        }

        $hourBucket = DhakaClock::hourBucket((string) $event['ts']);

        if ($decision === 'HOLD') {
            $used = $this->capacity->usedCount($sessionId, $hourBucket);
            if ($used >= (int) $session->hold_capacity_per_hour) {
                $decision = 'APPROVE';
                $reasonCodes = ['HOLD_CAPACITY_EXCEEDED'];
                $actions = [];
            }
        }

        if ($decision === 'APPROVE') {
            $available = $this->ledger->debit($sessionId, $seq, $accountId, $amount);
            if (($event['type'] ?? null) === 'TRANSFER' && ($event['rail'] ?? null) === 'INTERNAL') {
                $counterparty = (string) $event['counterparty']['account_id'];
                $this->ledger->credit($sessionId, $seq, $counterparty, $amount);
            }
            $actions = [];
        } elseif ($decision === 'HOLD') {
            $available = $this->ledger->reserveHold(
                $sessionId,
                $seq,
                $accountId,
                $amount,
                (string) $event['type'],
                isset($event['rail']) && is_string($event['rail']) ? $event['rail'] : null,
                isset($event['counterparty']['account_id']) && is_string($event['counterparty']['account_id'])
                    ? $event['counterparty']['account_id']
                    : null,
                $hourBucket,
            );
            $this->capacity->increment($sessionId, $hourBucket);
        } else {
            $freeze = false;
            foreach ($actions as $action) {
                if (is_array($action) && ($action['type'] ?? null) === 'FREEZE') {
                    $freeze = true;
                    break;
                }
            }
            if ($freeze) {
                $this->ledger->freeze($sessionId, $accountId, $seq);
            }
        }

        return [
            'decision' => $decision,
            'reason_codes' => array_values($reasonCodes),
            'matched_rules' => array_values($matchedRules),
            'actions' => $actions,
            'balance_after' => $available,
            'facts' => $facts,
            'explanation' => $this->explain($decision, $reasonCodes, $matchedRules, $facts),
        ];
    }

    /**
     * Money-in is never rule-evaluated and always credits, even when frozen.
     *
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    public function processMoneyIn(string $sessionId, array $event): array
    {
        $available = $this->ledger->credit(
            $sessionId,
            (int) $event['seq'],
            (string) $event['account_id'],
            (int) $event['amount'],
        );

        return [
            'decision' => 'APPROVE',
            'reason_codes' => ['NONE'],
            'matched_rules' => [],
            'actions' => [],
            'balance_after' => $available,
            'explanation' => 'APPROVE by MONEY_IN (NONE).',
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function sysDecline(string $reason, int $available): array
    {
        return [
            'decision' => 'DECLINE',
            'reason_codes' => [$reason],
            'matched_rules' => [],
            'actions' => [],
            'balance_after' => $available,
            'explanation' => 'DECLINE by SYSTEM (' . $reason . ').',
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function loadRuleset(object $session): ?array
    {
        $rulesetId = $session->active_ruleset_id ?? null;
        if ($rulesetId === null) {
            return null;
        }

        $row = DB::table('rulesets')->where('id', $rulesetId)->first();
        if ($row === null || $row->compilation_status !== 'COMPILED') {
            return null;
        }

        $compiled = json_decode((string) $row->compiled_rules_json, true);
        $required = json_decode((string) $row->required_facts_json, true);

        return [
            'compiled_rules' => is_array($compiled) ? $compiled : [],
            'required_facts' => is_array($required) ? array_values($required) : [],
            'default_decision' => (string) $row->default_decision,
            'default_reason' => (string) $row->default_reason,
        ];
    }

    /**
     * @param array<string,mixed> $event
     * @return array<string,mixed>
     */
    private function buildContext(string $sessionId, array $event, int $available): array
    {
        $context = [
            'available_balance' => $available,
            'counterparty_confirmed_fraud' => null,
            'mins_since_beneficiary_add' => null,
        ];

        if (($event['type'] ?? null) !== 'TRANSFER') {
            return $context;
        }

        $counterpartyId = $event['counterparty']['account_id'] ?? null;
        if (!is_string($counterpartyId) || $counterpartyId === '') {
            return $context;
        }

        $context['counterparty_confirmed_fraud'] = DB::table('confirmed_fraud_counterparties')
            ->where('session_id', $sessionId)
            ->where('counterparty_account_id', $counterpartyId)
            ->exists();

        $beneficiaryRow = DB::table('session_events')
            ->where('session_id', $sessionId)
            ->where('status', 'COMPLETED')
            ->where('seq', '<', (int) $event['seq'])
            ->where('event_type', 'BENEFICIARY_ADD')
            ->where('beneficiary_account_id', $counterpartyId)
            ->orderByDesc('seq')
            ->first(['ts_epoch']);

        if ($beneficiaryRow !== null && $beneficiaryRow->ts_epoch !== null) {
            $diff = DhakaClock::toEpochSeconds((string) $event['ts']) - (int) $beneficiaryRow->ts_epoch;
            $context['mins_since_beneficiary_add'] = $diff >= 0
                ? intdiv($diff, 60)
                : -intdiv(abs($diff) + 59, 60);
        }

        return $context;
    }

    /**
     * @param list<string> $reasonCodes
     * @param list<string> $matchedRules
     * @param array<string,mixed> $facts
     */
    private function explain(string $decision, array $reasonCodes, array $matchedRules, array $facts): string
    {
        $parts = [];
        foreach ($facts as $key => $value) {
            $parts[] = $key . '=' . $this->scalar($value);
        }
        $ruleStr = count($matchedRules) > 0 ? implode(',', $matchedRules) : 'DEFAULT';

        return $decision . ' by ' . $ruleStr . ' (' . implode(',', $reasonCodes) . '); facts: ' . implode(', ', $parts) . '.';
    }

    private function scalar(mixed $value): string
    {
        if ($value === null) return 'null';
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (is_int($value) || is_float($value)) return (string) $value;
        if (is_string($value)) return $value;
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
    }
}
