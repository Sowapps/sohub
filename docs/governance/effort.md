# Model use during an approved plan

The operator wants lower consumption for equivalent work. Preserve acceptance, independent review, client choice and effort settings. A plan with a smaller scope cannot prove a saving. Compare one fixed task with identical inputs and outcomes. Report model interventions separately from tokens and account quotas.

## Start

After GO, the holder records the start, scope and budget in the private approval record. Set `review.budget` with positive integer limits for `calls`, `fresh` (uncached input) and `output`. An optional `cached` limit tracks context reads. Set `percent` from 1 to 100. Start at 80 unless the agreed plan says otherwise. Derive limits from comparable completed work, factoring in differences in coverage and delegation. Capture available shared quotas before and after the plan.

Add `contact` only for an authorized update to the existing mobile conversation. Omit it for local measurement. Keep contacts, prompts, receipts, budgets, usage and quota observations private.

## Work

- Read the checkpoint and relevant sections once. Search before opening long files. Pass a bounded task, allowed paths, expected evidence, counterexample, time or call budget and return format to each reader. Avoid sending conversation history when the brief suffices. Stop duplicate investigations and retain independent review.
- Use [work.py](../../scripts/dev/README.md#repeatable-checks) to wait for the existing matrix. Leave logs on disk. Inspect a failing suite once, narrow the fault, then verify the correction. Never omit required cases or treat a retry as a clean first pass.
- At each lot boundary run `python3 -IB scripts/dev/budget.py preview` in the primary checkout. With mobile authorization use `alert --eta HH:MM --active N` instead. It sends once per plan at or above the threshold for any observed metric. This is a checkpoint, not a background quota monitor. Reduce repeated work when warned. Continue authorized acceptance.
- Before closure use `report --eta HH:MM --active N` for one authorized separate consumption update, or include the figures in the normal reply. Avoid duplicate automatic replies. Both actions verify the active GO, mobile scope, primary checkout and matching confirmed route. A private reservation precedes dispatch. If the result is uncertain, check the original receipt. Never clear a reservation to try again. Acceptance by the service does not establish phone receipt.

## Reconcile

Use `python3 -IB scripts/dev/effort.py` for the current plan. For an archived plan on the same bound thread use `--closed KEY --until ISO_TIMESTAMP_WITH_OFFSET` with its recorded observation boundary. Compare only the same time interval and preserve the original reading. Keep the final measurement time separate from the time of the last response.

Codex response IDs include summaries and linked descendants created during the interval. Snapshots are an explicitly marked fallback. Claude streaming blocks share a request ID. Cache creation counts as fresh input. Isolated Claude jobs report aggregate usage without a reliable call count. List older jobs in `review.claude_jobs` by private assignment name. Record the expected number of delegated sessions in `review.missions` to detect missing evidence. Reconcile interrupted jobs and any changes of holder separately.

Totals sum observed values. Read `gaps` first. Missing observations never prove zero cost. Cache reads, uncached input and output are separate measures. Token sums across clients express volume only. Quota changes are shared and cannot be assigned to one session. Never infer a provider charge or remaining quota from token counts.

Verify with the offline tests for [usage](../../tests/test_effort.py), [work](../../tests/test_work.py) and [notifications](../../tests/test_budget.py), then compare the [shared decisions](authoring.md) blind on both clients.
