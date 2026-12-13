@extends('layouts.app')

@section('title', 'Rulesets')
@section('heading', 'Rulesets')
@section('subtitle', 'Compiled rule programs per session, newest first.')

@section('content')
    @if ($rulesets->isEmpty())
        <section class="panel">
            <x-empty title="No rulesets" text="Send a RULES_UPDATE event from the simulator to compile rules." />
        </section>
    @else
        @foreach ($rulesets as $ruleset)
            <section class="panel">
                <div class="panel-head">
                    <div class="panel-title">
                        <span class="dot"></span>
                        <span class="mono">{{ $ruleset->session_id }}</span>
                        <span class="dim">seq {{ $ruleset->seq }}</span>
                    </div>
                    <div class="panel-actions">
                        <x-badge :value="$ruleset->compilation_status" />
                        <span class="dim">default</span>
                        <x-badge :value="$ruleset->default_decision" />
                    </div>
                </div>
                <div class="panel-body">
                    <div class="flex between center gap8" style="flex-wrap: wrap;">
                        <div class="chips">
                            @forelse (($ruleset->facts ?? []) as $fact)
                                <x-badge :value="$fact" kind="muted" />
                            @empty
                                <span class="dim">No required facts.</span>
                            @endforelse
                        </div>
                        <a class="link" href="{{ route('sessions.show', $ruleset->session_id) }}">Open session →</a>
                    </div>
                    @if ($ruleset->compilation_status === 'FAILED')
                        <div class="flash err mt12">Compilation failed for this ruleset.</div>
                    @else
                        <x-json :data="$ruleset->rules" class="mt12" />
                    @endif
                </div>
            </section>
        @endforeach
    @endif
@endsection
