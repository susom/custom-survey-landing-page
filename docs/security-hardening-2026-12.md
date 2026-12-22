# Limits on access-code attempts (2026-12)

- 10 attempts per browser and 30 per address in 15 minutes. The counts per address are small files named by a hash, never the address.
- Expired files are removed at most every 5 minutes, up to 200 checked at a time. Each round goes on where the last one stopped, so
  expired files behind many active ones are removed too. The position is in `.prune.lock` ("time position").
- The waiting time on the page is counted from the clock, so it is right after the computer was asleep.

Tested: the cleanup, with 600 files of which 100 had expired (before: 66 were never removed; now all are gone after three rounds).
Not tested yet: the waiting time on the page after the computer was asleep.
