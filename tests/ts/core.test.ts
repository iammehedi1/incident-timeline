import { test } from 'node:test';
import assert from 'node:assert/strict';
import { formatDuration, formatTime, localToUtcIso, offsetMinutes, resolveWall, toIso, wallString, zoned } from '../../resources/ts/core/time.ts';
import { escapeMd, postmortem, statusPost } from '../../resources/ts/core/export.ts';
import { cadence, milestoneProblems, summarize, blamelessCheck, type Snapshot } from '../../resources/ts/core/incident.ts';
import { parseLogs, FORMATS, LIMITS } from '../../resources/ts/core/import.ts';

/** Small seeded PRNG so property tests are reproducible. */
function rng(seed: number) {
  return () => ((seed = (seed * 1664525 + 1013904223) >>> 0) / 2 ** 32);
}

const ZONES = ['UTC', 'America/Chicago', 'Europe/London', 'Asia/Kolkata', 'Australia/Lord_Howe', 'America/St_Johns', 'Asia/Kathmandu', 'Pacific/Chatham'];

test('property: every instant is a candidate of its own wall time, in every zone', () => {
  const r = rng(7);
  for (let k = 0; k < 4000; k++) {
    const tz = ZONES[k % ZONES.length];
    const ms = Date.UTC(2026, 0, 1) + Math.floor(r() * 365 * 86400) * 1000;
    const [d, t] = zoned(toIso(ms), tz).wall.split(' ');
    const [y, mo, dd] = d.split('-').map(Number);
    const [h, mi, s] = t.split(':').map(Number);
    const res = resolveWall({ y, mo, d: dd, h, mi, s }, tz);
    assert.ok(res.candidates.includes(ms), `${tz} ${toIso(ms)} -> ${res.kind} ${res.candidates.map(toIso)}`);
  }
});

test('DST edges: fall-back is ambiguous, spring-forward is a gap', () => {
  const amb = resolveWall({ y: 2026, mo: 11, d: 1, h: 1, mi: 30, s: 0 }, 'America/Chicago');
  assert.equal(amb.kind, 'ambiguous');
  assert.deepEqual(amb.candidates.map(toIso), ['2026-11-01T06:30:00Z', '2026-11-01T07:30:00Z']);
  const gap = resolveWall({ y: 2026, mo: 3, d: 8, h: 2, mi: 30, s: 0 }, 'America/Chicago');
  assert.equal(gap.kind, 'gap');
  assert.equal(toIso(gap.ms), '2026-03-08T08:30:00Z');
  // Lord Howe Island moves its clocks by 30 minutes.
  assert.equal(resolveWall({ y: 2026, mo: 4, d: 5, h: 1, mi: 45, s: 0 }, 'Australia/Lord_Howe').kind, 'ambiguous');
  assert.equal(localToUtcIso('2026-03-08T02:30', 'America/Chicago'), null);
  assert.equal(localToUtcIso('2026-02-30T08:00', 'UTC'), null);
  assert.equal(localToUtcIso('2026-11-12T08:02', 'America/Chicago'), '2026-11-12T14:02:00Z');
});

test('offsets and formatting', () => {
  assert.equal(offsetMinutes(Date.UTC(2026, 6, 1), 'America/Chicago'), -300);
  assert.equal(formatTime('2026-07-01T12:00:00Z', 'America/Chicago'), '2026-07-01 12:00:00 UTC (2026-07-01 07:00:00 America/Chicago, UTC-05:00)');
  assert.equal(formatTime('2026-11-12T23:45:00Z', 'Asia/Kolkata'), '2026-11-12 23:45:00 UTC (2026-11-13 05:15:00 Asia/Kolkata, UTC+05:30)');
  assert.equal(formatDuration(0), '0s');
  assert.equal(formatDuration(1260), '21m 00s');
  assert.equal(formatDuration(3 * 3600 + 5 * 60), '3h 05m');
  assert.equal(formatDuration(-90), '-1m 30s');
  assert.equal(formatDuration(90000), '1d 01h');
  assert.equal(wallString({ y: 99, mo: 1, d: 1, h: 0, mi: 0, s: 0 }), '0099-01-01 00:00:00');
});

test('escape keeps markup literal', () => {
  assert.equal(escapeMd('  a\n<b>*x*</b> [l](u) `c` | ~ & # !  '), String.raw`a \<b\>\*x\*\</b\> \[l\]\(u\) \`c\` \| \~ \& \# \!`);
});

const base = (): Snapshot => ({
  incident: {
    id: 1, title: 't', severity: 'sev1', status: 'resolved', affected_service: 's', summary: 'x', customer_impact: 'y', timezone: 'UTC',
    started_at: '2026-11-12T14:00:00Z', detected_at: '2026-11-12T14:10:00Z', acknowledged_at: null, mitigated_at: null, resolved_at: '2026-11-12T16:00:00Z',
  },
  evidence: [], hypotheses: [], factors: [], actions: [],
});

