<?php

namespace Tests\Unit;

use App\Domain\Rules\RuleCompiler;
use PHPUnit\Framework\TestCase;

class RuleCompilerTest extends TestCase
{
    public function test_compiles_night0_r1_and_r2(): void
    {
        $compiler = new RuleCompiler();
        $r1 = $compiler->compileRuleset([
            'version' => 'R-1',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [[
                'id' => 'R-ATO-02', 'priority' => 10, 'enabled' => true,
                'text' => "If the customer's SIM was swapped 60 minutes ago or less, and it's a transfer to a payee they have never paid before, and on top of both of those either the amount is 50000 Taka or more or the account has already sent 1 or more outgoing payments (transfers, MFS cash-outs, card payments or bill payments) in the 10 minutes before this one, then decline it as an account takeover, freeze the account, and don't check any further rules.",
            ]],
        ]);
        $this->assertSame(['f.mins_since_sim_swap','counterparty.is_new','f.out_count_10m'], $r1['required_facts']);
        $rule = $r1['compiled_rules'][0];
        $this->assertSame('R-ATO-02', $rule['id']);
        $this->assertSame('DECLINE', $rule['then']['decision']);
        $this->assertSame('ACCOUNT_TAKEOVER', $rule['then']['reason']);
        $this->assertTrue($rule['then']['freeze']);
        $this->assertTrue($rule['stop']);
        $this->assertSame('all', array_key_first($rule['when']));
        $this->assertCount(3, $rule['when']['all']);
        $this->assertSame('any', array_key_first($rule['when']['all'][2]));

        $r2 = $compiler->compileRuleset([
            'version' => 'R-2',
            'default' => ['decision' => 'APPROVE', 'reason' => 'NONE'],
            'rules' => [
                [
                    'id' => 'R-ATO-02', 'priority' => 10, 'enabled' => true,
                    'text' => "Decline it as an account takeover and freeze the account when three things come together: the customer's latest SIM swap was 60 minutes ago or less, it's a transfer to a payee this customer has never paid before, and either the amount is at least 50000 Taka or this account already made at least 1 outgoing payment (a transfer, MFS cash-out, card payment or bill payment) in the 10 minutes before this one. Once that matches, don't check any further rules.",
                ],
                [
                    'id' => 'R-ATO-03', 'priority' => 20, 'enabled' => true,
                    'text' => "If the customer has failed to log in 2 or more times in the 45 minutes before this event, and their SIM was swapped 60 minutes ago or less, hold it for the analysts as an account takeover, and keep checking the rest.",
                ],
            ],
        ]);
        $this->assertCount(2, $r2['compiled_rules']);
        $this->assertSame('R-ATO-02', $r2['compiled_rules'][0]['id']);
        $this->assertSame('R-ATO-03', $r2['compiled_rules'][1]['id']);
        $this->assertFalse($r2['compiled_rules'][1]['stop']);
        $this->assertSame('HOLD', $r2['compiled_rules'][1]['then']['decision']);
        $this->assertContains('f.failed_logins_45m', $r2['required_facts']);
        $this->assertContains('f.mins_since_sim_swap', $r2['required_facts']);
        $this->assertContains('counterparty.is_new', $r2['required_facts']);
        $this->assertContains('f.out_count_10m', $r2['required_facts']);

        $ato3 = $r2['compiled_rules'][1]['when'];
        $this->assertSame('all', array_key_first($ato3));
        $this->assertCount(2, $ato3['all']);
        $byFact = [];
        foreach ($ato3['all'] as $leaf) { $byFact[$leaf['fact']] = $leaf; }
        $this->assertSame(['op' => 'gte', 'value' => 2], ['op' => $byFact['f.failed_logins_45m']['op'], 'value' => $byFact['f.failed_logins_45m']['value']]);
        $this->assertSame(['op' => 'lte', 'value' => 60], ['op' => $byFact['f.mins_since_sim_swap']['op'], 'value' => $byFact['f.mins_since_sim_swap']['value']]);
    }

    public function test_unsupported_fact_compiles_as_missing_leaf(): void
    {
        $compiler = new RuleCompiler();
        $ast = $compiler->compileRule([
            'id' => 'R-X', 'priority' => 1, 'enabled' => true,
            'text' => "If the customer's risk score is 10 or more, decline it as account takeover and don't check any further rules.",
        ]);
        $this->assertSame('is_missing', $ast['when']['op'] ?? null);
        $this->assertStringStartsWith('__unsupported:', $ast['when']['fact'] ?? '');
    }
}