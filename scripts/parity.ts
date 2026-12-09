// Usage: node scripts/parity.ts <snapshot-dir>
// Fails if the TypeScript exports differ by even one byte from the Laravel exports.
import { readFileSync } from 'node:fs';
import { customerUpdate, postmortem, escapeMd, formatTime, type Snapshot } from '../resources/ts/export.ts';

const dir = process.argv[2] ?? '.tmp/snap';
const snap: Snapshot = JSON.parse(readFileSync(`${dir}/incident.json`, 'utf8'));
let failed = 0;
const check = (name: string, actual: string, expected: string) => {
  if (actual === expected) return console.log(`ok   ${name}`);
  failed++;
  console.log(`FAIL ${name}\n--- php\n${expected}\n--- ts\n${actual}`);
};
check('customer-update.md', customerUpdate(snap), readFileSync(`${dir}/customer-update.md`, 'utf8'));
check('postmortem.md', postmortem(snap), readFileSync(`${dir}/postmortem.md`, 'utf8'));
check('escape', escapeMd('  a\n<b>*x*</b> [l](u) `c` | ~ & # !  '), String.raw`a \<b\>\*x\*\</b\> \[l\]\(u\) \`c\` \| \~ \& \# \!`);
check('dst offset', formatTime('2026-07-01T12:00:00Z', 'America/Chicago'), '2026-07-01 12:00:00 UTC (2026-07-01 07:00:00 America/Chicago, UTC-05:00)');
check('half-hour zone', formatTime('2026-11-12T23:45:00Z', 'Asia/Kolkata'), '2026-11-12 23:45:00 UTC (2026-11-13 05:15:00 Asia/Kolkata, UTC+05:30)');
check('utc zone', formatTime('2026-11-12T14:02:00Z', 'UTC'), '2026-11-12 14:02:00 UTC (2026-11-12 14:02:00 UTC, UTC+00:00)');
process.exit(failed ? 1 : 0);
