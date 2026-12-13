@extends('layouts.app')

@section('title', 'Session '.$row->session_id)
@section('heading', 'Session '.$row->session_id)
@section('subtitle', 'Full audit trail for this simulated night.')

@section('actions')
    <a class="btn btn-ghost" href="{{ route('sessions.index') }}">Back to sessions</a>
    <a class="btn btn-primary" href="{{ route('simulator.index') }}">Simulator</a>
@endsection

@section('content')
    <section class="panel">
        <div class="panel-head">
            <div class="panel-title"><span class="dot"></span>Session state</div>
            <div class="panel-actions"><x-badge :value="$row->status" /></div>
        </div>
        <div class="panel-body">
            <div class="kv">
                <div><div class="k">Default decision</div><div class="v"><x-badge :value="$row->default_decision" /></div></div>
                <div><div class="k">Next expected seq</div><div class="v">{{ $row->next_expected_seq }}</div></div>
                <div><div class="k">Active ruleset</div><div class="v">{{ $row->active_ruleset_id !== null ? '#'.$row->active_ruleset_id : '—' }}</div></div>
                <div><div class="k">Updated</div><div class="v">{{ $row->updated_at }}</div></div>
                <div><div class="k">Created</div><div class="v">{{ $row->created_at }}</div></div>
            </div>
        </div>
    </section>

    <div class="grid stats">
        <x-stat label="Accounts" :value="$accounts->count()" tone="info" />
        <x-stat label="Events" :value="$events->count()" tone="default" />
        <x-stat label="Open holds" :value="$holds->where('status', 'OPEN')->count()" tone="warn" />
        <x-stat label="Fraud flags" :value="$fraud->count()" tone="bad" />
    </div>

    <section class="panel">
        <div class="panel-head"><div class="panel-title"><span class="dot"></span>Accounts</div></div>
        <div class="panel-body flush">
            @if ($accounts->isEmpty())
                <x-empty title="No accounts" text="This session has no funded accounts." />
            @else
                <div class="table-wrap">
                    <table class="tbl">
                        <thead><tr><th>Account</th><th class="num">Available</th><th class="num">Held</th><th>Frozen</th></tr></thead>
                        <tbody>
                            @foreach ($accounts as $account)
                                <tr>
                                    <td class="mono">{{ $account->account_id }}</td>
                                    <td class="num">{{ number_format((int) $account->available_balance) }}</td>
                                    <td class="num">{{ number_format((int) $account->reserved_balance) }}</td>
                                    <td>@if ($account->is_frozen)<x-badge value="FROZEN" kind="bad" />@else <span class="dim">no</span> @endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-title"><span class="dot"></span>Events</div>
            <div class="panel-actions">{{ $events->count() }} processed</div>
        </div>
        <div class="panel-body">
            @if ($events->isEmpty())
                <x-empty title="No events" text="Nothing has been delivered yet." />
            @else
                @foreach ($events as $event)
                    <details class="rules">
                        <summary>
                            <span class="mono dim">#{{ $event->seq }}</span>
                            <x-badge :value="$event->type" />
                            <x-badge :value="$event->decision ?? '—'" />
                            @if ($event->reason)
                                <span class="mono dim">{{ $event->reason }}</span>
                            @endif
                            <span class="dim mono" style="margin-left:auto">
                                {{ $event->balance_after !== null ? number_format((int) $event->balance_after) : '' }}
                            </span>
                        </summary>
                        <div class="rules-body">
                            <div class="chips mt8">
                                @foreach (($event->resp['reason_codes'] ?? []) as $code)
                                    <x-badge :value="$code" kind="warn" />
                                @endforeach
                                @foreach (($event->actions ?? []) as $action)
                                    <x-badge :value="$action" kind="violet" />
                                @endforeach
                            </div>
                            <x-json :data="$event->resp" class="mt12" />
                        </div>
                    </details>
                @endforeach
            @endif
        </div>
    </section>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head"><div class="panel-title"><span class="dot"></span>Rulesets</div></div>
            <div class="panel-body">
                @if ($rulesets->isEmpty())
                    <x-empty title="No rulesets" text="Rules have not been compiled for this session." />
                @else
                    @foreach ($rulesets as $ruleset)
                        <details class="rules" @if ($active && $active->id === $ruleset->id) open @endif>
                            <summary>
                                <span class="mono dim">seq {{ $ruleset->seq }}</span>
                                <x-badge :value="$ruleset->compilation_status" />
                                <span class="dim">default</span>
                                <x-badge :value="$ruleset->default_decision" />
                                @if ($active && $active->id === $ruleset->id)
                                    <x-badge value="ACTIVE" kind="good" />
                                @endif
                            </summary>
                            <div class="rules-body">
                                <div class="chips mt8">
                                    @forelse (($ruleset->facts ?? []) as $fact)
                                        <x-badge :value="$fact" kind="muted" />
                                    @empty
                                        <span class="dim">No required facts.</span>
                                    @endforelse
                                </div>
                                <x-json :data="$ruleset->rules" class="mt12" />
                            </div>
                        </details>
                    @endforeach
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head"><div class="panel-title"><span class="dot"></span>Holds</div></div>
            <div class="panel-body flush">
                @if ($holds->isEmpty())
                    <x-empty title="No holds" text="No money is currently held." />
                @else
                    <div class="table-wrap">
                        <table class="tbl">
                            <thead><tr><th>Acct</th><th class="num">Amount</th><th>Status</th><th>Seq</th></tr></thead>
                            <tbody>
                                @foreach ($holds as $hold)
                                    <tr>
                                        <td class="mono">{{ $hold->account_id }}</td>
                                        <td class="num">{{ number_format((int) $hold->amount) }}</td>
                                        <td><x-badge :value="$hold->status" /></td>
                                        <td class="mono dim">{{ $hold->seq }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>
    </div>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head"><div class="panel-title"><span class="dot"></span>Fraud counterparties</div></div>
            <div class="panel-body flush">
                @if ($fraud->isEmpty())
                    <x-empty title="No fraud flags" text="No counterparty has been confirmed fraudulent." />
                @else
                    <div class="table-wrap">
                        <table class="tbl">
                            <thead><tr><th>Counterparty</th><th>Confirmed by seq</th></tr></thead>
                            <tbody>
                                @foreach ($fraud as $flag)
                                    <tr>
                                        <td class="mono">{{ $flag->counterparty_account_id }}</td>
                                        <td class="mono dim">{{ $flag->confirmed_by_seq }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <div class="panel-title"><span class="dot"></span>Ledger</div>
                <div class="panel-actions">{{ $ledger->count() }} entries</div>
            </div>
            <div class="panel-body flush">
                @if ($ledger->isEmpty())
                    <x-empty title="No ledger entries" text="Money movement will appear here." />
                @else
                    <div class="table-wrap">
                        <table class="tbl">
                            <thead><tr><th>Type</th><th>Acct</th><th class="num">Amount</th></tr></thead>
                            <tbody>
                                @foreach ($ledger as $entry)
                                    <tr>
                                        <td><x-badge :value="$entry->entry_type" /></td>
                                        <td class="mono">{{ $entry->account_id }}</td>
                                        <td class="num">{{ number_format((int) $entry->amount) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
