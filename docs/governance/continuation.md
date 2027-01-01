<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Continuing approved work

On 1 January 2027 the operator requested automatic selection of available work
after interruption. New editing plans with at least three lots require a dependency declaration in the
[acceptance journal](../../scripts/dev/README.md#acceptance-ledger) for both
supervisors. Earlier approvals keep their original sequence and scope.

At activation the holder must include the approved dependencies for development plans ending in delivery and opening. Supply
`dependencies` at the root of the private scope. An empty list means all
regular lots are independent. Each prerequisite must be an earlier regular
lot, numbered from one. Give a separate reason for each phase.

```json
[
  {"lot":2,"requires":1,"phase":"development","reason":"The adapter consumes the generated contract."},
  {"lot":3,"requires":1,"phase":"shipment","reason":"Publishing the manual requires a verified contract."}
]
```

With this scope a blocker in lot 1 prevents starting lot 2. Lot 3 can proceed
but shipment requires lot 1 to pass even for a partial delivery. The journal
checks structure and outcomes. Reviewers check the reasons and the original
authority. Never retrofit dependencies into a frozen scope.

1. Run `python3 -IB scripts/dev/evidence.py` after interruption. Reconcile
   active lots and external receipts before continuing. An uncertain effect
   needs verification at its source.
2. Run `python3 -IB scripts/dev/evidence.py next` to record the first eligible
   start or reopening in proposal order. This appends one event under lock.
   It launches no client, publication or other work. Independent regular lots
   may overlap without a minimum. Manual starts obey the same selection.
3. Record each gap and finish the affected lot. Continue available work.
   Before delivery, after verifying recovery, record
   `python3 -IB scripts/dev/evidence.py unblock ID SOURCE` for each recovered
   criterion. Use the private receipt reference. The journal accepts each
   reference once per criterion. If the check fails again, verify a new
   recovery and use its own receipt. The next eligible reopening
   under the same GO requires fresh observations only for those criteria.
   Do not repeat completed actions.
4. If nothing is eligible, finish active work or check the recorded dependencies.
   A missing regular lot prevents untimed delivery. A
   [minimum](planning.md#optional-minimum-duration) preserves strict order,
   cutoff and carry-over. Opening still follows delivery.

Run `python3 -IB tests/continuation.py` and `python3 -IB tests/evidence.py` for
recovery, refusal and compatibility checks.
