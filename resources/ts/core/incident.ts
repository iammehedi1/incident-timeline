// Snapshot types, severity policy, response metrics and the blameless language check.
// Mirrored in app/Support/IncidentPolicy.php.
import { parseIso } from './time.ts';

export type Visibility = 'internal' | 'customer';
export type Disposition = 'open' | 'confirmed' | 'rejected';
export type Status = 'investigating' | 'identified' | 'monitoring' | 'resolved';
export type Severity = 'sev1' | 'sev2' | 'sev3' | 'sev4';
export type FactorCategory = 'trigger' | 'latent' | 'detection' | 'response';
export type ActionKind = 'prevent' | 'detect' | 'mitigate' | 'process';

export interface Evidence {
  id: number;
  occurred_at: string; // ISO UTC, "2026-11-12T14:02:00Z"
  last_occurred_at: string | null;
  count: number;
  visibility: Visibility;
  source: string;
  time_note: string | null;
  body: string;
}

export interface Hypothesis {
  id: number;
  statement: string;
  disposition: Disposition;
  note: string | null;
  recorded_at: string;
  decided_at: string | null;
  evidence_ids: number[];
}

export interface Factor { id: number; category: FactorCategory; description: string }
export interface ActionItem { id: number; title: string; kind: ActionKind; owner: string; due_on: string; done: boolean }

export interface Milestones {
  started_at: string;
  detected_at: string | null;
  acknowledged_at: string | null;
  mitigated_at: string | null;
  resolved_at: string | null;
}

export interface IncidentRecord extends Milestones {
  id: number;
  title: string;
  severity: Severity;
  status: Status;
  affected_service: string;
  summary: string;
  customer_impact: string;
  timezone: string;
}

export interface Snapshot {
  incident: IncidentRecord;
  evidence: Evidence[];
  hypotheses: Hypothesis[];
  factors: Factor[];
  actions: ActionItem[];
}

export const STATUS_LABELS: Record<Status, string> = { investigating: 'Investigating', identified: 'Identified', monitoring: 'Monitoring', resolved: 'Resolved' };
export const DISPOSITION_LABELS: Record<Disposition, string> = { open: 'Open', confirmed: 'Confirmed', rejected: 'Rejected' };
export const FACTOR_LABELS: Record<FactorCategory, string> = { trigger: 'Trigger', latent: 'Latent condition', detection: 'Detection gap', response: 'Response' };
export const ACTION_LABELS: Record<ActionKind, string> = { prevent: 'Prevent', detect: 'Detect', mitigate: 'Mitigate', process: 'Process' };

/** Severity policy: what each level means, how often customers hear from us, whether a postmortem is due. */
export const SEVERITIES: Record<Severity, { label: string; meaning: string; updateMinutes: number | null; postmortem: boolean }> = {
  sev1: { label: 'SEV1', meaning: 'Site down, data loss or security exposure for many customers', updateMinutes: 30, postmortem: true },
  sev2: { label: 'SEV2', meaning: 'A core flow is broken for many customers (checkout, login, wp-admin)', updateMinutes: 60, postmortem: true },
  sev3: { label: 'SEV3', meaning: 'Partial degradation with a workaround, or a few customers affected', updateMinutes: 120, postmortem: false },
  sev4: { label: 'SEV4', meaning: 'No customer-facing impact; internal follow-up only', updateMinutes: null, postmortem: false },
};

export type MetricKey = 'ttd' | 'tta' | 'ttm' | 'ttr';
export const METRICS: { key: MetricKey; label: string; from: keyof Milestones; to: keyof Milestones; definition: string }[] = [
  { key: 'ttd', label: 'Time to detect', from: 'started_at', to: 'detected_at', definition: 'Impact start to the first alert or report' },
  { key: 'tta', label: 'Time to acknowledge', from: 'detected_at', to: 'acknowledged_at', definition: 'Detection to a named responder owning it' },
  { key: 'ttm', label: 'Time to mitigate', from: 'started_at', to: 'mitigated_at', definition: 'Impact start to customer impact stopping' },
  { key: 'ttr', label: 'Time to resolve', from: 'started_at', to: 'resolved_at', definition: 'Impact start to the incident being closed' },
];

const secondsBetween = (a: string | null, b: string | null) => (a && b ? (parseIso(b) - parseIso(a)) / 1000 : null);

export function durations(m: Milestones): Record<MetricKey, number | null> {
  return Object.fromEntries(METRICS.map((x) => [x.key, secondsBetween(m[x.from], m[x.to])])) as Record<MetricKey, number | null>;
}

const MILESTONE_ORDER: [keyof Milestones, string][] = [
  ['started_at', 'impact start'], ['detected_at', 'detection'], ['acknowledged_at', 'acknowledgement'],
  ['mitigated_at', 'mitigation'], ['resolved_at', 'resolution'],
];

