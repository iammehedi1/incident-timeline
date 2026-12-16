<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Golden files: the seeded incident's exports must match tests/golden byte for byte.
 * tests/ts/golden.test.ts feeds the same incident.json to the TypeScript core and expects the same bytes.
 * After an intended format change: UPDATE_GOLDEN=1 php artisan test --filter GoldenExportTest
 */
class GoldenExportTest extends TestCase
{
    use RefreshDatabase;

    private const FILES = ['incident.json', 'customer-update.md', 'postmortem.md', 'status-posts.json', 'history.json'];

    public function test_seeded_exports_match_golden_files(): void
    {
        $this->withoutVite();
        $this->seed(DatabaseSeeder::class);
        $dir = sys_get_temp_dir().'/incident-timeline-golden-'.getmypid();
        $this->command('incident:snapshot', ['dir' => $dir])->assertExitCode(0);

        foreach (self::FILES as $file) {
            $actual = (string) file_get_contents("$dir/$file");
            if (getenv('UPDATE_GOLDEN')) {
                File::put(base_path("tests/golden/$file"), $actual);
            }
            $this->assertSame((string) file_get_contents(base_path("tests/golden/$file")), $actual, $file);
        }
        File::deleteDirectory($dir);

        // The HTTP downloads are the same bytes as the snapshot command.
        $this->assertSame((string) file_get_contents(base_path('tests/golden/postmortem.md')), $this->get('/incidents/1/export/postmortem.md')->getContent());
        $this->assertSame((string) file_get_contents(base_path('tests/golden/customer-update.md')), $this->get('/incidents/1/export/customer-update.md')->getContent());
    }

    public function test_snapshot_command_rejects_an_unknown_incident(): void
    {
        $dir = sys_get_temp_dir().'/incident-timeline-snapshot-'.getmypid();
        $this->command('incident:snapshot', ['dir' => $dir, '--incident' => '999'])
            ->expectsOutputToContain('No incident with id 999.')
            ->assertExitCode(1);
        $this->command('incident:snapshot', ['dir' => $dir, '--incident' => 'abc'])
            ->expectsOutputToContain('No incident with id abc.')
            ->assertExitCode(1);
        $this->command('incident:snapshot', ['dir' => $dir, '--incident' => "\xFF"])
            ->expectsOutputToContain('No incident with id ?.')
            ->assertExitCode(1);
    }
}
