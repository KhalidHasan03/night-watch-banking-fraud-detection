@extends('layouts.app')

@section('title', 'Fraud flags')
@section('heading', 'Fraud flags')
@section('subtitle', 'Counterparty accounts confirmed fraudulent by analyst verdicts.')

@section('content')
    <section class="panel">
        <div class="panel-head">
            <div class="panel-title"><span class="dot"></span>Confirmed counterparties</div>
            <div class="panel-actions">{{ $flags->count() }} records</div>
        </div>
        <div class="panel-body flush">
            @if ($flags->isEmpty())
                <x-empty title="No fraud flags" text="Confirm a counterparty as fraud via an ANALYST_VERDICT event." />
            @else
                <div class="table-wrap">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>Session</th>
                                <th>Counterparty</th>
                                <th>Confirmed by seq</th>
                                <th>Session status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($flags as $flag)
                                <tr class="row-link" onclick="window.location='{{ route('sessions.show', $flag->session_id) }}'">
                                    <td class="mono">{{ $flag->session_id }}</td>
                                    <td class="mono">{{ $flag->counterparty_account_id }}</td>
                                    <td class="mono dim">{{ $flag->confirmed_by_seq }}</td>
                                    <td><x-badge :value="$flag->session_status ?? '—'" /></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
