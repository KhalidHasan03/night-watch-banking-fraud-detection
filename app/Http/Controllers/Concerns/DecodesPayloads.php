<?php

namespace App\Http\Controllers\Concerns;

trait DecodesPayloads
{
    /** @return array<string,mixed> */
    protected function decodeResponse(?string $raw): array
    {
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    protected function decorateEvent(object $row): object
    {
        $resp = $this->decodeResponse($row->response_json ?? null);
        $row->type = $row->event_type ?? null;
        $row->resp = $resp;
        $row->reason = $resp['reason_codes'][0] ?? null;
        $row->actions = $resp['actions'] ?? [];
        $row->balance_after = $resp['balance_after'] ?? null;
        $row->facts = $resp['facts'] ?? [];
        return $row;
    }

    protected function decorateRuleset(object $row): object
    {
        $compiled = json_decode((string) ($row->compiled_rules_json ?? '[]'), true);
        $facts = json_decode((string) ($row->required_facts_json ?? '[]'), true);
        $row->rules = is_array($compiled) ? $compiled : [];
        $row->facts = is_array($facts) ? $facts : [];
        return $row;
    }
}
