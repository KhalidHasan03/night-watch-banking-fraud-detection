<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DecodesPayloads;
use Illuminate\Support\Facades\DB;

class RulesetController
{
    use DecodesPayloads;

    public function index()
    {
        $rulesets = DB::table('rulesets as r')
            ->leftJoin('night_sessions as s', 's.session_id', '=', 'r.session_id')
            ->select('r.*', 's.status as session_status', 's.default_decision as session_default')
            ->orderByDesc('r.id')
            ->get()
            ->map(fn (object $ruleset) => $this->decorateRuleset($ruleset));

        return view('rulesets.index', compact('rulesets'));
    }
}
