<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Test effort and timing

The focused release manifest can select four additional archived checks.
`session-ports` exercises architecture and terminal cancellation adapters.
`session-api` covers window controls, context and device guides.
`session-mcp` verifies temporary client profiles, permissions and dispatch.
`session-phone` covers peers, locations, session controls, lots and live
terminal updates. Initial costs are estimates until measured. The terminal
draft and recovery checks remain separate dependencies of the link and
storage changes respectively.

The operator asked to avoid repeating work after interruption. The lead
added a provisional stamp for each direct success in the release runner.
On resumption only a clean authorized release with matching inputs and the
latest attempt in both checkouts can turn it into a proof. A retry or a
partial stamp cannot qualify. See the [resumption cases](../../tests/matrix.py).

## Browser fixtures

Each focused group owns its loopback server and temporary database. The
disposable [router](../../tests/http/router.php) resets its connection before
selecting the fixture schema. Only the short-lived server reuses compiled
PHP scripts. The speech group starts one browser with simulated input and
creates separate contexts for the standalone form, authenticated form,
dictation and other views. Independent microphone runs still own their browser.

For a failed page, read [navigation observations](../../tests/access/browser-health.cjs)
alongside the original assertion. A missing load, unfinished requests,
a script exception and an incorrect visible result require separate checks.
Network counts can include intentional refusals. They never turn a failure
into acceptance. The runner gives its owned process group time to close
the private cluster and discards the temporary browser profiles with it.
A forced stop or host loss can still leave files. Inspect only the attempt
in question and keep any pre-existing directories intact.

## Script-only tests and diagnostics

The operator requires Codex, Claude and their delegates to run every test
and diagnostic through a dedicated script, including urgent fixes. Use
[the project entry points](../../scripts/dev/README.md#unattended-diagnostics)
or a short, reviewable script in a private `local/` subdirectory for a
one-off. Never drive a test with direct commands, inline shell snippets
or input sent to an existing terminal.

Simulate interactive input inside the script using fixtures and isolated
streams. Keep real credentials and operator sessions out of tests.
Bound waits for external events. The script owns cleanup of its temporary
files and child processes on success, failure, timeout and cancellation.
Missing input or access leaves that observation unverified. Report the
gap and continue independent work. Never start a real provisioning flow
as a diagnostic.

The managed runner selects scripts by group. Live preflight selects
read-only Forge observations. Both isolate stdin and the process group.
Review the contents of scripts and any invocation outside these entry
points. These controls cannot intercept an arbitrary shell command.

## Resumed deliveries

For [an approved delivery recovery](../../scripts/dev/README.md#continuing-a-blocked-delivery),
the operator requires the supervisor to reserve the cost of each group.
The [clock](../../scripts/dev/check_time.py) checks the available slots and
the greater of the initial estimate and the latest attempt. It counts past
attempts, current elapsed time and the unused part of each reservation under
one lock. Insufficient capacity leaves the group pending. Review pressure,
evidence and genuine active effort before another start. A reservation is an
estimate. No deadline interrupts a running case.

For these recoveries the [matrix](../../scripts/dev/matrix.py) reports the
first failure. Correct its cause before resuming. Each invocation gets its
own private [committed archive](../../scripts/dev/fixtures.py), prepared by the
first admitted consumer. Subsequent consumers receive independent copies.
A failed preparation cannot be reused. No database or browser state passes
between groups. A direct invocation ignores an inherited template path.
A contributor's previous development and preparation remain charged.
Only new time must fit inside the resumed window. The final inventory and
revision checks still apply.

## Effort accounting

On 1 January 2027 the operator corrected the 31 December runtime ceiling.
Preparation and writing must take less active effort than development.
Long runs call for investigation. Outside the specific admission rule
for resumed deliveries, keep the ratio advisory for both clients.
In all cases let work in flight finish.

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
