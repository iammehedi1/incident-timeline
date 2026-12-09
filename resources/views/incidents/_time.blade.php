{{-- UTC is the record; the incident zone is always named; app.ts adds the viewer's zone. --}}
<span class="when">
    <time class="utc" datetime="{{ $at->copy()->utc()->format('Y-m-d\TH:i:s\Z') }}">{{ $at->copy()->utc()->format('Y-m-d H:i:s') }} UTC</time>
    <span>{{ $at->copy()->setTimezone($tz)->format('Y-m-d H:i:s') }} {{ $tz }} (UTC{{ $at->copy()->setTimezone($tz)->format('P') }})</span>
    <span class="viewer-time" data-utc="{{ $at->copy()->utc()->format('Y-m-d\TH:i:s\Z') }}" hidden></span>
</span>
