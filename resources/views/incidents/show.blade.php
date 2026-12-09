@extends('layout')
@section('title', $incident->title)
@section('content')
@php($tz = $incident->timezone)
@php($internal = $incident->evidence->where('visibility', 'internal'))
<div class="wrap">
    <header class="incident-head">
        <a href="{{ route('incidents.index') }}">All incidents</a>
        <h1>{{ $incident->title }}</h1>
        <dl class="meta">
            <div><dt>Severity</dt><dd>{{ strtoupper($incident->severity) }}</dd></div>
            <div><dt>Status</dt><dd>{{ ucfirst($incident->status) }}</dd></div>
            <div><dt>Started</dt><dd class="num">{{ $incident->started_at->format('Y-m-d H:i:s') }} UTC</dd></div>
            <div><dt>Resolved</dt><dd class="num">{{ $incident->resolved_at ? $incident->resolved_at->format('Y-m-d H:i:s').' UTC' : 'Not yet' }}</dd></div>
            <div><dt>Display zone</dt><dd>{{ $tz }} (UTC{{ $incident->started_at->copy()->setTimezone($tz)->format('P') }})</dd></div>
        </dl>
        <form class="actions" method="post" action="{{ route('incidents.update', $incident) }}" style="margin-top:1.25rem">
            @csrf @method('patch')
            <label for="status" class="visually-hidden">Incident status</label>
            <select id="status" name="status" style="width:auto">
                @foreach (\App\Models\Incident::STATUSES as $s)<option value="{{ $s }}" @selected($incident->status === $s)>{{ ucfirst($s) }}</option>@endforeach
            </select>
            <button class="btn btn-quiet" type="submit">Update status</button>
        </form>
        @if (session('status'))<p class="flash" role="status">{{ session('status') }}</p>@endif
        @error('status')<p class="flash flash-error" role="alert">{{ $message }}</p>@enderror
    </header>
</div>

