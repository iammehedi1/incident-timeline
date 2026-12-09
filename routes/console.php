<?php

use App\Models\Incident;
use App\Support\IncidentExport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

// Writes the seeded incident's snapshot and both real exports for the static Pages walkthrough.
Artisan::command('incident:snapshot {dir} {--incident=1}', function (string $dir) {
    $snap = IncidentExport::snapshot(Incident::findOrFail($this->option('incident')));
    File::ensureDirectoryExists($dir);
    File::put("$dir/incident.json", json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    File::put("$dir/customer-update.md", IncidentExport::customer($snap));
    File::put("$dir/postmortem.md", IncidentExport::postmortem($snap));
    $this->info("Wrote incident.json, customer-update.md, postmortem.md to $dir");
})->purpose('Export the seeded incident for the static walkthrough');
