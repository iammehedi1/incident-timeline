<?php

namespace App\Support;

use App\Models\Incident;
use Carbon\CarbonImmutable;

/**
 * Markdown exports. Mirrored line for line in resources/ts/export.ts;
 * scripts/parity.ts fails CI if the two ever produce different bytes.
 * Both sides read the same snapshot shape, so the input is identical too.
 */
class IncidentExport
{
    public const STATUS_LABELS = [
        'investigating' => 'Investigating',
        'identified' => 'Identified',
        'monitoring' => 'Monitoring',
        'resolved' => 'Resolved',
    ];

    public const DISPOSITION_LABELS = ['open' => 'Open', 'confirmed' => 'Confirmed', 'rejected' => 'Rejected'];

    public static function snapshot(Incident $incident): array
    {
        $iso = fn ($t) => $t?->copy()->utc()->format('Y-m-d\TH:i:s\Z');

        return [
            'incident' => [
                'id' => $incident->id,
                'title' => $incident->title,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'summary' => $incident->summary,
                'customer_impact' => $incident->customer_impact,
                'timezone' => $incident->timezone,
                'started_at' => $iso($incident->started_at),
                'resolved_at' => $iso($incident->resolved_at),
            ],
            'evidence' => $incident->evidence->map(fn ($e) => [
                'id' => $e->id,
                'occurred_at' => $iso($e->occurred_at),
                'visibility' => $e->visibility,
                'source' => $e->source,
                'body' => $e->body,
            ])->values()->all(),
            'hypotheses' => $incident->hypotheses->map(fn ($h) => [
                'id' => $h->id,
                'statement' => $h->statement,
                'disposition' => $h->disposition,
                'note' => $h->note,
                'recorded_at' => $iso($h->recorded_at),
            ])->values()->all(),
        ];
    }

    /** Escape user text so it renders literally: no HTML, links, emphasis, code or tables. */
    public static function escape(?string $text): string
    {
        $flat = trim(preg_replace('/[\t\n\x0B\f\r ]+/', ' ', (string) $text));

        return preg_replace('/[\\\\`*_\[\]()<>#!|~&]/', '\\\\$0', $flat);
    }

    /** "2026-11-12 14:02:00 UTC (2026-11-12 08:02:00 America/Chicago, UTC-06:00)" */
    public static function time(string $isoUtc, string $tz): string
    {
        $utc = CarbonImmutable::parse($isoUtc, 'UTC');
        $local = $utc->setTimezone($tz);

        return $utc->format('Y-m-d H:i:s').' UTC ('.$local->format('Y-m-d H:i:s').' '.$tz.', UTC'.$local->format('P').')';
    }

    public static function sortedEvidence(array $snap): array
    {
        $evidence = $snap['evidence'];
        usort($evidence, fn ($a, $b) => [$a['occurred_at'], $a['id']] <=> [$b['occurred_at'], $b['id']]);

        return $evidence;
    }

    /** @param int[] $includeInternalIds internal evidence the operator explicitly chose to share */
    public static function customer(array $snap, array $includeInternalIds = []): string
    {
        $i = $snap['incident'];
        $tz = $i['timezone'];
        $include = array_map('intval', $includeInternalIds);
        $out = [
            '# Customer update: '.self::escape($i['title']),
            '',
            'Status: '.self::STATUS_LABELS[$i['status']],
            'Started: '.self::time($i['started_at'], $tz),
        ];
        if ($i['resolved_at']) {
            $out[] = 'Resolved: '.self::time($i['resolved_at'], $tz);
        }
        array_push($out, '', '## Impact', '', self::escape($i['customer_impact']), '', '## Timeline', '');
        $lines = [];
        foreach (self::sortedEvidence($snap) as $e) {
            if ($e['visibility'] === 'customer' || in_array($e['id'], $include, true)) {
                $lines[] = '- '.self::time($e['occurred_at'], $tz).': '.self::escape($e['body']);
            }
        }
        array_push($out, ...($lines ?: ['No customer-visible updates yet.']));

        return implode("\n", $out)."\n";
    }

    public static function postmortem(array $snap): string
    {
        $i = $snap['incident'];
        $tz = $i['timezone'];
        $out = [
            '# Postmortem: '.self::escape($i['title']),
            '',
            'Severity: '.strtoupper($i['severity']),
            'Status: '.self::STATUS_LABELS[$i['status']],
            'Started: '.self::time($i['started_at'], $tz),
            'Resolved: '.($i['resolved_at'] ? self::time($i['resolved_at'], $tz) : 'Not resolved'),
            'Display zone: '.$tz,
            '',
            '## Summary',
            '',
            self::escape($i['summary']),
            '',
            '## Customer impact',
            '',
            self::escape($i['customer_impact']),
            '',
            '## Timeline',
            '',
        ];
        $lines = [];
        foreach (self::sortedEvidence($snap) as $e) {
            $lines[] = '- '.self::time($e['occurred_at'], $tz).' \['.$e['visibility'].'\] '
                .self::escape($e['source']).': '.self::escape($e['body']);
        }
        array_push($out, ...($lines ?: ['No evidence recorded.']));
        array_push($out, '', '## Hypotheses', '');
        $hyps = $snap['hypotheses'];
        usort($hyps, fn ($a, $b) => [$a['recorded_at'], $a['id']] <=> [$b['recorded_at'], $b['id']]);
        $lines = [];
        foreach ($hyps as $h) {
            $line = '- '.self::DISPOSITION_LABELS[$h['disposition']].': '.self::escape($h['statement'])
                .' Recorded '.self::time($h['recorded_at'], $tz).'.';
            if ($h['note'] !== null && trim($h['note']) !== '') {
                $line .= ' Note: '.self::escape($h['note']);
            }
            $lines[] = $line;
        }
        array_push($out, ...($lines ?: ['No hypotheses recorded.']));

        return implode("\n", $out)."\n";
    }
}
