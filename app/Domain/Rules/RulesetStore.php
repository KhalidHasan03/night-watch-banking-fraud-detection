<?php

namespace App\Domain\Rules;

final class RulesetStore
{
    public function __construct(private readonly RuleCompiler $compiler)
    {
    }

    /**
     * @param array<string,mixed> $ruleset
     * @return array{ruleset_id:int,default_decision:string,default_reason:string}
     */
    public function compileAndStore(string $sessionId, int $seq, array $ruleset): array
    {
        $compiled = $this->compiler->compileRuleset($ruleset);
        $id = \Illuminate\Support\Facades\DB::table('rulesets')->insertGetId([
            'session_id' => $sessionId,
            'seq' => $seq,
            'version' => (string) ($ruleset['version'] ?? ''),
            'default_decision' => $compiled['default_decision'],
            'default_reason' => $compiled['default_reason'],
            'compiled_rules_json' => json_encode($compiled['compiled_rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'required_facts_json' => json_encode(array_values($compiled['required_facts']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'compilation_status' => 'COMPILED',
            'error_detail' => null,
        ]);
        return ['ruleset_id' => (int) $id, 'default_decision' => $compiled['default_decision'], 'default_reason' => $compiled['default_reason']];
    }
}