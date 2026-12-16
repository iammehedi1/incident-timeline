@extends('layout')
@section('title', 'Incidents')
@section('content')
@php($fmt = fn ($v) => $v === null ? 'n/a' : \App\Support\Time::duration($v))
<main id="main" class="wrap workpanel">
    <div class="panel-grid">
        <div class="stack">
            <section aria-labelledby="list-h">
                <div class="section-head"><h1 id="list-h">Incidents</h1><span class="hint">{{ $incidents->count() }} total</span></div>
                @if (session('status'))<p class="flash" role="status">{{ session('status') }}</p>@endif
                @if ($incidents->isEmpty())
                    <p class="empty">No incidents yet. Open one with the form, or run <code>php artisan db:seed</code> for the sample checkout incident.</p>
                @else
                    <ul class="incident-list">
                        @foreach ($incidents as $incident)
                            <li>
                                <a href="{{ route('incidents.show', $incident) }}">{{ $incident->title }}</a>
                                <span class="hint"><span class="sev sev-{{ $incident->severity }}" style="height:1.375rem;font-size:0.75rem">{{ strtoupper($incident->severity) }}</span> {{ ucfirst($incident->status) }} · started <time datetime="{{ $incident->started_at->format('Y-m-d\TH:i:s\Z') }}">{{ $incident->started_at->format('Y-m-d H:i') }} UTC</time></span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            @if ($incidents->isNotEmpty())
            <section aria-labelledby="mttx-h">
                <div class="section-head"><h2 id="mttx-h">Response metrics</h2><span class="hint">Incidents without a milestone are left out of that metric</span></div>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr><th scope="col">Across all incidents</th>@foreach (\App\Support\IncidentPolicy::METRICS as $k => $m)<th scope="col" class="num">{{ strtoupper($k) }}</th>@endforeach</tr></thead>
                        <tbody>
                            <tr><td>Mean (MTTD, MTTA, MTTM, MTTR)</td>@foreach ($portfolio as $s)<td class="num">{{ $fmt($s['mean']) }}</td>@endforeach</tr>
                            <tr><td>Median</td>@foreach ($portfolio as $s)<td class="num">{{ $fmt($s['median']) }}</td>@endforeach</tr>
                            <tr><td>Incidents counted (n)</td>@foreach ($portfolio as $s)<td class="num">{{ $s['n'] }}</td>@endforeach</tr>
                        </tbody>
                    </table>
                </div>
            </section>
            @endif
        </div>
        <aside>
            <section class="box" aria-labelledby="open-h">
                <h2 id="open-h">Open an incident</h2>
                <form class="form-grid" method="post" action="{{ route('incidents.store') }}" novalidate style="margin-top:1rem">
                    @csrf
                    @include('incidents._field', ['name' => 'title', 'label' => 'Title', 'max' => 160])
                    <div class="field">
                        <label for="severity">Severity</label>
                        <select id="severity" name="severity">
                            @foreach (\App\Support\IncidentPolicy::SEVERITIES as $k => $s)<option value="{{ $k }}" @selected(old('severity', 'sev2') === $k)>{{ $s['label'] }}: {{ $s['meaning'] }}</option>@endforeach
                        </select>
                        @error('severity')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    @include('incidents._field', ['name' => 'affected_service', 'label' => 'Affected', 'max' => 160, 'hint' => 'Customer words, for example "Checkout on shop.example.com".'])
                    @include('incidents._field', ['name' => 'timezone', 'label' => 'Incident time zone', 'hint' => 'IANA name, for example America/Chicago. Storage stays UTC.', 'value' => 'UTC'])
                    <div class="field">
                        <label for="started_at">Impact started (in that zone)</label>
                        <input id="started_at" name="started_at" type="datetime-local" step="1" value="{{ old('started_at') }}" @error('started_at') aria-invalid="true" aria-describedby="started_at-error" @enderror>
                        @error('started_at')<p class="error" id="started_at-error">{{ $message }}</p>@enderror
                    </div>
                    @include('incidents._field', ['name' => 'summary', 'label' => 'Internal summary', 'textarea' => true])
                    @include('incidents._field', ['name' => 'customer_impact', 'label' => 'Customer impact', 'textarea' => true, 'hint' => 'Appears in customer updates and status posts.'])
                    <div class="actions"><button class="btn" type="submit">Open incident</button></div>
                </form>
            </section>
        </aside>
    </div>
</main>
@endsection
