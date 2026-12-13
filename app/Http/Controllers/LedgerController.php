<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LedgerController
{
    public function index(Request $request)
    {
        $session = $request->query('session');
        $session = is_string($session) && $session !== '' ? $session : null;

        $query = DB::table('ledger_entries as l')
            ->leftJoin('night_sessions as s', 's.session_id', '=', 'l.session_id')
            ->select('l.*', 's.status as session_status');

        if ($session !== null) {
            $query->where('l.session_id', $session);
        }

        $entries = $query->orderByDesc('l.id')->limit(200)->get();
        $sessions = DB::table('night_sessions')->orderBy('session_id')->pluck('session_id');

        return view('ledger.index', compact('entries', 'session', 'sessions'));
    }
}
