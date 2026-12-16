<?php

namespace App\Support;

use App\Models\Incident;

/**
 * Markdown and status-page exports. Mirrored line for line in resources/ts/core/export.ts;
 * tests/golden holds the expected bytes and both test suites compare against it.
 * Both sides read the same snapshot shape, so the input is identical too.
 *
 * @phpstan-type Snapshot array{incident: array<string, mixed>, evidence: list<array<string, mixed>>, hypotheses: list<array<string, mixed>>, factors: list<array<string, mixed>>, actions: list<array<string, mixed>>}
 */
final class IncidentExport
{
    /** @return Snapshot */
    public static function snapshot(Incident $incident): array
    {
        $iso = fn ($t) => $t?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
        $incident->loadMissing(['evidence', 'hypotheses.evidence', 'factors', 'actions']);

        return [
            'incident' => [
                'id' => $incident->id,
                'title' => $incident->title,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'affected_service' => $incident->affected_service,
                'summary' => $incident->summary,
                'customer_impact' => $incident->customer_impact,
                'timezone' => $incident->timezone,
                'started_at' => $iso($incident->started_at),
                'detected_at' => $iso($incident->detected_at),
                'acknowledged_at' => $iso($incident->acknowledged_at),
                'mitigated_at' => $iso($incident->mitigated_at),
                'resolved_at' => $iso($incident->resolved_at),
            ],
            'evidence' => array_values($incident->evidence->map(fn ($e) => [
                'id' => $e->id,
                'occurred_at' => $iso($e->occurred_at),
                'last_occurred_at' => $iso($e->last_occurred_at),
                'count' => $e->count,
                'visibility' => $e->visibility,
                'source' => $e->source,
                'time_note' => $e->time_note,
                'body' => $e->body,
            ])->all()),
            'hypotheses' => array_values($incident->hypotheses->map(fn ($h) => [
                'id' => $h->id,
                'statement' => $h->statement,
                'disposition' => $h->disposition,
                'note' => $h->note,
                'recorded_at' => $iso($h->recorded_at),
                'decided_at' => $iso($h->decided_at),
                'evidence_ids' => $h->evidence->pluck('id')->sort()->values()->all(),
            ])->all()),
            'factors' => array_values($incident->factors->map(fn ($f) => ['id' => $f->id, 'category' => $f->category, 'description' => $f->description])->all()),
            'actions' => array_values($incident->actions->map(fn ($a) => [
                'id' => $a->id, 'title' => $a->title, 'kind' => $a->kind, 'owner' => $a->owner,
                'due_on' => $a->due_on->format('Y-m-d'), 'done' => (bool) $a->done,
            ])->all()),
        ];
    }

    /** Escape user text so it renders literally: no HTML, links, emphasis, code or tables. */
    public static function escape(?string $text): string
    {
        $flat = trim((string) preg_replace('/[\t\n\x0B\f\r ]+/', ' ', (string) $text));

        return (string) preg_replace('/[\\\\`*_\[\]()<>#!|~&]/', '\\\\$0', $flat);
    }

