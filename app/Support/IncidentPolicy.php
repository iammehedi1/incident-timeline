<?php

namespace App\Support;

/**
 * Severity policy, response metrics and the blameless language check.
 * Mirror of resources/ts/core/incident.ts.
 *
 * @phpstan-type Summary array{n: int, mean: ?int, median: ?int}
 * @phpstan-type Cadence array{target_minutes: ?int, updates: int, first_update_seconds: ?int, gaps: list<array{from: string, to: string, seconds: int}>}
 */
final class IncidentPolicy
{
    public const SEVERITIES = [
        'sev1' => ['label' => 'SEV1', 'meaning' => 'Site down, data loss or security exposure for many customers', 'updateMinutes' => 30, 'postmortem' => true],
        'sev2' => ['label' => 'SEV2', 'meaning' => 'A core flow is broken for many customers (checkout, login, wp-admin)', 'updateMinutes' => 60, 'postmortem' => true],
        'sev3' => ['label' => 'SEV3', 'meaning' => 'Partial degradation with a workaround, or a few customers affected', 'updateMinutes' => 120, 'postmortem' => false],
        'sev4' => ['label' => 'SEV4', 'meaning' => 'No customer-facing impact; internal follow-up only', 'updateMinutes' => null, 'postmortem' => false],
    ];

    public const STATUS_LABELS = ['investigating' => 'Investigating', 'identified' => 'Identified', 'monitoring' => 'Monitoring', 'resolved' => 'Resolved'];

    public const DISPOSITION_LABELS = ['open' => 'Open', 'confirmed' => 'Confirmed', 'rejected' => 'Rejected'];

    public const FACTOR_LABELS = ['trigger' => 'Trigger', 'latent' => 'Latent condition', 'detection' => 'Detection gap', 'response' => 'Response'];

    public const ACTION_LABELS = ['prevent' => 'Prevent', 'detect' => 'Detect', 'mitigate' => 'Mitigate', 'process' => 'Process'];

    public const METRICS = [
        'ttd' => ['label' => 'Time to detect', 'from' => 'started_at', 'to' => 'detected_at', 'definition' => 'Impact start to the first alert or report'],
        'tta' => ['label' => 'Time to acknowledge', 'from' => 'detected_at', 'to' => 'acknowledged_at', 'definition' => 'Detection to a named responder owning it'],
        'ttm' => ['label' => 'Time to mitigate', 'from' => 'started_at', 'to' => 'mitigated_at', 'definition' => 'Impact start to customer impact stopping'],
        'ttr' => ['label' => 'Time to resolve', 'from' => 'started_at', 'to' => 'resolved_at', 'definition' => 'Impact start to the incident being closed'],
    ];

    public const MILESTONES = [
        'started_at' => 'Impact started', 'detected_at' => 'Detected', 'acknowledged_at' => 'Acknowledged',
        'mitigated_at' => 'Mitigated', 'resolved_at' => 'Resolved',
    ];

    private const MILESTONE_NOUNS = [
        'started_at' => 'impact start', 'detected_at' => 'detection', 'acknowledged_at' => 'acknowledgement',
        'mitigated_at' => 'mitigation', 'resolved_at' => 'resolution',
    ];

    public const BLAMELESS_RULES = [
        ['/\b(human|operator|user) error\b/i', 'Describe the condition that made the action possible, not the person.'],
        ['/\bcareless(ly|ness)?\b|\bnegligen(t|ce)\b|\bsloppy\b|\bincompetent\b/i', 'Describe what the person knew and saw at the time.'],
        ["/\\bshould have\\b|\\bshould've\\b/i", 'Hindsight. Say what information was available then.'],
        ['/\bfailed to\b|\bneglected to\b/i', 'Say what happened, and what would have made the right action easier.'],
        ['/\b(forgot|forgetting) to\b/i', 'Ask why the step relied on memory; propose a check or automation.'],
        ['/\b(fault|blame|blamed|culprit)\b/i', 'Name the system or decision, not who is at fault.'],
    ];

    /**
     * @param  array<string, mixed>  $m  milestones as ISO UTC strings or null
     * @return array<string, ?int> seconds per metric key
     */
    public static function durations(array $m): array
    {
        $out = [];
        foreach (self::METRICS as $key => $x) {
            $a = $m[$x['from']] ?? null;
            $b = $m[$x['to']] ?? null;
            $out[$key] = $a && $b ? Time::parseIso($b) - Time::parseIso($a) : null;
        }

        return $out;
    }

