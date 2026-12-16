# Release notes

## v0.2.1 (2026-12-17)

Audit and hardening fixes:

- Cap stored unparsed-line snippets at 1000 in both parsers while `stats.unparsed` still counts every line.
- Cap the warnings list at 1000 entries in both parsers; suppressed warnings are summarised in the last entry.
- Replace invalid UTF-8 while parsing logs, and use `JSON_INVALID_UTF8_SUBSTITUTE` for JSON exports and the embedded snapshot, so malformed input cannot break downloads or the incident page.
- Make email redaction linear on long token-like lines.
- Read four-digit years 0001-0099 as written in both parsers, including lines with explicit UTC offsets, and reject year 0000 as in PHP.
- Pad years below 100 in wall-time warning text (cosmetic parity with ISO timestamps).
- Enforce the 2 MB paste limit by byte length on the server as well as the CLI and static demo.
- Return exit code 1 from `incident:snapshot` and `incident:import` for an unknown or non-numeric incident id instead of throwing; the id is printed without JSON quoting or invalid UTF-8 blanks.
- Fix the singular wording of the assumed-zone warning.
- Include the local date in status-page times when it differs from the UTC date, and say "impact start" when detection is missing in the postmortem, the incident page and the demo status panel.
- Ignore local design-tool output in `.impeccable/`, and remove session meta-commentary from `PRODUCT.md`.

### Checks run locally (macOS, PHP 8.6.0, Node 24.24)

| Check | Command | Result |
|---|---|---|
| PHPUnit, 47 tests (unit, feature, golden exports) | `php artisan test` | passed |
| Larastan level 8 | `vendor/bin/phpstan analyse --memory-limit=1G` | 0 errors |
| Pint | `vendor/bin/pint --test` | passed |
| TypeScript tests, 32 (golden parity, 11 fixtures, DST property, fuzz) | `npm test` | passed |
| Typecheck | `npm run typecheck` | passed |
| Frontend build | `npm run build` | passed |
| Parser benchmark | `npm run bench` | passed |
| Static walkthrough build | `npm run build:pages` | passed |
| Golden files match a fresh export | `php artisan incident:snapshot site-data` + `diff` | identical |
| Browser check, app | `node scripts/browser-check.mjs app http://127.0.0.1:10700` | all passed |
| Browser check, demo | `node scripts/browser-check.mjs pages http://127.0.0.1:10703/` | all passed |

CI has not been run for these uncommitted changes.

## v0.2.0 (2026-12-16)

Paste-to-evidence import, DST-aware UTC handling, severity policy, response metrics, hypothesis evidence links, status-page templates and a blameless postmortem, with the same TypeScript core running in the Pages demo.

- Tested commit: `d7c2b4e` (code); the release tag adds only a browser-check wait for the network-loaded sample and these notes
- CI run: https://github.com/iammehedi1/incident-timeline/actions/runs/49845185293 (success)
- Pages run: https://github.com/iammehedi1/incident-timeline/actions/runs/49845185176 (success, deployed)
- Pages URL: https://iammehedi1.github.io/incident-timeline/

### Checks run locally (macOS, PHP 8.6.0, Node 24.24)

| Check | Command | Result |
|---|---|---|
| PHPUnit, 38 tests (unit, feature, golden exports) | `php artisan test` | passed |
| Larastan level 8 | `vendor/bin/phpstan analyse --memory-limit=1G` | 0 errors |
| Pint | `vendor/bin/pint --test` | passed |
| TypeScript tests, 25 (golden parity, 10 fixtures, DST property, fuzz) | `npm test` | passed |
| Typecheck | `npx tsc --noEmit` | passed |
| Golden files match a fresh export | `php artisan incident:snapshot site-data` + `diff` | identical |
| Browser check, app, 1440x900 + 390x844 + keyboard | `node scripts/browser-check.mjs app http://127.0.0.1:10700` | all passed |
| Browser check, demo (vite preview) | `node scripts/browser-check.mjs pages http://127.0.0.1:10703/` | all passed |

### Checks run in CI (ubuntu-latest, PHP 8.4, Node 24)

Pint, Larastan, `php artisan test`, typecheck, `npm test`, `npm run build`, seed + snapshot + golden diff, parser benchmark, `npm run build:pages`, both browser checks in Playwright Chromium.

