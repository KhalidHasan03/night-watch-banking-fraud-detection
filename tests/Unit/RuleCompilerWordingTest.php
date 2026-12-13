<?php

namespace Tests\Unit;

use App\Domain\Rules\RuleCompilationException;
use App\Domain\Rules\RuleCompiler;
use PHPUnit\Framework\TestCase;

class RuleCompilerWordingTest extends TestCase
{
    public function test_condition_first_and_outcome_first_yield_same_ast(): void
    {
        $conditionFirst = $this->compileText(
            "If the amount is at least 50000 Taka, then decline it as an account takeover and don't check any further rules."
        );
        $outcomeFirst = $this->compileText(
            "Decline it as an account takeover when the amount is at least 50000 Taka. Don't check any further rules."
        );

        $this->assertSame(['fact' => 'event.amount', 'op' => 'gte', 'value' => 50000], $conditionFirst['when']);
        $this->assertSame($conditionFirst['when'], $outcomeFirst['when']);
        $this->assertSame('DECLINE', $conditionFirst['then']['decision']);
        $this->assertSame('ACCOUNT_TAKEOVER', $conditionFirst['then']['reason']);
        $this->assertFalse($conditionFirst['then']['freeze']);
        $this->assertTrue($conditionFirst['stop']);
        $this->assertSame($conditionFirst['then'], $outcomeFirst['then']);
    }

    public function test_operator_phrase_variations(): void
    {
        $cases = [
            ['event.amount is 50000 or more', 'gte', 50000],
            ['event.amount is at least 50000', 'gte', 50000],
            ['event.amount is more than 50000', 'gt', 50000],
            ['event.amount is 50000 or less', 'lte', 50000],
            ['event.amount is no more than 50000', 'lte', 50000],
            ['event.amount is less than 50000', 'lt', 50000],
            ['event.amount is not equal to 50000', 'neq', 50000],
            ['event.amount is equal to 50000', 'eq', 50000],
        ];

        foreach ($cases as [$condition, $op, $value]) {
            $this->assertSame(
                ['fact' => 'event.amount', 'op' => $op, 'value' => $value],
                $this->conditionAst($condition),
                $condition
            );
        }

        $this->assertSame(
            ['fact' => 'event.amount', 'op' => 'is_missing', 'value' => null],
            $this->conditionAst('event.amount is missing or null')
        );
    }

    public function test_grouping_combinators(): void
    {
        $this->assertSame(
            ['all' => [
                ['fact' => 'event.amount', 'op' => 'gte', 'value' => 100],
                ['fact' => 'f.out_count_30m', 'op' => 'gte', 'value' => 2],
            ]],
            $this->conditionAst('both event.amount is at least 100 and f.out_count_30m is 2 or more')
        );

        $this->assertSame(
            ['any' => [
                ['fact' => 'event.amount', 'op' => 'gte', 'value' => 100],
                ['fact' => 'f.out_count_30m', 'op' => 'gte', 'value' => 2],
            ]],
            $this->conditionAst('either event.amount is at least 100 or f.out_count_30m is 2 or more')
        );

        $expectedThree = ['all' => [
            ['fact' => 'event.amount', 'op' => 'gte', 'value' => 100],
            ['fact' => 'f.out_count_30m', 'op' => 'gte', 'value' => 2],
            ['fact' => 'event.type', 'op' => 'eq', 'value' => 'TRANSFER'],
        ]];

        $this->assertSame(
            $expectedThree,
            $this->conditionAst("all of these: event.amount is at least 100, f.out_count_30m is 2 or more, and it's a transfer")
        );
        $this->assertSame(
            $expectedThree,
            $this->conditionAst("three things come together: event.amount is at least 100, f.out_count_30m is 2 or more, and it's a transfer")
        );
        $this->assertSame(
            $expectedThree,
            $this->conditionAst("event.amount is at least 100, and on top of both of those f.out_count_30m is 2 or more, and it's a transfer")
        );

        $this->assertSame(
            ['all' => [
                ['fact' => 'event.amount', 'op' => 'gte', 'value' => 100],
                ['fact' => 'f.out_count_30m', 'op' => 'gte', 'value' => 2],
            ]],
            $this->conditionAst('event.amount is at least 100, and f.out_count_30m is 2 or more')
        );
    }

