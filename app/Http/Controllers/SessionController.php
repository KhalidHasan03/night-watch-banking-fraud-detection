<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DecodesPayloads;
use Illuminate\Support\Facades\DB;

class SessionController
{
    use DecodesPayloads;

    public function index()
    {
        $sessions = DB::table('night_sessions')
            ->select(
                'night_sessions.*',
                DB::raw('(select count(*) from session_accounts a where a.session_id = night_sessions.session_id) as accounts_count'),
                DB::raw('(select count(*) from session_events e where e.session_id = night_sessions.session_id) as events_count'),
                DB::raw("(select count(*) from account_holds h where h.session_id = night_sessions.session_id and h.status = 'OPEN') as open_holds_count")
            )
            ->orderByDesc('created_at')
            ->get();

        return view('sessions.index', compact('sessions'));
    }

    public function show(string $session)
    {
        $row = DB::table('night_sessions')->where('session_id', $session)->first();
        abort_if($row === null, 404, 'Session not found');

        $accounts = DB::table('session_accounts')
            ->where('session_id', $session)
            ->orderBy('account_id')
            ->get();

        $events = DB::table('session_events')
            ->where('session_id', $session)
            ->orderBy('seq')
            ->get()
            ->map(fn (object $event) => $this->decorateEvent($event));

        $rulesets = DB::table('rulesets')
            ->where('session_id', $session)
            ->orderByDesc('seq')
            ->get()
            ->map(fn (object $ruleset) => $this->decorateRuleset($ruleset));

        $active = null;
        if ($row->active_ruleset_id !== null) {
            $active = $rulesets->firstWhere('id', (int) $row->active_ruleset_id);
        }

        $holds = DB::table('account_holds')
            ->where('session_id', $session)
            ->orderByDesc('seq')
            ->get();

        $fraud = DB::table('confirmed_fraud_counterparties')
            ->where('session_id', $session)
            ->orderBy('counterparty_account_id')
            ->get();

        $ledger = DB::table('ledger_entries')
            ->where('session_id', $session)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return view('sessions.show', compact('row', 'accounts', 'events', 'rulesets', 'active', 'holds', 'fraud', 'ledger'));
    }
}