### Published URL verification

- `curl` on `/`, `incident.json`, `postmortem.md`, `sample.log`, `history.json`: all 200.
- `node scripts/browser-check.mjs pages https://iammehedi1.github.io/incident-timeline/`: all passed (desktop, mobile, keyboard, import, hypotheses, status, exports).
- `impeccable detect --json` on the live URL: no findings.

## v0.1.0 (2026-12-09)

First public release: Laravel 13 + TypeScript (Vite 8) + SQLite incident timeline, seeded PHP-FPM incident, Markdown exports, static walkthrough on GitHub Pages.

- Tested commit: `c54b71858cc2b125b8c5a12e55c8cf358ef2cada`
- Repo: https://github.com/iammehedi1/incident-timeline
- CI run: https://github.com/iammehedi1/incident-timeline/actions/runs/48341838371 (success)
- Pages run: https://github.com/iammehedi1/incident-timeline/actions/runs/48341838465 (success, deployed)
- Pages URL: https://iammehedi1.github.io/incident-timeline/

### Checks run locally (macOS, PHP 8.6.0, Node 23.11)

| Check | Command | Result |
|---|---|---|
| Feature tests (8 tests, 68 assertions) | `php artisan test` | passed |
| Typecheck | `npx tsc --noEmit` | passed |
| Laravel asset build | `npm run build` | passed |
| Seed + export + TS/PHP parity | `php artisan migrate:fresh --seed && php artisan incident:snapshot site-data && npm run parity` | 6/6 ok |
| Walkthrough build | `npm run build:pages` | passed |
| Browser check, app, 1440x900 + 390x844 + keyboard | `node scripts/browser-check.mjs app http://127.0.0.1:10700` | all passed |
| Browser check, walkthrough (vite preview) | `node scripts/browser-check.mjs pages http://127.0.0.1:10703/` | all passed |

### Checks run in CI (ubuntu-latest, PHP 8.4, Node 24)

Same list as above, from `.github/workflows/ci.yml`: composer install, migrations on a SQLite file, `php artisan test`, typecheck, `npm run build`, seed + snapshot + parity, `npm run build:pages`, both browser checks with Playwright Chromium. Screenshots and the example exports are uploaded as run artifacts.

### Published URL verification

Run from this Mac against https://iammehedi1.github.io/incident-timeline/ after the Pages deploy:

- `curl -sSfI` returned 200 for the page, `customer-update.md`, `postmortem.md`, `incident.json`, the JS and CSS bundles and the fonts.
- The live `postmortem.md` is byte-identical to the export the Laravel app writes locally (`diff` clean).
- `node scripts/browser-check.mjs pages https://iammehedi1.github.io/incident-timeline/` passed every check at 1440x900 and 390x844: no horizontal scroll, 44px targets, skip link first, focus ring on 25 tab stops, 10 seeded entries, empty body rejected, same-second ordering, customer filter, all three downloads, internal entry only in the customer update when ticked, arrow-key preview tabs, no console errors.
- Keyboard-only pass at 390x844: added evidence, ticked an internal entry, downloaded the customer update, all with Tab, Space and Enter.

### Publication

- `gh api user` confirmed `iammehedi1` before every push.
- Repo created public as `iammehedi1/incident-timeline` (after about 15 minutes of GitHub's "created too many repositories" rate limit, retried in a loop as the lead asked).
- Pages enabled with `build_type=workflow`. Deployed from the Pages workflow.
- Scrub: the shared `git grep` pattern hits only loopback addresses (127.0.0.1 ports 10700-10703), empty skeleton env placeholders in `.env.example`, Laravel skeleton config keys (`password`, `token`, `secret` names in `config/*` and the User model), `id-token: write` in the Pages workflow, and the word "secret" as test data. No real secrets, hosts, IPs or emails.

### Blockers

None open.

- Fixed during release: first CI run failed because `phpunit.xml` still listed the removed `tests/Unit` suite. The second failed because the views needed a Vite manifest in tests. Tests now call `withoutVite()`.
- Not verified: the Laravel app itself is not deployed anywhere public by design. It runs locally and in CI only.
- Laravel's skeleton `AGENTS.md`/`CLAUDE.md` (a prompt to install Laravel Boost) were removed. Boost was not installed.
