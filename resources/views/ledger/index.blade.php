@extends('layouts.app')

@section('title', 'Ledger')
@section('heading', 'Ledger')
@section('subtitle', 'Double-entry money movement across sessions.')

@section('actions')
    <form method="GET" action="{{ route('ledger.index') }}" class="flex gap8 center">
        <select name="session">
            <option value="">All sessions</option>
            @foreach ($sessions as $option)
                <option value="{{ $option }}" @selected($option === $session)>{{ $option }}</option>
            @endforeach
        </select>
        <button class="btn btn-primary btn-sm" type="submit">Filter</button>
    </form>
@endsection

@section('content')
    <section class="panel">
        <div class="panel-head">
            <div class="panel-title"><span class="dot"></span>Entries</div>
            <div class="panel-actions">{{ $entries->count() }} shown @if ($session)· filtered by <span class="mono">{{ $session }}</span>@endif</div>
        </div>
        <div class="panel-body flush">
            @if ($entries->isEmpty())
                <x-empty title="No ledger entries" text="Money movement will appear here after transfers are processed." />
            @else
                <div class="table-wrap">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>Session</th>
                                <th>Account</th>
                                <th class="num">Amount</th>
                                <th>Seq</th>
                                <th>Created</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($entries as $entry)
                                <tr>
                                    <td><x-badge :value="$entry->entry_type" /></td>
                                    <td class="mono">{{ $entry->session_id }}</td>
                                    <td class="mono">{{ $entry->account_id }}</td>
                                    <td class="num">{{ number_format((int) $entry->amount) }}</td>
                                    <td class="mono dim">{{ $entry->seq }}</td>
                                    <td class="mono dim nowrap">{{ $entry->created_at }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