    public function test_any_one_of_these_parses_as_disjunction(): void
    {
        $this->assertSame(
            ['any' => [
                ['fact' => 'event.amount', 'op' => 'gte', 'value' => 100],
                ['fact' => 'f.out_count_30m', 'op' => 'gte', 'value' => 2],
                ['fact' => 'event.type', 'op' => 'eq', 'value' => 'TRANSFER'],
            ]],
            $this->conditionAst("any one of these: event.amount is at least 100, f.out_count_30m is 2 or more, or it's a transfer")
        );
    }

    public function test_empty_groups_and_negation(): void
    {
        $this->assertSame(
            ['all' => []],
            $this->conditionAst('all of an empty list of conditions are met')
        );
        $this->assertSame(
            ['any' => []],
            $this->conditionAst('any of an empty list of conditions is met')
        );
        $this->assertSame(
            ['not' => ['fact' => 'event.amount', 'op' => 'gte', 'value' => 50000]],
            $this->conditionAst('it is not the case that event.amount is 50000 or more')
        );
    }

    public function test_typed_and_quoted_literals_preserve_types(): void
    {
        $this->assertSame(
            ['fact' => 'event.memo', 'op' => 'eq', 'value' => '7000'],
            $this->conditionAst('event.memo is equal to the string "7000"')
        );
        $this->assertSame(
            ['fact' => 'event.memo', 'op' => 'eq', 'value' => '7000'],
            $this->conditionAst('event.memo is equal to "7000"')
        );
        $this->assertSame(
            ['fact' => 'event.amount', 'op' => 'eq', 'value' => 50000],
            $this->conditionAst('event.amount is equal to the number 50000')
        );
        $this->assertSame(
            ['fact' => 'event.amount', 'op' => 'eq', 'value' => '50000'],
            $this->conditionAst('event.amount is equal to the string "50000"')
        );
        $this->assertSame(
            ['fact' => 'event.memo', 'op' => 'neq', 'value' => 'refund'],
            $this->conditionAst('event.memo is not equal to the string "refund"')
        );
    }

