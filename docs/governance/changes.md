# How our working practices change

[Governance](README.md) · [Current planning rules](planning.md) · [Lessons](lessons.md)

For each change to working practices, update the affected instructions and scripts in the same lot. Add a dated entry here stating the source, prior behavior, new rule, reason, scope, verification and superseded instructions. Link the applicable rule or tool, its tests and any follow-up. Keep operator quotes, approvals, host details and raw evidence private. Revisit this log when resuming work. A suggested practice remains a proposal until authorized.

## 24 December 2026 · S1 · One plan, independent lots

Operator decision. A series of short plans required the operator to stay available between unrelated tasks. One approval can cover multiple topics, deliveries and independent workstreams. [Planning](planning.md) now distinguishes the approval boundary from the work breakdown. A blocked phone confirmation leaves other lots running. A new request outside the approved outcomes is retained for review. The previous direction to defer every correction until another proposal is superseded for defects inside the approved scope.

Check the plan and scope against the private record before resuming. Review each lot against its own acceptance case and record a change of practice before closing the lot. At closure reconcile the full plan, including deferred evidence. [Scope checks](../../tests/authority.py) must reject an unrelated action even while another lot is active.

## 24 December 2026 · S6 · Evidence and estimation

Delivery observation. A detached review can leave a stale running marker and a terminal launcher can exit before isolated tests finish. [Development tools](../../scripts/dev/README.md) distinguish completion from process liveness. Use the runner's completion record, distinguish a different PID namespace from an interrupted job, check identity before counting active work and keep missing counters unknown. The [review](../../scripts/dev/review.py) separates committed changes from unfinished local files. A local interface draft must not imply a published interface change.

Use comparable completed exercises and comparable deployments when forecasting. Include work unique to this plan separately. Check the [review tests](../../tests/review.py) and [assignment tests](../../tests/assignments.py) for incomplete runs, differing revisions and lost workers.
