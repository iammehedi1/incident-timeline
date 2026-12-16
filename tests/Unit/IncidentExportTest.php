<?php

namespace Tests\Unit;

use App\Support\IncidentExport;
use PHPUnit\Framework\TestCase;

class IncidentExportTest extends TestCase
{
    /** @return array{incident: array<string, mixed>, evidence: list<array<string, mixed>>, hypotheses: list<array<string, mixed>>, factors: list<array<string, mixed>>, actions: list<array<string, mixed>>} */
    private function snap(): array
    {
        return [
            'incident' => [
                'id' => 1, 'title' => 't', 'severity' => 'sev1', 'status' => 'investigating', 'affected_service' => 's',
                'summary' => 'x', 'customer_impact' => 'y', 'timezone' => 'UTC',
                'started_at' => '2026-11-12T14:00:00Z', 'detected_at' => '2026-11-12T14:10:00Z', 'acknowledged_at' => null,
                'mitigated_at' => null, 'resolved_at' => null,
            ],
            'evidence' => [], 'hypotheses' => [], 'factors' => [], 'actions' => [],
        ];
    }

    public function test_status_post_keeps_the_local_date_when_it_differs_from_utc(): void
    {
        $snap = $this->snap();
        $snap['incident']['timezone'] = 'Asia/Kolkata';
        $snap['incident']['status'] = 'resolved';
        $snap['incident']['mitigated_at'] = '2026-11-12T20:00:00Z';
        $snap['incident']['resolved_at'] = '2026-11-12T21:00:00Z';

        $post = IncidentExport::statusPost($snap, 'resolved', '2026-11-12T21:00:00Z');

        $this->assertStringContainsString('(2026-11-13 01:30:00 Asia/Kolkata)', $post['body']);
    }

    public function test_postmortem_says_impact_start_when_detection_is_missing(): void
    {
        $snap = $this->snap();
        $snap['incident']['detected_at'] = null;
        $snap['evidence'][] = [
            'id' => 1, 'occurred_at' => '2026-11-12T14:20:00Z', 'last_occurred_at' => null, 'count' => 1,
            'visibility' => 'customer', 'source' => 'Status page', 'time_note' => null, 'body' => 'a',
        ];

        $md = IncidentExport::postmortem($snap);

        $this->assertStringContainsString('First update 20m 00s after impact start.', $md);
        $this->assertStringNotContainsString('after detection', $md);
    }
}
