# Postmortem: Checkout returns 502 errors: PHP-FPM pool exhausted

This review is blameless. It describes systems, signals and decisions, not individual fault.

| Field | Value |
|---|---|
| Severity | SEV2: A core flow is broken for many customers \(checkout, login, wp-admin\) |
| Status | Resolved |
| Affected | Checkout on shop.example.com |
| Customer impact | 21m 00s |
| Display zone | America/Chicago |

## Summary

Slow responses from the payment provider held every PHP-FPM worker on the shop web tier. Once pm.max\_children was reached, nginx timed out waiting for FastCGI and returned 502 and 504 to checkout requests for 21 minutes.

## Customer impact

Some customers could not load checkout or complete payment between 14:00 and 14:21 UTC. Browsing and cart pages stayed available. No orders were charged twice.

## Key times

| Milestone | UTC | America/Chicago |
|---|---|---|
| Impact started | 2026-11-12 14:00:00 | 2026-11-12 08:00:00 (UTC-06:00) |
| Detected | 2026-11-12 14:03:00 | 2026-11-12 08:03:00 (UTC-06:00) |
| Acknowledged | 2026-11-12 14:05:00 | 2026-11-12 08:05:00 (UTC-06:00) |
| Mitigated | 2026-11-12 14:21:00 | 2026-11-12 08:21:00 (UTC-06:00) |
| Resolved | 2026-11-12 14:50:00 | 2026-11-12 08:50:00 (UTC-06:00) |

## Response metrics

| Metric | Value | Measured as |
|---|---|---|
| Time to detect | 3m 00s | Impact start to the first alert or report |
| Time to acknowledge | 2m 00s | Detection to a named responder owning it |
| Time to mitigate | 21m 00s | Impact start to customer impact stopping |
| Time to resolve | 50m 00s | Impact start to the incident being closed |

## Customer communication

- Policy for SEV2: a customer update at least every 60 minutes until resolved.
- Customer-visible updates: 4. First update 4m 00s after detection.
- Gaps longer than policy: none.

## Timeline

