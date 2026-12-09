<?php

namespace Database\Seeders;

use App\Models\Incident;
use Illuminate\Database\Seeder;

/** Fictional PHP-FPM incident. All names, hosts and numbers are synthetic. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $incident = Incident::create([
            'title' => 'Checkout returns 502 errors: PHP-FPM pool exhausted',
            'severity' => 'sev2',
            'status' => 'resolved',
            'summary' => 'Slow responses from the payment provider held every PHP-FPM worker on the shop web tier. Once pm.max_children was reached, nginx timed out waiting for FastCGI and returned 502 to checkout requests for about 28 minutes.',
            'customer_impact' => 'Some customers could not load checkout or complete payment on shop.example.com between 14:02 and 14:30 UTC. Browsing and cart pages stayed available. No orders were charged twice.',
            'timezone' => 'America/Chicago',
            'started_at' => '2026-11-12 14:00:00',
            'resolved_at' => '2026-11-12 14:30:00',
        ]);

        // Two entries share 14:02:00 on purpose: export order falls back to id.
        $evidence = [
            ['2026-11-12 14:02:00', 'customer', 'Status page', 'Some customers see errors when loading checkout. We are investigating.'],
            ['2026-11-12 14:02:00', 'internal', 'nginx error log', 'upstream timed out (110: Connection timed out) while reading response header from upstream, upstream: "fastcgi://unix:/run/php/php8.3-fpm.sock"'],
            ['2026-11-12 14:04:30', 'internal', 'php-fpm log', 'WARNING: [pool www] server reached pm.max_children setting (20), consider raising it'],
            ['2026-11-12 14:06:10', 'internal', 'php-fpm slow log', 'Stack ends in curl_exec() at app/Payments/Gateway.php:88 for 17 of 20 busy workers.'],
            ['2026-11-12 14:07:45', 'internal', 'Support ticket', 'Customer wrote: "<b>Pay now</b> spins forever" and pasted [a link](https://example.invalid/cart). *Urgent*'],
            ['2026-11-12 14:09:00', 'internal', 'Metrics', 'Active FPM workers 20/20 for 7 minutes. Payment provider p95 latency 9.8 s (normal 0.3 s).'],
            ['2026-11-12 14:12:00', 'customer', 'Status page', 'We found the cause: slow responses from a payment provider were tying up our application. A fix is in progress.'],
            ['2026-11-12 14:15:00', 'internal', 'Change log', 'Set payment HTTP timeout to 3 s and raised pm.max_children from 20 to 40 after a memory check (about 60 MB per worker on a 4 GB host).'],
            ['2026-11-12 14:21:00', 'internal', 'Metrics', '502 rate back to 0. Active FPM workers 11/40.'],
            ['2026-11-12 14:30:00', 'customer', 'Status page', 'Checkout is working normally again. We will keep monitoring.'],
        ];
        foreach ($evidence as [$at, $visibility, $source, $body]) {
            $incident->evidence()->create(['occurred_at' => $at, 'visibility' => $visibility, 'source' => $source, 'body' => $body]);
        }

        $hypotheses = [
            ['2026-11-12 14:05:00', 'Database lock contention is slowing checkout queries.', 'rejected', 'MySQL processlist showed no lock waits. The slow log points at outbound HTTP instead.'],
            ['2026-11-12 14:08:00', 'Payment provider latency holds FPM workers until pm.max_children is reached.', 'confirmed', 'Slow log stacks end in curl_exec to the provider. Recovery followed the 3 s timeout.'],
            ['2026-11-12 14:10:00', 'An OPcache reset during a deploy caused a cold-start spike.', 'rejected', 'No deploy ran between 13:00 and 15:00 UTC.'],
        ];
        foreach ($hypotheses as [$at, $statement, $disposition, $note]) {
            $incident->hypotheses()->create(['recorded_at' => $at, 'statement' => $statement, 'disposition' => $disposition, 'note' => $note]);
        }
    }
}
