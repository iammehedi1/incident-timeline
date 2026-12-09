<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\Incident;
use App\Support\IncidentExport;
use Database\Seeders\DatabaseSeeder;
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

    private function incident(array $overrides = []): Incident
    {
        return Incident::create($overrides + [
            'title' => 'Test incident',
            'severity' => 'sev3',
            'status' => 'investigating',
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

        $ev = Evidence::sole();
        $this->assertSame('2026-11-12 14:02:30', $ev->getRawOriginal('occurred_at'), 'Local Chicago input must be stored as UTC.');

        $this->get("/incidents/{$incident->id}")
            ->assertOk()
            ->assertSee('2026-11-12 14:02:30 UTC')
            ->assertSee('2026-11-12 08:02:30 America/Chicago (UTC-06:00)')
            ->assertSee('We are investigating.');
    }

    public function test_same_time_entries_order_by_id_everywhere(): void
    {
        $incident = $this->incident();
        $late = $this->evidence($incident, '2026-11-12 14:10:00', 'customer', 'late');
        $first = $this->evidence($incident, '2026-11-12 14:05:00', 'customer', 'same-a');
        $second = $this->evidence($incident, '2026-11-12 14:05:00', 'customer', 'same-b');

        $this->assertSame([$first->id, $second->id, $late->id], $incident->fresh()->evidence->pluck('id')->all());

        // Shuffled input still exports in time-then-id order, byte for byte.
        $snap = IncidentExport::snapshot($incident->fresh());
        $expected = IncidentExport::postmortem($snap);
        $snap['evidence'] = array_reverse($snap['evidence']);
        $this->assertSame($expected, IncidentExport::postmortem($snap));
        $this->assertMatchesRegularExpression('/same-a.*\n.*same-b.*\n.*late/', $expected);
    }

    public function test_invalid_inputs_are_rejected(): void
    {
        $incident = $this->incident();

        $this->post('/incidents', ['title' => '', 'severity' => 'sev9', 'timezone' => 'Mars/Olympus', 'started_at' => 'yesterday'])
            ->assertSessionHasErrors(['title', 'severity', 'timezone', 'started_at', 'summary', 'customer_impact']);

        $this->post("/incidents/{$incident->id}/evidence", [
            'occurred_at' => '12/11/2026 08:00',
            'visibility' => 'public',
            'source' => str_repeat('x', 121),
            'body' => '',
        ])->assertSessionHasErrorsIn('evidence', ['occurred_at', 'visibility', 'source', 'body']);

        $this->post("/incidents/{$incident->id}/evidence", [
            'occurred_at' => '2026-02-30T08:00', 'visibility' => 'internal', 'source' => 's', 'body' => 'b',
        ])->assertSessionHasErrorsIn('evidence', ['occurred_at']);

        $this->post("/incidents/{$incident->id}/hypotheses", ['statement' => ''])->assertSessionHasErrorsIn('hypothesis', ['statement']);
        $hyp = $incident->hypotheses()->create(['statement' => 's', 'disposition' => 'open', 'recorded_at' => now()]);
        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'maybe'])->assertSessionHasErrorsIn('disposition'.$hyp->id, ['disposition']);
        $this->patch("/incidents/{$incident->id}", ['status' => 'closed'])->assertSessionHasErrors('status');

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
        $this->assertStringContainsString('We are investigating.', $default);
        $this->assertStringNotContainsString('max', $default);
        $this->assertStringNotContainsString('Internal summary', $default);
        $this->assertStringNotContainsString('Gateway latency', $default);

        $selected = $this->get("/incidents/{$incident->id}/export/customer-update.md?include[]={$internal->id}")->getContent();
        $this->assertStringContainsString('pm.max\_children reached', $selected);
    }

    public function test_internal_postmortem_includes_everything_and_escapes_markdown(): void
    {
        $incident = $this->incident();
        $this->evidence($incident, '2026-11-12 14:02:00', 'customer', 'We are investigating.');
        $this->evidence($incident, '2026-11-12 14:03:00', 'internal', "<script>alert(1)</script>\n# heading [x](javascript:alert(1))");
        $incident->hypotheses()->create(['statement' => 'Gateway latency', 'disposition' => 'confirmed', 'note' => 'slow log', 'recorded_at' => '2026-11-12 14:04:00']);

        $md = $this->get("/incidents/{$incident->id}/export/postmortem.md")->assertOk()->getContent();
        $this->assertStringContainsString('\[customer\] test: We are investigating.', $md);
        $this->assertStringContainsString('\[internal\] test: \<script\>alert\(1\)\</script\> \# heading \[x\]\(javascript:alert\(1\)\)', $md);
        $this->assertStringContainsString('Internal summary.', $md);
        $this->assertStringContainsString('- Confirmed: Gateway latency Recorded 2026-11-12 14:04:00 UTC (2026-11-12 08:04:00 America/Chicago, UTC-06:00). Note: slow log', $md);
        $this->assertStringNotContainsString('<script>', $md);
    }

    public function test_exports_are_deterministic_and_seeded_incident_matches_golden_shape(): void
    {
        $this->seed(DatabaseSeeder::class);
        $incident = Incident::sole();
        $a = $this->get("/incidents/{$incident->id}/export/postmortem.md")->getContent();
        $b = $this->get("/incidents/{$incident->id}/export/postmortem.md")->getContent();
        $this->assertSame($a, $b);
        $this->assertSame(10, substr_count($a, "\n- 2026-11-12"));
        $this->assertStringContainsString('\<b\>Pay now\</b\>', $a);

        $customer = $this->get("/incidents/{$incident->id}/export/customer-update.md")->getContent();
        $this->assertSame(3, substr_count($customer, "\n- 2026-11-12"));
        $this->assertStringNotContainsString('nginx', $customer);

        $this->get('/')->assertOk()->assertSee('PHP-FPM pool exhausted');
        $this->get("/incidents/{$incident->id}")->assertOk()->assertSee('Payment provider latency holds FPM workers');
    }

    public function test_hypothesis_disposition_and_status_flow(): void
    {
        $incident = $this->incident();
        $this->post("/incidents/{$incident->id}/hypotheses", ['statement' => 'DB locks'])->assertSessionHasNoErrors();
        $hyp = $incident->hypotheses()->sole();
        $this->assertSame('open', $hyp->disposition);

        $this->patch("/hypotheses/{$hyp->id}", ['disposition' => 'rejected', 'note' => 'No lock waits'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $hyp->fresh()->disposition);

        $this->patch("/incidents/{$incident->id}", ['status' => 'resolved'])->assertSessionHasNoErrors();
        $this->assertNotNull($incident->fresh()->resolved_at);
        $this->assertStringContainsString('Status: Resolved', $this->get("/incidents/{$incident->id}/export/customer-update.md")->getContent());
    }

    public function test_escape_matches_typescript_fixture(): void
    {
        // Same fixture as scripts/parity.ts.
        $this->assertSame('a \<b\>\*x\*\</b\> \[l\]\(u\) \`c\` \| \~ \& \# \!', IncidentExport::escape("  a\n<b>*x*</b> [l](u) `c` | ~ & # !  "));
    }
}
