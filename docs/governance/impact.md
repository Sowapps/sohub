# Selecting checks by contract

On 1 January 2027 the operator required checks for observable consequences
and separate timing for [three categories](test-cost.md). The supervisor
chose a dependency graph, with explicit review of shared implementations.
Use [the classifier](../../scripts/dev/impact.py) from either client.

For each changed file outside documentation, identify which behavior
changed and why. A caller of an unchanged service exercises its own boundary.
A storage migration also requires recovery. A changed grant affects chat,
consent and their downstream transport. A draft synchronization fixture
does not by itself change the native clients. Changing unrelated terminal
behavior invalidates that justification. Version metadata alone needs
consistency checks. Never infer unchanged behavior from file names alone.

The supervisor compares the actual diff with each justification, including
changes inside shared entry points. Review every proposed exception. New
ports add their consumer edges and a positive and negative case to
[the selection checks](../../tests/test_impact.py). Assign execution work
only to isolated checkouts. Share successful logs for the same verified
inputs through the existing release journal. An interrupted or newer failed
attempt invalidates reuse. Do not copy a receipt between approvals.

The graph and path constraints check structure. The reviewer checks meaning.
A change outside the supported contracts requires its own impact analysis.
A stable publication always retains the broader release policy.

## Messages after an absence

The operator requires proportional checks. The supervisor split the change to
ordinary messages across storage, delivery and display. A storage change adds
restore. Lifetime changes exercise dispatch, queue holds, prior attempts, batch,
tasks, decisions, delayed receipt, assistant access and the phone view. The
`message-phone` group exercises interruption, the pending menu and steady
rendering. The `message-receipts` group exercises the service boundaries.
See [mapping checks](../../tests/test_impact.py) for the refusal of a phone-only
review of a host change. General client or transport changes still require
their own review.

## Before execution

For a supervised change outside the small deterministic sets in
[the runner guide](../../scripts/dev/README.md#checks-by-impact), write
`PLAN.REVISION.impact.json` privately (mode 0600) under the primary
`local/supervisor`. Use the full revision, approval baseline and base in
`revision`, `baseline` and `base`. In `paths` map every changed code
path to an allowed `contract` and a nonempty `reason`. Use
`impact.py` function `patch_id(root, base, revision, paths)` for `patch`.
The [classifier](../../scripts/dev/impact.py) lists the accepted paths.
A missing consumer or invalid path requires analysis before approval
of that scope. To cover an unsupported domain with the general matrix,
replace both paths and patch with `groups`, the exact conservative minimum
mapped to individual rationales. Stable checks require a separate explicit
review under `review.stable_checks`. Never set it to recover from a refusal.

Check the diff and the mapping in independent review. Preview with
`python3 -IB scripts/dev/matrix.py plan release`. The selection digest
travels with the receipt. An extra direct group cannot start through
the launcher. Valid independent groups remain runnable. An omitted or
changed result prevents delivery. The checks apply to the managed
entry points only. Local scripts and Git hooks have the same owner.
They cannot protect against deliberate edits or raw interpreter calls.
