<?php

namespace App\Http\Controllers;

use App\Models\ActionItem;
use App\Models\ContributingFactor;
use App\Models\Evidence;
use App\Models\Hypothesis;
use App\Models\Incident;
use App\Support\IncidentExport;
use App\Support\IncidentPolicy;
use App\Support\LogImport;
use App\Support\Time;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class IncidentController extends Controller
{
    private const LOCAL_TIME = 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s';

    public function index(): View
    {
        $incidents = Incident::orderByDesc('started_at')->orderByDesc('id')->get();
        $milestones = array_values($incidents->map(fn (Incident $i) => IncidentExport::snapshot($i)['incident'])->all());

        return view('incidents.index', ['incidents' => $incidents, 'portfolio' => IncidentPolicy::portfolio($milestones)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'title' => 'required|string|max:160',
            'severity' => ['required', Rule::in(Incident::SEVERITIES)],
            'affected_service' => 'required|string|max:160',
            'timezone' => 'required|timezone:all',
            'started_at' => ['required', self::LOCAL_TIME],
            'summary' => 'required|string|max:5000',
            'customer_impact' => 'required|string|max:5000',
        ]);
        $data['started_at'] = $this->toUtc('started_at', $data['started_at'], $data['timezone']);
        $incident = Incident::create($data + ['status' => 'investigating']);

        return redirect()->route('incidents.show', $incident)->with('status', 'Incident opened.');
    }

    public function show(Request $request, Incident $incident): View
    {
        $snapshot = IncidentExport::snapshot($incident);
        $template = $request->query('template');
        $post = null;
        if (is_string($template) && isset(IncidentPolicy::STATUS_LABELS[$template])) {
            $post = IncidentExport::statusPost($snapshot, $template, Time::toIso(now()->getTimestamp()));
        }

        return view('incidents.show', [
            'incident' => $incident,
            'snapshot' => $snapshot,
            'durations' => IncidentPolicy::durations($snapshot['incident']),
            'problems' => IncidentPolicy::milestoneProblems($snapshot['incident']),
            'cadence' => IncidentPolicy::cadence($snapshot),
            'blameless' => IncidentPolicy::blamelessCheck($snapshot),
            'template' => $post ? $template : null,
            'post' => $post,
        ]);
    }

    /** Status, and the milestones that drive TTD/TTA/TTM/TTR. Milestones are typed in the incident zone. */
    public function update(Request $request, Incident $incident): RedirectResponse
    {
        $rules = ['status' => ['required', Rule::in(Incident::STATUSES)]];
        foreach (Incident::MILESTONES as $m) {
            $rules[$m] = [$m === 'started_at' ? 'sometimes' : 'nullable', self::LOCAL_TIME];
        }
        $data = $request->validateWithBag('incident', $rules);
        $values = ['status' => $data['status']];
        foreach (Incident::MILESTONES as $m) {
            if (array_key_exists($m, $data)) {
                $values[$m] = $data[$m] ? $this->toUtc($m, $data[$m], $incident->timezone, 'incident') : null;
            }
        }
        if ($data['status'] === 'resolved' && empty($values['resolved_at']) && ! $incident->resolved_at) {
            $values['resolved_at'] = now()->startOfSecond();
        }
        if ($data['status'] !== 'resolved' && array_key_exists('resolved_at', $values) === false) {
            $values['resolved_at'] = null;
        }
        $iso = fn ($t) => $t ? CarbonImmutable::parse($t)->utc()->format('Y-m-d\TH:i:s\Z') : null;
        $check = [];
        foreach (Incident::MILESTONES as $m) {
            $check[$m] = $iso(array_key_exists($m, $values) ? $values[$m] : $incident->{$m});
        }
        if ($problems = IncidentPolicy::milestoneProblems($check)) {
            throw ValidationException::withMessages(['milestones' => $problems])->errorBag('incident');
        }
        $incident->update($values);

        return redirect()->to(route('incidents.show', $incident).'#milestones')->with('status', 'Incident updated.');
    }

    public function storeEvidence(Request $request, Incident $incident): RedirectResponse
    {
        $data = $request->validateWithBag('evidence', [
            'occurred_at' => ['required', self::LOCAL_TIME],
            'visibility' => ['required', Rule::in(Evidence::VISIBILITIES)],
            'source' => 'required|string|max:120',
            'body' => 'required|string|max:5000',
        ]);
        $data['occurred_at'] = $this->toUtc('occurred_at', $data['occurred_at'], $incident->timezone, 'evidence');
        $evidence = $incident->evidence()->create($data);

        return redirect()->to(route('incidents.show', $incident).'#ev-'.$evidence->id)->with('status', "Evidence #{$evidence->id} added.");
    }

    public function importForm(Incident $incident): View
    {
        return view('incidents.import', ['incident' => $incident, 'result' => null, 'input' => [
            'logs' => '', 'zone' => $incident->timezone, 'redact' => true, 'include_success' => false, 'collapse' => 300,
        ]]);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function parseRequest(Request $request, Incident $incident): array
    {
        $data = $request->validateWithBag('import', [
            'logs' => 'required|string|max:'.LogImport::MAX_INPUT_BYTES,
            'zone' => 'required|timezone:all',
            'collapse' => 'required|integer|min:0|max:3600',
            'redact' => 'boolean',
            'include_success' => 'boolean',
        ], ['logs.max' => 'Paste at most 2 MB of log lines at a time.']);
        if (strlen($data['logs']) > LogImport::MAX_INPUT_BYTES) {
            throw ValidationException::withMessages(['logs' => 'Paste at most 2 MB of log lines at a time.'])->errorBag('import');
        }
        if (! Time::isZone($data['zone'])) {
            throw ValidationException::withMessages(['zone' => 'Use an Area/Location zone name such as America/Chicago, or UTC.'])->errorBag('import');
        }
        $snap = IncidentExport::snapshot($incident)['incident'];
        $input = ['logs' => $data['logs'], 'zone' => $data['zone'], 'redact' => $request->boolean('redact'),
            'include_success' => $request->boolean('include_success'), 'collapse' => (int) $data['collapse']];

        return [$input, LogImport::parse($data['logs'], [
            'assumeZone' => $data['zone'],
            'redact' => $input['redact'],
            'includeSuccess' => $input['include_success'],
            'collapseSeconds' => $input['collapse'],
            'window' => ['start' => $snap['started_at'], 'end' => $snap['resolved_at']],
        ])];
    }

    public function importPreview(Request $request, Incident $incident): View
    {
        [$input, $result] = $this->parseRequest($request, $incident);

        return view('incidents.import', ['incident' => $incident, 'result' => $result, 'input' => $input]);
    }

    /** Re-parses the same text with the same options server-side, then stores the entries the operator kept. */
    public function importStore(Request $request, Incident $incident): RedirectResponse
    {
        [, $result] = $this->parseRequest($request, $incident);
        $keep = array_map('intval', (array) $request->input('lines', []));
        $added = 0;
        foreach ($result['entries'] as $e) {
            if (in_array($e['line'], $keep, true)) {
                $incident->evidence()->create(Evidence::fromImport($e));
                $added++;
            }
        }

        return redirect()->to(route('incidents.show', $incident).'#timeline')
            ->with('status', $added ? "Imported $added ".($added === 1 ? 'entry' : 'entries').' as internal evidence.' : 'Nothing imported: no entries were selected.');
    }

    public function storeHypothesis(Request $request, Incident $incident): RedirectResponse
    {
        $data = $request->validateWithBag('hypothesis', ['statement' => 'required|string|max:2000']);
        $incident->hypotheses()->create($data + ['disposition' => 'open', 'recorded_at' => now()->startOfSecond()]);

        return redirect()->to(route('incidents.show', $incident).'#hypotheses')->with('status', 'Hypothesis recorded as open.');
    }

    /** A confirmed or rejected hypothesis must point at the evidence it rests on. */
    public function updateHypothesis(Request $request, Hypothesis $hypothesis): RedirectResponse
    {
        $bag = 'disposition'.$hypothesis->id;
        $data = $request->validateWithBag($bag, [
            'disposition' => ['required', Rule::in(Hypothesis::DISPOSITIONS)],
            'note' => 'nullable|string|max:2000',
            'evidence_ids' => ['array', 'required_unless:disposition,open'],
            'evidence_ids.*' => ['integer', Rule::exists('evidence', 'id')->where('incident_id', $hypothesis->incident_id)],
        ], ['evidence_ids.required_unless' => 'Link at least one evidence entry before confirming or rejecting.']);
        $decided = $data['disposition'] === 'open' ? null
            : ($hypothesis->disposition === $data['disposition'] && $hypothesis->decided_at ? $hypothesis->decided_at : now()->startOfSecond());
        $hypothesis->update(['disposition' => $data['disposition'], 'note' => $data['note'] ?? null, 'decided_at' => $decided]);
        $hypothesis->evidence()->sync($data['evidence_ids'] ?? []);

        return redirect()->to(route('incidents.show', $hypothesis->incident_id).'#hyp-'.$hypothesis->id)->with('status', 'Hypothesis marked '.$data['disposition'].'.');
    }

    public function storeFactor(Request $request, Incident $incident): RedirectResponse
    {
        $data = $request->validateWithBag('factor', [
            'category' => ['required', Rule::in(ContributingFactor::CATEGORIES)],
            'description' => 'required|string|max:2000',
        ]);
        $incident->factors()->create($data);

        return redirect()->to(route('incidents.show', $incident).'#postmortem')->with('status', 'Contributing factor added.');
    }

    public function destroyFactor(ContributingFactor $factor): RedirectResponse
    {
        $factor->delete();

        return redirect()->to(route('incidents.show', $factor->incident_id).'#postmortem')->with('status', 'Contributing factor removed.');
    }

    public function storeAction(Request $request, Incident $incident): RedirectResponse
    {
        $data = $request->validateWithBag('action', [
            'title' => 'required|string|max:300',
            'kind' => ['required', Rule::in(ActionItem::KINDS)],
            'owner' => 'required|string|max:120',
            'due_on' => 'required|date_format:Y-m-d',
        ]);
        $incident->actions()->create($data + ['done' => false]);

        return redirect()->to(route('incidents.show', $incident).'#postmortem')->with('status', 'Action item added.');
    }

    public function updateAction(Request $request, ActionItem $action): RedirectResponse
    {
        $data = $request->validate(['done' => 'required|boolean']);
        $action->update(['done' => (bool) $data['done']]);

        return redirect()->to(route('incidents.show', $action->incident_id).'#postmortem')->with('status', $action->done ? 'Action item done.' : 'Action item reopened.');
    }

    public function exportCustomer(Request $request, Incident $incident): Response
    {
        $data = $request->validate([
            'include' => 'array',
            'include.*' => ['integer', Rule::exists('evidence', 'id')->where('incident_id', $incident->id)],
        ]);

        return $this->download(
            IncidentExport::customer(IncidentExport::snapshot($incident), $data['include'] ?? []),
            "incident-{$incident->id}-customer-update.md",
        );
    }

    public function exportPostmortem(Incident $incident): Response
    {
        return $this->download(IncidentExport::postmortem(IncidentExport::snapshot($incident)), "incident-{$incident->id}-postmortem.md");
    }

    public function exportJson(Incident $incident): Response
    {
        $json = json_encode(IncidentExport::snapshot($incident), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";

        return $this->download($json, "incident-{$incident->id}.json", 'application/json');
    }

    /** Local wall time to UTC. A time that does not exist (DST gap) is rejected instead of being shifted. */
    private function toUtc(string $field, string $local, string $tz, string $bag = 'default'): CarbonImmutable
    {
        $iso = Time::localToUtcIso($local, $tz);
        if ($iso === null) {
            throw ValidationException::withMessages([$field => "$local does not exist in $tz: the clocks skip that hour when daylight saving time starts."])->errorBag($bag);
        }

        return CarbonImmutable::parse($iso);
    }

    private function download(string $body, string $filename, string $type = 'text/markdown'): Response
    {
        return response($body, 200, [
            'Content-Type' => $type.'; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
