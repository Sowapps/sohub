<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Test effort and timing

On 1 January 2027 the operator corrected the 31 December runtime ceiling.
Preparation and writing must take less active effort than development.
Long runs call for investigation. Never refuse or interrupt a useful
check because of the ratio. This applies to both clients.

The holder records cumulative active seconds for each contributor under
one stable private name with
`python3 -IB scripts/dev/check_time.py set DEVELOPMENT --preparation PREPARATION --worker NAME`.
Use the default `lead` for the holder. Exclude execution, waits and review.
Count each person's effort once, including simultaneous assignments.
Track critical waits and [tokens](effort.md) separately. Missing declarations
require reconciliation with the assignment records. The clock cannot detect
an omitted contributor.

Use the managed runner. For a separately measured attempt append
`--spent SECONDS --category KEY` to that contributor's declaration once.
Classify by observable behavior. Split mixed suites into separately timed
groups before running them.

| Key | Report label | Scope |
| --- | --- | --- |
| unit | tests unitaires | One isolated unit |
| integration | tests d’intégration | Collaboration across components |
| functional | tests fonctionnels | Observable interface or API behavior, including complete journeys |

`python3 -IB scripts/dev/check_time.py report` prints only those three
durations. Sum each attempt once, including failures, retries and concurrent
work. Active, unclassified or missing history leaves the split unavailable.
Never estimate it from old totals.

At equality or excess, investigate the relevant alert. For preparation,
identify repeated setup and simplify fixtures. For runtime, compare selected
contracts, repeat counts and the longest attempt against retained evidence.
Record cause, corrective action and verification privately. Alerts leave
the child exit status intact. Check these cases with
`python3 -IB tests/test_budget.py CheckTime`.
