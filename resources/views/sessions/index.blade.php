@extends('layouts.app')

@section('title', 'Sessions')
@section('heading', 'Sessions')
@section('subtitle', 'Every simulated night with its accounts, events, rulesets and holds.')

@section('actions')
    <a class="btn btn-primary" href="{{ route('simulator.index') }}">New session</a>
@endsection

@section('content')
    <section class="panel">
        <div class="panel-head">
            <div class="panel-title"><span class="dot"></span>All sessions</div>
            <div class="panel-actions">{{ $sessions->count() }} total</div>
        </div>
        <div class="panel-body flush">
            @if ($sessions->isEmpty())
                <x-empty title="No sessions" text="Start one by running Night 0 in the simulator." />
            @else
                <div class="table-wrap">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>Session</th>
                                <th>Status</th>
                                <th>Default</th>
                                <th class="num">Accounts</th>
                                <th class="num">Events</th>
                                <th class="num">Open holds</th>
                                <th>Next seq</th>
                                <th>Created</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sessions as $session)
                                <tr class="row-link" onclick="window.location='{{ route('sessions.show', $session->session_id) }}'">
                                    <td class="mono">{{ $session->session_id }}</td>
                                    <td><x-badge :value="$session->status" /></td>
                                    <td><x-badge :value="$session->default_decision" /></td>
                                    <td class="num">{{ $session->accounts_count }}</td>
                                    <td class="num">{{ $session->events_count }}</td>
                                    <td class="num">{{ $session->open_holds_count }}</td>
                                    <td class="mono dim">{{ $session->next_expected_seq }}</td>
                                    <td class="mono dim nowrap">{{ $session->created_at }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