test('cadence: SEV1 needs an update every 30 minutes until resolved', () => {
  const s = base();
  s.evidence.push({ id: 1, occurred_at: '2026-11-12T14:20:00Z', last_occurred_at: null, count: 1, visibility: 'customer', source: 'Status', time_note: null, body: 'a' });
  s.evidence.push({ id: 2, occurred_at: '2026-11-12T15:30:00Z', last_occurred_at: null, count: 1, visibility: 'customer', source: 'Status', time_note: null, body: 'b' });
  s.evidence.push({ id: 3, occurred_at: '2026-11-12T15:00:00Z', last_occurred_at: null, count: 1, visibility: 'internal', source: 'Log', time_note: null, body: 'c' });
  const c = cadence(s);
  assert.equal(c.updates, 2);
  assert.equal(c.first_update_seconds, 600);
  assert.deepEqual(c.gaps.map((g) => [g.from, g.to, g.seconds]), [['2026-11-12T14:20:00Z', '2026-11-12T15:30:00Z', 4200]]);
  s.incident.severity = 'sev4';
  assert.deepEqual(cadence(s).gaps, []);
});

test('milestones that run backwards are reported', () => {
  const s = base().incident;
  s.acknowledged_at = '2026-11-12T14:05:00Z';
  assert.deepEqual(milestoneProblems(s), ['Acknowledgement is before detection.']);
});

test('summary statistics', () => {
  assert.deepEqual(summarize([]), { n: 0, mean: null, median: null });
  assert.deepEqual(summarize([60, 120, 10000]), { n: 3, mean: 3393, median: 120 });
  assert.deepEqual(summarize([60, 120]), { n: 2, mean: 90, median: 90 });
});

test('blameless check flags blame and hindsight', () => {
  const s = base();
  s.incident.summary = 'Human error: the engineer should have checked the slow log.';
  s.actions.push({ id: 4, title: 'Remind people not to forget to purge cache', kind: 'process', owner: 'x', due_on: '2026-12-01', done: false });
  assert.deepEqual(blamelessCheck(s).map((f) => [f.field, f.phrase]), [['Summary', 'Human error'], ['Summary', 'should have']]);
});

test('fuzz: the parser never throws and keeps its invariants', () => {
  const r = rng(42);
  const pieces = [
    '2026/11/12 08:02:00 [error] 1#1: *2 upstream timed out, client: 192.0.2.1', '[12-Nov-2026 08:04:30] WARNING: [pool www] busy',
    '[12-Nov-2026 08:06:10]  [pool www] pid 4', '[0x0000] curl_exec() /a.php:1', 'script_filename = /i.php', '#0 /x.php(1): f()',
    '203.0.113.1 - - [12/Nov/2026:08:01:58 -0600] "GET / HTTP/1.1" 502 1 "-" "-"', '[12-Nov-2026 14:07:45 UTC] PHP Fatal error: x',
    '[Thu Nov 12 14:02:01 2026] [error] [client 192.0.2.4] y', '2026-11-12T14:02:00Z ERROR z', '', '\r', '[', ']]]', '2026/13/40 99:99:99 [error] 1#1: q',
    '\u0000ÿ', 'ü € 中文', '[01-Nov-2026 01:30:00] WARNING: [pool www] dst', '[08-Mar-2026 02:30:00] WARNING: [pool www] gap',
  ];
  for (let k = 0; k < 300; k++) {
    const n = Math.floor(r() * 40);
    const lines = Array.from({ length: n }, () => {
      const p = pieces[Math.floor(r() * pieces.length)];
      const cut = r() < 0.2 ? p.slice(0, Math.floor(r() * p.length)) : p;
      return cut;
    });
    const res = parseLogs(lines.join('\n'), { assumeZone: ZONES[k % ZONES.length], collapseSeconds: k % 3 ? 300 : 0 });
    const s = res.stats;
    assert.equal(s.records, FORMATS.reduce((a, f) => a + s.formats[f], 0));
    assert.equal(s.lines, s.records + s.continuation + s.unparsed);
    assert.equal(s.entries + s.collapsed + s.skipped_success, s.records);
    assert.equal(res.entries.reduce((a, e) => a + e.count, 0), s.entries + s.collapsed);
    for (let i = 1; i < res.entries.length; i++) assert.ok(res.entries[i - 1].occurred_at <= res.entries[i].occurred_at);
    for (const e of res.entries) assert.match(e.occurred_at, /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);
  }
});

