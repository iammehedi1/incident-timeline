@extends('layout')
@section('title', $incident->title)
@section('content')
@php($tz = $incident->timezone)
@php($P = \App\Support\IncidentPolicy::class)
@php($sev = $P::SEVERITIES[$incident->severity])
@php($local = fn ($t) => $t ? $t->copy()->setTimezone($tz)->format('Y-m-d\TH:i:s') : '')
@php($internal = $incident->evidence->where('visibility', 'internal'))
@php($ib = $errors->getBag('incident'))
<div class="wrap">
    <section class="head" aria-labelledby="title">
        <a href="{{ route('incidents.index') }}">All incidents</a>
        <div class="head-top" style="margin-top:0.75rem">
            <span class="sev sev-{{ $incident->severity }}" title="{{ $sev['meaning'] }}">{{ $sev['label'] }}</span>
            <span class="tag">{{ $P::STATUS_LABELS[$incident->status] }}</span>
            <span class="hint">{{ $incident->affected_service }}</span>
        </div>
        <h1 id="title">{{ $incident->title }}</h1>
        <dl class="meta">
            <div><dt>Impact started</dt><dd class="num">{{ $incident->started_at->format('Y-m-d H:i:s') }} UTC</dd></div>
            <div><dt>Resolved</dt><dd class="{{ $incident->resolved_at ? 'num' : '' }}">{{ $incident->resolved_at ? $incident->resolved_at->format('Y-m-d H:i:s').' UTC' : 'Not yet' }}</dd></div>
            <div><dt>Incident zone</dt><dd>{{ $tz }} (UTC{{ $incident->started_at->copy()->setTimezone($tz)->format('P') }})</dd></div>
        </dl>
        <dl class="metrics" aria-label="Response metrics">
            @foreach ($P::METRICS as $k => $m)
                <div class="metric"><dt>{{ $m['label'] }} ({{ strtoupper($k) }})</dt><dd>
                    <span class="value {{ $durations[$k] === null ? 'missing' : '' }}">{{ $durations[$k] === null ? 'Not recorded' : \App\Support\Time::duration($durations[$k]) }}</span>
                    <span class="def">{{ $m['definition'] }}</span></dd></div>
            @endforeach
            <div class="metric"><dt>Customer updates</dt><dd><span class="value">{{ $cadence['updates'] }}</span>
                <span class="def">@if($cadence['target_minutes'] === null) Not required at this severity @else {{ $cadence['gaps'] ? count($cadence['gaps']).' over' : 'No gap over' }} the {{ $cadence['target_minutes'] }}-minute policy @endif</span></dd></div>
        </dl>
        @foreach ($problems as $p)<p class="flash flash-warn">Check the milestones: {{ $p }}</p>@endforeach
        @if ($incident->evidence->isNotEmpty())
            <figure class="diagram" aria-labelledby="diagram-h">
                <div class="diagram-head"><h2 id="diagram-h">Line diagram</h2><span class="hint">Clock: {{ $tz }}</span></div>
                <div id="diagram"><p class="hint">The diagram draws with the page script. Every entry is in the timeline below.</p></div>
            </figure>
        @endif
        @if (session('status'))<p class="flash" role="status">{{ session('status') }}</p>@endif
    </section>
</div>

<nav class="wrap worktabs" aria-label="Sections">
    <a class="tab-link" href="#timeline">Timeline</a>
    <a class="tab-link" href="{{ route('import.form', $incident) }}">Import logs</a>
    <a class="tab-link" href="#hypotheses">Hypotheses</a>
    <a class="tab-link" href="#postmortem">Postmortem</a>
    <a class="tab-link" href="#status-post">Status updates</a>
    <a class="tab-link" href="#milestones">Milestones</a>
    <a class="tab-link" href="#export">Exports</a>
</nav>

