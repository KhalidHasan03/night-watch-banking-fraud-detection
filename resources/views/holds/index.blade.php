@extends('layouts.app')

@section('title', 'Holds')
@section('heading', 'Holds')
@section('subtitle', 'Reserved funds awaiting analyst verdict.')

@section('content')
    <div class="grid stats">
        <x-stat label="Open holds" :value="$open" tone="warn" />
        <x-stat label="Released as fraud" :value="$released" tone="bad" />
        <x-stat label="Captured as legit" :value="$captured" tone="good" />
        <x-stat label="Total holds" :value="$holds->count()" tone="info" />
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-title"><span class="dot"></span>All holds</div>
            <div class="panel-actions">{{ $holds->count() }} records</div>
        </div>
        <div class="panel-body flush">
            @if ($holds->isEmpty())
                <x-empty title="No holds" text="Holds are created when a transfer matches a HOLD rule." />
            @else
                <div class="table-wrap">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>Session</th>
                                <th>Account</th>
                                <th class="num">Amount</th>
                                <th>Status</th>
                                <th>Seq</th>
                                <th>Hour bucket</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($holds as $hold)
                                <tr class="row-link" onclick="window.location='{{ route('sessions.show', $hold->session_id) }}'">
                                    <td class="mono">{{ $hold->session_id }}</td>
                                    <td class="mono">{{ $hold->account_id }}</td>
                                    <td class="num">{{ number_format((int) $hold->amount) }}</td>
                                    <td><x-badge :value="$hold->status" /></td>
                                    <td class="mono dim">{{ $hold->seq }}</td>
                                    <td class="mono dim nowrap">{{ $hold->dhaka_hour_bucket }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