test('size limits: a large paste is parsed and capped', () => {
  const line = (i: number) => `2026/11/12 08:${String(Math.floor(i / 60) % 60).padStart(2, '0')}:${String(i % 60).padStart(2, '0')} [error] 1#1: *${i} message ${i % 7 === 0 ? 'A' : 'B'}${i}`;
  const text = Array.from({ length: 20000 }, (_, i) => line(i)).join('\n');
  const t0 = performance.now();
  const res = parseLogs(text, { assumeZone: 'UTC', collapseSeconds: 0 });
  const ms = performance.now() - t0;
  assert.equal(res.stats.records, 20000);
  assert.equal(res.entries.length, 500);
  assert.ok(res.warnings.some((w) => w.code === 'max_entries'));
  assert.ok(ms < 5000, `20k lines took ${ms} ms`);
});

test('unparsed line snippets are capped while the total is counted', () => {
  const res = parseLogs('x\n'.repeat(1500), { assumeZone: 'UTC', collapseSeconds: 0 });
  assert.equal(res.unparsed.length, LIMITS.maxUnparsed);
  assert.equal(res.stats.unparsed, 1500);
  assert.equal(res.stats.lines, 1500);
  assert.equal(res.warnings.find((w) => w.code === 'unparsed')?.message, '1500 lines matched no known format (first: line 1).');
});

test('redaction of long token-like lines stays linear', () => {
  const lines = Array.from({ length: 20 }, (_, i) => `2026/11/12 08:00:${String(i).padStart(2, '0')} [error] 1#1: *${i} ${'a'.repeat(16000)}`);
  const t0 = performance.now();
  const res = parseLogs(lines.join('\n'), { assumeZone: 'UTC', collapseSeconds: 0 });
  const ms = performance.now() - t0;
  assert.equal(res.stats.records, 20);
  assert.ok(ms < 1000, `long token lines took ${ms} ms`);
});

test('years below 100 are not shifted into the 1900s', () => {
  const res = parseLogs('0099/01/01 00:00:00 [error] 1#1: *1 x\n', { assumeZone: 'UTC', collapseSeconds: 0 });
  assert.equal(res.entries[0].occurred_at, '0099-01-01T00:00:00Z');
  assert.equal(zoned('0099-01-01T00:00:00Z', 'UTC').wall, '0099-01-01 00:00:00');
  const iso = parseLogs('0099-01-01T00:00:00Z ERROR x\n', { assumeZone: 'UTC', collapseSeconds: 0 });
  assert.equal(iso.entries[0].time_basis, 'offset');
  assert.equal(iso.entries[0].occurred_at, '0099-01-01T00:00:00Z');
  const access = parseLogs('203.0.113.9 - - [01/Jan/0099:00:00:00 +0000] "GET / HTTP/1.1" 500 12\n', { assumeZone: 'UTC', collapseSeconds: 0 });
  assert.equal(access.entries[0].occurred_at, '0099-01-01T00:00:00Z');
  const zero = parseLogs('0000/01/01 00:00:00 [error] 1#1: *1 x\n', { assumeZone: 'UTC' });
  assert.equal(zero.entries.length, 0);
  assert.equal(zero.unparsed.length, 1);
  assert.ok(zero.warnings.some((w) => w.code === 'invalid_date'));
});

test('status post keeps the local date when it differs from UTC', () => {
  const s = base();
  s.incident.timezone = 'Asia/Kolkata';
  s.incident.status = 'resolved';
  s.incident.mitigated_at = '2026-11-12T20:00:00Z';
  s.incident.resolved_at = '2026-11-12T21:00:00Z';
  assert.match(statusPost(s, 'resolved', '2026-11-12T21:00:00Z').body, /\(2026-11-13 01:30:00 Asia\/Kolkata\)/);
});

test('postmortem says impact start when detection is missing', () => {
  const s = base();
  s.incident.severity = 'sev1';
  s.incident.detected_at = null;
  s.evidence.push({ id: 1, occurred_at: '2026-11-12T14:20:00Z', last_occurred_at: null, count: 1, visibility: 'customer', source: 'Status page', time_note: null, body: 'a' });
  const md = postmortem(s);
  assert.ok(md.includes('First update 20m 00s after impact start.'));
  assert.ok(!md.includes('after detection'));
});

test('warnings are capped with a summary entry', () => {
  const lines = Array.from({ length: 2000 }, (_, i) => `2026/02/30 10:00:00 [error] 1#1: *${i} impossible date ${i}`);
  const res = parseLogs(lines.join('\n'), { assumeZone: 'UTC', collapseSeconds: 0 });
  assert.equal(res.warnings.length, LIMITS.maxWarnings);
  const last = res.warnings[LIMITS.maxWarnings - 1];
  assert.equal(last.code, 'warnings_truncated');
  assert.equal(last.line, 1000);
  assert.equal(last.message, 'Suppressed 1001 additional warnings (first: line 1000).');
  assert.equal(res.unparsed.length, LIMITS.maxUnparsed);
  assert.equal(res.stats.unparsed, 2000);
});
