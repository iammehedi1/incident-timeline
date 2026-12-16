<?php

namespace Database\Seeders;

use App\Models\Evidence;
use App\Models\Incident;
use App\Support\LogImport;
use Illuminate\Database\Seeder;

/** Fictional incidents. All names, hosts, addresses and numbers are synthetic. */
class DatabaseSeeder extends Seeder
{
    public const SAMPLE_LOG = 'tests/fixtures/import/mixed-incident/input.log';

    public function run(): void
    {
        $this->checkoutIncident();
        $this->history();
    }

    private function checkoutIncident(): void
    {
        $incident = Incident::create([
            'title' => 'Checkout returns 502 errors: PHP-FPM pool exhausted',
            'severity' => 'sev2',
            'status' => 'resolved',
            'affected_service' => 'Checkout on shop.example.com',
            'summary' => 'Slow responses from the payment provider held every PHP-FPM worker on the shop web tier. Once pm.max_children was reached, nginx timed out waiting for FastCGI and returned 502 and 504 to checkout requests for 21 minutes.',
            'customer_impact' => 'Some customers could not load checkout or complete payment between 14:00 and 14:21 UTC. Browsing and cart pages stayed available. No orders were charged twice.',
            'timezone' => 'America/Chicago',
            'started_at' => '2026-11-12 14:00:00',
            'detected_at' => '2026-11-12 14:03:00',
            'acknowledged_at' => '2026-11-12 14:05:00',
            'mitigated_at' => '2026-11-12 14:21:00',
            'resolved_at' => '2026-11-12 14:50:00',
        ]);

        $manual = [
            'metrics' => ['2026-11-12 14:00:00', 'internal', 'Metrics', 'Payment provider p95 latency rose from 0.3 s to 9.8 s.'],
            'probe' => ['2026-11-12 14:03:00', 'internal', 'Uptime monitor', 'Checkout probe failed 3 of 3 checks from 2 regions (HTTP 502 after 10 s). Page sent to on-call.'],
            'ack' => ['2026-11-12 14:05:00', 'internal', 'On-call', 'Page acknowledged. Incident opened as SEV2: checkout is the affected flow.'],
            'status1' => ['2026-11-12 14:07:00', 'customer', 'Status page', 'Investigating: We are investigating problems with checkout on shop.example.com. Some customers cannot load checkout or complete payment.'],
            'ticket' => ['2026-11-12 14:07:45', 'internal', 'Support ticket', 'Customer wrote: "<b>Pay now</b> spins forever" and pasted [a link](https://example.invalid/cart). *Urgent*'],
            'processlist' => ['2026-11-12 14:08:30', 'internal', 'MySQL processlist', '3 queries running, none waiting on locks; longest 0.4 s.'],
            'workers' => ['2026-11-12 14:09:00', 'internal', 'Metrics', 'Active FPM workers 20/20 for 7 minutes; listen queue 112.'],
            'deploys' => ['2026-11-12 14:10:30', 'internal', 'Deploy log', 'Last deploy finished 2026-11-11 16:40 UTC. Nothing ran today.'],
            'status2' => ['2026-11-12 14:12:00', 'customer', 'Status page', 'Identified: Slow responses from a payment provider are tying up our application. A fix is in progress.'],
            'change' => ['2026-11-12 14:15:00', 'internal', 'Change log', 'Set payment HTTP timeout to 3 s and raised pm.max_children from 20 to 40 after a memory check (about 60 MB per worker on a 4 GB host).'],
            'recovery' => ['2026-11-12 14:21:00', 'internal', 'Metrics', '502 rate back to 0. Active FPM workers 11/40.'],
            'status3' => ['2026-11-12 14:22:00', 'customer', 'Status page', 'Monitoring: A fix has been applied for checkout. We are watching it closely to make sure it holds.'],
            'status4' => ['2026-11-12 14:50:00', 'customer', 'Status page', 'Resolved: Checkout has worked normally since 14:21 UTC. We will publish a summary of what happened and what we are changing.'],
        ];
        $ev = array_map(fn (array $m) => $incident->evidence()->create(['occurred_at' => $m[0], 'visibility' => $m[1], 'source' => $m[2], 'body' => $m[3]]), $manual);

        // The rest of the timeline comes from pasting real-format log lines through the importer.
        $result = LogImport::parse((string) file_get_contents(base_path(self::SAMPLE_LOG)), [
            'assumeZone' => 'America/Chicago',
            'window' => ['start' => '2026-11-12T14:00:00Z', 'end' => '2026-11-12T14:50:00Z'],
        ]);
        $imported = [];
        foreach ($result['entries'] as $e) {
            $imported[$e['format']][] = $incident->evidence()->create(Evidence::fromImport($e));
        }

        $hypotheses = [
            ['2026-11-12 14:06:00', '2026-11-12 14:09:00', 'Database lock contention is slowing checkout queries.', 'rejected',
                'Processlist shows no lock waits. The slow log points at outbound HTTP instead.', [$ev['processlist']->id]],
            ['2026-11-12 14:08:00', '2026-11-12 14:21:00', 'Payment provider latency holds FPM workers until pm.max_children is reached.', 'confirmed',
                'Slow log stacks end in curl_exec to the provider; the PHP fatal is a cURL timeout; recovery followed the 3 s timeout.',
                [$ev['metrics']->id, $imported['fpm_slowlog'][0]->id, $imported['php_error'][0]->id, $ev['recovery']->id]],
            ['2026-11-12 14:10:00', '2026-11-12 14:11:00', 'An OPcache reset during a deploy caused a cold-start spike.', 'rejected',
                'No deploy ran today.', [$ev['deploys']->id]],
        ];
        foreach ($hypotheses as [$at, $decided, $statement, $disposition, $note, $ids]) {
            $incident->hypotheses()->create(['recorded_at' => $at, 'decided_at' => $decided, 'statement' => $statement, 'disposition' => $disposition, 'note' => $note])
                ->evidence()->attach($ids);
        }

        foreach ([
            ['trigger', 'Payment provider API latency rose from 0.3 s to 9.8 s at p95 at 14:00 UTC.'],
            ['latent', 'The payment client used a 30 s HTTP timeout, so each slow call held a PHP-FPM worker for up to 30 s.'],
            ['latent', 'pm.max_children was 20 on a 4 GB host with memory for about 40 workers, leaving no headroom for a slow upstream.'],
            ['detection', 'No alert watched PHP-FPM active workers or the listen queue. The first signal was an external probe 3 minutes after impact began.'],
            ['response', 'The 502 runbook starts with database load, which took about 4 minutes before the slow log was read.'],
        ] as [$category, $description]) {
            $incident->factors()->create(['category' => $category, 'description' => $description]);
        }

        foreach ([
            ['Set a 3 s connect and 5 s total timeout on payment API calls, with one retry', 'prevent', 'Payments plugin maintainers', '2026-11-19', true],
            ['Alert when PHP-FPM active processes stay above 90% of pm.max_children for 2 minutes', 'detect', 'Platform on-call', '2026-11-20', false],
            ['Put "check the slow log for outbound HTTP" first in the 502 runbook', 'process', 'Support leads', '2026-11-24', false],
            ['Size pm.max_children from measured worker memory and record the headroom', 'mitigate', 'Platform team', '2026-11-26', false],
        ] as [$title, $kind, $owner, $due, $done]) {
            $incident->actions()->create(['title' => $title, 'kind' => $kind, 'owner' => $owner, 'due_on' => $due, 'done' => $done]);
        }
    }

