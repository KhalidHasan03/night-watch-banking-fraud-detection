<?php

namespace App\Domain\Evaluation;

final class RuleEvaluator
{
    public function __construct(
        private readonly FactResolver $factResolver,
        private readonly FeatureCalculator $featureCalculator,
        private readonly OperatorEvaluator $operatorEvaluator,
    ) {
    }

    /**
     * @param array<string,mixed> $event
     * @param array<string,mixed> $ruleset compiled payload
     * @param array<string,mixed> $context
     * @return array{decision:string,reason_codes:list<string>,matched_rules:list<string>,actions:list<array<string,mixed>>,facts:array<string,mixed>,explanation:string}
     */
    public function evaluate(array $event, array $ruleset, array $context): array
    {
        $requiredFacts = $ruleset['required_facts'] ?? [];
        if (!is_array($requiredFacts)) $requiredFacts = [];

        $featureNames = array_values(array_filter($requiredFacts, fn($f) => is_string($f) && str_starts_with($f, 'f.')));
        $featureValues = $this->featureCalculator->compute($event, $featureNames);

        $facts = [];
        foreach ($requiredFacts as $fact) {
            if (!is_string($fact)) continue;
            if (str_starts_with($fact, 'event.')) {
                continue;
            }
            if (str_starts_with($fact, 'f.')) {
                $facts[$fact] = $featureValues[$fact] ?? null;
                continue;
            }
            $facts[$fact] = $this->factResolver->resolve($fact, $event, $context);
        }

        $matchedRules = [];
        $matched = [];
        $rules = $ruleset['compiled_rules'] ?? [];
        if (!is_array($rules)) $rules = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) continue;
            $when = $rule['when'] ?? null;
            if (!is_array($when)) continue;
            $ok = $this->evalNode($when, $event, $context, $facts);
            if ($ok) {
                $matchedRules[] = (string) ($rule['id'] ?? '');
                $matched[] = $rule;
                if (($rule['stop'] ?? false) === true) {
                    break;
                }
            }
        }

        $defaultDecision = is_string($ruleset['default_decision'] ?? null) ? $ruleset['default_decision'] : 'APPROVE';
        $defaultReason = is_string($ruleset['default_reason'] ?? null) ? $ruleset['default_reason'] : 'NONE';

        if (count($matched) === 0) {
            $decision = $defaultDecision;
            $reasonCodes = [$defaultReason];
            $freeze = false;
        } else {
            [$decision, $reasonCodes, $freeze] = $this->aggregate($matched);
        }

        $actions = [];
        if ($decision === 'DECLINE' && $freeze === true) {
            $accountId = $event['account_id'] ?? null;
            if (is_string($accountId)) {
                $actions[] = ['type' => 'FREEZE', 'account_id' => $accountId];
            }
        }

        $explanation = $this->explain($decision, $reasonCodes, $matchedRules, $facts);

        return [
            'decision' => $decision,
            'reason_codes' => $reasonCodes,
            'matched_rules' => $matchedRules,
            'actions' => $actions,
            'facts' => $facts,
            'explanation' => $explanation,
        ];
    }

    /**
     * @param array<string,mixed> $node
     * @param array<string,mixed> $event
     * @param array<string,mixed> $context
     * @param array<string,mixed> $facts
     */
    private function evalNode(array $node, array $event, array $context, array $facts): bool
    {
        if (isset($node['all']) && is_array($node['all'])) {
            foreach ($node['all'] as $child) {
                if (!is_array($child) || !$this->evalNode($child, $event, $context, $facts)) return false;
            }
            return true;
        }
        if (isset($node['any']) && is_array($node['any'])) {
            foreach ($node['any'] as $child) {
                if (is_array($child) && $this->evalNode($child, $event, $context, $facts)) return true;
            }
            return false;
        }
        if (isset($node['not']) && is_array($node['not'])) {
            return !$this->evalNode($node['not'], $event, $context, $facts);
        }
        if (isset($node['fact'], $node['op'])) {
            $fact = (string) $node['fact'];
            $op = (string) $node['op'];
            $value = $node['value'] ?? null;
            $factValue = array_key_exists($fact, $facts)
                ? $facts[$fact]
                : $this->factResolver->resolve($fact, $event, $context);
            return $this->operatorEvaluator->evaluate($op, $factValue, $value);
        }
        return false;
    }

    /**
     * @param list<array<string,mixed>> $matched
     * @return array{0:string,1:list<string>,2:bool}
     */
    private function aggregate(array $matched): array
    {
        $decision = 'APPROVE';
        $hasDecline = false;
        $hasHold = false;
        $freeze = false;
        $reasons = [];
        foreach ($matched as $rule) {
            $then = $rule['then'] ?? [];
            if (!is_array($then)) continue;
            $d = $then['decision'] ?? 'APPROVE';
            $r = $then['reason'] ?? 'NONE';
            if ($d === 'DECLINE') { $hasDecline = true; if (($then['freeze'] ?? false) === true) $freeze = true; }
            if ($d === 'HOLD') $hasHold = true;
            if (is_string($r) && !in_array($r, $reasons, true)) $reasons[] = $r;
        }
        if ($hasDecline) $decision = 'DECLINE';
        elseif ($hasHold) $decision = 'HOLD';
        if ($decision !== 'DECLINE') $freeze = false;
        if (count($reasons) === 0) $reasons = ['NONE'];
        if (count($reasons) > 1) {
            $reasons = array_values(array_filter($reasons, fn($r) => $r !== 'NONE'));
            if (count($reasons) === 0) $reasons = ['NONE'];
        }
        return [$decision, array_values($reasons), $freeze];
    }

    /**
     * @param list<string> $matchedRules
     * @param array<string,mixed> $facts
     */
    private function explain(string $decision, array $reasonCodes, array $matchedRules, array $facts): string
    {
        $parts = [];
        foreach ($facts as $k => $v) {
            $parts[] = $k . '=' . $this->scalar($v);
        }
        $ruleStr = count($matchedRules) ? implode(',', $matchedRules) : 'DEFAULT';
        return $decision . ' by ' . $ruleStr . ' (' . implode(',', $reasonCodes) . '); facts: ' . implode(', ', $parts) . '.';
    }

    private function scalar(mixed $v): string
    {
        if ($v === null) return 'null';
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_int($v) || is_float($v)) return (string) $v;
        if (is_string($v)) return $v;
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
    }
}