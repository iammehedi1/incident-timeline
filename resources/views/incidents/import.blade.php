@extends('layout')
@section('title', 'Import logs: '.$incident->title)
@section('content')
@php($tz = $incident->timezone)
@php($b = $errors->import)
<main id="main" class="wrap workpanel">
    <a href="{{ route('incidents.show', $incident) }}">Back to the incident</a>
    <div class="section-head" style="margin-top:0.75rem"><h1>Import logs</h1><span class="hint">{{ $incident->title }}</span></div>
    <p class="lede">Paste nginx or Apache access and error logs, the php-fpm log and slow log, PHP or WordPress debug.log, or ISO-timestamped application logs. Times become UTC; lines without a zone are read in the zone you choose, and every assumption is listed.</p>
    <form class="form-grid two" method="post" action="{{ route('import.preview', $incident) }}" novalidate style="margin-top:1.25rem">
        @csrf
        <div class="field full">
            <label for="logs">Paste log lines</label>
            <small id="logs-hint">Up to 2 MB. Repeats of one message within the merge window become one entry with a count.</small>
            <textarea id="logs" name="logs" class="logs" spellcheck="false" aria-describedby="logs-hint" @if($b->has('logs')) aria-invalid="true" @endif>{{ old('logs', $input['logs']) }}</textarea>
            @if($b->has('logs'))<p class="error">{{ $b->first('logs') }}</p>@endif
        </div>
        <div class="field">
            <label for="zone">Server zone for lines without one</label>
            <input id="zone" name="zone" type="text" value="{{ old('zone', $input['zone']) }}" spellcheck="false" @if($b->has('zone')) aria-invalid="true" @endif>
            @if($b->has('zone'))<p class="error">{{ $b->first('zone') }}</p>@endif
        </div>
        <div class="field">
            <label for="collapse">Merge repeats within (seconds)</label>
            <input id="collapse" name="collapse" type="number" min="0" max="3600" value="{{ old('collapse', $input['collapse']) }}">
            @if($b->has('collapse'))<p class="error">{{ $b->first('collapse') }}</p>@endif
        </div>
        <div class="full actions">
            <input type="hidden" name="redact" value="0">
            <label class="inline-check"><input type="checkbox" name="redact" value="1" @checked($input['redact'])> Redact IPs, emails and secret query values</label>
            <input type="hidden" name="include_success" value="0">
            <label class="inline-check"><input type="checkbox" name="include_success" value="1" @checked($input['include_success'])> Keep 2xx and 3xx access lines</label>
        </div>
        <div class="actions full"><button class="btn" type="submit">Parse and preview</button></div>
    </form>

    @if ($result)
        @php($s = $result['stats'])
        <section aria-labelledby="preview-h" style="margin-top:2rem">
            <h2 id="preview-h">Preview</h2>
            <p class="import-stats">
                <span><b>{{ $s['entries'] }}</b> entries</span><span><b>{{ $s['collapsed'] }}</b> repeats merged</span>
                <span><b>{{ $s['skipped_success'] }}</b> 2xx/3xx skipped</span><span><b>{{ $s['unparsed'] }}</b> unparsed</span>
                <span><b>{{ $s['continuation'] }}</b> continuation lines</span>
            </p>
            @if ($result['warnings'])
                <ul class="warnings" aria-label="Parser warnings">@foreach ($result['warnings'] as $w)<li><code class="{{ $w['code'] === 'assumed_zone' ? 'c-info' : '' }}">{{ $w['code'] }}</code><span>{{ $w['message'] }}</span></li>@endforeach</ul>
            @endif
            @if ($result['entries'])
                <form method="post" action="{{ route('import.store', $incident) }}">
                    @csrf
                    <input type="hidden" name="logs" value="{{ $input['logs'] }}">
                    <input type="hidden" name="zone" value="{{ $input['zone'] }}">
                    <input type="hidden" name="collapse" value="{{ $input['collapse'] }}">
                    <input type="hidden" name="redact" value="{{ $input['redact'] ? 1 : 0 }}">
                    <input type="hidden" name="include_success" value="{{ $input['include_success'] ? 1 : 0 }}">
                    <div class="table-wrap"><table class="data">
                        <caption class="visually-hidden">Parsed entries, ordered by time</caption>
                        <thead><tr><th scope="col" class="cell-check">Keep</th><th scope="col">Time</th><th scope="col">Source</th><th scope="col">Level</th><th scope="col" class="num">Count</th><th scope="col">Entry</th><th scope="col">How the time was read</th></tr></thead>
                        <tbody>
                            @foreach ($result['entries'] as $e)
                                <tr>
                                    <td class="cell-check"><input type="checkbox" name="lines[]" value="{{ $e['line'] }}" checked aria-label="Import line {{ $e['line'] }}"></td>
                                    <td class="num"><time datetime="{{ $e['occurred_at'] }}">{{ str_replace(['T', 'Z'], [' ', ''], $e['occurred_at']) }} UTC</time><br><span class="hint">{{ \App\Support\Time::zoned($e['occurred_at'], $tz)['wall'] }} {{ $tz }}</span></td>
                                    <td>{{ $e['source'] }}</td>
                                    <td><span class="tag tag-{{ $e['level'] }}">{{ $e['level'] }}</span></td>
                                    <td class="num">{{ $e['count'] > 1 ? 'x'.$e['count'] : '1' }}</td>
                                    <td class="log">{{ $e['body'] }}</td>
                                    <td class="hint">{{ \App\Support\LogImport::timeNote($e) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table></div>
                    <div class="actions" style="margin-top:1rem"><button class="btn" type="submit">Add checked entries to the timeline</button><span class="hint">Imported entries are internal until you share them.</span></div>
                </form>
            @else
                <p class="empty">No entries to import. Check the warnings above, or paste lines from one of the supported formats.</p>
            @endif
            @if ($s['unparsed'])
                <details style="margin-top:1rem"><summary>{{ $s['unparsed'] }} unparsed {{ $s['unparsed'] === 1 ? 'line' : 'lines' }}@if (count($result['unparsed']) < $s['unparsed']) (showing first {{ count($result['unparsed']) }})@endif</summary>
                    <pre class="unparsed" tabindex="0">@foreach ($result['unparsed'] as $u){{ str_pad((string) $u['line'], 5, ' ', STR_PAD_LEFT) }}  {{ $u['text'] }}
@endforeach</pre></details>
            @endif
        </section>
    @endif
</main>
@endsection
