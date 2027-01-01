# Overnight observations for the r13 candidate

The supervisor recorded these four studies on 1 January. Times belong to
one accepted personal event on the prior candidate. Aggregate only. The
parallel service load and the physical phone screen were not isolated.

## Performance, high priority

The accepted callback followed creation by 1.80 seconds. A linked reply
followed at 66.76 seconds. An authenticated client acknowledged the reply.
The remaining 64.96 seconds include external processing. Trace receipt and
provider timing separately before changing the polling period. A five-second
host sample recorded 25.51% busy CPU and 5.58% I/O wait on four cores.
It cannot establish saturation or a percentile. Compare a busy interval
with an idle one and check phone rendering during the next authorized trial.

## External access, high priority

[Callback](../../src/Infrastructure/AssistantCallback.php) restricts the host,
checks public addresses at each attempt, pins the selected address, verifies
TLS and does not follow redirects. [Subscriptions](../../src/Infrastructure/AssistantSubscriptions.php)
recheck consent and the eligible event before sending. Shared consent still
cannot identify a particular assistant. Preserve the warning and require a
separate binding before attributing one. Verify actual renewal and withdrawal
on the intended peer stream when authorized. Never withdraw the live personal
subscription for a diagnostic.

## Optimization, medium priority

Two disks together reported 30 writes and 319488 bytes over the sample.
These host counters cannot attribute writes to this worker. In [one worker
loop](../../scripts/worker.php) each idle wake check attempts an expiry
update and a candidate lookup. At one tick per second, grouping only expiry
cleanup every minute would save roughly 59 statements per minute per worker,
not necessarily any physical writes. Keep immediate expiry enforcement and
erasure until measuring affected rows and deciding the erasure deadline.

## Refactoring, medium priority

[Claim](../../src/Infrastructure/AssistantWakeQueue.php) and dispatch both
read authority and pending delivery. One successful personal event requires
two evaluations. Removing the second would lose revocation between them.
Keep both reads. Extract a shared eligibility predicate only after comparing
plans for a busy queue and preserving the late-receipt refusal. Measure
candidate selection with many dormant channels before adding an index.
