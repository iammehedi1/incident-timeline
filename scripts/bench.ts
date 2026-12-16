// Times both parsers on the same synthetic nginx error log and writes bench.json for the Pages footer.
// Usage: node scripts/bench.ts site-data/bench.json
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { parseLogs, LIMITS } from '../resources/ts/core/import.ts';

const out = process.argv[2] ?? '.tmp/bench.json';
const lines: string[] = [];
for (let i = 0; i < 6000; i++) {
  const t = new Date(Date.UTC(2026, 10, 12, 14, 0, 0) + i * 1000).toISOString();
  const wall = `${t.slice(0, 10).replaceAll('-', '/')} ${t.slice(11, 19)}`;
  // Documentation-range clients (RFC 5737) so redaction runs on every line.
  lines.push(`${wall} [error] 2211#2211: *${8800 + i} upstream timed out (110: Connection timed out) while reading response header from upstream, client: 198.51.100.${i % 250}, server: shop.example.com, request: "GET /p/${i % 40} HTTP/2.0", upstream: "fastcgi://unix:/run/php/php8.3-fpm.sock:"`);
}
const text = lines.join('\n');
if (text.length > LIMITS.maxInputBytes) throw new Error('bench input exceeds the 2 MB paste limit');
mkdirSync('.tmp', { recursive: true });
writeFileSync('.tmp/bench.log', text);

const median = (xs: number[]) => xs.sort((a, b) => a - b)[Math.floor(xs.length / 2)];
const runs: number[] = [];
let entries = 0;
for (let r = 0; r < 7; r++) {
  const t0 = performance.now();
  entries = parseLogs(text, { assumeZone: 'UTC' }).stats.records;
  runs.push(performance.now() - t0);
}
if (entries !== lines.length) throw new Error(`expected ${lines.length} records, got ${entries}`);
const php = Number(execFileSync('php', ['scripts/bench.php', '.tmp/bench.log'], { encoding: 'utf8' }).trim());
const result = {
  node: { lines: lines.length, ms: Math.round(median(runs)) },
  php: { lines: lines.length, ms: php },
  run: process.env.GITHUB_RUN_ID ? `${process.env.GITHUB_SERVER_URL}/${process.env.GITHUB_REPOSITORY}/actions/runs/${process.env.GITHUB_RUN_ID}` : null,
};
writeFileSync(out, JSON.stringify(result, null, 2) + '\n');
console.log(JSON.stringify(result));
