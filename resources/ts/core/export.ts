// Markdown and status-page exports. Mirrored line for line in app/Support/IncidentExport.php;
// tests/golden holds the expected bytes and both test suites compare against it.
import { formatDuration, formatTime, parseIso, toIso, zoned } from './time.ts';
import {
  ACTION_LABELS, DISPOSITION_LABELS, FACTOR_LABELS, METRICS, SEVERITIES, STATUS_LABELS,
  cadence, durations, milestoneProblems,
  type Evidence, type Hypothesis, type Milestones, type Snapshot, type Status,
} from './incident.ts';

/** Escape user text so CommonMark renders it literally: no HTML, links, emphasis, code or tables. */
export function escapeMd(text: string | null): string {
  return (text ?? '').replace(/[\t\n\x0B\f\r ]+/g, ' ').replace(/^ | $/g, '').replace(/[\\`*_[\]()<>#!|~&]/g, '\\$&');
}

const byTimeThenId = <T extends { id: number }>(key: (x: T) => string) => (a: T, b: T) =>
  key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : a.id - b.id;

export const sortedEvidence = (snap: Snapshot) => [...snap.evidence].sort(byTimeThenId<Evidence>((e) => e.occurred_at));
const sortedHypotheses = (snap: Snapshot) => [...snap.hypotheses].sort(byTimeThenId<Hypothesis>((h) => h.recorded_at));

const repeat = (e: Evidence) => (e.count > 1 && e.last_occurred_at ? ` (x${e.count}, last at ${zoned(e.last_occurred_at, 'UTC').wall} UTC)` : '');
const refs = (ids: number[]) => [...ids].sort((a, b) => a - b).map((id) => `#${id}`).join(', ');

export function customerUpdate(snap: Snapshot, includeInternalIds: number[] = []): string {
  const i = snap.incident;
  const tz = i.timezone;
  const out = [
    `# Customer update: ${escapeMd(i.title)}`,
    '',
    `Status: ${STATUS_LABELS[i.status]}`,
    `Affected: ${escapeMd(i.affected_service)}`,
    `Started: ${formatTime(i.started_at, tz)}`,
  ];
  if (i.resolved_at) out.push(`Resolved: ${formatTime(i.resolved_at, tz)}`);
  out.push('', '## Impact', '', escapeMd(i.customer_impact), '', '## Timeline', '');
  const lines = sortedEvidence(snap)
    .filter((e) => e.visibility === 'customer' || includeInternalIds.includes(e.id))
    .map((e) => `- ${formatTime(e.occurred_at, tz)}: ${escapeMd(e.body)}`);
  out.push(...(lines.length ? lines : ['No customer-visible updates yet.']));
  return out.join('\n') + '\n';
}

/** "2026-11-12 14:12 UTC (08:12 America/Chicago)" for status page text. */
function shortTime(iso: string, tz: string): string {
  const utc = zoned(iso, 'UTC').wall;
  const local = zoned(iso, tz).wall;
  const shown = local.slice(0, 10) === utc.slice(0, 10) ? local.slice(11, 16) : local;
  return `${utc.slice(0, 16)} UTC (${shown} ${tz})`;
}

/** Status page post for a given state, in plain text, from the incident's own fields. */
export function statusPost(snap: Snapshot, status: Status, atIso: string): { title: string; body: string } {
  const i = snap.incident;
  const sev = SEVERITIES[i.severity];
  const what = i.affected_service.trim();
  const impact = i.customer_impact.replace(/\s+/g, ' ').trim();
  let body: string;
  if (status === 'investigating') body = `We are investigating problems with ${what}. ${impact}`;
  else if (status === 'identified') body = `We have identified the cause of the problems with ${what} and are working on a fix. ${impact}`;
  else if (status === 'monitoring') body = `A fix has been applied for ${what}. We are watching it closely to make sure it holds.`;
  else {
    const since = i.mitigated_at ?? i.resolved_at ?? atIso;
    body = `This incident is resolved. ${what} has worked normally since ${shortTime(since, i.timezone)}.`
      + (sev.postmortem ? ' We will publish a summary of what happened and what we are changing.' : '');
  }
  if (status !== 'resolved' && sev.updateMinutes !== null) {
    body += ` Next update by ${shortTime(toIso(parseIso(atIso) + sev.updateMinutes * 60000), i.timezone)}.`;
  }
  return { title: `${STATUS_LABELS[status]}: ${i.title.trim()}`, body };
}

const MILESTONE_NAMES: [keyof Milestones, string][] = [
  ['started_at', 'Impact started'], ['detected_at', 'Detected'], ['acknowledged_at', 'Acknowledged'],
  ['mitigated_at', 'Mitigated'], ['resolved_at', 'Resolved'],
];

export function postmortem(snap: Snapshot): string {
  const i = snap.incident;
  const tz = i.timezone;
  const sev = SEVERITIES[i.severity];
  const d = durations(i);
  const impactEnd = i.mitigated_at ?? i.resolved_at;
  const out = [
    `# Postmortem: ${escapeMd(i.title)}`,
    '',
    'This review is blameless. It describes systems, signals and decisions, not individual fault.',
    '',
    '| Field | Value |',
    '|---|---|',
    `| Severity | ${sev.label}: ${escapeMd(sev.meaning)} |`,
    `| Status | ${STATUS_LABELS[i.status]} |`,
    `| Affected | ${escapeMd(i.affected_service)} |`,
    `| Customer impact | ${impactEnd ? formatDuration((parseIso(impactEnd) - parseIso(i.started_at)) / 1000) : 'Ongoing'} |`,
    `| Display zone | ${tz} |`,
    '',
    '## Summary',
    '',
    escapeMd(i.summary),
    '',
    '## Customer impact',
    '',
    escapeMd(i.customer_impact),
    '',
    '## Key times',
    '',
    `| Milestone | UTC | ${tz} |`,
    '|---|---|---|',
    ...MILESTONE_NAMES.map(([k, name]) => {
      const t = i[k];
      if (!t) return `| ${name} | Not recorded | |`;
      const local = zoned(t, tz);
      return `| ${name} | ${zoned(t, 'UTC').wall} | ${local.wall} (UTC${local.offset}) |`;
    }),
    '',
    '## Response metrics',
    '',
    '| Metric | Value | Measured as |',
    '|---|---|---|',
    ...METRICS.map((m) => `| ${m.label} | ${d[m.key] === null ? 'Not recorded' : formatDuration(d[m.key]!)} | ${m.definition} |`),
  ];
  const problems = milestoneProblems(i);
  if (problems.length) out.push('', ...problems.map((p) => `- Check the milestones: ${p}`));

  const c = cadence(snap);
  out.push('', '## Customer communication', '');
  out.push(c.target_minutes === null
    ? `- Policy for ${sev.label}: no customer updates required.`
    : `- Policy for ${sev.label}: a customer update at least every ${c.target_minutes} minutes until resolved.`);
  const after = i.detected_at ? 'detection' : 'impact start';
  out.push(`- Customer-visible updates: ${c.updates}.${c.first_update_seconds === null ? '' : ` First update ${formatDuration(c.first_update_seconds)} after ${after}.`}`);
  if (c.target_minutes !== null) {
    out.push(c.gaps.length
      ? `- Gaps longer than policy: ${c.gaps.map((g) => `${zoned(g.from, 'UTC').wall} to ${zoned(g.to, 'UTC').wall} UTC (${formatDuration(g.seconds)})`).join('; ')}.`
      : '- Gaps longer than policy: none.');
  }

  out.push('', '## Timeline', '');
  const ev = sortedEvidence(snap).map((e) => `- ${formatTime(e.occurred_at, tz)} \\[${e.visibility}\\] #${e.id} ${escapeMd(e.source)}: ${escapeMd(e.body)}${repeat(e)}`
    + (e.time_note ? ` Time read from ${escapeMd(e.time_note)}.` : ''));
  out.push(...(ev.length ? ev : ['No evidence recorded.']));

  const hyps = sortedHypotheses(snap);
  const confirmed = hyps.filter((h) => h.disposition === 'confirmed');
  out.push('', '## Root cause', '');
  out.push(...(confirmed.length
    ? confirmed.map((h) => `- ${escapeMd(h.statement)}${h.evidence_ids.length ? ` Evidence: ${refs(h.evidence_ids)}.` : ''}`)
    : ['No hypothesis has been confirmed yet.']));

  out.push('', '## Hypotheses considered', '');
  const hy = hyps.map((h) => {
    let line = `- ${DISPOSITION_LABELS[h.disposition]}: ${escapeMd(h.statement)} Recorded ${formatTime(h.recorded_at, tz)}.`;
    if (h.decided_at) line += ` Decided ${formatTime(h.decided_at, tz)}.`;
    if (h.evidence_ids.length) line += ` Evidence: ${refs(h.evidence_ids)}.`;
    if (h.note !== null && h.note.trim() !== '') line += ` Note: ${escapeMd(h.note)}`;
    return line;
  });
  out.push(...(hy.length ? hy : ['No hypotheses recorded.']));

  out.push('', '## Contributing factors', '');
  const factors = [...snap.factors].sort((a, b) => a.id - b.id);
  out.push(...(factors.length
    ? ['| Category | Factor |', '|---|---|', ...factors.map((f) => `| ${FACTOR_LABELS[f.category]} | ${escapeMd(f.description)} |`)]
    : ['None recorded.']));

  out.push('', '## Action items', '');
  const actions = [...snap.actions].sort((a, b) => (a.due_on < b.due_on ? -1 : a.due_on > b.due_on ? 1 : a.id - b.id));
  out.push(...(actions.length
    ? ['| Action | Type | Owner | Due | Status |', '|---|---|---|---|---|',
      ...actions.map((a) => `| ${escapeMd(a.title)} | ${ACTION_LABELS[a.kind]} | ${escapeMd(a.owner)} | ${a.due_on} | ${a.done ? 'Done' : 'Open'} |`)]
    : ['None recorded.']));
  return out.join('\n') + '\n';
}
