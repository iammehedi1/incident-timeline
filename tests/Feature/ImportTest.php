<?php

namespace Tests\Feature;

use App\Models\Incident;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    private Incident $incident;

    private string $sample;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->incident = Incident::create([
            'title' => 'Checkout 502', 'severity' => 'sev2', 'status' => 'investigating', 'affected_service' => 'Checkout',
            'summary' => 's', 'customer_impact' => 'c', 'timezone' => 'America/Chicago', 'started_at' => '2026-11-12 14:00:00',
        ]);
        $this->sample = (string) file_get_contents(base_path(DatabaseSeeder::SAMPLE_LOG));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function form(array $extra = []): array
    {
        return $extra + ['logs' => $this->sample, 'zone' => 'America/Chicago', 'collapse' => 300, 'redact' => '1'];
    }

    public function test_preview_shows_parsed_entries_warnings_and_redaction_without_writing(): void
    {
        $this->get("/incidents/{$this->incident->id}/import")->assertOk()->assertSee('Paste log lines');
        $res = $this->post("/incidents/{$this->incident->id}/import/preview", $this->form())
            ->assertOk()
            ->assertSee('php-fpm slow log')
            ->assertSee('2026-11-12 14:06:10 UTC')
            ->assertSee('had no time zone and were read as America/Chicago')
            ->assertSee('[ip-1]');
        // The paste is echoed back in the form; the preview table must be redacted.
        $table = (string) strstr((string) $res->getContent(), '<tbody>');
        $this->assertStringContainsString('[ip-1]', $table);
        $this->assertStringNotContainsString('203.0.113.9', $table);
        $this->assertSame(0, $this->incident->evidence()->count());
    }

    public function test_commit_reparses_and_stores_only_selected_entries_as_internal(): void
    {
        $this->post("/incidents/{$this->incident->id}/import", $this->form(['lines' => [3, 9]]))
            ->assertRedirect()->assertSessionHas('status', 'Imported 2 entries as internal evidence.');
        $rows = $this->incident->evidence()->get();
        $this->assertSame(['nginx error log', 'php-fpm slow log'], $rows->pluck('source')->all());
        $this->assertSame(['internal', 'internal'], $rows->pluck('visibility')->all());
        $this->assertSame('2026-11-12 14:02:00', $rows[0]->getRawOriginal('occurred_at'));
        $this->assertSame(3, $rows[0]->count);
        $this->assertSame('2026-11-12 14:02:40', $rows[0]->getRawOriginal('last_occurred_at'));
        $this->assertSame('pasted lines 9-13, zone assumed America/Chicago', $rows[1]->time_note);

        $md = (string) $this->get("/incidents/{$this->incident->id}/export/postmortem.md")->getContent();
        $this->assertStringContainsString('(x3, last at 2026-11-12 14:02:40 UTC) Time read from pasted line 3, zone assumed America/Chicago.', $md);
    }

    public function test_import_input_is_validated(): void
    {
        $id = $this->incident->id;
        $this->post("/incidents/$id/import/preview", ['logs' => '', 'zone' => 'Mars/Olympus', 'collapse' => -1])
            ->assertSessionHasErrorsIn('import', ['logs', 'zone', 'collapse']);
        $this->post("/incidents/$id/import/preview", $this->form(['zone' => 'EST']))->assertSessionHasErrorsIn('import', ['zone']);
        $this->post("/incidents/$id/import/preview", $this->form(['logs' => str_repeat("x\n", 1_000_001)]))->assertSessionHasErrorsIn('import', ['logs']);
        $this->post("/incidents/$id/import/preview", $this->form(['logs' => str_repeat("\u{20AC}", 700_000)]))->assertSessionHasErrorsIn('import', ['logs']);
    }

    public function test_artisan_import_json_dry_run_and_exit_codes(): void
    {
        $file = base_path('tests/fixtures/import/dst-fallback/input.log');
        $this->command('incident:import', ['incident' => $this->incident->id, 'file' => $file, '--zone' => 'America/Chicago', '--dry-run' => true])
            ->expectsOutputToContain('happens twice in America/Chicago')
            ->expectsOutputToContain('Dry run: nothing written.')
            ->assertExitCode(0);
        $this->command('incident:import', ['incident' => $this->incident->id, 'file' => $file, '--zone' => 'America/Chicago', '--dry-run' => true, '--fail-on-warning' => true])
            ->assertExitCode(2);
        $this->command('incident:import', ['incident' => $this->incident->id, 'file' => $file, '--zone' => 'CST'])->assertExitCode(1);
        $this->command('incident:import', ['incident' => '999', 'file' => $file])
            ->expectsOutputToContain('No incident with id 999.')
            ->assertExitCode(1);
        $this->assertSame(0, $this->incident->evidence()->count());

        $this->command('incident:import', ['incident' => $this->incident->id, 'file' => base_path(DatabaseSeeder::SAMPLE_LOG), '--zone' => 'America/Chicago'])
            ->assertExitCode(0);
        $this->assertSame(9, $this->incident->evidence()->count());
    }
}
