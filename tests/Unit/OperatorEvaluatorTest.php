<?php

namespace Tests\Unit;

use App\Domain\Evaluation\OperatorEvaluator;
use PHPUnit\Framework\TestCase;

class OperatorEvaluatorTest extends TestCase
{
    private OperatorEvaluator $op;

    protected function setUp(): void
    {
        $this->op = new OperatorEvaluator();
    }

    public function test_eq_and_neq_use_strict_types(): void
    {
        $this->assertFalse($this->op->evaluate('eq', true, 1));
        $this->assertFalse($this->op->evaluate('eq', 'Abc', 'abc'));
        $this->assertTrue($this->op->evaluate('eq', 5000000000, 5000000000));

        // Different PHP types -> neq is false too (documented strict quirk).
        $this->assertFalse($this->op->evaluate('neq', true, 1));
        $this->assertTrue($this->op->evaluate('neq', 1, 2));

        $this->assertFalse($this->op->evaluate('eq', null, 1));
        $this->assertFalse($this->op->evaluate('neq', null, 1));
    }

    public function test_relational_operators_require_integers(): void
    {
        $this->assertTrue($this->op->evaluate('gt', 5000000000, 3000000000));
        $this->assertTrue($this->op->evaluate('gte', 10, 10));
        $this->assertTrue($this->op->evaluate('lt', 1, 2));
        $this->assertTrue($this->op->evaluate('lte', 2, 2));

        $this->assertFalse($this->op->evaluate('gt', true, 0));
        $this->assertFalse($this->op->evaluate('gt', '5000000000', 3000000000));
        $this->assertFalse($this->op->evaluate('gte', null, 0));
    }

    public function test_in_and_not_in_are_strict(): void
    {
        $this->assertTrue($this->op->evaluate('in', 2, [1, 2, 3]));
        $this->assertFalse($this->op->evaluate('in', '2', [1, 2, 3]));
        $this->assertFalse($this->op->evaluate('in', 2, '2'));
        $this->assertTrue($this->op->evaluate('not_in', '2', [1, 2, 3]));
        $this->assertFalse($this->op->evaluate('not_in', 2, [1, 2, 3]));
        $this->assertFalse($this->op->evaluate('not_in', null, [1, 2]));
    }

    public function test_contains_any_normalizes_unicode_and_case(): void
    {
        if (class_exists(\Normalizer::class)) {
            $composed = "caf\u{00E9}";
            $decomposed = "cafe\u{0301}";
            $this->assertTrue($this->op->evaluate('contains_any', $composed, [$decomposed]));
        }

        $this->assertTrue($this->op->evaluate('contains_any', 'He said HELLO there', ['hello']));
        $this->assertFalse($this->op->evaluate('contains_any', 'nothing here', ['absent']));
    }

    public function test_contains_any_empty_needle_matches_any_non_null_string(): void
    {
        $this->assertTrue($this->op->evaluate('contains_any', 'anything', ['']));
    }

    public function test_contains_any_rejects_non_string_fact(): void
    {
        $this->assertFalse($this->op->evaluate('contains_any', 123, ['12']));
        $this->assertFalse($this->op->evaluate('contains_any', null, ['x']));
        $this->assertFalse($this->op->evaluate('contains_any', 'abc', 'abc'));
    }

    public function test_is_missing_only_true_for_null(): void
    {
        $this->assertTrue($this->op->evaluate('is_missing', null, true));
        $this->assertFalse($this->op->evaluate('is_missing', '', true));
        $this->assertFalse($this->op->evaluate('is_missing', 0, true));
        $this->assertFalse($this->op->evaluate('is_missing', false, true));
    }
}
