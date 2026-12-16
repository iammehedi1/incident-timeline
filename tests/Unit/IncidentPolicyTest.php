<?php

namespace Tests\Unit;

use App\Support\IncidentPolicy;
use PHPUnit\Framework\TestCase;

/** Same cases as tests/ts/core.test.ts. */
class IncidentPolicyTest extends TestCase
{
    /** @return array<string, mixed> */
    private function snap(): array
    {
        return [
            'incident' => [
                'id' => 1, 'title' => 't', 'severity' => 'sev1', 'status' => 'resolved', 'affected_service' => 's', 'summary' => 'x', 'customer_impact' => 'y', 'timezone' => 'UTC',
                'started_at' => '2026-11-12T14:00:00Z', 'detected_at' => '2026-11-12T14:10:00Z', 'acknowledged_at' => null, 'mitigated_at' => null, 'resolved_at' => '2026-11-12T16:00:00Z',
            ],
            'evidence' => [], 'hypotheses' => [], 'factors' => [], 'actions' => [],
        ];
    }

    public function test_cadence_against_severity_policy(): void
    {
        $s = $this->snap();
        foreach ([[1, '2026-11-12T14:20:00Z', 'customer'], [2, '2026-11-12T15:30:00Z', 'customer'], [3, '2026-11-12T15:00:00Z', 'internal']] as [$id, $at, $vis]) {
            $s['evidence'][] = ['id' => $id, 'occurred_at' => $at, 'visibility' => $vis];
        }
        $c = IncidentPolicy::cadence($s);
        $this->assertSame(2, $c['updates']);
        $this->assertSame(600, $c['first_update_seconds']);
        $this->assertSame([['from' => '2026-11-12T14:20:00Z', 'to' => '2026-11-12T15:30:00Z', 'seconds' => 4200]], $c['gaps']);
        $s['incident']['severity'] = 'sev4';
        $this->assertSame([], IncidentPolicy::cadence($s)['gaps']);
    }

    public function test_milestone_problems_and_durations(): void
    {
        $i = $this->snap()['incident'];
        $i['acknowledged_at'] = '2026-11-12T14:05:00Z';
        $this->assertSame(['Acknowledgement is before detection.'], IncidentPolicy::milestoneProblems($i));
        $this->assertSame(['ttd' => 600, 'tta' => -300, 'ttm' => null, 'ttr' => 7200], IncidentPolicy::durations($i));
    }

    public function test_summary_statistics(): void
    {
        $this->assertSame(['n' => 0, 'mean' => null, 'median' => null], IncidentPolicy::summarize([]));
        $this->assertSame(['n' => 3, 'mean' => 3393, 'median' => 120], IncidentPolicy::summarize([60, 120, 10000]));
        $this->assertSame(['n' => 2, 'mean' => 90, 'median' => 90], IncidentPolicy::summarize([60, 120]));
    }

    public function test_blameless_check(): void
    {
        $s = $this->snap();
        $s['incident']['summary'] = 'Human error: the engineer should have checked the slow log.';
        $s['actions'][] = ['id' => 4, 'title' => 'Remind people not to forget to purge cache'];
        $this->assertSame([['Summary', 'Human error'], ['Summary', 'should have']],
            array_map(fn ($f) => [$f['field'], $f['phrase']], IncidentPolicy::blamelessCheck($s)));
    }
}
