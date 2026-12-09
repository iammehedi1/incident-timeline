// Mirror of app/Support/IncidentExport.php. scripts/parity.ts checks byte equality in CI.

export type Visibility = 'internal' | 'customer';
export type Disposition = 'open' | 'confirmed' | 'rejected';

export interface Evidence {
  id: number;
  occurred_at: string; // ISO UTC, "2026-11-12T14:02:00Z"
  visibility: Visibility;
  source: string;
  body: string;
}

export interface Hypothesis {
  id: number;
  statement: string;
  disposition: Disposition;
  note: string | null;
  recorded_at: string;
}

export interface Snapshot {
  incident: {
    id: number;
    title: string;
    severity: string;
    status: 'investigating' | 'identified' | 'monitoring' | 'resolved';
    summary: string;
    customer_impact: string;
    timezone: string;
    started_at: string;
    resolved_at: string | null;
  };
  evidence: Evidence[];
  hypotheses: Hypothesis[];
}

export const STATUS_LABELS = { investigating: 'Investigating', identified: 'Identified', monitoring: 'Monitoring', resolved: 'Resolved' };
export const DISPOSITION_LABELS = { open: 'Open', confirmed: 'Confirmed', rejected: 'Rejected' };

export function escapeMd(text: string | null): string {
  return (text ?? '').replace(/[\t\n\x0B\f\r ]+/g, ' ').replace(/^ | $/g, '').replace(/[\\`*_[\]()<>#!|~&]/g, '\\$&');
}

const pad = (n: number) => String(n).padStart(2, '0');

/** Wall-clock parts of an instant in an IANA zone, plus its UTC offset in minutes. */
export function zoned(iso: string, tz: string) {
  const d = new Date(iso);
  const p: Record<string, number> = {};
  for (const part of new Intl.DateTimeFormat('en-US', {
    timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit',
  }).formatToParts(d)) {
    if (part.type !== 'literal') p[part.type] = Number(part.value);
  }
  const wall = `${p.year}-${pad(p.month)}-${pad(p.day)} ${pad(p.hour)}:${pad(p.minute)}:${pad(p.second)}`;
  const offset = Math.round((Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - d.getTime()) / 60000);
  const abs = Math.abs(offset);
  return { wall, offset: `${offset < 0 ? '-' : '+'}${pad(Math.floor(abs / 60))}:${pad(abs % 60)}` };
}

/** "2026-11-12 14:02:00 UTC (2026-11-12 08:02:00 America/Chicago, UTC-06:00)" */
export function formatTime(iso: string, tz: string): string {
  const local = zoned(iso, tz);
  return `${zoned(iso, 'UTC').wall} UTC (${local.wall} ${tz}, UTC${local.offset})`;
}

const byTimeThenId = <T extends { id: number }>(key: (x: T) => string) => (a: T, b: T) =>
  key(a) < key(b) ? -1 : key(a) > key(b) ? 1 : a.id - b.id;

export const sortedEvidence = (snap: Snapshot) => [...snap.evidence].sort(byTimeThenId<Evidence>((e) => e.occurred_at));

export function customerUpdate(snap: Snapshot, includeInternalIds: number[] = []): string {
  const i = snap.incident;
  const tz = i.timezone;
  const out = [
    `# Customer update: ${escapeMd(i.title)}`,
    '',
    `Status: ${STATUS_LABELS[i.status]}`,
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

export function postmortem(snap: Snapshot): string {
  const i = snap.incident;
  const tz = i.timezone;
  const out = [
    `# Postmortem: ${escapeMd(i.title)}`,
    '',
    `Severity: ${i.severity.toUpperCase()}`,
    `Status: ${STATUS_LABELS[i.status]}`,
    `Started: ${formatTime(i.started_at, tz)}`,
    `Resolved: ${i.resolved_at ? formatTime(i.resolved_at, tz) : 'Not resolved'}`,
    `Display zone: ${tz}`,
    '',
    '## Summary',
    '',
    escapeMd(i.summary),
    '',
    '## Customer impact',
    '',
    escapeMd(i.customer_impact),
    '',
    '## Timeline',
    '',
  ];
  const ev = sortedEvidence(snap).map(
    (e) => `- ${formatTime(e.occurred_at, tz)} \\[${e.visibility}\\] ${escapeMd(e.source)}: ${escapeMd(e.body)}`,
  );
  out.push(...(ev.length ? ev : ['No evidence recorded.']));
  out.push('', '## Hypotheses', '');
  const hy = [...snap.hypotheses].sort(byTimeThenId<Hypothesis>((h) => h.recorded_at)).map((h) => {
    let line = `- ${DISPOSITION_LABELS[h.disposition]}: ${escapeMd(h.statement)} Recorded ${formatTime(h.recorded_at, tz)}.`;
    if (h.note !== null && h.note.trim() !== '') line += ` Note: ${escapeMd(h.note)}`;
    return line;
  });
  out.push(...(hy.length ? hy : ['No hypotheses recorded.']));
  return out.join('\n') + '\n';
}

/** "2026-11-12T08:02[:00]" read as wall time in tz, returned as ISO UTC. Mirrors CarbonImmutable::parse($v, $tz)->utc(). */
export function localToUtcIso(wall: string, tz: string): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(wall);
  if (!m) return null;
  const [y, mo, d, h, mi, s] = m.slice(1).map((v) => Number(v ?? 0));
  const asUtc = Date.UTC(y, mo - 1, d, h, mi, s);
  if (new Date(asUtc).getUTCDate() !== d || h > 23 || mi > 59 || s > 59) return null;
  const offsetAt = (t: number) => {
    const z = zoned(new Date(t).toISOString(), tz).offset;
    return (z[0] === '-' ? -1 : 1) * (Number(z.slice(1, 3)) * 60 + Number(z.slice(4))) * 60000;
  };
  const t = asUtc - offsetAt(asUtc - offsetAt(asUtc));
  return new Date(t).toISOString().replace('.000Z', 'Z');
}
