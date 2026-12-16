<?php

use App\Models\Evidence;
use App\Models\Incident;
use App\Support\IncidentExport;
use App\Support\IncidentPolicy;
use App\Support\LogImport;
use App\Support\Time;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

// Writes the seeded incident's snapshot, every export and the history metrics for the static Pages demo.
Artisan::command('incident:snapshot {dir} {--incident=1}', function (string $dir) {
    $raw = $this->option('incident');
    $id = filter_var($raw, FILTER_VALIDATE_INT);
    $incident = $id === false ? null : Incident::find($id);
    if (! $incident) {
        $label = is_string($raw) || is_int($raw) ? (string) $raw : '';
        $this->error('No incident with id '.mb_convert_encoding($label, 'UTF-8', 'UTF-8').'.');

        return 1;
    }
    $snap = IncidentExport::snapshot($incident);
    $json = fn ($v) => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    File::ensureDirectoryExists($dir);
    File::put("$dir/incident.json", $json($snap));
    File::put("$dir/customer-update.md", IncidentExport::customer($snap));
    File::put("$dir/postmortem.md", IncidentExport::postmortem($snap));
    $posts = [];
    foreach (array_keys(IncidentPolicy::STATUS_LABELS) as $status) {
        $posts[$status] = IncidentExport::statusPost($snap, $status, '2026-11-12T14:07:00Z');
    }
    File::put("$dir/status-posts.json", $json($posts));
    $all = array_values(Incident::orderBy('started_at')->get()->map(fn (Incident $i) => IncidentExport::snapshot($i)['incident'])->all());
    File::put("$dir/history.json", $json(['incidents' => $all, 'portfolio' => IncidentPolicy::portfolio($all)]));
    File::copy(base_path(DatabaseSeeder::SAMPLE_LOG), "$dir/sample.log");
    $this->info("Wrote incident.json, customer-update.md, postmortem.md, status-posts.json, history.json, sample.log to $dir");
})->purpose('Export the seeded incident for the static demo and golden files');

// Exit codes: 0 parsed (and imported unless --dry-run), 1 bad input, 2 warnings with --fail-on-warning.
Artisan::command('incident:import
    {incident : Incident id}
    {file : Log file to read, or - for stdin}
    {--zone=UTC : IANA zone for lines that carry no zone (nginx/Apache error logs, php-fpm)}
    {--collapse=300 : Merge repeats of the same message within this many seconds; 0 disables}
    {--include-success : Keep access-log lines with status below 400}
    {--no-redact : Keep IPs, emails and secret-looking query values}
    {--dry-run : Parse and report without writing evidence}
    {--json : Print the parse result as JSON}
    {--fail-on-warning : Exit 2 when the parser reports any warning}', function () {
    $raw = $this->argument('incident');
    $id = filter_var($raw, FILTER_VALIDATE_INT);
    $incident = $id === false ? null : Incident::find($id);
    $file = $this->argument('file');
    $file = is_string($file) ? $file : '-';
    if (! $incident) {
        $label = is_string($raw) || is_int($raw) ? (string) $raw : '';
        $this->error('No incident with id '.mb_convert_encoding($label, 'UTF-8', 'UTF-8').'.');

        return 1;
    }
    $text = $file === '-' ? (string) stream_get_contents(STDIN) : (is_readable($file) ? (string) file_get_contents($file) : null);
    $zone = $this->option('zone');
    $zone = is_string($zone) ? $zone : 'UTC';
    if ($text === null || strlen($text) > LogImport::MAX_INPUT_BYTES || ! Time::isZone($zone)) {
        $this->error($text === null ? "Cannot read $file." : (Time::isZone($zone) ? 'Input is larger than 2 MB; split it.' : "Unknown zone $zone; use an Area/Location name or UTC."));

        return 1;
    }
    $snap = IncidentExport::snapshot($incident)['incident'];
    $result = LogImport::parse($text, [
        'assumeZone' => $zone,
        'redact' => ! $this->option('no-redact'),
        'includeSuccess' => (bool) $this->option('include-success'),
        'collapseSeconds' => (int) $this->option('collapse'),
        'window' => ['start' => $snap['started_at'], 'end' => $snap['resolved_at']],
    ]);
    if (! $this->option('dry-run')) {
        foreach ($result['entries'] as $e) {
            $incident->evidence()->create(Evidence::fromImport($e));
        }
    }
    if ($this->option('json')) {
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    } else {
        $s = $result['stats'];
        $this->line(sprintf('%d lines, %d entries (%d repeats merged), %d unparsed, %d successful requests skipped.', $s['lines'], $s['entries'], $s['collapsed'], $s['unparsed'], $s['skipped_success']));
        foreach ($result['warnings'] as $w) {
            $this->warn('  '.$w['message']);
        }
        $this->info($this->option('dry-run') ? 'Dry run: nothing written.' : 'Imported '.$s['entries'].' entries into incident '.$incident->id.' as internal evidence.');
    }

    return $this->option('fail-on-warning') && $result['warnings'] ? 2 : 0;
})->purpose('Parse server log lines into timeline evidence with UTC times');