<main id="main" class="wrap workpanel stack">
    <section id="timeline" class="panel-grid" aria-labelledby="timeline-h">
        <div>
            <div class="section-head"><h2 id="timeline-h">Timeline</h2><span class="hint">{{ $incident->evidence->count() }} entries, by time then entry number</span></div>
            @if ($incident->evidence->isEmpty())
                <p class="empty">No evidence yet. Add the first log line, metric or customer report, or <a href="{{ route('import.form', $incident) }}">import pasted logs</a>. Entries sort by time, so order of entry does not matter.</p>
            @else
                <ol class="timeline">
                    @foreach ($incident->evidence as $ev)
                        <li class="entry" id="ev-{{ $ev->id }}" tabindex="-1">
                            @include('incidents._time', ['at' => $ev->occurred_at])
                            <div class="what">
                                <div class="what-head">
                                    <span class="source">{{ $ev->source }}</span>
                                    <span class="tag tag-{{ $ev->visibility }}">{{ $ev->visibility === 'internal' ? 'Internal' : 'Customer-visible' }}</span>
                                    @if ($ev->count > 1 && $ev->last_occurred_at)<span class="tag">x{{ $ev->count }} until {{ $ev->last_occurred_at->format('H:i:s') }} UTC</span>@endif
                                    <span class="entry-no num">#{{ $ev->id }}</span>
                                </div>
                                <p class="body {{ $ev->time_note ? 'log' : '' }}">{{ $ev->body }}</p>
                                @if ($ev->time_note)<p class="time-note">Time read from {{ $ev->time_note }}.</p>@endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
        <aside>
            <form class="box form-grid" method="post" action="{{ route('evidence.store', $incident) }}" novalidate aria-labelledby="add-h">
                @csrf
                <h3 id="add-h">Add an entry</h3>
                @php($e = $errors->evidence)
                <div class="field">
                    <label for="occurred_at">Time in {{ $tz }}</label>
                    <input id="occurred_at" name="occurred_at" type="datetime-local" step="1" value="{{ old('occurred_at') }}" @if($e->has('occurred_at')) aria-invalid="true" aria-describedby="occurred_at-error" @endif>
                    @if($e->has('occurred_at'))<p class="error" id="occurred_at-error">{{ $e->first('occurred_at') }}</p>@endif
                </div>
                @include('incidents._field', ['name' => 'source', 'label' => 'Source', 'bag' => 'evidence', 'max' => 120, 'hint' => 'Log, metric, ticket or person.'])
                <fieldset>
                    <legend>Visibility</legend>
                    <div class="choices">
                        <label class="choice"><input type="radio" name="visibility" value="internal" @checked(old('visibility', 'internal') === 'internal')> Internal</label>
                        <label class="choice"><input type="radio" name="visibility" value="customer" @checked(old('visibility') === 'customer')> Customer-visible</label>
                    </div>
                    @if($e->has('visibility'))<p class="error">{{ $e->first('visibility') }}</p>@endif
                </fieldset>
                @include('incidents._field', ['name' => 'body', 'label' => 'What happened', 'bag' => 'evidence', 'textarea' => true, 'max' => 5000])
                <div class="actions"><button class="btn" type="submit">Add entry</button></div>
            </form>
        </aside>
    </section>

    <section id="hypotheses" aria-labelledby="hyp-h">
        <div class="section-head"><h2 id="hyp-h">Hypotheses</h2><span class="hint">A confirmed or rejected hypothesis must link the evidence it rests on.</span></div>
        <div class="panel-grid">
            @if ($incident->hypotheses->isEmpty())
                <p class="empty">No hypotheses yet. Write each idea down before testing it, then confirm or reject it against evidence.</p>
            @else
                <ul class="hyp-list">
                    @foreach ($incident->hypotheses as $h)
                        @php($bag = $errors->getBag('disposition'.$h->id))
                        @php($linked = $h->evidence->pluck('id')->all())
                        <li class="hyp is-{{ $h->disposition }}" id="hyp-{{ $h->id }}" tabindex="-1">
                            <div class="what-head"><span class="tag tag-{{ $h->disposition }}">{{ ucfirst($h->disposition) }}</span>
                                <span class="hint">Recorded {{ $h->recorded_at->format('Y-m-d H:i:s') }} UTC{{ $h->decided_at ? ', decided '.$h->decided_at->format('H:i:s').' UTC' : '' }}</span></div>
                            <p class="hyp-statement">{{ $h->statement }}</p>
                            @if ($h->note)<p class="note">{{ $h->note }}</p>@endif
                            @if ($linked)
                                <div class="chips">@foreach ($h->evidence as $le)<a class="chip" href="#ev-{{ $le->id }}">#{{ $le->id }} {{ $le->source }}</a>@endforeach</div>
                            @else
                                <p class="hint">No evidence linked yet.</p>
                            @endif
                            <details @if($bag->any()) open @endif>
                                <summary>Change disposition and evidence</summary>
                                <form class="form-grid" method="post" action="{{ route('hypotheses.update', $h) }}" novalidate>
                                    @csrf @method('patch')
                                    <div class="field">
                                        <label for="disp-{{ $h->id }}">Disposition</label>
                                        <select id="disp-{{ $h->id }}" name="disposition">
                                            @foreach (\App\Models\Hypothesis::DISPOSITIONS as $d)<option value="{{ $d }}" @selected(old('disposition', $h->disposition) === $d)>{{ ucfirst($d) }}</option>@endforeach
                                        </select>
                                        @if($bag->has('disposition'))<p class="error">{{ $bag->first('disposition') }}</p>@endif
                                    </div>
                                    <fieldset>
                                        <legend>Evidence it rests on</legend>
                                        <div class="check-list">
                                            @foreach ($incident->evidence as $ev)
                                                <label class="check"><input type="checkbox" name="evidence_ids[]" value="{{ $ev->id }}" @checked(in_array($ev->id, $linked, true))><span><time datetime="{{ $ev->occurred_at->format('Y-m-d\TH:i:s\Z') }}">#{{ $ev->id }} · {{ $ev->occurred_at->format('H:i:s') }} UTC · {{ $ev->source }}</time>{{ \Illuminate\Support\Str::limit($ev->body, 110) }}</span></label>
                                            @endforeach
                                        </div>
                                        @foreach ($bag->get('evidence_ids*') as $msgs)@foreach ((array) $msgs as $msg)<p class="error">{{ $msg }}</p>@endforeach @endforeach
                                    </fieldset>
                                    <div class="field">
                                        <label for="note-{{ $h->id }}">Why</label>
                                        <textarea id="note-{{ $h->id }}" name="note" maxlength="2000">{{ $h->note }}</textarea>
                                    </div>
                                    <div class="actions"><button class="btn btn-quiet" type="submit">Save</button></div>
                                </form>
                            </details>
                        </li>
                    @endforeach
                </ul>
            @endif
            <aside>
                <form class="box form-grid" method="post" action="{{ route('hypotheses.store', $incident) }}" novalidate>
                    @csrf
                    @include('incidents._field', ['name' => 'statement', 'label' => 'New hypothesis', 'bag' => 'hypothesis', 'textarea' => true, 'max' => 2000])
                    <div class="actions"><button class="btn" type="submit">Record as open</button></div>
                </form>
            </aside>
        </div>
    </section>

    <section id="postmortem" class="stack" aria-labelledby="pm-h">
        <div class="section-head"><h2 id="pm-h">Postmortem</h2><span class="hint">Blameless: systems, signals and decisions, not individual fault</span></div>
        @if ($blameless)
            <div class="flash flash-warn" role="note"><p><b>Blameless check: {{ count($blameless) }} {{ count($blameless) === 1 ? 'phrase' : 'phrases' }} to rewrite</b></p>
                <ul style="margin:0.5rem 0 0;padding-left:1.25rem">@foreach ($blameless as $f)<li>{{ $f['field'] }}: "{{ $f['phrase'] }}". {{ $f['advice'] }}</li>@endforeach</ul></div>
        @else
            <p class="flash">Blameless check: no blame or hindsight phrases in the summary, notes, factors or action items.</p>
        @endif
        <div>
            <h3>Contributing factors</h3>
            <div class="table-wrap" style="margin-top:0.5rem"><table class="data"><thead><tr><th scope="col">Category</th><th scope="col">Factor</th><th scope="col"><span class="visually-hidden">Remove</span></th></tr></thead><tbody>
                @forelse ($incident->factors as $f)
                    <tr><td>{{ $P::FACTOR_LABELS[$f->category] }}</td><td>{{ $f->description }}</td>
                        <td><form method="post" action="{{ route('factors.destroy', $f) }}">@csrf @method('delete')<button class="linkbtn" type="submit">Remove<span class="visually-hidden"> factor {{ $f->id }}</span></button></form></td></tr>
                @empty
                    <tr><td colspan="3" class="empty">None yet. Start with the trigger, then the conditions that let it hurt.</td></tr>
                @endforelse
            </tbody></table></div>
            @php($fb = $errors->factor)
            <form class="form-grid two" method="post" action="{{ route('factors.store', $incident) }}" novalidate style="margin-top:1rem">
                @csrf
                <div class="field"><label for="category">Category</label>
                    <select id="category" name="category">@foreach ($P::FACTOR_LABELS as $k => $l)<option value="{{ $k }}" @selected(old('category') === $k)>{{ $l }}</option>@endforeach</select>
                    @if($fb->has('category'))<p class="error">{{ $fb->first('category') }}</p>@endif</div>
                @include('incidents._field', ['name' => 'description', 'label' => 'Factor', 'bag' => 'factor', 'max' => 2000])
                <div class="actions full"><button class="btn btn-quiet" type="submit">Add factor</button></div>
            </form>
        </div>
        <div>
            <h3>Action items</h3>
            <div class="table-wrap" style="margin-top:0.5rem"><table class="data"><thead><tr><th scope="col">Action</th><th scope="col">Type</th><th scope="col">Owner</th><th scope="col">Due</th><th scope="col">Status</th></tr></thead><tbody>
                @forelse ($incident->actions as $a)
                    <tr class="{{ $a->done ? 'is-done' : '' }}"><td>{{ $a->title }}</td><td>{{ $P::ACTION_LABELS[$a->kind] }}</td><td>{{ $a->owner }}</td><td class="num">{{ $a->due_on->format('Y-m-d') }}</td>
                        <td><form method="post" action="{{ route('actions.update', $a) }}">@csrf @method('patch')<input type="hidden" name="done" value="{{ $a->done ? 0 : 1 }}"><button class="linkbtn" type="submit">{{ $a->done ? 'Done; reopen' : 'Open; mark done' }}<span class="visually-hidden">: {{ $a->title }}</span></button></form></td></tr>
                @empty
                    <tr><td colspan="5" class="empty">None yet. Every action needs an owner and a due date.</td></tr>
                @endforelse
            </tbody></table></div>
            @php($ab = $errors->action)
            <form class="form-grid two" method="post" action="{{ route('actions.store', $incident) }}" novalidate style="margin-top:1rem">
                @csrf
                @include('incidents._field', ['name' => 'title', 'id' => 'action-title', 'label' => 'Action', 'bag' => 'action', 'max' => 300, 'class' => 'full'])
                <div class="field"><label for="kind">Type</label>
                    <select id="kind" name="kind">@foreach ($P::ACTION_LABELS as $k => $l)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $l }}</option>@endforeach</select>
                    @if($ab->has('kind'))<p class="error">{{ $ab->first('kind') }}</p>@endif</div>
                @include('incidents._field', ['name' => 'owner', 'label' => 'Owner', 'bag' => 'action', 'max' => 120, 'hint' => 'Team or role.'])
                <div class="field"><label for="due_on">Due</label>
                    <input id="due_on" name="due_on" type="date" value="{{ old('due_on') }}" @if($ab->has('due_on')) aria-invalid="true" aria-describedby="due_on-error" @endif>
                    @if($ab->has('due_on'))<p class="error" id="due_on-error">{{ $ab->first('due_on') }}</p>@endif</div>
                <div class="actions full"><button class="btn btn-quiet" type="submit">Add action item</button></div>
            </form>
        </div>
    </section>

    <section id="status-post" class="panel-grid" aria-labelledby="post-h">
        <div>
            <div class="section-head"><h2 id="post-h">Status page update</h2><span class="hint">Filled from the incident's fields and the {{ $sev['label'] }} policy</span></div>
            <form method="get" action="{{ route('incidents.show', $incident) }}#status-post" class="actions">
                <label for="template" class="visually-hidden">State</label>
                <select id="template" name="template" style="width:auto">@foreach ($P::STATUS_LABELS as $k => $l)<option value="{{ $k }}" @selected($template === $k)>{{ $l }}</option>@endforeach</select>
                <button class="btn btn-quiet" type="submit">Draft update</button>
            </form>
            @if ($post)
                <form class="form-grid" method="post" action="{{ route('evidence.store', $incident) }}" style="margin-top:1rem">
                    @csrf
                    <input type="hidden" name="visibility" value="customer">
                    <input type="hidden" name="source" value="Status page">
                    <div class="field"><label for="post-at">Post time in {{ $tz }}</label>
                        <input id="post-at" name="occurred_at" type="datetime-local" step="1" value="{{ now()->setTimezone($tz)->format('Y-m-d\TH:i:s') }}"></div>
                    <div class="field"><label for="post-body">{{ $post['title'] }}</label>
                        <small>Edit before posting. Plain text, ready to paste into a status page.</small>
                        <textarea id="post-body" name="body" rows="6">{{ \App\Support\IncidentPolicy::STATUS_LABELS[$template] }}: {{ $post['body'] }}</textarea></div>
                    <div class="actions"><button class="btn" type="submit">Add to timeline as customer-visible</button></div>
                </form>
            @endif
        </div>
        <aside>
            <h3>Customer update cadence</h3>
            <ul class="hint" style="margin:0.5rem 0 0;padding-left:1.25rem">
                <li>{{ $cadence['target_minutes'] === null ? 'No customer updates required at '.$sev['label'].'.' : $sev['label'].': at least every '.$cadence['target_minutes'].' minutes until resolved.' }}</li>
                <li>{{ $cadence['updates'] }} customer-visible {{ $cadence['updates'] === 1 ? 'update' : 'updates' }}@if($cadence['first_update_seconds'] !== null); the first came {{ \App\Support\Time::duration($cadence['first_update_seconds']) }} after {{ $incident->detected_at ? 'detection' : 'impact start' }} @endif.</li>
                @forelse ($cadence['gaps'] as $g)<li>Gap {{ substr($g['from'], 11, 5) }} to {{ substr($g['to'], 11, 5) }} UTC: {{ \App\Support\Time::duration($g['seconds']) }}.</li>@empty<li>No gap longer than the policy.</li>@endforelse
            </ul>
        </aside>
    </section>

    <section id="milestones" aria-labelledby="ms-h">
        <div class="section-head"><h2 id="ms-h">Status and milestones</h2><span class="hint">Times in {{ $tz }}. These drive TTD, TTA, TTM and TTR.</span></div>
        <form class="form-grid two" method="post" action="{{ route('incidents.update', $incident) }}" novalidate>
            @csrf @method('patch')
            <div class="field"><label for="status">Status</label>
                <select id="status" name="status">@foreach (\App\Models\Incident::STATUSES as $s)<option value="{{ $s }}" @selected($incident->status === $s)>{{ ucfirst($s) }}</option>@endforeach</select>
                @if($ib->has('status'))<p class="error">{{ $ib->first('status') }}</p>@endif</div>
            @foreach ($P::MILESTONES as $k => $label)
                <div class="field"><label for="{{ $k }}">{{ $label }}</label>
                    <input id="{{ $k }}" name="{{ $k }}" type="datetime-local" step="1" value="{{ old($k, $local($incident->{$k})) }}" @if($k === 'started_at') required @endif @if($ib->has($k)) aria-invalid="true" @endif>
                    @if($ib->has($k))<p class="error">{{ $ib->first($k) }}</p>@endif</div>
            @endforeach
            @foreach ($ib->get('milestones') as $msg)<p class="error full">{{ $msg }}</p>@endforeach
            <div class="actions full"><button class="btn" type="submit">Save status and milestones</button></div>
        </form>
    </section>

    <section id="export" class="panel-grid" aria-labelledby="export-h">
        <div data-preview>
            <div class="section-head"><h2 id="export-h">Exports</h2><span class="hint">Markdown, escaped so user text renders literally. Same input, same bytes.</span></div>
            <div class="tabs" role="tablist" aria-label="Export preview">
                <button role="tab" id="tab-customer" aria-selected="true" aria-controls="preview">Customer update</button>
                <button role="tab" id="tab-pm" aria-selected="false" aria-controls="preview" tabindex="-1">Postmortem</button>
            </div>
            <pre class="preview" id="preview" role="tabpanel" aria-labelledby="tab-customer" tabindex="0">The preview loads with the page script. Downloads work without it.</pre>
        </div>
        <aside>
            <form method="get" action="{{ route('export.customer', $incident) }}" id="export-form">
                <fieldset>
                    <legend>Share internal entries in the customer update</legend>
                    <p class="hint">Off by default. Only customer-visible entries go out unless you tick one.</p>
                    @if ($internal->isEmpty())
                        <p class="hint" style="margin-top:0.5rem">No internal entries.</p>
                    @else
                        <div class="check-list" style="margin-top:0.5rem">
                            @foreach ($internal as $ev)
                                <label class="check"><input type="checkbox" name="include[]" value="{{ $ev->id }}"><span><time datetime="{{ $ev->occurred_at->format('Y-m-d\TH:i:s\Z') }}">#{{ $ev->id }} · {{ $ev->occurred_at->format('H:i:s') }} UTC · {{ $ev->source }}</time>{{ \Illuminate\Support\Str::limit($ev->body, 90) }}</span></label>
                            @endforeach
                        </div>
                    @endif
                    @error('include.*')<p class="error">{{ $message }}</p>@enderror
                </fieldset>
                <div class="actions" style="margin-top:1rem">
                    <button class="btn" type="submit">Download customer update</button>
                    <a class="btn btn-quiet" href="{{ route('export.postmortem', $incident) }}">Download postmortem</a>
                    <a class="btn btn-quiet" href="{{ route('export.json', $incident) }}">Download incident.json</a>
                </div>
            </form>
        </aside>
    </section>
</main>
<script type="application/json" id="snapshot">@json($snapshot, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)</script>
@endsection