/** Milestones that run backwards ("detection is before impact start"). */
export function milestoneProblems(m: Milestones): string[] {
  const out: string[] = [];
  for (let i = 1; i < MILESTONE_ORDER.length; i++) {
    const [key, name] = MILESTONE_ORDER[i];
    const t = m[key];
    if (!t) continue;
    for (let j = i - 1; j >= 0; j--) {
      const [pk, pname] = MILESTONE_ORDER[j];
      const p = m[pk];
      if (!p) continue;
      if (parseIso(t) < parseIso(p)) out.push(`${name[0].toUpperCase()}${name.slice(1)} is before ${pname}.`);
      break;
    }
  }
  return out;
}

export interface Summary { n: number; mean: number | null; median: number | null }

export function summarize(values: number[]): Summary {
  if (!values.length) return { n: 0, mean: null, median: null };
  const s = [...values].sort((a, b) => a - b);
  const mid = Math.floor(s.length / 2);
  const median = s.length % 2 ? s[mid] : (s[mid - 1] + s[mid]) / 2;
  return { n: s.length, mean: Math.round(s.reduce((a, b) => a + b, 0) / s.length), median: Math.round(median) };
}

/** MTTD, MTTA, MTTM, MTTR over a set of incidents; incidents missing a milestone are left out of that metric. */
export function portfolio(incidents: Milestones[]): Record<MetricKey, Summary> {
  const all = incidents.map(durations);
  return Object.fromEntries(METRICS.map((x) => [x.key, summarize(all.map((d) => d[x.key]).filter((v): v is number => v !== null))])) as Record<MetricKey, Summary>;
}

export interface Cadence {
  target_minutes: number | null;
  updates: number;
  first_update_seconds: number | null;
  gaps: { from: string; to: string; seconds: number }[];
}

/**
 * Customer update cadence against the severity policy. Measured from detection (or impact start)
 * through each customer-visible entry to resolution. An unresolved incident's open tail is not
 * judged, so the result never depends on the current time.
 */
export function cadence(snap: Snapshot): Cadence {
  const i = snap.incident;
  const target = SEVERITIES[i.severity].updateMinutes;
  const from = i.detected_at ?? i.started_at;
  const updates = snap.evidence.filter((e) => e.visibility === 'customer').map((e) => e.occurred_at)
    .filter((t) => parseIso(t) >= parseIso(from)).sort();
  const points = [from, ...updates];
  if (i.resolved_at && (!updates.length || parseIso(updates[updates.length - 1]) < parseIso(i.resolved_at))) points.push(i.resolved_at);
  const gaps: Cadence['gaps'] = [];
  if (target !== null) {
    for (let k = 1; k < points.length; k++) {
      const s = (parseIso(points[k]) - parseIso(points[k - 1])) / 1000;
      if (s > target * 60) gaps.push({ from: points[k - 1], to: points[k], seconds: s });
    }
  }
  return {
    target_minutes: target,
    updates: updates.length,
    first_update_seconds: updates.length ? (parseIso(updates[0]) - parseIso(from)) / 1000 : null,
    gaps,
  };
}

/** Phrases that assign blame or use hindsight, with what to write instead. */
export const BLAMELESS_RULES: [RegExp, string][] = [
  [/\b(human|operator|user) error\b/i, 'Describe the condition that made the action possible, not the person.'],
  [/\bcareless(ly|ness)?\b|\bnegligen(t|ce)\b|\bsloppy\b|\bincompetent\b/i, 'Describe what the person knew and saw at the time.'],
  [/\bshould have\b|\bshould've\b/i, 'Hindsight. Say what information was available then.'],
  [/\bfailed to\b|\bneglected to\b/i, 'Say what happened, and what would have made the right action easier.'],
  [/\b(forgot|forgetting) to\b/i, 'Ask why the step relied on memory; propose a check or automation.'],
  [/\b(fault|blame|blamed|culprit)\b/i, 'Name the system or decision, not who is at fault.'],
];

export interface BlamelessFinding { field: string; phrase: string; advice: string }

export function blamelessCheck(snap: Snapshot): BlamelessFinding[] {
  const fields: [string, string | null][] = [
    ['Summary', snap.incident.summary],
    ...snap.hypotheses.map((h): [string, string | null] => [`Hypothesis ${h.id} note`, h.note]),
    ...snap.factors.map((f): [string, string | null] => [`Contributing factor ${f.id}`, f.description]),
    ...snap.actions.map((a): [string, string | null] => [`Action item ${a.id}`, a.title]),
  ];
  const out: BlamelessFinding[] = [];
  for (const [field, text] of fields) {
    if (!text) continue;
    for (const [rx, advice] of BLAMELESS_RULES) {
      const m = rx.exec(text);
      if (m) out.push({ field, phrase: m[0], advice });
    }
  }
  return out;
}
