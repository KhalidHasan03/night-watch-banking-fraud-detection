<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;

class HoldController
{
    public function index()
    {
        $holds = DB::table('account_holds as h')
            ->leftJoin('night_sessions as s', 's.session_id', '=', 'h.session_id')
            ->select('h.*', 's.status as session_status')
            ->orderByDesc('h.seq')
            ->get();

        $open = $holds->where('status', 'OPEN')->count();
        $released = $holds->where('status', 'RELEASED_FRAUD')->count();
        $captured = $holds->where('status', 'CAPTURED_LEGIT')->count();

        return view('holds.index', compact('holds', 'open', 'released', 'captured'));
    }
}
