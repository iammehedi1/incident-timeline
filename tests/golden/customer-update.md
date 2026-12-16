# Customer update: Checkout returns 502 errors: PHP-FPM pool exhausted

Status: Resolved
Affected: Checkout on shop.example.com
Started: 2026-11-12 14:00:00 UTC (2026-11-12 08:00:00 America/Chicago, UTC-06:00)
Resolved: 2026-11-12 14:50:00 UTC (2026-11-12 08:50:00 America/Chicago, UTC-06:00)

## Impact

Some customers could not load checkout or complete payment between 14:00 and 14:21 UTC. Browsing and cart pages stayed available. No orders were charged twice.

## Timeline

- 2026-11-12 14:07:00 UTC (2026-11-12 08:07:00 America/Chicago, UTC-06:00): Investigating: We are investigating problems with checkout on shop.example.com. Some customers cannot load checkout or complete payment.
- 2026-11-12 14:12:00 UTC (2026-11-12 08:12:00 America/Chicago, UTC-06:00): Identified: Slow responses from a payment provider are tying up our application. A fix is in progress.
- 2026-11-12 14:22:00 UTC (2026-11-12 08:22:00 America/Chicago, UTC-06:00): Monitoring: A fix has been applied for checkout. We are watching it closely to make sure it holds.
- 2026-11-12 14:50:00 UTC (2026-11-12 08:50:00 America/Chicago, UTC-06:00): Resolved: Checkout has worked normally since 14:21 UTC. We will publish a summary of what happened and what we are changing.
