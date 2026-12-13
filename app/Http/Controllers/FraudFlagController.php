<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;

class FraudFlagController
{
    public function index()
    {
        $flags = DB::table('confirmed_fraud_counterparties as f')
            ->leftJoin('night_sessions as s', 's.session_id', '=', 'f.session_id')
            ->select('f.*', 's.status as session_status')
            ->orderBy('f.session_id')
            ->orderBy('f.counterparty_account_id')
            ->get();

        return view('fraud.index', compact('flags'));
    }
}
