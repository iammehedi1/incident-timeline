// Usage: node scripts/fixtures.ts [--update]
// Runs the TypeScript parser over tests/fixtures/import/*; --update rewrites expected.json.
// PHPUnit (tests/Unit/LogImportFixturesTest.php) asserts the PHP parser gives the same output.
import { readdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { parseLogs } from '../resources/ts/core/import.ts';

const root = 'tests/fixtures/import';
const update = process.argv.includes('--update');
let failed = 0;
for (const name of readdirSync(root).sort()) {
  const dir = `${root}/${name}`;
  const result = parseLogs(readFileSync(`${dir}/input.log`, 'utf8'), JSON.parse(readFileSync(`${dir}/options.json`, 'utf8')));
  const json = JSON.stringify(result, null, 2) + '\n';
  if (update) { writeFileSync(`${dir}/expected.json`, json); console.log(`wrote ${dir}/expected.json`); continue; }
  const ok = existsSync(`${dir}/expected.json`) && readFileSync(`${dir}/expected.json`, 'utf8') === json;
  console.log(`${ok ? 'ok  ' : 'FAIL'} import/${name}`);
  if (!ok) failed++;
}
process.exit(failed ? 1 : 0);
