# Incident Timeline

Paste raw web-server and PHP logs into an incident record, get a UTC timeline with every time-zone assumption listed, and export a status-page update and a blameless postmortem.

[![CI](https://github.com/iammehedi1/incident-timeline/actions/workflows/ci.yml/badge.svg)](https://github.com/iammehedi1/incident-timeline/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/iammehedi1/incident-timeline)](https://github.com/iammehedi1/incident-timeline/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

![The seeded checkout incident: metrics strip and line diagram with one line per log source](docs/screenshot.png)

Live demo (static, synthetic data, runs the same TypeScript core in your browser): https://iammehedi1.github.io/incident-timeline/

## Why

During a hosting incident the evidence arrives as nginx error lines in server time, access logs with offsets, php-fpm slow logs, a WordPress `debug.log` in UTC and a support ticket in someone's local time. Lining those up by hand is where timelines go wrong, especially around a DST change. This tool parses the lines, converts every time to UTC, says how each time was read, and keeps the record honest: hypotheses must link the evidence they rest on, metrics come from recorded milestones, and the postmortem language is checked for blame.

## Quick start

Needs PHP 8.4+ with pdo_sqlite, Composer and Node 22.18+ (TypeScript type stripping).

```sh
composer install && cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --seed
npm install && npm run build
php artisan serve --host=127.0.0.1 --port=10700
```

Import from the command line (exit 0 ok, 1 bad input, 2 warnings with `--fail-on-warning`):

```sh
php artisan incident:import 1 /var/log/nginx/error.log --zone=America/Chicago --dry-run
```

## Example output

From the seeded sample (`tests/fixtures/import/mixed-incident/input.log`):

```text
29 lines, 9 entries (5 repeats merged), 0 unparsed, 2 successful requests skipped.
 10 lines had no time zone and were read as America/Chicago (first: line 3).
```

Each entry keeps a note such as `pasted lines 9-13, zone assumed America/Chicago`, which the postmortem prints next to the entry. Full exports from CI: [postmortem.md](https://iammehedi1.github.io/incident-timeline/postmortem.md), [customer-update.md](https://iammehedi1.github.io/incident-timeline/customer-update.md), [incident.json](https://iammehedi1.github.io/incident-timeline/incident.json).

## How it works

```mermaid
flowchart LR
  P[Pasted log lines] --> I[Import parser<br>PHP LogImport + TS import.ts]
  I -->|UTC entries + warnings| DB[(SQLite)]
  M[Manual evidence, milestones,<br>hypotheses, factors, actions] --> DB
  DB --> S[Snapshot JSON]
  S --> X[Exports<br>PHP IncidentExport + TS export.ts]
  X --> C[Customer update .md]
  X --> PM[Postmortem .md]
  X --> SP[Status page post]
  S --> D[Static demo on Pages]
```

The parser, time rules and exports exist twice, in PHP for the app and TypeScript for the browser. Both run against the same fixture corpus and golden files, and CI fails if they differ by one byte.

## Features

| Area | What it does |
|---|---|
| Log import | nginx error, access (combined with offset), Apache 2.2/2.4 error, php-fpm, php-fpm slow log (multi-line), PHP / WordPress `debug.log`, ISO-timestamped app logs |
| Time zones | UTC normalisation; zone abbreviations like `CST` refused as ambiguous; DST fall-back times resolved by log order and flagged; DST-gap times moved forward and flagged |
| Noise control | Repeats within a window merge into one entry with a count and last time; 2xx/3xx skipped by default; IPs, emails and secret query values redacted |
| Severity | SEV1 to SEV4 with update cadence and postmortem requirement; cadence gaps reported |
| Metrics | TTD, TTA, TTM, TTR per incident; mean and median across incidents; milestone order checks |
| Hypotheses | Open, confirmed or rejected; confirming or rejecting requires linked evidence |
| Postmortem | Impact, key times, metrics, timeline, root cause, hypotheses, contributing factors, action items with owners and due dates, blameless-language check |
| Status updates | Investigating / identified / monitoring / resolved templates with the next update time from the severity policy |

## Tests

| Check | Command | Where |
|---|---|---|
| PHPUnit: unit, feature, export golden files | `php artisan test` | local + CI |
| Larastan level 8 | `vendor/bin/phpstan analyse` | local + CI |
| Pint | `vendor/bin/pint --test` | local + CI |
| TS: golden parity, 11 import fixtures, DST property test (4000 instants x 8 zones), fuzz | `npm test` | local + CI |
| Browser: 1440x900, 390x844, keyboard, import and export flows | `node scripts/browser-check.mjs app\|pages <url>` | local + CI |

CI runs on Ubuntu with PHP 8.4 and Node 24. Local runs used macOS, PHP 8.6 and Node 24.

## Compared with hosted tools

PagerDuty, incident.io, FireHydrant and Statuspage are better for teams: paging, roles, Slack integration, audit trails and hosted status pages. This tool does none of that. It is a single-operator workbench for the part those tools leave to you: turning pasted server logs into a correct UTC timeline and a reviewable postmortem, offline, with readable exports.

## Limits and safety

- No authentication or multi-user audit trail. Run it locally.
- Evidence cannot be edited or deleted after it is added.
- Paste limit 2 MB (bytes), 16 KB per line, 500 entries per import.
- Unparsed-line details are kept for the first 1000 lines; the unparsed count still covers all of them.
- At most 1000 warnings are listed; if more are produced, the last entry reports how many were suppressed.
- Redaction is pattern-based. Review the preview before sharing anything.
- The demo keeps changes in the browser tab only.
- GitHub-flavoured Markdown still autolinks bare `https://` URLs. Other link syntax is escaped.

## Related tools

- [edge-log-triage](https://github.com/iammehedi1/edge-log-triage): Turns nginx, Apache and Cloudflare logs into WordPress findings and rules; use it to triage access log evidence before building the timeline.
- [slowlog-lens](https://github.com/iammehedi1/slowlog-lens): WordPress-aware PHP-FPM slowlog analyzer; use it when FPM slowlog entries in the timeline need plugin attribution and flame graphs.
- [wp-incident-lab](https://github.com/iammehedi1/wp-incident-lab): Docker lab that reproduces WordPress incidents with collected evidence; use it to practice a timeline from the same logs or compare real evidence with a controlled run.
- [wp-hosting-doctor](https://github.com/iammehedi1/wp-hosting-doctor): Read-only WP-CLI checks for PHP, autoload, cron and Action Scheduler; use it to capture hosting state for the postmortem.

## License

MIT. Archivo and IBM Plex Mono are under the SIL Open Font License 1.1 (`resources/fonts/OFL.txt`; Archivo via `@fontsource-variable/archivo`).
