# Product

<!-- impeccable:product-schema 1 -->

Derived from the repository and the owner's written brief; sections are marked confirmed where the brief confirms them.

## Platform

web

## Users

Primary (inferred): a WordPress hosting or support engineer running an incident, or writing it up afterwards. During the incident they paste raw server log lines, record hypotheses and post customer status updates. After it, they produce a blameless postmortem.

Secondary (confirmed by brief): senior hosting engineers and engineering leaders evaluating the owner's portfolio. They judge depth they can verify in about a minute.

## Product Purpose

A single-operator incident record. Evidence is stored in UTC with the source zone kept; every hypothesis, metric and customer update traces back to evidence entries. Exports are deterministic Markdown (customer update, status page post, postmortem).

## Positioning

Log lines from nginx, Apache, PHP-FPM and WordPress debug.log become timeline evidence with correct UTC times and explicit warnings when a zone is assumed or ambiguous. The same TypeScript and PHP logic is checked byte for byte in CI and runs in the static demo.

## Operating Context

Used on a laptop during an outage, next to a terminal and a status page editor. Times arrive in mixed zones (server local, UTC, the customer's zone). Output is pasted into a status page, a ticket or a postmortem document.

## Capabilities and Constraints

- Laravel 13 + SQLite app (server-rendered forms work without JavaScript) and a static GitHub Pages demo with synthetic data.
- No authentication; local single-operator tool.
- Synthetic data only. No employer names.

## Evidence on Hand

Seeded synthetic incidents, CI-generated exports and parity results. No real customers, testimonials or usage numbers exist; none may be invented.

## Product Principles

1. Every time shows UTC and the zone it came from; nothing is silently guessed.
2. Claims link to evidence.
3. Same input, same bytes.
4. Blameless by default: systems and decisions, not people.

## Accessibility & Inclusion

WCAG 2.2 AA: 4.5:1 body contrast, visible focus, 44px targets, keyboard operable, reduced motion respected.
