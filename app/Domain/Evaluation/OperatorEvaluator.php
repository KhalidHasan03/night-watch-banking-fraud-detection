<?php

namespace App\Domain\Evaluation;

final class OperatorEvaluator
{
    public function evaluate(string $op, mixed $factValue, mixed $ruleValue): bool
    {
        if ($op === 'is_missing') {
            return $factValue === null;
        }
        if ($factValue === null) {
            return false;
        }

        return match ($op) {
            'eq' => $factValue === $ruleValue,
            'neq' => $this->sameType($factValue, $ruleValue) ? $factValue !== $ruleValue : false,
            'gt' => is_int($factValue) && is_int($ruleValue) && $factValue > $ruleValue,
            'gte' => is_int($factValue) && is_int($ruleValue) && $factValue >= $ruleValue,
            'lt' => is_int($factValue) && is_int($ruleValue) && $factValue < $ruleValue,
            'lte' => is_int($factValue) && is_int($ruleValue) && $factValue <= $ruleValue,
            'in' => is_array($ruleValue) ? $this->inArrayStrict($factValue, $ruleValue) : false,
            'not_in' => is_array($ruleValue) ? !$this->inArrayStrict($factValue, $ruleValue) : false,
            'contains_any' => $this->containsAny($factValue, $ruleValue),
            default => false,
        };
    }

    private function sameType(mixed $a, mixed $b): bool
    {
        return gettype($a) === gettype($b);
    }

    /** @param array<mixed> $arr */
    private function inArrayStrict(mixed $needle, array $arr): bool
    {
        return in_array($needle, $arr, true);
    }

    private function containsAny(mixed $factValue, mixed $ruleValue): bool
    {
        if (!is_string($factValue) || !is_array($ruleValue)) {
            return false;
        }
        $hay = $this->norm($factValue);
        foreach ($ruleValue as $needle) {
            if (!is_string($needle)) {
                continue;
            }
            $n = $this->norm($needle);
            if ($n === '' || str_contains($hay, $n)) {
                return true;
            }
        }
        return false;
    }

    private function norm(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if (is_string($n)) {
                $s = $n;
            }
        }
        return mb_strtolower($s, 'UTF-8');
    }
}