<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\Incident;
use App\Support\IncidentExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncidentTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // tests must not depend on a frontend build
    }

    /** @param array<string, mixed> $overrides */
    private function incident(array $overrides = []): Incident
    {
        return Incident::create($overrides + [
            'title' => 'Test incident',
            'severity' => 'sev3',
            'status' => 'investigating',
            'affected_service' => 'Checkout',
            'summary' => 'Internal summary.',
            'customer_impact' => 'Checkout slow.',
            'timezone' => 'America/Chicago',
            'started_at' => '2026-11-12 14:00:00',
        ]);
    }

    private function evidence(Incident $incident, string $at, string $visibility, string $body): Evidence
    {
        return $incident->evidence()->create(['occurred_at' => $at, 'visibility' => $visibility, 'source' => 'test', 'body' => $body]);
    }

    public function test_operator_opens_incident_and_appends_evidence_stored_in_utc(): void
    {
        $this->post('/incidents', [
            'title' => 'FPM pool exhausted',
            'severity' => 'sev2',
            'affected_service' => 'Checkout on shop.example.com',
            'timezone' => 'America/Chicago',
            'started_at' => '2026-11-12T08:00',
            'summary' => 'Workers saturated.',
            'customer_impact' => 'Checkout errors.',
        ])->assertRedirect();

        $incident = Incident::sole();
        $this->assertSame('investigating', $incident->status);
        $this->assertSame('2026-11-12 14:00:00', $incident->getRawOriginal('started_at'));

        $this->post("/incidents/{$incident->id}/evidence", [
            'occurred_at' => '2026-11-12T08:02:30',
            'visibility' => 'customer',
            'source' => 'Status page',
            'body' => 'We are investigating.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('2026-11-12 14:02:30', Evidence::sole()->getRawOriginal('occurred_at'), 'Local Chicago input must be stored as UTC.');
        $this->get("/incidents/{$incident->id}")
            ->assertOk()
            ->assertSee('2026-11-12 14:02:30 UTC')
            ->assertSee('08:02:30')
            ->assertSee('We are investigating.');
    }

    public function test_wall_time_inside_a_dst_gap_is_rejected_not_shifted(): void
    {
        $incident = $this->incident();
        $this->post("/incidents/{$incident->id}/evidence", [
            'occurred_at' => '2026-03-08T02:30', 'visibility' => 'internal', 'source' => 's', 'body' => 'b',
        ])->assertSessionHasErrorsIn('evidence', ['occurred_at']);
        $this->assertSame(0, $incident->evidence()->count());
    }

    public function test_same_time_entries_order_by_id_everywhere(): void
    {
        $incident = $this->incident();
        $late = $this->evidence($incident, '2026-11-12 14:10:00', 'customer', 'late');
        $first = $this->evidence($incident, '2026-11-12 14:05:00', 'customer', 'same-a');
        $second = $this->evidence($incident, '2026-11-12 14:05:00', 'customer', 'same-b');

        $this->assertSame([$first->id, $second->id, $late->id], $incident->refresh()->evidence->pluck('id')->all());

        $snap = IncidentExport::snapshot($incident->refresh());
        $expected = IncidentExport::postmortem($snap);
        $snap['evidence'] = array_reverse($snap['evidence']);
        $this->assertSame($expected, IncidentExport::postmortem($snap));
        $this->assertMatchesRegularExpression('/same-a.*\n.*same-b.*\n.*late/', $expected);
    }

    public function test_invalid_inputs_are_rejected(): void
    {
        $incident = $this->incident();

        $this->post('/incidents', ['title' => '', 'severity' => 'sev9', 'timezone' => 'Mars/Olympus', 'started_at' => 'yesterday'])
            ->assertSessionHasErrors(['title', 'severity', 'affected_service', 'timezone', 'started_at', 'summary', 'customer_impact']);

        $this->post("/incidents/{$incident->id}/evidence", [
            'occurred_at' => '12/11/2026 08:00', 'visibility' => 'public', 'source' => str_repeat('x', 121), 'body' => '',
        ])->assertSessionHasErrorsIn('evidence', ['occurred_at', 'visibility', 'source', 'body']);

        $this->post("/incidents/{$incident->id}/evidence", [
            'occurred_at' => '2026-02-30T08:00', 'visibility' => 'internal', 'source' => 's', 'body' => 'b',
        ])->assertSessionHasErrorsIn('evidence', ['occurred_at']);

        $this->post("/incidents/{$incident->id}/hypotheses", ['statement' => ''])->assertSessionHasErrorsIn('hypothesis', ['statement']);
        $hyp = $incident->hypotheses()->create(['statement' => 's', 'disposition' => 'open', 'recorded_at' => now()]);
        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'maybe'])->assertSessionHasErrorsIn('disposition'.$hyp->id, ['disposition']);
        $this->patch("/incidents/{$incident->id}", ['status' => 'closed'])->assertSessionHasErrorsIn('incident', ['status']);
        $this->post("/incidents/{$incident->id}/factors", ['category' => 'blame', 'description' => ''])->assertSessionHasErrorsIn('factor', ['category', 'description']);
        $this->post("/incidents/{$incident->id}/actions", ['title' => '', 'kind' => 'x', 'owner' => '', 'due_on' => '20/11/2026'])
            ->assertSessionHasErrorsIn('action', ['title', 'kind', 'owner', 'due_on']);

        // Evidence from another incident cannot be pulled into this customer export.
        $other = $this->evidence($this->incident(['title' => 'Other']), '2026-11-12 14:00:00', 'internal', 'secret');
        $this->getJson("/incidents/{$incident->id}/export/customer-update.md?include[]={$other->id}")->assertStatus(422);

        $this->assertSame(0, $incident->evidence()->count());
    }

    public function test_customer_export_excludes_internal_evidence_unless_selected(): void
    {
        $incident = $this->incident();
        $this->evidence($incident, '2026-11-12 14:02:00', 'customer', 'We are investigating.');
        $internal = $this->evidence($incident, '2026-11-12 14:03:00', 'internal', 'pm.max_children reached');
        $incident->hypotheses()->create(['statement' => 'Gateway latency', 'disposition' => 'confirmed', 'recorded_at' => '2026-11-12 14:04:00']);

        $default = $this->get("/incidents/{$incident->id}/export/customer-update.md")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="incident-'.$incident->id.'-customer-update.md"')
            ->getContent();
        $this->assertStringContainsString('We are investigating.', (string) $default);
        $this->assertStringNotContainsString('max', (string) $default);
        $this->assertStringNotContainsString('Internal summary', (string) $default);
        $this->assertStringNotContainsString('Gateway latency', (string) $default);

        $selected = $this->get("/incidents/{$incident->id}/export/customer-update.md?include[]={$internal->id}")->getContent();
        $this->assertStringContainsString('pm.max\_children reached', (string) $selected);
    }

    public function test_postmortem_escapes_markdown_and_never_emits_raw_html(): void
    {
        $incident = $this->incident();
        $this->evidence($incident, '2026-11-12 14:02:00', 'customer', 'We are investigating.');
        $bad = $this->evidence($incident, '2026-11-12 14:03:00', 'internal', "<script>alert(1)</script>\n# heading [x](javascript:alert(1))");
        $incident->factors()->create(['category' => 'latent', 'description' => 'pipe | in a table cell']);

        $md = (string) $this->get("/incidents/{$incident->id}/export/postmortem.md")->assertOk()->getContent();
        $this->assertStringContainsString("\\[internal\\] #{$bad->id} test: \\<script\\>alert\\(1\\)\\</script\\> \\# heading \\[x\\]\\(javascript:alert\\(1\\)\\)", $md);
        $this->assertStringContainsString('| Latent condition | pipe \| in a table cell |', $md);
        $this->assertStringNotContainsString('<script>', $md);
    }

    public function test_hypothesis_needs_linked_evidence_from_the_same_incident_to_be_decided(): void
    {
        $incident = $this->incident();
        $ev = $this->evidence($incident, '2026-11-12 14:03:00', 'internal', 'processlist: no lock waits');
        $foreign = $this->evidence($this->incident(['title' => 'Other']), '2026-11-12 14:03:00', 'internal', 'x');
        $this->post("/incidents/{$incident->id}/hypotheses", ['statement' => 'DB locks'])->assertSessionHasNoErrors();
        $hyp = $incident->hypotheses()->sole();
        $bag = 'disposition'.$hyp->id;

        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'rejected', 'note' => 'No lock waits'])->assertSessionHasErrorsIn($bag, ['evidence_ids']);
        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'rejected', 'evidence_ids' => [$foreign->id]])->assertSessionHasErrorsIn($bag, ['evidence_ids.0']);
        $this->assertSame('open', $hyp->refresh()->disposition);

        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'rejected', 'note' => 'No lock waits', 'evidence_ids' => [$ev->id]])->assertSessionHasNoErrors();
        $hyp->refresh();
        $this->assertSame('rejected', $hyp->disposition);
        $this->assertNotNull($hyp->decided_at);
        $this->assertSame([$ev->id], $hyp->evidence->pluck('id')->all());
        $this->assertStringContainsString("Evidence: #{$ev->id}. Note: No lock waits", (string) $this->get("/incidents/{$incident->id}/export/postmortem.md")->getContent());

        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'open'])->assertSessionHasNoErrors();
        $this->assertNull($hyp->refresh()->decided_at);
    }

    public function test_milestones_drive_metrics_and_must_run_forwards(): void
    {
        $incident = $this->incident(['severity' => 'sev2']);
        $this->patch("/incidents/{$incident->id}", [
            'status' => 'monitoring', 'started_at' => '2026-11-12T08:00', 'detected_at' => '2026-11-12T07:59', 'acknowledged_at' => '', 'mitigated_at' => '', 'resolved_at' => '',
        ])->assertSessionHasErrorsIn('incident', ['milestones']);

        $this->patch("/incidents/{$incident->id}", [
            'status' => 'resolved', 'started_at' => '2026-11-12T08:00', 'detected_at' => '2026-11-12T08:03', 'acknowledged_at' => '2026-11-12T08:05',
            'mitigated_at' => '2026-11-12T08:21', 'resolved_at' => '2026-11-12T08:50',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-12 14:03:00', $incident->refresh()->getRawOriginal('detected_at'));

        $md = (string) $this->get("/incidents/{$incident->id}/export/postmortem.md")->getContent();
        $this->assertStringContainsString('| Time to detect | 3m 00s |', $md);
        $this->assertStringContainsString('| Time to acknowledge | 2m 00s |', $md);
        $this->assertStringContainsString('| Time to mitigate | 21m 00s |', $md);
        $this->assertStringContainsString('| Time to resolve | 50m 00s |', $md);
        $this->assertStringContainsString('| Customer impact | 21m 00s |', $md);
        $this->assertStringContainsString('Customer-visible updates: 0.', $md);
        $this->get("/incidents/{$incident->id}")->assertOk()->assertSee('3m 00s');
    }

    public function test_status_without_milestones_still_stamps_resolution(): void
    {
        $incident = $this->incident();
        $this->patch("/incidents/{$incident->id}", ['status' => 'resolved'])->assertSessionHasNoErrors();
        $this->assertNotNull($incident->refresh()->resolved_at);
        $this->patch("/incidents/{$incident->id}", ['status' => 'monitoring'])->assertSessionHasNoErrors();
        $this->assertNull($incident->refresh()->resolved_at);
    }

    public function test_status_template_prefills_a_customer_visible_entry(): void
    {
        $incident = $this->incident(['severity' => 'sev2']);
        $this->get("/incidents/{$incident->id}?template=identified")
            ->assertOk()
            ->assertSee('We have identified the cause of the problems with Checkout and are working on a fix.')
            ->assertSee('Next update by');
        $this->get("/incidents/{$incident->id}?template=bogus")->assertOk()->assertDontSee('We have identified');
    }

    public function test_factors_and_action_items_flow_into_the_postmortem(): void
    {
        $incident = $this->incident();
        $this->post("/incidents/{$incident->id}/factors", ['category' => 'detection', 'description' => 'No alert on FPM saturation.'])->assertSessionHasNoErrors();
        $this->post("/incidents/{$incident->id}/actions", ['title' => 'Alert on active workers', 'kind' => 'detect', 'owner' => 'Platform on-call', 'due_on' => '2026-11-20'])->assertSessionHasNoErrors();
        $action = $incident->actions()->sole();
        $this->patch("/actions/{$action->id}", ['done' => '1'])->assertSessionHasNoErrors();

        $md = (string) $this->get("/incidents/{$incident->id}/export/postmortem.md")->getContent();
        $this->assertStringContainsString('| Detection gap | No alert on FPM saturation. |', $md);
        $this->assertStringContainsString('| Alert on active workers | Detect | Platform on-call | 2026-11-20 | Done |', $md);

        $factor = $incident->factors()->sole();
        $this->delete("/factors/{$factor->id}")->assertRedirect();
        $this->assertSame(0, $incident->factors()->count());
    }

    public function test_blameless_findings_are_shown_on_the_incident(): void
    {
        $incident = $this->incident(['summary' => 'Human error during the deploy.']);
        $this->get("/incidents/{$incident->id}")->assertOk()->assertSee('Human error')->assertSee('not the person');
    }

    public function test_json_snapshot_export(): void
    {
        $incident = $this->incident();
        $this->get("/incidents/{$incident->id}/export/incident.json")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=UTF-8')
            ->assertJsonPath('incident.timezone', 'America/Chicago')
            ->assertJsonPath('incident.started_at', '2026-11-12T14:00:00Z');
    }

    public function test_invalid_utf8_in_stored_text_does_not_break_json_export_or_page(): void
    {
        $incident = $this->incident(['summary' => "bad \xFF\xFE byte"]);
        $json = (string) $this->get("/incidents/{$incident->id}/export/incident.json")->assertOk()->getContent();
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString("\u{FFFD}", $decoded['incident']['summary']);

        $page = (string) $this->get("/incidents/{$incident->id}")->assertOk()->getContent();
        $this->assertStringContainsString('\\ufffd', $page);
    }
}