- 2026-11-12 14:00:00 UTC (2026-11-12 08:00:00 America/Chicago, UTC-06:00) \[internal\] #1 Metrics: Payment provider p95 latency rose from 0.3 s to 9.8 s.
- 2026-11-12 14:01:58 UTC (2026-11-12 08:01:58 America/Chicago, UTC-06:00) \[internal\] #14 access log: POST /?wc-ajax=checkout 504 in 60.001 s Time read from pasted line 2, offset UTC-06:00 from log.
- 2026-11-12 14:02:00 UTC (2026-11-12 08:02:00 America/Chicago, UTC-06:00) \[internal\] #15 nginx error log: upstream timed out \(110: Connection timed out\) while reading response header from upstream, client: \[ip-1\], server: shop.example.com, request: "POST /?wc-ajax=checkout HTTP/2.0", upstream: "fastcgi://unix:/run/php/php8.3-fpm.sock:", host: "shop.example.com" (x3, last at 2026-11-12 14:02:40 UTC) Time read from pasted line 3, zone assumed America/Chicago.
- 2026-11-12 14:02:04 UTC (2026-11-12 08:02:04 America/Chicago, UTC-06:00) \[internal\] #16 access log: GET /checkout/ 502 in 10.002 s (x2, last at 2026-11-12 14:02:40 UTC) Time read from pasted line 4, offset UTC-06:00 from log.
- 2026-11-12 14:03:00 UTC (2026-11-12 08:03:00 America/Chicago, UTC-06:00) \[internal\] #2 Uptime monitor: Checkout probe failed 3 of 3 checks from 2 regions \(HTTP 502 after 10 s\). Page sent to on-call.
- 2026-11-12 14:04:30 UTC (2026-11-12 08:04:30 America/Chicago, UTC-06:00) \[internal\] #17 php-fpm log: WARNING: \[pool www\] server reached pm.max\_children setting \(20\), consider raising it Time read from pasted line 8, zone assumed America/Chicago.
- 2026-11-12 14:05:00 UTC (2026-11-12 08:05:00 America/Chicago, UTC-06:00) \[internal\] #3 On-call: Page acknowledged. Incident opened as SEV2: checkout is the affected flow.
- 2026-11-12 14:06:10 UTC (2026-11-12 08:06:10 America/Chicago, UTC-06:00) \[internal\] #18 php-fpm slow log: Slow request in pool www: top frame curl\_exec\(\) /var/www/html/wp-content/plugins/shop-payments/src/Gateway.php:88; script /var/www/html/index.php; 3 frames (x3, last at 2026-11-12 14:06:12 UTC) Time read from pasted lines 9-13, zone assumed America/Chicago.
- 2026-11-12 14:07:00 UTC (2026-11-12 08:07:00 America/Chicago, UTC-06:00) \[customer\] #4 Status page: Investigating: We are investigating problems with checkout on shop.example.com. Some customers cannot load checkout or complete payment.
- 2026-11-12 14:07:45 UTC (2026-11-12 08:07:45 America/Chicago, UTC-06:00) \[internal\] #5 Support ticket: Customer wrote: "\<b\>Pay now\</b\> spins forever" and pasted \[a link\]\(https://example.invalid/cart\). \*Urgent\*
- 2026-11-12 14:07:46 UTC (2026-11-12 08:07:46 America/Chicago, UTC-06:00) \[internal\] #19 PHP error log: PHP Fatal error: Uncaught GuzzleHttp\\Exception\\ConnectException: cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received in /var/www/html/wp-content/plugins/shop-payments/vendor/guzzlehttp/guzzle/src/Handler/CurlFactory.php:275; stack \#0 /var/www/html/wp-content/plugins/shop-payments/src/Gateway.php\(88\): GuzzleHttp\\Client-\>request\(\) \(+4 lines\) Time read from pasted lines 21-25, zone UTC from log.
- 2026-11-12 14:08:30 UTC (2026-11-12 08:08:30 America/Chicago, UTC-06:00) \[internal\] #6 MySQL processlist: 3 queries running, none waiting on locks; longest 0.4 s.
- 2026-11-12 14:09:00 UTC (2026-11-12 08:09:00 America/Chicago, UTC-06:00) \[internal\] #7 Metrics: Active FPM workers 20/20 for 7 minutes; listen queue 112.
- 2026-11-12 14:10:30 UTC (2026-11-12 08:10:30 America/Chicago, UTC-06:00) \[internal\] #8 Deploy log: Last deploy finished 2026-11-11 16:40 UTC. Nothing ran today.
- 2026-11-12 14:12:00 UTC (2026-11-12 08:12:00 America/Chicago, UTC-06:00) \[customer\] #9 Status page: Identified: Slow responses from a payment provider are tying up our application. A fix is in progress.
- 2026-11-12 14:14:02 UTC (2026-11-12 08:14:02 America/Chicago, UTC-06:00) \[internal\] #20 nginx error log: connect\(\) to unix:/run/php/php8.3-fpm.sock failed \(11: Resource temporarily unavailable\) while connecting to upstream, client: \[ip-3\], server: shop.example.com, request: "GET / HTTP/2.0", upstream: "fastcgi://unix:/run/php/php8.3-fpm.sock:", host: "shop.example.com" Time read from pasted line 26, zone assumed America/Chicago.
- 2026-11-12 14:15:00 UTC (2026-11-12 08:15:00 America/Chicago, UTC-06:00) \[internal\] #10 Change log: Set payment HTTP timeout to 3 s and raised pm.max\_children from 20 to 40 after a memory check \(about 60 MB per worker on a 4 GB host\).
- 2026-11-12 14:15:05 UTC (2026-11-12 08:15:05 America/Chicago, UTC-06:00) \[internal\] #21 php-fpm log: NOTICE: Reloading in progress ... Time read from pasted line 27, zone assumed America/Chicago.
- 2026-11-12 14:15:05 UTC (2026-11-12 08:15:05 America/Chicago, UTC-06:00) \[internal\] #22 php-fpm log: NOTICE: using inherited socket fd=9, "/run/php/php8.3-fpm.sock" Time read from pasted line 28, zone assumed America/Chicago.
- 2026-11-12 14:21:00 UTC (2026-11-12 08:21:00 America/Chicago, UTC-06:00) \[internal\] #11 Metrics: 502 rate back to 0. Active FPM workers 11/40.
- 2026-11-12 14:22:00 UTC (2026-11-12 08:22:00 America/Chicago, UTC-06:00) \[customer\] #12 Status page: Monitoring: A fix has been applied for checkout. We are watching it closely to make sure it holds.
- 2026-11-12 14:50:00 UTC (2026-11-12 08:50:00 America/Chicago, UTC-06:00) \[customer\] #13 Status page: Resolved: Checkout has worked normally since 14:21 UTC. We will publish a summary of what happened and what we are changing.

