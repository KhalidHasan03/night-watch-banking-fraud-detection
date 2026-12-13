@extends('layouts.app')

@section('title', 'Overview')
@section('heading', 'Overview')
@section('subtitle', 'Live snapshot of Night Watch sessions, decisions, holds and money movement.')

@section('actions')
    <a class="btn btn-ghost" href="{{ route('sessions.index') }}">All sessions</a>
    <a class="btn btn-primary" href="{{ route('simulator.index') }}">Open simulator</a>
@endsection

@section('content')
    <div class="grid stats">
        <x-stat label="Sessions" :value="$stats['sessions']" :hint="$stats['active'].' active'" tone="info" />
        <x-stat label="Accounts" :value="$stats['accounts']" :hint="number_format($stats['available']).' BDT available'" tone="good" />
        <x-stat label="Events" :value="$stats['events']" hint="decisions recorded" tone="default" />
        <x-stat label="Open holds" :value="$stats['open_holds']" :hint="$stats['fraud_flags'].' fraud flags'" tone="warn" />
    </div>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <div class="panel-title"><span class="dot"></span>Recent decisions</div>
                <div class="panel-actions"><a class="link" href="{{ route('sessions.index') }}">View all</a></div>
            </div>
            <div class="panel-body flush">
                @if ($recent->isEmpty())
                    <x-empty title="No events yet" text="Use the simulator to send your first event." />
                @else
                    <div class="table-wrap">
                        <table class="tbl">
                            <thead>
                                <tr>
                                    <th>Session</th>
                                    <th>Seq</th>
                                    <th>Type</th>
                                    <th>Decision</th>
                                    <th>Reason</th>
                                    <th class="num">Balance</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($recent as $event)
                                    <tr class="row-link" onclick="window.location='{{ route('sessions.show', $event->session_id) }}'">
                                        <td class="mono">{{ $event->session_id }}</td>
                                        <td class="num">{{ $event->seq }}</td>
                                        <td><x-badge :value="$event->type" /></td>
                                        <td><x-badge :value="$event->decision ?? '—'" /></td>
                                        <td class="mono dim">{{ $event->reason ?? '—' }}</td>
                                        <td class="num">{{ $event->balance_after !== null ? number_format((int) $event->balance_after) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>

        <div class="stack">
            <section class="panel">
                <div class="panel-head"><div class="panel-title"><span class="dot"></span>Decision distribution</div></div>
                <div class="panel-body">
                    @if ($decisionCounts === [])
                        <x-empty title="No decisions yet" text="Decisions appear once events are processed." />
                    @else
                        <div class="bars">
                            @foreach ($decisionCounts as $decision => $count)
                                @php
                                    $clue = ['APPROVE' => 'good', 'HOLD' => 'warn', 'DECLINE' => 'bad', 'ACK' => 'info'][$decision] ?? 'muted';
                                @endphp
                                <div class="bar-row">
                                    <span class="mono">{{ $decision }}</span>
                                    <div class="bar-track"><div class="bar-fill {{ $clue }}" style="width: {{ (int) round($count / $maxDecision * 100) }}%"></div></div>
                                    <span class="cnt">{{ $count }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <div class="panel-title"><span class="dot"></span>Latest sessions</div>
                    <div class="panel-actions"><a class="link" href="{{ route('sessions.index') }}">All</a></div>
                </div>
                <div class="panel-body flush">
                    @if ($sessions->isEmpty())
                        <x-empty title="No sessions yet" text="Run Night 0 from the simulator." />
                    @else
                        <div class="table-wrap">
                            <table class="tbl">
                                <thead><tr><th>Session</th><th>Status</th><th>Default</th></tr></thead>
                                <tbody>
                                    @foreach ($sessions as $session)
                                        <tr class="row-link" onclick="window.location='{{ route('sessions.show', $session->session_id) }}'">
                                            <td class="mono">{{ $session->session_id }}</td>
                                            <td><x-badge :value="$session->status" /></td>
                                            <td><x-badge :value="$session->default_decision" /></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
