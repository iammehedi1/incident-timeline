// The TypeScript core must produce the same bytes as the Laravel app for the seeded incident.
// tests/golden/* is written by `php artisan incident:snapshot` (see GoldenExportTest.php).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { customerUpdate, postmortem, statusPost } from '../../resources/ts/core/export.ts';
import { portfolio, type Snapshot, type Status } from '../../resources/ts/core/incident.ts';
import { parseLogs } from '../../resources/ts/core/import.ts';

const golden = (f: string) => readFileSync(`tests/golden/${f}`, 'utf8');
const snap: Snapshot = JSON.parse(golden('incident.json'));

test('customer update matches the Laravel export byte for byte', () => {
  assert.equal(customerUpdate(snap), golden('customer-update.md'));
});

test('postmortem matches the Laravel export byte for byte', () => {
  assert.equal(postmortem(snap), golden('postmortem.md'));
});

test('status page posts match the Laravel templates', () => {
  const posts = JSON.parse(golden('status-posts.json'));
  for (const status of Object.keys(posts) as Status[]) {
    assert.deepEqual(statusPost(snap, status, '2026-11-12T14:07:00Z'), posts[status], status);
  }
});

test('MTTD/MTTA/MTTM/MTTR match the Laravel portfolio numbers', () => {
  const h = JSON.parse(golden('history.json'));
  assert.deepEqual(portfolio(h.incidents), h.portfolio);
});

test('exports do not depend on input order', () => {
  const shuffled: Snapshot = { ...snap, evidence: [...snap.evidence].reverse(), hypotheses: [...snap.hypotheses].reverse() };
  assert.equal(postmortem(shuffled), golden('postmortem.md'));
});

for (const name of readdirSync('tests/fixtures/import').sort()) {
  test(`import fixture ${name}`, () => {
    const dir = `tests/fixtures/import/${name}`;
    const got = parseLogs(readFileSync(`${dir}/input.log`, 'utf8'), JSON.parse(readFileSync(`${dir}/options.json`, 'utf8')));
    assert.deepEqual(got, JSON.parse(readFileSync(`${dir}/expected.json`, 'utf8')));
  });
}