    /**
     * Milestones that run backwards ("Detection is before impact start.").
     *
     * @param  array<string, mixed>  $m
     * @return list<string>
     */
    public static function milestoneProblems(array $m): array
    {
        $keys = array_keys(self::MILESTONE_NOUNS);
        $out = [];
        for ($i = 1; $i < count($keys); $i++) {
            $t = $m[$keys[$i]] ?? null;
            if (! $t) {
                continue;
            }
            for ($j = $i - 1; $j >= 0; $j--) {
                $p = $m[$keys[$j]] ?? null;
                if (! $p) {
                    continue;
                }
                if (Time::parseIso($t) < Time::parseIso($p)) {
                    $out[] = ucfirst(self::MILESTONE_NOUNS[$keys[$i]]).' is before '.self::MILESTONE_NOUNS[$keys[$j]].'.';
                }
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $values
     * @return Summary
     */
    public static function summarize(array $values): array
    {
        if (! $values) {
            return ['n' => 0, 'mean' => null, 'median' => null];
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        $median = $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;

        return ['n' => $n, 'mean' => (int) round(array_sum($values) / $n), 'median' => (int) round($median)];
    }

    /**
     * MTTD, MTTA, MTTM, MTTR; incidents missing a milestone are left out of that metric.
     *
     * @param  list<array<string, mixed>>  $incidents
     * @return array<string, Summary>
     */
    public static function portfolio(array $incidents): array
    {
        $all = array_map(self::durations(...), $incidents);
        $out = [];
        foreach (array_keys(self::METRICS) as $key) {
            $out[$key] = self::summarize(array_values(array_filter(array_column($all, $key), fn ($v) => $v !== null)));
        }

        return $out;
    }

    /**
     * Customer update cadence against the severity policy. The open tail of an unresolved incident is
     * not judged, so the result never depends on the current time.
     *
     * @param  array<string, mixed>  $snap
     * @return Cadence
     */
    public static function cadence(array $snap): array
    {
        $i = $snap['incident'];
        $target = self::SEVERITIES[$i['severity']]['updateMinutes'];
        $from = $i['detected_at'] ?? $i['started_at'];
        $updates = [];
        foreach ($snap['evidence'] as $e) {
            if ($e['visibility'] === 'customer' && Time::parseIso($e['occurred_at']) >= Time::parseIso($from)) {
                $updates[] = $e['occurred_at'];
            }
        }
        sort($updates, SORT_STRING);
        $points = [$from, ...$updates];
        if ($i['resolved_at'] && (! $updates || Time::parseIso(end($updates)) < Time::parseIso($i['resolved_at']))) {
            $points[] = $i['resolved_at'];
        }
        $gaps = [];
        if ($target !== null) {
            for ($k = 1; $k < count($points); $k++) {
                $s = Time::parseIso($points[$k]) - Time::parseIso($points[$k - 1]);
                if ($s > $target * 60) {
                    $gaps[] = ['from' => $points[$k - 1], 'to' => $points[$k], 'seconds' => $s];
                }
            }
        }

        return [
            'target_minutes' => $target,
            'updates' => count($updates),
            'first_update_seconds' => $updates ? Time::parseIso($updates[0]) - Time::parseIso($from) : null,
            'gaps' => $gaps,
        ];
    }

    /**
     * @param  array<string, mixed>  $snap
     * @return list<array{field: string, phrase: string, advice: string}>
     */
    public static function blamelessCheck(array $snap): array
    {
        $fields = [['Summary', $snap['incident']['summary']]];
        foreach ($snap['hypotheses'] as $h) {
            $fields[] = ["Hypothesis {$h['id']} note", $h['note']];
        }
        foreach ($snap['factors'] as $f) {
            $fields[] = ["Contributing factor {$f['id']}", $f['description']];
        }
        foreach ($snap['actions'] as $a) {
            $fields[] = ["Action item {$a['id']}", $a['title']];
        }
        $out = [];
        foreach ($fields as [$field, $text]) {
            if (! $text) {
                continue;
            }
            foreach (self::BLAMELESS_RULES as [$rx, $advice]) {
                if (preg_match($rx, $text, $m)) {
                    $out[] = ['field' => $field, 'phrase' => $m[0], 'advice' => $advice];
                }
            }
        }

        return $out;
    }
}