<main id="main" class="wrap workspace">
    <section id="timeline" aria-labelledby="timeline-h">
        <div class="section-head">
            <h2 id="timeline-h">Timeline</h2>
            <span class="hint">{{ $incident->evidence->count() }} entries, ordered by time, then entry number</span>
        </div>

        <form class="panel form-grid two" method="post" action="{{ route('evidence.store', $incident) }}" novalidate style="margin-bottom:1.5rem">
            @csrf
            <h3 class="full">Add evidence</h3>
            @php($e = $errors->evidence)
            <div class="field">
                <label for="occurred_at">Time in {{ $tz }}</label>
                <input id="occurred_at" name="occurred_at" type="datetime-local" step="1" value="{{ old('occurred_at') }}" @if($e->has('occurred_at')) aria-invalid="true" aria-describedby="occurred_at-error" @endif>
                @if($e->has('occurred_at'))<p class="error" id="occurred_at-error">{{ $e->first('occurred_at') }}</p>@endif
            </div>
            @include('incidents._field', ['name' => 'source', 'label' => 'Source', 'bag' => 'evidence', 'max' => 120, 'hint' => 'Log, metric, ticket or person.'])
            <fieldset class="full">
                <legend>Visibility</legend>
                <div class="choices">
                    <label class="choice"><input type="radio" name="visibility" value="internal" @checked(old('visibility', 'internal') === 'internal')> Internal only</label>
                    <label class="choice"><input type="radio" name="visibility" value="customer" @checked(old('visibility') === 'customer')> Customer-visible</label>
                </div>
                @if($e->has('visibility'))<p class="error">{{ $e->first('visibility') }}</p>@endif
            </fieldset>
            @include('incidents._field', ['name' => 'body', 'label' => 'What happened', 'bag' => 'evidence', 'textarea' => true, 'class' => 'full', 'max' => 5000])
            <div class="actions full"><button class="btn" type="submit">Add evidence</button></div>
        </form>

        @if ($incident->evidence->isEmpty())
            <p class="empty">No evidence yet. Add the first log line, metric or customer report above. Entries sort by time, so you can add them out of order.</p>
        @else
            <ol class="timeline">
                @foreach ($incident->evidence as $ev)
                    <li class="entry">
                        @include('incidents._time', ['at' => $ev->occurred_at])
                        <div class="what">
                            <div class="what-head">
                                <span class="badge badge-{{ $ev->visibility }}">{{ $ev->visibility === 'internal' ? 'Internal' : 'Customer-visible' }}</span>
                                <span class="source">{{ $ev->source }}</span>
                                <span class="entry-no num">#{{ $ev->id }}</span>
                            </div>
                            <p class="body">{{ $ev->body }}</p>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    <aside class="side">
        <section id="hypotheses" class="panel" aria-labelledby="hyp-h">
            <div class="section-head"><h2 id="hyp-h">Hypotheses</h2><span class="hint">{{ $incident->hypotheses->count() }}</span></div>
            @if ($incident->hypotheses->isEmpty())
                <p class="empty" style="margin-bottom:1rem">No hypotheses yet. Write down each idea before testing it, then mark it confirmed or rejected.</p>
            @else
                <ul class="hyp-list">
                    @foreach ($incident->hypotheses as $h)
                        @php($bag = $errors->getBag('disposition'.$h->id))
                        <li class="hyp">
                            <span><span class="badge badge-{{ $h->disposition }}">{{ ucfirst($h->disposition) }}</span></span>
                            <p>{{ $h->statement }}</p>
                            @if ($h->note)<p class="note">{{ $h->note }}</p>@endif
                            <details @if($bag->any()) open @endif>
                                <summary>Change disposition</summary>
                                <form class="form-grid" method="post" action="{{ route('hypotheses.update', $h) }}">
                                    @csrf @method('patch')
                                    <div class="field">
                                        <label for="disp-{{ $h->id }}">Disposition</label>
                                        <select id="disp-{{ $h->id }}" name="disposition">
                                            @foreach (\App\Models\Hypothesis::DISPOSITIONS as $d)<option value="{{ $d }}" @selected($h->disposition === $d)>{{ ucfirst($d) }}</option>@endforeach
                                        </select>
                                        @if($bag->has('disposition'))<p class="error">{{ $bag->first('disposition') }}</p>@endif
                                    </div>
                                    <div class="field">
                                        <label for="note-{{ $h->id }}">Evidence for the decision</label>
                                        <textarea id="note-{{ $h->id }}" name="note" maxlength="2000">{{ $h->note }}</textarea>
                                    </div>
                                    <div class="actions"><button class="btn btn-quiet" type="submit">Save disposition</button></div>
                                </form>
                            </details>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form class="form-grid" method="post" action="{{ route('hypotheses.store', $incident) }}" novalidate>
                @csrf
                @include('incidents._field', ['name' => 'statement', 'label' => 'New hypothesis', 'bag' => 'hypothesis', 'textarea' => true, 'max' => 2000])
                <div class="actions"><button class="btn" type="submit">Record hypothesis</button></div>
            </form>
        </section>

        <section id="export" class="panel" aria-labelledby="export-h">
            <h2 id="export-h">Export</h2>
            <form method="get" action="{{ route('export.customer', $incident) }}" id="export-form" style="margin-top:0.75rem">
                <fieldset>
                    <legend>Share internal entries in the customer update</legend>
                    <p class="hint">Off by default. Only customer-visible entries go out unless you tick one here.</p>
                    @if ($internal->isEmpty())
                        <p class="hint" style="margin-top:0.5rem">No internal entries.</p>
                    @else
                        <div class="check-list">
                            @foreach ($internal as $ev)
                                <label class="check"><input type="checkbox" name="include[]" value="{{ $ev->id }}"><span><time datetime="{{ $ev->occurred_at->format('Y-m-d\TH:i:s\Z') }}">#{{ $ev->id }} · {{ $ev->occurred_at->format('H:i:s') }} UTC</time>{{ \Illuminate\Support\Str::limit($ev->body, 90) }}</span></label>
                            @endforeach
                        </div>
                    @endif
                    @error('include.*')<p class="error">{{ $message }}</p>@enderror
                </fieldset>
                <div class="actions" style="margin-top:1rem">
                    <button class="btn" type="submit">Download customer update</button>
                    <a class="btn btn-quiet" href="{{ route('export.postmortem', $incident) }}">Download postmortem</a>
                </div>
            </form>
            <div data-preview>
                <div class="tabs" role="tablist" aria-label="Export preview">
                    <button class="tab" role="tab" id="tab-customer" aria-selected="true" aria-controls="preview">Customer update</button>
                    <button class="tab" role="tab" id="tab-postmortem" aria-selected="false" aria-controls="preview" tabindex="-1">Postmortem</button>
                </div>
                <pre class="preview" id="preview" role="tabpanel" aria-labelledby="tab-customer" tabindex="0">Preview loads with the page script. Downloads work without it.</pre>
                <p class="export-note">Markdown, escaped so user text renders literally. Same input always gives the same bytes.</p>
            </div>
        </section>
    </aside>
</main>
<script type="application/json" id="snapshot">@json($snapshot)</script>
@endsection
