<?php

namespace App\Http\Controllers;

use App\Models\Evidence;
use App\Models\Hypothesis;
use App\Models\Incident;
use App\Support\IncidentExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class IncidentController extends Controller
{
    private const LOCAL_TIME = 'date_format:Y-m-d\TH:i,Y-m-d\TH:i:s';

    public function index()
    {
        return view('incidents.index', ['incidents' => Incident::orderByDesc('started_at')->orderByDesc('id')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:160',
            'severity' => ['required', Rule::in(Incident::SEVERITIES)],
            'timezone' => 'required|timezone:all',
            'started_at' => ['required', self::LOCAL_TIME],
            'summary' => 'required|string|max:5000',
            'customer_impact' => 'required|string|max:5000',
        ]);
        $data['started_at'] = $this->toUtc($data['started_at'], $data['timezone']);
        $incident = Incident::create($data + ['status' => 'investigating']);

        return redirect()->route('incidents.show', $incident)->with('status', 'Incident opened.');
    }

    public function show(Incident $incident)
    {
        return view('incidents.show', [
            'incident' => $incident,
            'snapshot' => IncidentExport::snapshot($incident),
        ]);
    }

    public function update(Request $request, Incident $incident)
    {
        $data = $request->validate(['status' => ['required', Rule::in(Incident::STATUSES)]]);
        $incident->update([
            'status' => $data['status'],
            'resolved_at' => $data['status'] === 'resolved' ? ($incident->resolved_at ?? now()) : null,
        ]);

        return back()->with('status', 'Status updated.');
    }

    public function storeEvidence(Request $request, Incident $incident)
    {
        $data = $request->validateWithBag('evidence', [
            'occurred_at' => ['required', self::LOCAL_TIME],
            'visibility' => ['required', Rule::in(Evidence::VISIBILITIES)],
            'source' => 'required|string|max:120',
            'body' => 'required|string|max:5000',
        ]);
        $data['occurred_at'] = $this->toUtc($data['occurred_at'], $incident->timezone);
        $incident->evidence()->create($data);

        return redirect()->to(route('incidents.show', $incident).'#timeline')->with('status', 'Evidence added.');
    }

    public function storeHypothesis(Request $request, Incident $incident)
    {
        $data = $request->validateWithBag('hypothesis', [
            'statement' => 'required|string|max:2000',
        ]);
        $incident->hypotheses()->create($data + ['disposition' => 'open', 'recorded_at' => now()]);

        return redirect()->to(route('incidents.show', $incident).'#hypotheses')->with('status', 'Hypothesis recorded.');
    }

    public function updateHypothesis(Request $request, Hypothesis $hypothesis)
    {
        $data = $request->validateWithBag('disposition'.$hypothesis->id, [
            'disposition' => ['required', Rule::in(Hypothesis::DISPOSITIONS)],
            'note' => 'nullable|string|max:2000',
        ]);
        $hypothesis->update($data);

        return redirect()->to(route('incidents.show', $hypothesis->incident_id).'#hypotheses')->with('status', 'Disposition saved.');
    }

    public function exportCustomer(Request $request, Incident $incident)
    {
        $data = $request->validate([
            'include' => 'array',
            'include.*' => ['integer', Rule::exists('evidence', 'id')->where('incident_id', $incident->id)],
        ]);

        return $this->markdown(
            IncidentExport::customer(IncidentExport::snapshot($incident), $data['include'] ?? []),
            "incident-{$incident->id}-customer-update.md",
        );
    }

    public function exportPostmortem(Incident $incident)
    {
        return $this->markdown(IncidentExport::postmortem(IncidentExport::snapshot($incident)), "incident-{$incident->id}-postmortem.md");
    }

    // shortcut: a wall time skipped by a DST jump is shifted forward by Carbon; add an explicit check if operators hit it.
    private function toUtc(string $local, string $tz): CarbonImmutable
    {
        return CarbonImmutable::parse($local, $tz)->utc();
    }

    private function markdown(string $body, string $filename)
    {
        return response($body, 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