    public static function time(string $isoUtc, string $tz): string
    {
        return Time::format($isoUtc, $tz);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function byTimeThenId(array $rows, string $key): array
    {
        usort($rows, fn ($a, $b) => [$a[$key], $a['id']] <=> [$b[$key], $b['id']]);

        return $rows;
    }

    /** @param list<int> $ids */
    private static function refs(array $ids): string
    {
        sort($ids);

        return implode(', ', array_map(fn ($id) => '#'.$id, $ids));
    }

    /**
     * @param  Snapshot  $snap
     * @param  list<int|string>  $includeInternalIds  internal evidence the operator explicitly chose to share
     */
    public static function customer(array $snap, array $includeInternalIds = []): string
    {
        $i = $snap['incident'];
        $tz = $i['timezone'];
        $include = array_map('intval', $includeInternalIds);
        $out = [
            '# Customer update: '.self::escape($i['title']),
            '',
            'Status: '.IncidentPolicy::STATUS_LABELS[$i['status']],
            'Affected: '.self::escape($i['affected_service']),
            'Started: '.self::time($i['started_at'], $tz),
        ];
        if ($i['resolved_at']) {
            $out[] = 'Resolved: '.self::time($i['resolved_at'], $tz);
        }
        array_push($out, '', '## Impact', '', self::escape($i['customer_impact']), '', '## Timeline', '');
        $lines = [];
        foreach (self::byTimeThenId($snap['evidence'], 'occurred_at') as $e) {
            if ($e['visibility'] === 'customer' || in_array($e['id'], $include, true)) {
                $lines[] = '- '.self::time($e['occurred_at'], $tz).': '.self::escape($e['body']);
            }
        }
        array_push($out, ...($lines ?: ['No customer-visible updates yet.']));

        return implode("\n", $out)."\n";
    }

    private static function shortTime(string $iso, string $tz): string
    {
        $utc = Time::zoned($iso, 'UTC')['wall'];
        $local = Time::zoned($iso, $tz)['wall'];
        $shown = substr($local, 0, 10) === substr($utc, 0, 10) ? substr($local, 11, 5) : $local;

        return substr($utc, 0, 16).' UTC ('.$shown.' '.$tz.')';
    }

    /**
     * Status page post for a given state, in plain text, from the incident's own fields.
     *
     * @param  Snapshot  $snap
     * @return array{title: string, body: string}
     */
    public static function statusPost(array $snap, string $status, string $atIso): array
    {
        $i = $snap['incident'];
        $sev = IncidentPolicy::SEVERITIES[$i['severity']];
        $what = trim($i['affected_service']);
        $impact = trim((string) preg_replace('/\s+/', ' ', $i['customer_impact']));
        $body = match ($status) {
            'investigating' => "We are investigating problems with $what. $impact",
            'identified' => "We have identified the cause of the problems with $what and are working on a fix. $impact",
            'monitoring' => "A fix has been applied for $what. We are watching it closely to make sure it holds.",
            default => "This incident is resolved. $what has worked normally since ".self::shortTime($i['mitigated_at'] ?? $i['resolved_at'] ?? $atIso, $i['timezone']).'.'
                .($sev['postmortem'] ? ' We will publish a summary of what happened and what we are changing.' : ''),
        };
        if ($status !== 'resolved' && $sev['updateMinutes'] !== null) {
            $body .= ' Next update by '.self::shortTime(Time::toIso(Time::parseIso($atIso) + $sev['updateMinutes'] * 60), $i['timezone']).'.';
        }

        return ['title' => IncidentPolicy::STATUS_LABELS[$status].': '.trim($i['title']), 'body' => $body];
    }

    /** @param Snapshot $snap */
    public static function postmortem(array $snap): string
    {
        $i = $snap['incident'];
        $tz = $i['timezone'];
        $sev = IncidentPolicy::SEVERITIES[$i['severity']];
        $d = IncidentPolicy::durations($i);
        $impactEnd = $i['mitigated_at'] ?? $i['resolved_at'];
        $out = [
            '# Postmortem: '.self::escape($i['title']),
            '',
            'This review is blameless. It describes systems, signals and decisions, not individual fault.',
            '',
            '| Field | Value |',
            '|---|---|',
            '| Severity | '.$sev['label'].': '.self::escape($sev['meaning']).' |',
            '| Status | '.IncidentPolicy::STATUS_LABELS[$i['status']].' |',
            '| Affected | '.self::escape($i['affected_service']).' |',
            '| Customer impact | '.($impactEnd ? Time::duration(Time::parseIso($impactEnd) - Time::parseIso($i['started_at'])) : 'Ongoing').' |',
            '| Display zone | '.$tz.' |',
            '',
            '## Summary',
            '',
            self::escape($i['summary']),
            '',
            '## Customer impact',
            '',
            self::escape($i['customer_impact']),
            '',
            '## Key times',
            '',
            '| Milestone | UTC | '.$tz.' |',
            '|---|---|---|',
        ];
        foreach (IncidentPolicy::MILESTONES as $k => $name) {
            if (! $i[$k]) {
                $out[] = "| $name | Not recorded | |";

                continue;
            }
            $local = Time::zoned($i[$k], $tz);
            $out[] = "| $name | ".Time::zoned($i[$k], 'UTC')['wall'].' | '.$local['wall'].' (UTC'.$local['offset'].') |';
        }
        array_push($out, '', '## Response metrics', '', '| Metric | Value | Measured as |', '|---|---|---|');
        foreach (IncidentPolicy::METRICS as $key => $m) {
            $out[] = '| '.$m['label'].' | '.($d[$key] === null ? 'Not recorded' : Time::duration($d[$key])).' | '.$m['definition'].' |';
        }
        $problems = IncidentPolicy::milestoneProblems($i);
        if ($problems) {
            array_push($out, '', ...array_map(fn ($p) => '- Check the milestones: '.$p, $problems));
        }

        $c = IncidentPolicy::cadence($snap);
        array_push($out, '', '## Customer communication', '');
        $out[] = $c['target_minutes'] === null
            ? '- Policy for '.$sev['label'].': no customer updates required.'
            : '- Policy for '.$sev['label'].': a customer update at least every '.$c['target_minutes'].' minutes until resolved.';
        $after = $i['detected_at'] ? 'detection' : 'impact start';
        $out[] = '- Customer-visible updates: '.$c['updates'].'.'.($c['first_update_seconds'] === null ? '' : ' First update '.Time::duration($c['first_update_seconds']).' after '.$after.'.');
        if ($c['target_minutes'] !== null) {
            $out[] = $c['gaps']
                ? '- Gaps longer than policy: '.implode('; ', array_map(fn ($g) => Time::zoned($g['from'], 'UTC')['wall'].' to '.Time::zoned($g['to'], 'UTC')['wall'].' UTC ('.Time::duration($g['seconds']).')', $c['gaps'])).'.'
                : '- Gaps longer than policy: none.';
        }

        array_push($out, '', '## Timeline', '');
        $lines = [];
        foreach (self::byTimeThenId($snap['evidence'], 'occurred_at') as $e) {
            $repeat = $e['count'] > 1 && $e['last_occurred_at'] ? ' (x'.$e['count'].', last at '.Time::zoned($e['last_occurred_at'], 'UTC')['wall'].' UTC)' : '';
            $lines[] = '- '.self::time($e['occurred_at'], $tz).' \['.$e['visibility'].'\] #'.$e['id'].' '
                .self::escape($e['source']).': '.self::escape($e['body']).$repeat
                .($e['time_note'] ? ' Time read from '.self::escape($e['time_note']).'.' : '');
        }
        array_push($out, ...($lines ?: ['No evidence recorded.']));

        $hyps = self::byTimeThenId($snap['hypotheses'], 'recorded_at');
        array_push($out, '', '## Root cause', '');
        $lines = [];
        foreach ($hyps as $h) {
            if ($h['disposition'] === 'confirmed') {
                $lines[] = '- '.self::escape($h['statement']).($h['evidence_ids'] ? ' Evidence: '.self::refs($h['evidence_ids']).'.' : '');
            }
        }
        array_push($out, ...($lines ?: ['No hypothesis has been confirmed yet.']));

        array_push($out, '', '## Hypotheses considered', '');
        $lines = [];
        foreach ($hyps as $h) {
            $line = '- '.IncidentPolicy::DISPOSITION_LABELS[$h['disposition']].': '.self::escape($h['statement'])
                .' Recorded '.self::time($h['recorded_at'], $tz).'.';
            if ($h['decided_at']) {
                $line .= ' Decided '.self::time($h['decided_at'], $tz).'.';
            }
            if ($h['evidence_ids']) {
                $line .= ' Evidence: '.self::refs($h['evidence_ids']).'.';
            }
            if ($h['note'] !== null && trim($h['note']) !== '') {
                $line .= ' Note: '.self::escape($h['note']);
            }
            $lines[] = $line;
        }
        array_push($out, ...($lines ?: ['No hypotheses recorded.']));

        array_push($out, '', '## Contributing factors', '');
        $factors = $snap['factors'];
        usort($factors, fn ($a, $b) => $a['id'] <=> $b['id']);
        array_push($out, ...($factors
            ? ['| Category | Factor |', '|---|---|', ...array_map(fn ($f) => '| '.IncidentPolicy::FACTOR_LABELS[$f['category']].' | '.self::escape($f['description']).' |', $factors)]
            : ['None recorded.']));

        array_push($out, '', '## Action items', '');
        $actions = $snap['actions'];
        usort($actions, fn ($a, $b) => [$a['due_on'], $a['id']] <=> [$b['due_on'], $b['id']]);
        array_push($out, ...($actions
            ? ['| Action | Type | Owner | Due | Status |', '|---|---|---|---|---|', ...array_map(fn ($a) => '| '.self::escape($a['title']).' | '.IncidentPolicy::ACTION_LABELS[$a['kind']].' | '.self::escape($a['owner']).' | '.$a['due_on'].' | '.($a['done'] ? 'Done' : 'Open').' |', $actions)]
            : ['None recorded.']));

        return implode("\n", $out)."\n";
    }
}
