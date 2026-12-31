# Study: one handover for every project

26 December 2026. Read-only comparison of the supervisor handover of SoHub and of the OS project. Nothing was changed in OS.

## What exists

OS started from the SoHub launcher and then changed it. The two copies now differ.

| Situation | SoHub | OS |
| --- | --- | --- |
| The operator wants the other client | A planned transfer: named plan, checkpoint, independent review, then one command from the outgoing session | Naming the client is enough. The change is journalled with the revision and the number of uncommitted files |
| The outgoing client cannot answer, quota exhausted for instance | Not covered by a command | Same single command. A stricter recovery exists when the full evidence is wanted |
| A session is already open somewhere | Rejoined only on its own terminal | Rejoined whatever command started it |
| The phone | A different client needs a separate binding. Returning to the same registered thread reuses the existing approval. | Same, through the SoHub relay |

SoHub is the stricter one, OS the more usable one. On 25 December the strict path left the operator without a session on the phone after a quota ran out.

## Proposal

1. **The operator's word is the transfer.** SoHub adopts the OS rule: opening a client by its name makes it the holder. The checkpoint and the review stay for a planned transfer, they no longer block an urgent one.
2. **One tool, two projects.** The launcher becomes one small versioned tool with its tests, and each project keeps only its settings: name, clients, models. SoHub hosts it, OS takes a pinned version when its supervisor decides. Until then each project keeps its copy.
3. **From the phone.** A conversation offers "Hand over to Codex" or "to Claude". The host opens the other client, passes the checkpoint, and the conversation continues in place: same name, same history, one session. The former session stops receiving messages only once the new one has answered.

## Order and effort

| Step | Effort | Depends on |
| --- | --- | --- |
| Rule 1 in SoHub, with the journal and the rejoin | 40 to 60 min | Nothing |
| Hand over from the phone | 1 h 30 to 2 h 30 | Step 1, and an approval that covers the next process of the same project |
| Common tool, then adoption by OS | 1 h to 1 h 30, plus the OS side | An agreement of the OS supervisor and of the operator |

## Dry-run check

`scripts/dev/transfer.py` practices the current strict procedure. It does not implement the proposal above, and it cannot transfer a role. The real transfer remains the one in the [supervisor handover](../../scripts/dev/README.md#supervisor-handover), under its own approval.

```sh
python3 -IB scripts/dev/transfer.py --simulate
python3 -IB scripts/dev/transfer.py --simulate --scenario no-answer
python3 -IB scripts/dev/transfer.py --check --project SoHub --owner THREAD \
    --from codex --to claude --revision FULL_COMMIT --plan PLAN \
    --session-name "ADP SoHub Claude" --quota-from 95 --quota-to 10
python3 -IB tests/transfer.py
```

Exit code 0 means `consistent` or `rehearsed`, 1 means blocked, rolled back or failed, 2 means a wrong command line.

### Simulation

It builds a disposable project with invented records, runs the same preflight, then rehearses one message and a simulated destination answer. The real transfer routine checks a temporary project and a local fixture remote, with the native caller simulated. The fixture holder is restored in every case. Scenarios: `ok`, `unapproved`, `conflict`, `stale-revision`, `journal-gap`, `quota-low`, `quota-depleted`, `duplicate`, `concurrent`, `no-answer`, `wrong-answer`.

### Read-only preflight

It runs on the commissioned primary checkout and writes nothing. Every doubt blocks.

| Item | Required |
| --- | --- |
| Project and owner | Exactly `SoHub`. The owner is the exact thread of the current holding client |
| Destination name | Ends with ` Codex` or ` Claude`, matching `--to` |
| Revision | Full commit, equal to HEAD on `main` and to the last known `origin/main` |
| Changes | Clean tree, untracked files included |
| Tracked handover | `notes/handover/PLAN.md` identical to the committed file |
| Private journal | `local/docs/suivi.md`, owner-only, naming the plan and at least 10 characters of the revision in its first 4000 characters |
| Approval | Closed record with `GO`, evidence, both roles, review of this revision, readiness, receiving thread and an empty file inventory |
| Concurrency | No active or pending plan, no earlier transfer of this plan, no held handover lock, records unchanged during the check |
| Quota | A warning from 90% used or when not observed. A depleted destination blocks |

The journal convention is new with this check. A journal that does not follow it blocks until the outgoing holder adds the entry.

### Limits

- A `consistent` result is not an approval. Records are reminders, and `GO` or evidence text cannot prove consent.
- The owner, the session name and the quota percentages are declared by the caller. The owner is compared with the private binding. The name is not compared with a running client, and no quota is read from a provider.
- The caller's native process is not verified, unlike `python3 -IB scripts/dev/supervisor.py transfer`.
- The remote is not contacted. `origin/main` may be stale.
- Client liveness, the phone link, its approval, queued hub messages, other checkouts, ignored files and volumes are not inspected.
- Duplicate and concurrent messages are rehearsed in a fixture mailbox. This says nothing about how the live relay handles them.
- The lock is observed in `/proc/locks`. A process namespace that hides it can give a false pass, and the state may change right after the check.
- The simulation calls the transfer routine only on the disposable project. `tests/handover.py` also covers hooks and caller checks. Restoring the fixture is for testing only. After a real receipt, reconcile it with the holder and go back only through a new approved transfer.
- An exhausted outgoing client is reported, but the real procedure still needs a command from its session. That case remains uncovered until a decision on the proposal above.

## To decide

- Should two different clients ever share a phone grant during an approved transfer? The current design keeps them separate. Explicitly resuming an existing authorized thread is already covered.
- Does the common tool live in SoHub or in the shared toolkit?

## Proactive agent messages

In the [conversation detail mockup](mobile-an.html#peers), the grant explains a possible notification at rest, limited sharing, owner review and the approval boundary. Check the same disclosure before and after allowing messages. Revoke still closes access.