    /** Short resolved incidents so MTTD/MTTA/MTTM/MTTR have more than one data point. */
    private function history(): void
    {
        $rows = [
            ['wp-cron backlog delayed order emails by 40 minutes', 'sev3', 'Order confirmation emails', '2026-09-03 09:10', '2026-09-03 09:52', '2026-09-03 09:58', '2026-09-03 10:20', '2026-09-03 10:45'],
            ['Redis object cache evictions caused wp-admin timeouts', 'sev2', 'wp-admin on shop.example.com', '2026-09-21 16:30', '2026-09-21 16:34', '2026-09-21 16:41', '2026-09-21 17:05', '2026-09-21 17:40'],
            ['Expired TLS certificate on a custom domain', 'sev2', 'HTTPS on www.example.org', '2026-10-02 00:00', '2026-10-02 06:15', '2026-10-02 06:22', '2026-10-02 06:48', '2026-10-02 07:10'],
            ['Autoloaded options grew to 12 MB and tripled TTFB', 'sev3', 'All pages on blog.example.net', '2026-10-17 11:00', '2026-10-17 13:30', '2026-10-17 13:44', '2026-10-17 14:20', '2026-10-17 15:05'],
            ['Edge WAF rule blocked Store API checkout requests', 'sev1', 'Checkout on shop.example.com', '2026-11-04 19:12', '2026-11-04 19:15', '2026-11-04 19:17', '2026-11-04 19:29', '2026-11-04 20:00'],
        ];
        foreach ($rows as [$title, $sev, $service, $start, $detect, $ack, $mitigate, $resolve]) {
            Incident::create([
                'title' => $title, 'severity' => $sev, 'status' => 'resolved', 'affected_service' => $service,
                'summary' => 'Synthetic history entry for response metrics.', 'customer_impact' => 'Synthetic history entry.',
                'timezone' => 'UTC', 'started_at' => $start, 'detected_at' => $detect, 'acknowledged_at' => $ack,
                'mitigated_at' => $mitigate, 'resolved_at' => $resolve,
            ]);
        }
    }
}
