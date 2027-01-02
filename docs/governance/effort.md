# Model use during an approved plan

## Development retrospective

For each development both supervisors record the affected behavior, selected groups, actual development time, cumulative test time including failures, checks retained, missing proof, new and cached input, output, quota observations and one specific improvement for the next change. Use the [shared clock](../../scripts/dev/README.md#release-check-cost). Check its warnings at setup and on completion. Token limits follow the approved private budget. A provider window at 20% remaining or below triggers a warning. A missing or stale reading stays unknown. These observations are local, separate from mobile reporting and never grant a reset. Reduce repeated inputs or narrow the next assignment when warned. Never trade away an acceptance case.

## Scope

The operator wants lower consumption for equivalent work. Preserve acceptance, independent review, client choice and effort settings. A plan with a smaller scope cannot prove a saving. Compare one fixed task with identical inputs and outcomes. Report model interventions separately from tokens and account quotas.

## Start

After GO, the holder records the start, scope and budget in the private approval record. Set `review.budget` with positive integer limits for `calls`, `fresh` (uncached input) and `output`. An optional `cached` limit tracks context reads. Set `percent` from 1 to 100. Start at 80 unless the agreed plan says otherwise. Derive limits from comparable completed work, factoring in differences in coverage and delegation. Capture available shared quotas before and after the plan.

Add `contact` only for an authorized update to the existing mobile conversation. Omit it for local measurement. Keep contacts, prompts, receipts, budgets, usage and quota observations private.

## Work

- Read the checkpoint and relevant sections once. Search before opening long files. Pass a bounded task, allowed paths, expected evidence, counterexample, time or call budget and return format to each reader. Avoid sending conversation history when the brief suffices. Stop duplicate investigations and retain independent review.
- Use [work.py](../../scripts/dev/README.md#repeatable-checks) to wait for the existing matrix. Leave logs on disk. Inspect a failing suite once, narrow the fault, then verify the correction. Never omit required cases or treat a retry as a clean first pass.
- At each lot boundary run `python3 -IB scripts/dev/budget.py preview` in the primary checkout. Read the counters and threshold locally. Reduce repeated work when warned. Continue authorized acceptance.
- For an authorized [progress update](../../AGENTS.md#operator-communication), `alert --eta HH:MM` sends once per plan at or above the threshold for any observed metric. Before closure, `report --eta HH:MM` can announce the final checks. Both omit the figures. Include those in the final report. Avoid duplicate automatic replies. Both actions verify the active GO, mobile scope, primary checkout and matching confirmed route. A private reservation precedes dispatch. If the result is uncertain, check the original receipt. Never clear a reservation to try again. Acceptance by the service does not establish phone receipt.

## Reconcile

Use `python3 -IB scripts/dev/effort.py` for the current plan. For an archived plan on the same bound thread use `--closed KEY --until ISO_TIMESTAMP_WITH_OFFSET` with its recorded observation boundary. Compare only the same time interval and preserve the original reading. Keep the final measurement time separate from the time of the last response.

Codex response IDs include summaries and linked descendants created during the interval. Snapshots are an explicitly marked fallback. Claude streaming blocks share a request ID. Cache creation counts as fresh input. Isolated Claude jobs report aggregate usage without a reliable call count. List older jobs in `review.claude_jobs` by private assignment name. Record the expected number of delegated sessions in `review.missions` to detect missing evidence. Reconcile interrupted jobs and any changes of holder separately.

Totals sum observed values. Read `gaps` first. Missing observations never prove zero cost. Cache reads, uncached input and output are separate measures. Token sums across clients express volume only. Quota changes are shared and cannot be assigned to one session. Never infer a provider charge or remaining quota from token counts.

Verify with the offline tests for [usage](../../tests/test_effort.py), [work](../../tests/test_work.py) and [notifications](../../tests/test_budget.py), then compare the [shared decisions](authoring.md) blind on both clients.

## Instrumentation scope · 2 January 2027

The operator requested an assessment of repeated context, tool output and
reviews for equivalent outcomes. Earlier totals could miss returning agents.
The following scope preserves the existing acceptance and review requirements.

- Measure each lot and include returning review sessions within the approved interval.
- Resume from verified references and detect drift before reusing a checkpoint.
- Bound diagnostic output and surface changes, failures and completion.
- Compare reviewer context cost against coverage and defect detection.
- Warn on lot budgets and reconcile measured results with forecasts.
- Publish the reviewed tools and guides after focused checks on the development host.
- Assess actual savings and retain unverified outcomes for a comparable live run.

### Attribution

Use `python3 -IB scripts/dev/effort.py --lots` with the usual interval options.
A Codex response belongs to its recorded completion time. For a Claude
transcript, count the last streamed record of each response in the window. Time outside lots
and overlapping lots stay separate. A reused child is identified by its
parent and actual in-window counters, without assigning pre-plan responses.
A new spawn without counters is a gap. Claude aggregate jobs have no
per-response timestamps in this report. Use the unallocated total.
See [synthetic cases](../../tests/test_effort.py).

### Bounded resumption

After a commit, `python3 -IB scripts/dev/memory.py brief` gives the active
and finished lots, blockers, missing or stale proofs and decision references.
Compare a saved result with `memory.py brief SEAL` before relying on it.
On refusal, inspect the current scope and outstanding changes, then use
`memory.py resume` for the decision details. A seal compares two observations.
It does not prove a grant, replace the operator's messages or restore a session.
Check any alarm separately. Start a reviewer with the authorized outcome,
constraints, exact diff references and evidence, without passing the chat.
The client controls retained conversation history and compaction.

### Comparing first reviews

Run `python3 -IB scripts/dev/review_cost.py PAIR SCOPE LOT` in the checkout
containing both commits. Keep the two first reviews blind and independent.
Use the same requirements and complete diff. Verify coverage and substantive
evidence for each principle. Only reduce surrounding context. Keep targeted
follow-ups separate, widening coverage for any new behavior.

The private JSON pair has full `base` and `head` commits, a `defects` array
of distinct confirmed IDs and two samples, `baseline` and `candidate`.
Each has the original branch `report` including a findings array, measured
`cost` (calls, fresh, cached, output), `gaps` and one adjudicated entry in
`decisions` per finding in order. Use the confirmed ID, `false_positive` or
`observation`. Keep reasons privately. Split compound findings before scoring.
Record escaped defects against the original revision as they surface and
recompute both samples. Misses refer only to this reference set. The holder
checks counter provenance and coverage. Comparison never accepts a branch.
See [cases](../../tests/test_review_cost.py).

### Lot alerts and comparison

Use `python3 -IB scripts/dev/budget.py preview` during a lot, before a costly
operation and at boundaries. The local preview includes warnings at the
configured fraction of each lot's share. `budget.py lots` prints the full
comparison. Both read one snapshot and send nothing. They cannot warn
between observations. Plan alert and report remain explicit actions.

The frozen durations in hours and minutes weight the original budget.
Cumulative rounding retains each plan total. These shares are estimates.
A missing row has no observation. Gaps, parallel responses and responses
outside lots stay visible. A threshold calls for smaller excerpts, grouping
or waiting once. Preserve acceptance, review and delivery. Keep output bytes
separate from generated tokens. Compare identical work and disclose missed
targets, different conditions and shared quota movements independently.
See [budget cases](../../tests/test_budget.py).