## Root cause

- Payment provider latency holds FPM workers until pm.max\_children is reached. Evidence: #1, #11, #18, #19.

## Hypotheses considered

- Rejected: Database lock contention is slowing checkout queries. Recorded 2026-11-12 14:06:00 UTC (2026-11-12 08:06:00 America/Chicago, UTC-06:00). Decided 2026-11-12 14:09:00 UTC (2026-11-12 08:09:00 America/Chicago, UTC-06:00). Evidence: #6. Note: Processlist shows no lock waits. The slow log points at outbound HTTP instead.
- Confirmed: Payment provider latency holds FPM workers until pm.max\_children is reached. Recorded 2026-11-12 14:08:00 UTC (2026-11-12 08:08:00 America/Chicago, UTC-06:00). Decided 2026-11-12 14:21:00 UTC (2026-11-12 08:21:00 America/Chicago, UTC-06:00). Evidence: #1, #11, #18, #19. Note: Slow log stacks end in curl\_exec to the provider; the PHP fatal is a cURL timeout; recovery followed the 3 s timeout.
- Rejected: An OPcache reset during a deploy caused a cold-start spike. Recorded 2026-11-12 14:10:00 UTC (2026-11-12 08:10:00 America/Chicago, UTC-06:00). Decided 2026-11-12 14:11:00 UTC (2026-11-12 08:11:00 America/Chicago, UTC-06:00). Evidence: #8. Note: No deploy ran today.

## Contributing factors

| Category | Factor |
|---|---|
| Trigger | Payment provider API latency rose from 0.3 s to 9.8 s at p95 at 14:00 UTC. |
| Latent condition | The payment client used a 30 s HTTP timeout, so each slow call held a PHP-FPM worker for up to 30 s. |
| Latent condition | pm.max\_children was 20 on a 4 GB host with memory for about 40 workers, leaving no headroom for a slow upstream. |
| Detection gap | No alert watched PHP-FPM active workers or the listen queue. The first signal was an external probe 3 minutes after impact began. |
| Response | The 502 runbook starts with database load, which took about 4 minutes before the slow log was read. |

## Action items

| Action | Type | Owner | Due | Status |
|---|---|---|---|---|
| Set a 3 s connect and 5 s total timeout on payment API calls, with one retry | Prevent | Payments plugin maintainers | 2026-11-19 | Done |
| Alert when PHP-FPM active processes stay above 90% of pm.max\_children for 2 minutes | Detect | Platform on-call | 2026-11-20 | Open |
| Put "check the slow log for outbound HTTP" first in the 502 runbook | Process | Support leads | 2026-11-24 | Open |
| Size pm.max\_children from measured worker memory and record the headroom | Mitigate | Platform team | 2026-11-26 | Open |