    public function test_implicit_boolean_and_enum_leaves(): void
    {
        $this->assertSame(
            ['fact' => 'event.type', 'op' => 'eq', 'value' => 'TRANSFER'],
            $this->conditionAst("it's a transfer")
        );
        $this->assertSame(
            ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => true],
            $this->conditionAst('the payee is new')
        );
        $this->assertSame(
            ['fact' => 'counterparty.is_new', 'op' => 'eq', 'value' => true],
            $this->conditionAst('counterparty.is_new is true')
        );
        $this->assertSame(
            ['fact' => 'event.success', 'op' => 'eq', 'value' => false],
            $this->conditionAst('the login failed')
        );
        $this->assertSame(
            ['fact' => 'event.success', 'op' => 'eq', 'value' => true],
            $this->conditionAst('the login succeeded')
        );
    }

    public function test_reason_stop_and_freeze_phrase_variations(): void
    {
        $freeze = $this->compileText(
            "If event.amount is 50000 or more, decline it as account takeover, freeze the account, and don't check any further rules."
        );
        $this->assertSame('DECLINE', $freeze['then']['decision']);
        $this->assertSame('ACCOUNT_TAKEOVER', $freeze['then']['reason']);
        $this->assertTrue($freeze['then']['freeze']);
        $this->assertTrue($freeze['stop']);

        $doNot = $this->compileText(
            'If event.amount is 50000 or more, hold it as mule activity and do not check any further rules.'
        );
        $this->assertSame('HOLD', $doNot['then']['decision']);
        $this->assertSame('MULE_ACTIVITY', $doNot['then']['reason']);
        $this->assertTrue($doNot['stop']);

        $keep = $this->compileText(
            'When event.amount is 50000 or more, approve it as none, and keep checking the rest.'
        );
        $this->assertSame('APPROVE', $keep['then']['decision']);
        $this->assertSame('NONE', $keep['then']['reason']);
        $this->assertFalse($keep['stop']);

        $analyst = $this->compileText(
            'If event.amount is 50000 or more, hold it for the analysts as an account takeover, and keep checking the rest.'
        );
        $this->assertSame('HOLD', $analyst['then']['decision']);
        $this->assertSame('ACCOUNT_TAKEOVER', $analyst['then']['reason']);

        $this->assertSame('CARD_TESTING', $this->compileText(
            "If event.amount is 50000 or more, decline it as card testing and don't check any further rules."
        )['then']['reason']);

        $this->assertSame('SOCIAL_ENGINEERING_SCAM', $this->compileText(
            "If event.amount is 50000 or more, decline it as social engineering scam and don't check any further rules."
        )['then']['reason']);

        $this->assertSame('DORMANT_REACTIVATION', $this->compileText(
            "If event.amount is 50000 or more, decline it as dormant reactivation and don't check any further rules."
        )['then']['reason']);

        $this->assertSame('NONE', $this->compileText(
            "If event.amount is 50000 or more, decline it as none and don't check any further rules."
        )['then']['reason']);
    }

    public function test_structural_failures_throw_compilation_exception(): void
    {
        $invalidTexts = [
            'If event.amount is 50000 or more, decline it as none.',
            "If event.amount is 50000 or more, and don't check any further rules.",
            "Decline it as none and don't check any further rules.",
            '   ',
        ];

        foreach ($invalidTexts as $text) {
            try {
                $this->compileText($text);
                $this->fail('Expected compilation failure for: ' . $text);
            } catch (RuleCompilationException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $this->compiler()->compileRule(['text' => "If event.amount is 1 or more, decline it as none and don't check any further rules."]);
            $this->fail('Expected invalid rule shape failure for missing id/priority.');
        } catch (RuleCompilationException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->compiler()->compileRuleset(['rules' => 'not-an-array']);
            $this->fail('Expected rules-must-be-array failure.');
        } catch (RuleCompilationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_compile_ruleset_filters_disabled_sorts_and_dedupes_required_facts(): void
    {
        $out = $this->compiler()->compileRuleset([
            'default' => ['decision' => 'HOLD', 'reason' => 'MULE_ACTIVITY'],
            'rules' => [
                ['id' => 'R-B', 'priority' => 20, 'enabled' => true, 'text' => "If event.amount is 100 or more, decline it as none and don't check any further rules."],
                ['id' => 'R-D', 'priority' => 1, 'enabled' => false, 'text' => "If f.failed_logins_45m is 2 or more, decline it as none and don't check any further rules."],
                ['id' => 'R-A', 'priority' => 20, 'enabled' => true, 'text' => 'If f.out_count_30m is 2 or more, hold it as mule activity and keep checking the rest.'],
                ['id' => 'R-C', 'priority' => 10, 'enabled' => true, 'text' => "If counterparty.is_new is true, decline it as none and don't check any further rules."],
            ],
        ]);

        $this->assertSame(['R-C', 'R-A', 'R-B'], array_column($out['compiled_rules'], 'id'));
        $this->assertEqualsCanonicalizing(['counterparty.is_new', 'f.out_count_30m'], $out['required_facts']);
        $this->assertNotContains('f.failed_logins_45m', $out['required_facts']);
        $this->assertSame('HOLD', $out['default_decision']);
        $this->assertSame('MULE_ACTIVITY', $out['default_reason']);
    }

    private function compiler(): RuleCompiler
    {
        return new RuleCompiler();
    }

    /** @return array<string,mixed> */
    private function compileText(string $text, string $id = 'R-T', int $priority = 1, bool $enabled = true): array
    {
        return $this->compiler()->compileRule([
            'id' => $id,
            'priority' => $priority,
            'enabled' => $enabled,
            'text' => $text,
        ]);
    }

    /** @return array<string,mixed> */
    private function conditionAst(string $condition): array
    {
        return $this->compileText(
            'If ' . $condition . ", decline it as none and don't check any further rules."
        )['when'];
    }
}
