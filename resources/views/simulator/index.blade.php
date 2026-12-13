@extends('layouts.app')

@section('title', 'Simulator')
@section('heading', 'Simulator')
@section('subtitle', 'Send a single event or replay the full Night 0 scripted deliveries.')

@section('actions')
    <a class="btn btn-ghost" href="{{ route('sessions.index') }}">Sessions</a>
    <a class="btn btn-ghost" href="{{ route('dashboard') }}">Overview</a>
@endsection

@section('content')
    @php $result = $result ?? null; @endphp

    @if ($result)
        <section class="panel">
            <div class="panel-head">
                <div class="panel-title">
                    <span class="dot"></span>
                    @if (($result['mode'] ?? '') === 'night0') Night 0 replay @else Event result @endif
                </div>
                <div class="panel-actions">
                    @if (!empty($result['ok']))
                        <x-badge value="SUCCESS" kind="good" />
                    @else
                        <x-badge value="FAILED" kind="bad" />
                    @endif
                    @if (!empty($result['session_id']))
                        <a class="link mono" href="{{ route('sessions.show', $result['session_id']) }}">{{ $result['session_id'] }}</a>
                    @endif
                </div>
            </div>
            <div class="panel-body">
                @if (($result['mode'] ?? '') === 'night0')
                    @if (!empty($result['error']))
                        <div class="flash err">{{ $result['error'] }}</div>
                    @endif
                    <div class="table-wrap">
                        <table class="tbl">
                            <thead><tr><th>Seq</th><th>Type</th><th>HTTP</th><th>Decision</th><th>Reasons</th></tr></thead>
                            <tbody>
                                @foreach (($result['results'] ?? []) as $step)
                                    <tr>
                                        <td class="mono">{{ $step['seq'] }}</td>
                                        <td><x-badge :value="$step['type']" /></td>
                                        <td class="mono">{{ $step['status'] }}</td>
                                        <td>
                                            @if (($step['body']['decision'] ?? null) !== null)
                                                <x-badge :value="$step['body']['decision']" />
                                            @else
                                                <span class="dim">—</span>
                                            @endif
                                        </td>
                                        <td class="mono dim">
                                            {{ implode(', ', $step['body']['reason_codes'] ?? []) }}
                                            @if (!empty($step['error'])) {{ $step['error'] }} @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="flex between center gap8" style="flex-wrap: wrap;">
                        <div class="chips">
                            <span class="dim">HTTP</span>
                            <span class="badge b-muted mono">{{ $result['status'] ?? '—' }}</span>
                            @if (!empty($result['seq']))
                                <span class="dim">seq</span>
                                <span class="badge b-muted mono">{{ $result['seq'] }}</span>
                            @endif
                            @if (!empty($result['type']))
                                <x-badge :value="$result['type']" />
                            @endif
                        </div>
                    </div>
                    @if (!empty($result['error']))
                        <div class="flash err mt12">{{ $result['error'] }}</div>
                    @endif
                    <x-json :data="$result['body'] ?? []" class="mt12" />
                @endif
            </div>
        </section>
    @endif

    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <div class="panel-title"><span class="dot"></span>Send a single event</div>
                <div class="panel-actions">
                    <select id="preset">
                        <option value="">Custom / manual</option>
                        @foreach ($presets as $preset)
                            <option value="{{ $preset['seq'] }}">seq {{ $preset['seq'] }} · {{ $preset['type'] }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="panel-body">
                <form method="POST" action="{{ route('simulator.event') }}">
                    @csrf
                    <div class="field">
                        <label for="payload">Event JSON</label>
                        <textarea id="payload" name="payload" spellcheck="false">{{ old('payload', $payload) }}</textarea>
                        <p class="hint">POSTs to <code>/decide</code> semantics. Fields are validated exactly like the ingest endpoint.</p>
                    </div>
                    <div class="flex between center gap8 mt12">
                        <span class="hint">Preset loaded from <code>docs/Night_Watch_Night_0.json</code></span>
                        <button class="btn btn-primary" type="submit">Send event</button>
                    </div>
                </form>
            </div>
        </section>

        <div class="stack">
            <section class="panel">
                <div class="panel-head"><div class="panel-title"><span class="dot"></span>Run Night 0</div></div>
                <div class="panel-body">
                    @if ($night0 === null)
                        <x-empty title="Script not found" text="docs/Night_Watch_Night_0.json is missing." />
                    @else
                        <form method="POST" action="{{ route('simulator.night0') }}">
                            @csrf
                            <div class="field">
                                <label for="session_id">Session ID (optional)</label>
                                <input id="session_id" type="text" name="session_id" value="{{ old('session_id') }}" placeholder="auto-generated S-DEMO-…" maxlength="64">
                                <p class="hint">Replays all {{ count($presets) }} deliveries in order and stops on the first failure.</p>
                            </div>
                            <button class="btn btn-primary mt12" type="submit">Run full Night 0</button>
                        </form>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <div class="panel-title"><span class="dot"></span>Recent sessions</div>
                    <div class="panel-actions"><a class="link" href="{{ route('sessions.index') }}">All</a></div>
                </div>
                <div class="panel-body flush">
                    @if ($sessions->isEmpty())
                        <x-empty title="No sessions" text="Run Night 0 to create the first one." />
                    @else
                        <div class="table-wrap">
                            <table class="tbl">
                                <thead><tr><th>Session</th><th>Status</th><th>Next</th></tr></thead>
                                <tbody>
                                    @foreach ($sessions as $session)
                                        <tr class="row-link" onclick="window.location='{{ route('sessions.show', $session->session_id) }}'">
                                            <td class="mono">{{ $session->session_id }}</td>
                                            <td><x-badge :value="$session->status" /></td>
                                            <td class="mono dim">{{ $session->next_expected_seq }}</td>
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

    <script type="application/json" id="preset-data">{!! json_encode($presets, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!}</script>
    <script>
        (function () {
            var data = document.getElementById('preset-data');
            var select = document.getElementById('preset');
            var area = document.getElementById('payload');
            if (!data || !select || !area) return;
            var presets = [];
            try { presets = JSON.parse(data.textContent || '[]'); } catch (e) { presets = []; }
            select.addEventListener('change', function () {
                var match = presets.find(function (p) { return String(p.seq) === select.value; });
                if (match) area.value = match.json;
            });
        })();
    </script>
@endsection
