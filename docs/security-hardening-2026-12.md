# Limits on access-code attempts (2026-12)

- 10 attempts per browser and 30 per address in 15 minutes. The counts per address are small files named by a hash, never the address.
- Expired files are removed at most every 5 minutes, up to 200 checked at a time. Each round goes on where the last one stopped, so
  expired files behind many active ones are removed too. The position is in `.prune.lock` ("time position").
- The waiting time on the page is counted from the clock, so it is right after the computer was asleep.

Tested: the cleanup, with 600 files of which 100 had expired (before: 66 were never removed; now all are gone after three rounds).
Not tested yet: the waiting time on the page after the computer was asleep.

## Limits behind a load balancer

Behind a load balancer every visitor reaches REDCap with the balancer's address, unless REDCap was told to trust the
balancer (Control Center > Security & Authentication > "Use X-Forwarded-For from trusted proxies to identify clients?").
The limit per address then counts everybody together: 30 code checks by different people locked out all others. In that case the
limit is now 600 in 15 minutes. The limit of 10 per browser stays.

Measured on REDCap 17.6.7 with different people, one attempt each:

| | Before | Now |
|---|---|---|
| No balancer | 30 | 30 |
| Balancer REDCap does not trust | 30 | 600 |
| Trusted balancer, one visitor | 30 | 30 |
