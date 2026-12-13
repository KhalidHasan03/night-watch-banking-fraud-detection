<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') · Night Watch</title>
    <link rel="stylesheet" href="{{ asset('css/nightwatch.css') }}">
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <div class="brand">
            <div class="brand-mark">NW</div>
            <div class="brand-text">
                <strong>Night Watch</strong>
                <span>Fraud decision service</span>
            </div>
        </div>

        <nav class="nav">
            @php
                $nav = [
                    ['route' => 'dashboard', 'href' => route('dashboard'), 'label' => 'Overview', 'icon' => '◧'],
                    ['route' => 'sessions.*', 'href' => route('sessions.index'), 'label' => 'Sessions', 'icon' => '▤'],
                    ['route' => 'rulesets.*', 'href' => route('rulesets.index'), 'label' => 'Rulesets', 'icon' => '⚖'],
                    ['route' => 'holds.*', 'href' => route('holds.index'), 'label' => 'Holds', 'icon' => '⏸'],
                    ['route' => 'fraud.*', 'href' => route('fraud.index'), 'label' => 'Fraud flags', 'icon' => '⚑'],
                    ['route' => 'ledger.*', 'href' => route('ledger.index'), 'label' => 'Ledger', 'icon' => '≡'],
                    ['route' => 'simulator.*', 'href' => route('simulator.index'), 'label' => 'Simulator', 'icon' => '⌘'],
                ];
            @endphp
            @foreach ($nav as $item)
                <a class="nav-link {{ request()->routeIs($item['route']) ? 'active' : '' }}" href="{{ $item['href'] }}">
                    <span class="ico">{{ $item['icon'] }}</span>{{ $item['label'] }}
                </a>
            @endforeach
        </nav>

        <div class="side-foot">
            <a class="pill-link" href="{{ route('health') }}" target="_blank" rel="noopener">/health</a>
            <a class="pill-link" href="{{ url('/up') }}" target="_blank" rel="noopener">status</a>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <div>
                <h1 class="page-title">@yield('heading', 'Dashboard')</h1>
                @hasSection('subtitle')
                    <p class="page-sub">@yield('subtitle')</p>
                @endif
            </div>
            <div class="top-actions">@yield('actions')</div>
        </header>

        <main class="content">
            @if (session('status'))
                <div class="flash ok">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="flash err">{{ session('error') }}</div>
            @endif

            @yield('content')
        </main>

        <footer class="foot">
            Night Watch · Laravel {{ app()->version() }} · Dhaka time · <span class="mono">{{ now()->timezone('Asia/Dhaka')->format('Y-m-d H:i') }}</span>
        </footer>
    </div>
</div>
</body>
</html>
