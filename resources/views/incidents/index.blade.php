@extends('layout')
@section('title', 'Incidents')
@section('content')
<main id="main" class="wrap workspace">
    <section aria-labelledby="list-h">
        <div class="section-head"><h1 id="list-h">Incidents</h1><span class="hint">{{ $incidents->count() }} total</span></div>
        @if (session('status'))<p class="flash" role="status">{{ session('status') }}</p>@endif
        @if ($incidents->isEmpty())
            <p class="empty">No incidents yet. Open one with the form to start a timeline, or run <code>php artisan db:seed</code> for the sample PHP-FPM incident.</p>
        @else
            <ul class="incident-list">
                @foreach ($incidents as $incident)
                    <li>
                        <a href="{{ route('incidents.show', $incident) }}">{{ $incident->title }}</a>
                        <span class="hint">{{ strtoupper($incident->severity) }} · {{ ucfirst($incident->status) }} · started <time datetime="{{ $incident->started_at->format('Y-m-d\TH:i:s\Z') }}">{{ $incident->started_at->format('Y-m-d H:i') }} UTC</time></span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
    <aside class="side">
        <section class="panel" aria-labelledby="open-h">
            <h2 id="open-h">Open an incident</h2>
            <form class="form-grid" method="post" action="{{ route('incidents.store') }}" novalidate style="margin-top:1rem">
                @csrf
                @include('incidents._field', ['name' => 'title', 'label' => 'Title', 'max' => 160])
                <div class="field">
                    <label for="severity">Severity</label>
                    <select id="severity" name="severity">
                        @foreach (\App\Models\Incident::SEVERITIES as $s)<option value="{{ $s }}" @selected(old('severity', 'sev2') === $s)>{{ strtoupper($s) }}</option>@endforeach
                    </select>
                    @error('severity')<p class="error">{{ $message }}</p>@enderror
                </div>
                @include('incidents._field', ['name' => 'timezone', 'label' => 'Display time zone', 'hint' => 'IANA name, for example America/Chicago. Storage stays UTC.', 'value' => 'UTC'])
                <div class="field">
                    <label for="started_at">Started (in the display zone)</label>
                    <input id="started_at" name="started_at" type="datetime-local" step="1" value="{{ old('started_at') }}" @error('started_at') aria-invalid="true" aria-describedby="started_at-error" @enderror>
                    @error('started_at')<p class="error" id="started_at-error">{{ $message }}</p>@enderror
                </div>
                @include('incidents._field', ['name' => 'summary', 'label' => 'Internal summary', 'textarea' => true])
                @include('incidents._field', ['name' => 'customer_impact', 'label' => 'Customer impact', 'textarea' => true, 'hint' => 'Appears in the customer update.'])
                <div class="actions"><button class="btn" type="submit">Open incident</button></div>
            </form>
        </section>
    </aside>
</main>
@endsection
