<?php

namespace App\Domain\Rules;

final class RuleCompiler
{
    /**
     * @param array<string,mixed> $ruleset
     * @return array{compiled_rules: list<array<string,mixed>>, required_facts: list<string>, default_decision:string, default_reason:string}
     */
    public function compileRuleset(array $ruleset): array
    {
        $default = $ruleset['default'] ?? ['decision' => 'APPROVE', 'reason' => 'NONE'];
        $defaultDecision = is_array($default) && is_string($default['decision'] ?? null) ? $default['decision'] : 'APPROVE';
        $defaultReason = is_array($default) && is_string($default['reason'] ?? null) ? $default['reason'] : 'NONE';

        $compiled = [];
        $required = [];
        $rules = $ruleset['rules'] ?? [];
        if (!is_array($rules)) {
            throw new RuleCompilationException('Rules must be array');
        }

        foreach ($rules as $rule) {
            if (!is_array($rule) || ($rule['enabled'] ?? false) !== true) {
                continue;
            }
            $ast = $this->compileRule($rule);
            $compiled[] = $ast;
            foreach ($this->collectFacts($ast['when']) as $fact) {
                if ($fact !== '' && !str_starts_with($fact, 'event.') && !str_starts_with($fact, '__unsupported:')) {
                    $required[$fact] = true;
                }
            }
        }

        usort($compiled, function (array $a, array $b): int {
            $p = ($a['priority'] <=> $b['priority']);
            return $p !== 0 ? $p : strcmp((string) $a['id'], (string) $b['id']);
        });

        return [
            'compiled_rules' => array_values($compiled),
            'required_facts' => array_values(array_keys($required)),
            'default_decision' => $defaultDecision,
            'default_reason' => $defaultReason,
        ];
    }

    /**
     * @param array<string,mixed> $rule
     * @return array<string,mixed>
     */
    public function compileRule(array $rule): array
    {
        $id = $rule['id'] ?? null;
        $priority = $rule['priority'] ?? null;
        $text = $rule['text'] ?? null;
        if (!is_string($id) || !is_int($priority) || !is_string($text) || trim($text) === '') {
            throw new RuleCompilationException('Invalid rule shape');
        }

        [$conditionText, $then, $stop] = $this->splitOutcome($text);
        $when = $this->parseCondition($this->normalizeWs($conditionText));

        return [
            'id' => $id,
            'priority' => $priority,
            'when' => $when,
            'then' => $then,
            'stop' => $stop,
        ];
    }

    /**
     * @return array{0:string,1:array{decision:string,reason:string,freeze:bool},2:bool}
     */
    private function splitOutcome(string $text): array
    {
        $t = trim($text);
        $stop = null;
        $lower = mb_strtolower($t);
        if (str_contains($lower, "don't check any further rules") || str_contains($lower, "do not check any further rules")) {
            $stop = true;
        } elseif (str_contains($lower, 'keep checking the rest')) {
            $stop = false;
        }
        if ($stop === null) {
            throw new RuleCompilationException('Missing stop clause');
        }

        $freeze = str_contains($lower, 'freeze the account');
        $decision = null;
        foreach (['decline' => 'DECLINE', 'hold' => 'HOLD', 'approve' => 'APPROVE'] as $needle => $val) {
            if (preg_match('/\b' . $needle . '\s+it\b/i', $t) === 1) { $decision = $val; break; }
        }
        if ($decision === null) {
            throw new RuleCompilationException('Missing decision');
        }

        $reason = 'NONE';
        foreach (['ACCOUNT_TAKEOVER','MULE_ACTIVITY','SOCIAL_ENGINEERING_SCAM','CARD_TESTING','DORMANT_REACTIVATION','NONE'] as $r) {
            $phrase = 'as ' . strtolower(str_replace('_', ' ', $r));
            if ($r !== 'NONE' && str_contains($lower, $phrase)) { $reason = $r; break; }
            if ($r === 'NONE' && str_contains($lower, 'as none')) { $reason = 'NONE'; break; }
        }
        // also handle "for the analysts as an account takeover"
        if ($reason === 'NONE') {
            foreach (['ACCOUNT_TAKEOVER','MULE_ACTIVITY','SOCIAL_ENGINEERING_SCAM','CARD_TESTING','DORMANT_REACTIVATION'] as $r) {
                $phrase = strtolower(str_replace('_', ' ', $r));
                if (str_contains($lower, $phrase)) { $reason = $r; break; }
            }
        }

        $conditionText = $t;
        // condition-first
        if (preg_match('/^(If|When)\s+(.+?),\s*(then\s+)?(decline|hold|approve)\s+it\b/is', $t, $m) === 1) {
            $conditionText = $m[2];
        } elseif (preg_match('/^(Decline|Hold|Approve)\s+it\b.+?\bwhen\s+(.+?)(?:\.|$)/is', $t, $m) === 1) {
            $conditionText = $m[2];
        } elseif (preg_match('/^(Decline|Hold|Approve)\s+it\b.+?\bif\s+(.+?)(?:\.|$)/is', $t, $m) === 1) {
            $conditionText = $m[2];
        } else {
            // best effort: strip trailing outcome sentences
            $conditionText = preg_replace('/,?\s*(then\s+)?(decline|hold|approve)\s+it\b.*$/is', '', $t) ?? $t;
            $conditionText = preg_replace('/^(Decline|Hold|Approve)\s+it\s+.+?\s+(when|if)\s+/is', '', $conditionText) ?? $conditionText;
        }
        $conditionText = trim($conditionText, " \t\n\r\0\x0B.,");
        if ($conditionText === '') {
            throw new RuleCompilationException('Missing condition');
        }

        return [$conditionText, ['decision' => $decision, 'reason' => $reason, 'freeze' => $freeze], $stop];
    }

