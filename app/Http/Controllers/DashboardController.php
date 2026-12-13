<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DecodesPayloads;
use Illuminate\Support\Facades\DB;

class DashboardController
{
    use DecodesPayloads;

    public function index()
    {
        $sessionsByStatus = DB::table('night_sessions')
            ->select('status', DB::raw('count(*) as c'))
            ->groupBy('status')
            ->pluck('c', 'status');

        $decisionRows = DB::table('session_events')
            ->select('decision', DB::raw('count(*) as c'))
            ->groupBy('decision')
            ->get();
        $decisionCounts = [];
        foreach ($decisionRows as $row) {
            $decisionCounts[$row->decision ?? '—'] = (int) $row->c;
        }
        arsort($decisionCounts);
        $maxDecision = max(1, $decisionCounts === [] ? 1 : max($decisionCounts));

        $stats = [
            'sessions' => (int) DB::table('night_sessions')->count(),
            'active' => (int) ($sessionsByStatus['ACTIVE'] ?? 0),
            'accounts' => (int) DB::table('session_accounts')->count(),
            'events' => (int) DB::table('session_events')->count(),
            'open_holds' => (int) DB::table('account_holds')->where('status', 'OPEN')->count(),
            'fraud_flags' => (int) DB::table('confirmed_fraud_counterparties')->count(),
            'ledger' => (int) DB::table('ledger_entries')->count(),
            'available' => (int) DB::table('session_accounts')->sum('available_balance'),
        ];

        $recent = DB::table('session_events')
            ->orderByDesc('id')
            ->limit(12)
            ->get()
            ->map(fn (object $row) => $this->decorateEvent($row));

        $sessions = DB::table('night_sessions')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get();

        return view('dashboard', compact('stats', 'sessionsByStatus', 'decisionCounts', 'maxDecision', 'recent', 'sessions'));
    }
}