    private function normalizeWs(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** @param list<array<string,mixed>> $items @return array<string,mixed> */
    private function allOf(array $items): array
    {
        $flat = [];
        foreach ($items as $item) {
            if (isset($item['all']) && is_array($item['all'])) {
                foreach ($item['all'] as $child) { if (is_array($child)) $flat[] = $child; }
            } else {
                $flat[] = $item;
            }
        }
        return ['all' => array_values($flat)];
    }

    /** @return array<string,mixed> */
    private function parseCondition(string $text): array
    {
        $t = trim($text);
        $lower = mb_strtolower($t);

        if (str_contains($lower, 'all of an empty list of conditions are met')) {
            return ['all' => []];
        }
        if (str_contains($lower, 'any of an empty list of conditions is met')) {
            return ['any' => []];
        }

        if (preg_match('/^it is not the case that\s+(.+)$/i', $t, $m) === 1) {
            return ['not' => $this->parseCondition($m[1])];
        }

        // "three things come together: a, b, and c"
        if (preg_match('/^(?:all of these|[a-z]+ things come together|[0-9]+ things(?: come together)?):\s*(.+)$/i', $t, $m) === 1) {
            $parts = $this->splitList($m[1]);
            return $this->allOf(array_map(fn($p) => $this->parseCondition($p), $parts));
        }
        if (preg_match('/^(?:any one of these|any of these):\s*(.+)$/i', $t, $m) === 1) {
            $parts = $this->splitList($m[1], true);
            return ['any' => array_map(fn($p) => $this->parseCondition($p), $parts)];
        }

        // both A and B
        if (preg_match('/^both\s+(.+)\s+and\s+(.+)$/i', $t, $m) === 1) {
            $a = $this->parseCondition($m[1]);
            $b = $this->parseCondition($m[2]);
            return ['all' => [$a, $b]];
        }
        // either A or B
        if (preg_match('/^either\s+(.+)$/i', $t, $m) === 1) {
            $parts = $this->splitTopLevelOr($m[1]);
            if (count($parts) >= 2) {
                return ['any' => array_map(fn($p) => $this->parseCondition($p), $parts)];
            }
        }

        // "A, and on top of both of those either/..." common in Night0 R1
        if (preg_match('/^(.+?),\s*and on top of (?:both of those|that)\s+(.+)$/i', $t, $m) === 1) {
            return $this->allOf([$this->parseCondition($m[1]), $this->parseCondition($m[2])]);
        }

        // "A, and B, and C" / top-level comma-and all
        $parts = $this->splitTopLevelAll($t);
        if (count($parts) > 1) {
            return ['all' => array_map(fn($p) => $this->parseCondition($p), $parts)];
        }

        return $this->parseLeaf($t);
    }

    /**
     * @return list<string>
     */
    private function splitList(string $text, bool $or = false): array
    {
        $t = trim(trim($text), ".");
        // split on top-level commas
        $parts = [];
        $current = '';
        $depth = 0;
        $len = strlen($t);
        for ($i = 0; $i < $len; $i++) {
            $ch = $t[$i];
            if ($ch === '(') { $depth++; $current .= $ch; continue; }
            if ($ch === ')') { if ($depth > 0) $depth--; $current .= $ch; continue; }
            if ($ch === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = trim($current);
        $parts = array_values(array_filter($parts, fn($p) => $p !== ''));
        $out = [];
        foreach ($parts as $idx => $p) {
            $p = trim($p);
            if ($idx > 0) {
                $p = preg_replace('/^(and|or)\s+/i', '', $p) ?? $p;
            } else {
                $p = preg_replace('/^(and|or)\s+/i', '', $p) ?? $p;
            }
            $p = trim($p, " \t\n\r\0\x0B.");
            if ($p !== '') $out[] = $p;
        }
        // if only 1 part, try splitting by top-level 'and/or'
        if (count($out) <= 1) {
            $sep = $or ? 'or' : 'and';
            $parts = []; $current=''; $depth=0;
            for ($i=0; $i<strlen($t); $i++) {
                $ch=$t[$i];
                if ($ch==='('){$depth++; $current.=$ch; continue;}
                if ($ch===')'){if($depth>0)$depth--; $current.=$ch; continue;}
                if ($depth===0 && preg_match('/\A\s+'.$sep.'\s+/i', substr($t,$i), $mm)===1) {
                    $rest = substr($t, $i + strlen($mm[0]));
                    if ($sep==='or' && preg_match('/^(more|less)\b/i', $rest)===1) { $current.=$ch; continue; }
                    $parts[] = trim($current); $current=''; $i += strlen($mm[0]) - 1; continue;
                }
                $current .= $ch;
            }
            $parts[] = trim($current);
            $parts = array_values(array_filter(array_map(fn($p)=>trim($p," \t\n\r\0\x0B."), $parts), fn($p)=>$p!==''));
            if (count($parts) > 1) return $parts;
        }
        return $out ?: [$t];
    }

    /**
     * @return list<string>
     */
    private function splitTopLevelOr(string $text): array
    {
        $depth=0; $parts=[]; $current='';
        $len = strlen($text);
        for ($i=0; $i<$len; $i++) {
            $ch = $text[$i];
            if ($ch === '(') { $depth++; $current .= $ch; continue; }
            if ($ch === ')') { if($depth>0) $depth--; $current .= $ch; continue; }
            if ($depth === 0 && preg_match('/\A\s+or\s+/i', substr($text, $i), $mm) === 1) {
                $rest = substr($text, $i + strlen($mm[0]));
                if (preg_match('/^(more|less)\b/i', $rest) === 1) { $current .= $ch; continue; }
                $parts[] = trim($current);
                $current = '';
                $i += strlen($mm[0]) - 1;
                continue;
            }
            $current .= $ch;
        }
        $parts[] = trim($current);
        $parts = array_values(array_filter($parts, fn($p)=>$p!==''));
        return count($parts) >= 2 ? $parts : [$text];
    }

    /**
     * @return list<string>
     */
    private function splitTopLevelAll(string $text): array
    {
        if (!str_contains(mb_strtolower($text), ' and ')) return [$text];
        $parts = [];
        $current = '';
        $depth = 0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === '(') { $depth++; $current .= $ch; continue; }
            if ($ch === ')') { if ($depth > 0) $depth--; $current .= $ch; continue; }
            if ($depth === 0 && preg_match('/\A\s*,\s*and\s+/i', substr($text, $i), $mm) === 1) {
                $parts[] = trim($current);
                $current = '';
                $i += strlen($mm[0]) - 1;
                continue;
            }
            $current .= $ch;
        }
        $parts[] = trim($current);
        $parts = array_values(array_filter(array_map(fn($p)=>trim($p," \t\n\r\0\x0B."), $parts), fn($p)=>$p!==''));
        return count($parts) > 1 ? $parts : [$text];
    }

    /** @return array<string,mixed> */
    private function parseLeaf(string $text): array
    {
        $t = trim($text, " \t\n\r\0\x0B.");
        $l = mb_strtolower($t);

        // Special phrasing for Night 0 / spec
        $map = [
            "the customer's sim was swapped 60 minutes ago or less" => ['fact'=>'f.mins_since_sim_swap','op'=>'lte','value'=>60],
            "the customer's latest sim swap was 60 minutes ago or less" => ['fact'=>'f.mins_since_sim_swap','op'=>'lte','value'=>60],
            "it's a transfer to a payee they have never paid before" => ['fact'=>'counterparty.is_new','op'=>'eq','value'=>true],
            "it's a transfer to a payee this customer has never paid before" => ['fact'=>'counterparty.is_new','op'=>'eq','value'=>true],
            "it is a transfer to a payee they have never paid before" => ['fact'=>'counterparty.is_new','op'=>'eq','value'=>true],
        ];
        if (isset($map[$l])) return $map[$l];

        // SIM swap phrasings, e.g. "their SIM was swapped 60 minutes ago or less"
        if (str_contains($l, 'sim') && (str_contains($l, 'swap') || str_contains($l, 'swapped'))) {
            if (preg_match('/\b(\d+)\s+minutes?\b/i', $t, $m)) {
                $op = (str_contains($l, 'or more') || str_contains($l, 'at least')) ? 'gte' : 'lte';
                return ['fact'=>'f.mins_since_sim_swap','op'=>$op,'value'=>(int)$m[1]];
            }
        }

        // amount gte
        if (preg_match('/^(?:the amount is|amount is)?\s*(?:at least\s+)?([0-9]+)\s+taka\s+or\s+more$/i', $t, $m) || preg_match('/^the amount is\s+([0-9]+)\s+taka\s+or\s+more$/i', $t, $m)) {
            return ['fact'=>'event.amount','op'=>'gte','value'=>(int)$m[1]];
        }
        if (preg_match('/^the amount is at least\s+([0-9]+)\s+taka$/i', $t, $m)) {
            return ['fact'=>'event.amount','op'=>'gte','value'=>(int)$m[1]];
        }

        // out_count_10m >= N (Night 0 phrasing)
        if (preg_match('/(?:account has already sent|this account already made)\s+(?:at least\s+)?([0-9]+)\s+or\s+more\s+outgoing payments?.+?in the\s+10\s+minutes\b/i', $t, $m) ||
            preg_match('/(?:account has already sent|this account already made)\s+at least\s+([0-9]+)\s+outgoing payments?.+?in the\s+10\s+minutes\b/i', $t, $m)) {
            return ['fact'=>'f.out_count_10m','op'=>'gte','value'=>(int)$m[1]];
        }

        // failed_logins_45m >= N
        if (preg_match('/(?:customer has failed to log in|failed to log in)\s+([0-9]+)\s+or\s+more\s+times\s+in the\s+45\s+minutes\b/i', $t, $m)) {
            return ['fact'=>'f.failed_logins_45m','op'=>'gte','value'=>(int)$m[1]];
        }

        // generic: "the <fact phrase> is <N> or more/less" for known fact names
        $fact = $this->resolveFactPhrase($t);
        if ($fact !== null) {
            if (str_contains($l, ' is missing or null')) return ['fact'=>$fact,'op'=>'is_missing','value'=>null];
            if (preg_match('/\b(\d+)\s+or\s+more\b/i', $t, $m)) return ['fact'=>$fact,'op'=>'gte','value'=>(int)$m[1]];
            if (preg_match('/\bat\s+least\s+(\d+)\b/i', $t, $m)) return ['fact'=>$fact,'op'=>'gte','value'=>(int)$m[1]];
            if (preg_match('/\bno\s+more\s+than\s+(\d+)\b/i', $t, $m)) return ['fact'=>$fact,'op'=>'lte','value'=>(int)$m[1]];
            if (preg_match('/\bmore\s+than\s+(\d+)\b/i', $t, $m)) return ['fact'=>$fact,'op'=>'gt','value'=>(int)$m[1]];
            if (preg_match('/\b(\d+)\s+or\s+less\b/i', $t, $m)) return ['fact'=>$fact,'op'=>'lte','value'=>(int)$m[1]];
            if (preg_match('/\bless\s+than\s+(\d+)\b/i', $t, $m)) return ['fact'=>$fact,'op'=>'lt','value'=>(int)$m[1]];
            if (preg_match('/\bis\s+not\s+equal\s+to\b\s*(.+)$/i', $t, $m)) return ['fact'=>$fact,'op'=>'neq','value'=>$this->parseValue(trim($m[1]))];
            if (preg_match('/\bis\s+equal\s+to\b\s*(.+)$/i', $t, $m)) return ['fact'=>$fact,'op'=>'eq','value'=>$this->parseValue(trim($m[1]))];
            if (preg_match('/\bis\s+true\b/i', $t)) return ['fact'=>$fact,'op'=>'eq','value'=>true];
            if (preg_match('/\bis\s+false\b/i', $t)) return ['fact'=>$fact,'op'=>'eq','value'=>false];
        }

        // boolean / enum direct leaves
        if (preg_match("/^it's a transfer$/i", $t)) return ['fact'=>'event.type','op'=>'eq','value'=>'TRANSFER'];
        if (preg_match('/^the payee is new$/i', $t) || preg_match('/^payee is new$/i', $t)) return ['fact'=>'counterparty.is_new','op'=>'eq','value'=>true];
        if (preg_match('/^the login failed$/i', $t)) return ['fact'=>'event.success','op'=>'eq','value'=>false];
        if (preg_match('/^the login succeeded$/i', $t)) return ['fact'=>'event.success','op'=>'eq','value'=>true];

        // Unknown concept -> missing fact leaf (compile-safe per spec)
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', $t), '_'));
        $slug = substr($slug, 0, 60);
        return ['fact' => '__unsupported:' . $slug, 'op' => 'is_missing', 'value' => null];
    }

    private function resolveFactPhrase(string $text): ?string
    {
        $l = mb_strtolower($text);
        $known = [
            'f.mins_since_sim_swap','f.out_count_10m','f.failed_logins_45m','counterparty.is_new','counterparty.confirmed_fraud',
            'counterparty.first_seen_days','counterparty.mins_since_beneficiary_add','account.balance','txn.hour','txn.geo_is_home','txn.amount_pct_of_monthly_avg',
            'event.amount','event.type','event.rail','event.customer.segment','event.customer.age_band','event.customer.home_geo','event.geo','event.memo',
        ];
        foreach ($known as $k) {
            if (str_contains($l, str_replace('_',' ', $k)) || str_contains($l, $k)) return $k;
        }
        // common phrases
        $phrases = [
            'minutes since the sim swap' => 'f.mins_since_sim_swap',
            'minutes since sim swap' => 'f.mins_since_sim_swap',
            'failed logins in the last 45 minutes' => 'f.failed_logins_45m',
            'failed to log in' => 'f.failed_logins_45m',
            'outgoing payments in the 10 minutes' => 'f.out_count_10m',
            'payee is new' => 'counterparty.is_new',
            'never paid before' => 'counterparty.is_new',
        ];
        foreach ($phrases as $p=>$k) { if (str_contains($l, $p)) return $k; }
        if (preg_match('/\bf\.([a-z0-9_]+)\b/i', $text, $m)) return 'f.' . $m[1];
        if (preg_match('/\b(counterparty\.[a-z_]+|account\.balance|txn\.[a-z_]+|event\.[a-z0-9_.]+)\b/i', $text, $m)) return $m[1];
        return null;
    }

    private function parseValue(string $v): mixed
    {
        $v = trim($v, " \t\n\r\0\x0B.");
        if (preg_match('/^the number\s+(-?[0-9]+)$/i', $v, $m)) return (int) $m[1];
        if (preg_match('/^the string\s+"(.*)"$/is', $v, $m)) return $m[1];
        if (preg_match('/^"?(true|false)"?$/i', $v, $m)) return strtolower($m[1]) === 'true';
        if (preg_match('/^-?[0-9]+$/', $v)) return (int) $v;
        if (preg_match('/^"(.*)"$/s', $v, $m)) return $m[1];
        return $v;
    }

    /**
     * @param array<string,mixed> $node
     * @return list<string>
     */
    private function collectFacts(array $node): array
    {
        if (isset($node['fact']) && is_string($node['fact'])) return [$node['fact']];
        $out = [];
        foreach (['all','any'] as $k) {
            if (isset($node[$k]) && is_array($node[$k])) {
                foreach ($node[$k] as $child) if (is_array($child)) $out = array_merge($out, $this->collectFacts($child));
            }
        }
        if (isset($node['not']) && is_array($node['not'])) $out = array_merge($out, $this->collectFacts($node['not']));
        return $out;
    }
}