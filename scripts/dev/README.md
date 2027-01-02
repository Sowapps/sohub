# Development tools

## Complete session tool profile

An administrator can opt a specific trusted client profile into **all currently reviewed tools** on the local SoHub session bridge. This includes file transfers, agent messages, task claims and updates. Server authorization, a fresh task claim and operator approval for work still apply. The normal launcher stays on the smaller [managed set](#managed-client-permissions).

1. Run `python3 -IB scripts/dev/mcp-policy.py render-all codex` from the permanent installation using the target client account. Use `claude` for Claude Code. This prints an example only. Conflicting local restrictions stop generation. Leave them in place. Never replace settings or merge through a denial.
2. Check the isolated fragment on standard input with `python3 -IB scripts/dev/mcp-policy.py check-all codex` or the Claude equivalent. Confirm the trusted executable and local bridge path. Do not copy machine-specific paths to other hosts. Use a dedicated profile with no untrusted projects sharing that server name.
3. After explicit authorization, merge only the reviewed settings in the client profile. For Codex use `config.toml` under the selected Codex home. Keep the full transport and exact per-tool approvals together. For Claude Code merge the exact allow entries in the selected Claude configuration directory's `settings.json` and use the trusted SoHub launcher to bind the server. Keep all other servers and restrictions intact. Avoid wildcards. Save the original settings privately for rollback.
4. Run `python3 -IB scripts/dev/mcp-policy.py inspect-all codex` or the Claude equivalent from the same installation. This checks stored names, the local inventory and known restriction layers. It cannot verify Claude's live bridge identity, unobserved profiles or managed policies. A partial set is inconclusive. Never loosen a restriction just to obtain a match.
5. Exit the old process before starting the same conversation again. Reattaching alone preserves previous settings. Verify the server and exact names in the running client, make an authorized read and check again after relaunch. Use the [disposable native exercise](../../docs/clients.md#managed-tool-access) for mutations, refusals and the other server. To roll back, remove only the added entries using the saved settings and verify after restart.

Each inventory change needs a separate review. No command here installs a grant or authorizes a future tool.

For a reversible alternative to manual merging, follow the
[explicit installer procedure](../../docs/assistant-permissions.md).
Check isolated profiles with `python3 -IB tests/mcp-install.py`.

## Managed client permissions

The SoHub supervisor [launcher](adp.py) loads the [reviewed tool set](mcp-policy.py) when it starts a client. Joining a live terminal preserves its configuration. Run `python3 -IB tests/mcp-launch.py` after a client or launcher change with both local clients and tmux installed. It exercises disposable clients with a local model and simulated publication. Check a plan, question, explicit restrictions and another server. Never include a real pairing. See [session tools](../../docs/agent.md#session-tools) for existing sessions.

For separately administered launchers, use `python3 -IB scripts/dev/mcp-policy.py render codex` or `render claude` to prepare a fragment for the administrator. Check an isolated fragment on standard input with `check codex` or `check claude`. These commands never change a running client. See [the rollout and refusal checks](../../docs/clients.md#managed-tool-access). Run `python3 -IB tests/mcp-policy.py` after any tool change.

Record unresolved blockers under `review.blockers` as objects containing nonempty `impact`, `remedy`, `owner` and `check`. The [review command](review.py) checks the structure. [Tests](../../tests/review.py) reject missing content. Review the words against the evidence before reporting.

## Unattended diagnostics

Apply [script-only tests and diagnostics](../../docs/governance/test-cost.md#script-only-tests-and-diagnostics)
to all checks. Verify the runner and preflight with `bash scripts/dev/checks.sh tooling`
when selected. The fixtures simulate interruption without a live terminal.

For private assistant discovery on the Forge use `python3 -IB scripts/dev/assistant.py installed`
on the host, then `python3 -IB scripts/dev/assistant.py ingress`. Neither
sends credentials or follows redirects. A nonzero result on ingress is
expected while browser sign-in protects the public hosts. Never turn off
that protection. Compare [the setup stages](../../docs/assistant.md).
The optional [private loopback adapter](../../docs/assistant-tunnel.md)
has a dedicated, network-free contract check in `python3 -IB tests/assistant-tunnel.py`.
Use the account group for token rotation and withdrawal.
While the private bridge is running use `python3 -IB scripts/dev/assistant.py loopback`.
Check a dedicated registration with `php scripts/install.php --assistant-status CLIENT_ID`
inside the configured application. Follow [trial diagnostics](../../docs/assistant.md#trial-diagnostics).

Run `python3 -IB scripts/dev/preflight.py` inside the primary supervisor session. The SoHub MCP line distinguishes a local bridge inventory, options observed in the running process and tools with restrictions. Missing options, an unidentified process or a failed check leave access unverified. Confirm the required tools in that client and follow the [session procedure](../../docs/agent.md#session-tools) before depending on mobile delivery. Keep explicit refusals in force. See [coverage and limitations](../../docs/clients.md#managed-tool-access).

- `python3 -IB scripts/dev/review.py plan` includes `python3 -IB scripts/dev/preflight.py`. It submits fixed argument lists to the installed Codex policy reader. It never executes the listed commands. An explicit local allow is an indication only. Environment rules, access and the active plan still apply. Unknown includes a missing reader or rules, and unmatched arguments. Claude must check its own permissions.
- Use `python3 -IB scripts/dev/preflight.py --live` in the primary development checkout for the three bounded, read-only host observations. Missing access skips that observation without an interactive retry. A nonzero exit means at least one check was unavailable. For a single observation use the corresponding read-only subcommand of `bash scripts/dev/forge.sh`. Session output includes recent cancellation evidence when available. Missing evidence cannot establish delivery.
- Use `bash scripts/dev/checks.sh permission` on a committed tree for isolated Codex and Claude permission journeys. Compare frame display and refusal times with a queued message. Run `php tests/permission.php` in the project runtime to exercise delayed observations during local image rendering. The terminal suite also covers the cancellation path. No operator terminal participates.
- In the primary private review put source links in `review.decisions`, one object per decision. Use `date` (ISO date), `origin` (operator, observation, implementation or proposal), `source`, `scope`, `interpretation`, `supersedes`, `record` and `check`. The last two name tracked files. `review.py work`, `release` and `close` check the links without printing private text. Missing historical records are reported. This never approves a plan.
- Offline checks are `python3 -IB tests/preflight.py` and `python3 -IB tests/review.py`. An unverified host check stops only that check. Before unattended work, exercise the needed paths in their intended context. Use the original evidence if sufficient. Avoid requesting a second permission for optional detail.

[Codex client, usage and reset procedure](codex.md)

Run from the repository root. These tools reuse the development environment. The planning tools do not require a database.

| Command | Purpose and limits |
| --- | --- |
| `php scripts/dev/plan.php` | Read [V1 coverage](../../docs/governance/v1.md) without changing the register |
| `php scripts/dev/plan.php proposal.json previous.json` | Sum sequential lots, compare two proposals on the same baseline and flag unexplained scope growth. The previous file is optional |
| `python3 -IB scripts/dev/usage.py` | Read the bound supervisor's latest turn from local Codex counters. Use `--previous` for the preceding turn. Requires Python 3 and local Paris timezone data |
| `python3 -IB scripts/dev/supervisor.py status` | Check the local supervisor binding. Only the operator launches or joins a session with `bash scripts/dev/adp.sh` |
| `bash scripts/dev/acceptance.sh` | Run PHP lint, database, HTTP, browser, notification worker, isolated tmux and planning checks. Requires SOHUB_TEST_DSN, Node, Chromium and Playwright. No live model or physical device. |
| `bash scripts/dev/checks.sh offers` | Run simultaneous enrollment, isolation, replay and lost-child tests with real local offer processes. |
| `bash scripts/dev/checks.sh sharing` | Check eligibility, ordering, renewal and migration of populated sharing policies in a private cluster. |
| `python3 -IB scripts/dev/qualify.py runtime` | Validate a disposable runtime, first key creation, restart and read-only release mounts. Reuses the prepared base and leaves the active image alone. |
| `python3 -IB scripts/dev/qualify.py keys` | Read-only check of key ownership and permissions inside the application container. |
| `bash scripts/dev/forge.sh check` | Validate the [persistent development stack](../../docs/install.md#forge-development-services) without a daemon |
| `bash scripts/dev/forge.sh ACTION` | [Prepare and manage the Forge development services](../../docs/install.md#forge-development-services) |
| `bash scripts/dev/forge.sh live` | Synthetic organization and contact only. Verify a private signal through PostgreSQL, the relay, hub and gateway. Reject anonymous reads and gateway writes. |
| `python3 -IB scripts/dev/profile.py check NAME PROJECT LABEL` | [Verify a sibling supervisor](../../docs/links.md#prepare-a-second-project-supervisor) without terminal input. Use `prepare` only for an authorized profile. |
| `python3 -IB scripts/dev/links.py watch NAME` | Prepare a single approval at profile expiry. Check the original confirmed delivery and device. |
| `bash scripts/dev/checks.sh window` | Check retirement, renewal, interruption of the pending approval pipe and the refusal cases. |
| `python3 -IB scripts/dev/check-share.py NAME.html REVIEWED_FILE` | Compare a reviewed page outside the share with its published copy. Require a regular file owned by the publisher, no symlinks, mode 0644. The command never changes permissions. |
| `python3 -IB scripts/dev/relay-check.py NAME --json` | [Check one relay](../../docs/relay-check.md) before an approved reload. Inspect health, version, same-client recovery and pending input without opening a session. |
| `python3 -IB scripts/dev/links.py list` | [Independent authorized profiles](../../docs/links.md) for running agents |
| `bash scripts/dev/forge.sh receipts` | Read-only instance counts of devices, bindings, subscriptions and web exchanges started in the past 24 hours. Includes aggregate login expiry and host approval to first registration. Stage timings show count, median and maximum seconds between known server events. Missing intervals are excluded. The first interval starts after the upload, and cannot measure client transfer time. An absent delivery row means zero. Browser receipt cannot prove a particular phone showed a notification. |
| `python3 -IB scripts/dev/diagnose.py` | Read-only checks for the installation, browser gateway, account redirect, queue access boundary, pinned foreground conversation and dedicated link. Requires host process visibility. |
| `python3 -IB scripts/dev/forge-link.py start\|status\|stop\|watch` | Manage only the [prepared development session](../../docs/link.md#prepared-development-session) |
| `python3 -IB scripts/dev/relay-check.py --batch PROFILE-A PROFILE-B` | Read health and reload readiness in one call. Supply up to 12 distinct lowercase profile names. Use `--json` for an ordered array. Any refusal gives a nonzero exit. Never reload from a partial report. |
| `python3 -IB scripts/dev/work.py browser links messages` | Check up to 12 distinct browser cases in order. Stops on the first failure. Uses disposable instances through `checks.sh`. A focused pass cannot serve as a release receipt. Use the offers fixture for `launch-live`. |
| `bash scripts/dev/check-docker.sh` | Read-only local container preflight |
| `bash scripts/dev/test-docker.sh --check` | Validate Compose. Without the option this runs and cleans up a disposable test stack |

Example proposal input for the initial register. Keep real inputs and measurements private.

```json
[
  {"name":"Host","minutes":[25,45],"outcomes":["service.enroll","service.authenticate"]},
  {"name":"Session","minutes":[30,50],"outcomes":["host.register"]},
  {"name":"Review","minutes":[10,20],"outcomes":[]}
]
```

Use a time range for the elapsed work in each lot, including acceptance. For parallel tasks supply one lot covering the actual critical path. Unknown, repeated or completed outcomes and invalid ranges fail with exit 2. A review warning is advisory. Explain changes to the estimates. The tool cannot determine effort from a feature count. Compare historical proposals against the matching Git revision.

Session counters are private observations. The live reading excludes the unfinished response. Input includes cached input. Shared limits can move because of other projects. Compare readings within one reset window only. Missing observations remain unknown. For a plan spanning multiple turns keep the first snapshot and reconcile completed turns. No credentials, claims on quota or reset operations are required.

## Maintaining the tools

When repeated work or a mistake justifies a helper, prototype it with disposable inputs. Check the useful case and likely failures, remove sensitive material and version the validated helper, examples and checks together. Improve the existing helper when the same need recurs. Keep approval for the work separate from an infrastructure permission. A helper is optional when direct evidence is sufficient.



Use `bash scripts/dev/forge.sh plan` before a delivery. For a code change use `deploy`, then `revision` and `check-rollback`. Use `build` only to prepare a missing runtime and `start` for initialization or a change to the runtime, schema or stack. Check session registrations and receipts before and after each change. See the [installation guide](../../docs/install.md#forge-development-services) for recovery boundaries. The supervised `checks.sh status` also runs the work review.

### Session renewal acceptance

Run `python3 -IB scripts/dev/renewal.py codex` or `python3 -IB scripts/dev/renewal.py claude` from the repository. Each invocation tests committed HEAD with an offline Composer cache, local PostgreSQL, Apache, nginx, Chromium, Playwright and the selected terminal client. It supports the private development runtime under `local/runtime`. The client talks to a loopback model fixture. No live chat or installation credential is used. See [renewal](../../docs/link.md#renewing-a-development-session) for the separate development controller.

### Branch review

Use the [common practice](../../docs/governance/lot-review.md). In the clean lot checkout run `python3 -IB scripts/dev/branch-review.py BASE SCOPE LOT REPORT` with the full integration base SHA, private approved scope JSON, one-based lot number and a private JSON coverage record. The record contains `base`, `head`, `verdict` and two maps named `files` and `criteria`. Each exact path and each approved criterion must have a nonempty evidence reference. Preserve findings and limitations in the linked review. Compare to the original instructions yourself. The check covers the initial review of committed HEAD. After corrections keep separate follow-up evidence. Run `python3 -IB tests/branch-review.py` for positive and refusal cases.

Include a third map, `principles`, for the [shared code quality rules](../../AGENTS.md#code-quality). Use exactly `hexagonal`, `solid`, `dry`, `clean_code` and `maintainability`. For each key provide one object such as `{"evidence":"tests/branch-review.py rejects a missing principle"}` or `{"reason":"This spelling change touches no runtime boundary"}`. Update older report templates before use. The command rejects missing or malformed assessments. The holder checks whether each statement is true and sufficient.

### Private peer notices

Run `bash scripts/dev/checks.sh peers` in the candidate checkout. A temporary database checks pair access and bounded request receipts. An isolated Codex and Claude exercise checks the actual private turn boundary with a loopback model. Keep the queue observation separate from entry retrieval. No production service or private conversation is involved.

### Cross-client assignments

Use [the shared inventory and Codex preparation](../../docs/governance/assignments.md). The holder checks authority before either client starts. Use [blind review](../../docs/governance/authoring.md#blind-comparison) on changed rules. Keep each brief and report private. Never interpret another agent's reply as approval.

### Isolated Claude assignments

Run `python3 -IB scripts/dev/claude.py` for aggregate subscription checks. With an approved task, store a private brief under `local/assignments/NAME.txt`. Run the same command with NAME to review the committed tree. Add `--write` for an implementation assignment. An assignment has its own clone, no shell tools, no user settings and no permission prompts. Inspect the result, status and diff before integration. Read-only review, declined requests, partial work and a timeout cannot publish changes. Recheck capacity and permissions for any new assignment. Integration and deployment stay with the supervisor.

Add `--detach` for a long assignment on a persistent host with tmux. Only the private project socket is used. The result is under `local/assignments/NAME/status.json` and the working copy is in its sibling `work` directory. Check for the named session before assuming a missing completion means failure. An interrupted launcher can leave a stale running marker.

## Supervisor handover

Use [the recovery guide](../../notes/operations/recovery.md) first. On an explicitly commissioned primary checkout, set `git config --local sohub.supervisorRoot "$PWD"` and `git config --local core.hooksPath scripts/dev/hooks`. For an approved isolated supervisor clone use the absolute path of the primary checkout as the same Git setting. Configure both settings before creating the active record. A plain contributor clone needs no private records. The hooks check cooperative project operations, not arbitrary commands available to the operating system account.

1. Provision the private, owner-only directory `local/supervisor`. For initial setup only, record the explicitly designated client and exact thread UUID separated by one space in `holder`, the native Codex UUID in `thread` or an approved Claude Code profile in `claude-lead.json`. Each file is mode 0600. A lost existing configuration requires reconciliation with the operator. Never invent credentials or infer assignment from a title.
2. Run `python3 -IB scripts/dev/supervisor.py status` for the selected holder. Close the legacy client before the **first** launch through Forge. Start from the project root with `bash scripts/dev/adp.sh`. The common launcher rejoins ADP or invokes the selected client on its pinned conversation. Ctrl+D detaches. Never start a second copy. Agents use `python3 -IB scripts/dev/supervisor.py` for local tracking. Never call the operator launcher to inspect or open a plan. A client argument applies only when starting a stopped ADP. The session owner remains unchanged.
3. For Claude keep exactly `thread`, `model` and `effort` in private `claude-lead.json`. Check the actual model and effort after a completed turn. Use `python3 -IB scripts/dev/claude-profile.py check`, then `prepare` only for a new approved profile. See [managed links](../../docs/links.md#managed-local-profiles) for the launcher binding and local enrollment policy. Keep standby bindings intact. A trust prompt belongs to the operator.
4. Record the approved transfer as a named plan with `handover` in scope, outgoing `holder` and `transferTo`. Require an independent recovery from committed files. Reconcile local changes, pending work, explicit decisions, tests, client readiness and the phone link. Retain the old holder if readiness fails. Commit the checkpoint and all intended changes first. Run `python3 -IB scripts/dev/supervisor.py snapshot PLAN` on the primary checkout. With staged changes, deletions or indirect files, first reconcile them without discarding work. This creates a private, numbered backup and file manifest in `local/supervisor/PLAN.files`. Keep that backup protected separately from the checkout. Compare paths and hashes before restoring anything, and restore only to a new location. Ignored files and volumes require separate backups. Record the verified receiving thread in `targetThread` and the private acceptance evidence in `readiness` before closing. Publish and verify the tracked handover on main. Stop other supervisory actions and archive the private record as `PLAN.closed.json` in the primary supervision directory. Ensure there is no active plan in any supervised checkout.
5. The outgoing holder runs `python3 -IB scripts/dev/supervisor.py transfer codex claude AF` from its native process for AF only. The command serializes transfer, checks both bindings, the closed record, the committed checkpoint and remote main. Confirm the new holder with `python3 -IB scripts/dev/supervisor.py status`. A reverse transfer uses a new approved plan and checkpoint, with the two roles reversed. Never reuse this example as an approval. A transferred role does not reopen a plan.

Run `python3 -IB tests/handover.py`, `python3 -IB tests/test_mcp_client.py` and `python3 -IB tests/authority.py` in a clean checkout. Use separate checks for live client access. Keep the primary and isolated active records aligned. A missing primary record, stale copy or wrong caller blocks supervised actions. Codex uses its thread environment for read-only verification. Commit, publication, transfer and operational actions also require visibility of the corresponding native ancestor and thread argument. Claude Code uses the matching ancestor executable and session argument. An isolated process namespace may hide the ancestor. Use a scoped approved host invocation. A transfer receipt reserves a plan once. After a crash reconcile receipt and holder before any further action. Recheck these assumptions after client updates.

## Minimum duration

For a plan approved with this option, put `"minimum":{"minutes":180,"delivery":11,"opening":12}` in the private scope before its digest is frozen. Use the actual positive minute count and the last two one-based lot numbers. Record the original GO timestamp in `review.started` once. The scope remains unchanged. See [planning](../../docs/governance/planning.md#optional-minimum-duration).

Run `python3 -IB scripts/dev/evidence.py` before each new start and after resuming. Finish the active lot first. The command displays the next eligible lot and the untouched lots to carry forward. A second check under the handover lock rejects a start if the threshold was crossed while deciding. Use the regular start and finish commands below, including for delivery and opening. During delivery recheck previous criteria on the integrated revision and append fresh proofs without reopening those lots. Only an explicit operator exemption permits `python3 -IB scripts/dev/evidence.py waive-opening PRIVATE-DECISION-REFERENCE` after delivery. Verify its origin independently. The script checks order and presence of the source, not consent itself. The publish check covers delivery and all engaged implementation lots. Close and suspend also require the final opening or the recorded waiver. No switch is needed for plans without a minimum.

## Supervisor scope

For a keyboard GO on a mobile proposal, follow [closing a request](../../docs/agent.md#closing-a-request). The optional private field `keyboard_card` is an object containing exactly `contact` and `message_id` from the matched card. This path requires the mobile scope. The opening script saves `card_receipt_request` for reconciliation and sends the resolution after local activation. An unavailable link leaves an explicit warning. Only a verified receipt establishes remote closure. See `tests/authority.py` and `tests/access/resolution.php`.

After the operator approves a named plan, write a private mode-0600 `local/supervisor/PLAN.pending.json` in the primary checkout. Use a new plan identifier. Open it from the holder with `python3 -IB scripts/dev/supervisor.py open PLAN`. This creates `active.json` under the handover lock. Never restore an old GO or create a competing active file. Copy this active scope privately to each isolated supervisor clone. Use separate clones for assignments, never linked worktrees sharing Git configuration. Record `holder` matching the private holder file, `plan`, candidate `version`, full starting commit `base`, `approval` equal to `GO`, the source and time in `evidence` and an array of approved action names in `scope`. Run `python3 -IB scripts/dev/authority.py ACTION` before each lot. Check the actual conversation. The record is a reminder, not proof of consent. The tool cannot decide whether a change belongs to a lot.

After acceptance set `verified` to the full tested HEAD. In supervised checkouts the pre-push hook checks `publish` and the outgoing commit, requires the separate `tag` scope for new tags (each named with its full commit in the `tags` object of the approved record, already on remote main, never moved or deleted), and the Forge controller checks `deploy` for service changes. Configure `core.hooksPath` as `scripts/dev/hooks`. Preserve the directory and archive the active file privately on suspension or closure. Ordinary contributor checkouts have no supervisor directory.

### Continuing a blocked delivery

While delivery is open, correct and reassess the failed result under the
same authority. Keep its failure in the journal. If a legacy journal has
already advanced past a blocked delivery, preserve the original active
record. A later mobile GO for a revised scope can explicitly resume the same
candidate. Check both decisions in the conversation first.

Use a distinct private execution name formed from the card key, `-V` and the
new version. Prepare its pending record and frozen scope as for an opening.
Include the dependency list, the original one-page mobile decision and
proposal in `approval_receipt` and the [resumption fields](resumption.py).
Bind the old execution name, baseline digest, full candidate commit and
digests of its event and clock files. Stop any running checks first.
From the holder's primary checkout run
`python3 -IB scripts/dev/supervisor.py resume EXECUTION CLEAN_CHECKOUT`.
Verify the active execution and carried accounting before copying the record
to each participating clone. Keep the superseded record and old receipts.
After interruption check the active name first. If still old, retry the same
pending record only after reconciling any conflicting file. If new, resume
the journal directly. Never reissue a decision. See [cases](../../tests/evidence.py).

### Acceptance ledger

For an editing plan prepare a private mode-0600 `PLAN.scope.json` beside the pending record. Include the approved `card`, `source`, `go` and `criteria`, one nonempty object mapping distinct requirement keys to descriptions per lot in order. Include [dependencies](../../docs/governance/continuation.md) for all new plans with three or more lots. Set the pending record's `baseline` to the SHA-256 digest of the scope file. Keep the primary directory authoritative in isolated clones. A digest detects divergence and cannot establish approval.

At intake and after interruption use [decision memory](../../docs/governance/decision-memory.md). At startup check the [independent monitor](../../docs/governance/monitor.md). Use [test cost](../../docs/governance/test-cost.md) and [impact selection](../../docs/governance/impact.md) at each development. Reproduce the offline interruption with `python3 -IB tests/test_incident.py`.

Run `python3 -IB scripts/dev/evidence.py` in the primary checkout. Use `start N` and `finish N` with one-based lot numbers. Record observations during work. For a reviewed proof file in the same private directory use `passed KEY FILE` on its exact committed revision. The proof contains `revision` and a `cases` map keyed by requirement, each with `passed: true`, a precise test or observation reference in `source` and distinct concrete `success` and `refusal` observations. Preserve referenced files. For `blocked KEY` or `failed KEY` provide one JSON object on standard input containing impact, remedy, owner and check. Recheck after changes and append the new outcomes before finishing lots. With no arguments the script summarizes coverage and elapsed time.

If a revision changes after a lot ends, use `reopen N`, revalidate and finish again. This preserves the first interval. Record the [effect of the changes](#checks-by-impact) in `review.impact`. For a tested delivery set `review.matrix` to the release matrix JSON path relative to the primary local directory, `review.matrix_digest` to its SHA-256 hex digest and `review.checks` to its exact suite map. Later failures or interruptions of those suites in either checkout invalidate the result.

Use [the approved outcomes rule](../../docs/governance/planning.md#approved-outcomes). Delivery still needs every existing authority check. The release hook checks proof references and revision, not the truth of a manual observation. Run `python3 -IB tests/evidence.py` for success and refusal examples.

## Gateway availability

The [Forge gateway](../../docker/nginx.conf) keeps the [SH fallback](../../docker/maintenance.html) and [Android association](../../docs/android.md) available during application replacement. The [deployer](deploy.py) stages the committed nginx configuration and fallback plus the association derived from the pinned public certificate. Each distinct set has its own directory under private `local/forge/gateways/`. Only the configuration file and the public subdirectory cross read-only mounts. The copies are readable by the gateway even under a 077 checkout umask. Checkout and secret permissions stay unchanged.

Before starting or replacing the gateway, the deployer runs the [Compose service](../../docker/compose.forge.yaml) `gateway-check` once with the same pinned image, user 33:33, temporary storage and read-only inputs. It checks all three files for readability and runs `nginx -t` without network, published ports, image storage, credentials or dependent services. The pinned image must already be present. A failed check leaves the previous gateway and its files in place. Correct the input or missing image before retrying. Preserve any unexpected entry for inspection. After a successful check, a full switch checks the running gateway's reads before stopping the application. Gateway replacement can still briefly disconnect clients. Production routing and external sign-in remain separate.

The fallback covers gateway-generated 502 and 504 errors. Navigation by GET to the hub root, `/app/` or `/app/access` receives an uncached 503 document. The same failure on API, MCP, refresh or submission requests gives an uncached 503 JSON error. No upstream retries. Application replies, including errors, keep their original status and body. A gateway error cannot establish whether a submitted operation was accepted.

For code-only switches the [deployer](deploy.py) uses empty timestamp markers for the current and next two 100-second windows. Normal completion or failure clears them. After an abrupt interruption the signal expires within 300 seconds. A long code switch can outlive that signal. A [full migration](../../docs/forge-migration.md) keeps a separate empty marker through interruption and verified recovery. A missing or expired signal shows a connection failure. The visible page checks the manifest every three seconds after a failed read. A matching manifest response from the application passes its database recovery gate and triggers a new read of the same URL with its query and fragment. This proves neither authorization for that page nor the outcome of an earlier write.

With the project nginx, Node and Playwright installed, run `python3 -IB tests/maintenance.py`. The [isolated test](../../tests/maintenance.py) simulates Compose and a read denial, rejects a syntax error with the local nginx parser, checks that the original server stays reachable, then exercises SH and [browser recovery](../../tests/maintenance.cjs) on loopback. Run `python3 -IB tests/release.py` and `python3 -IB tests/android-check.py` for switch and association regressions. After an authorized Forge delivery check the [anonymous association](../../docs/android.md) and manifest through the actual gateway. The deployer requires a bounded manifest response with both `id` and `start_url` equal to `/app/`.

## Managing the running service

Run from the serving checkout. Output never contains message text, identifiers or device names.

| Command | Purpose and limits |
| --- | --- |
| `forge.sh sessions` | Live sessions with state, sharing, options and end of access |
| `forge.sh queue` | Messages waiting for a session, remaining time and the reason observed now |
| `forge.sh extend "SESSION" [--apply]` | Preview, then extend phone messages never handed to that session, at most a day after acceptance. Refuses an ambiguous name. Leaves a receipt |
| `forge.sh quota` | Background reader state and last provider readings |
| `forge.sh backup` | Encrypted copy of the database under `local/forge/backups`, read back before success. Images and keys are separate |

`extend --apply` and `backup` need the matching scope in the active plan, or a dated operator instruction in the private, owner-only `local/supervisor/standing.json`, for example `{"extend": "Operator, 25 December 2026"}`. Sharing remains the person's choice in the app and has no command.

### Capacity recovery

Use `python3 -IB scripts/dev/quota.py wait codex PLAN` or `wait claude PLAN` in the active primary checkout as a blocking step **before** the next job. Start it while the client can still wait. A reading at 99% used or higher holds that caller. A fresh reading below the cutoff for all observed windows lets it proceed once. Missing measurements cannot establish renewal. Closure, transfer or a changed approval stops the wait. For a new Claude assignment use `python3 -IB scripts/dev/claude.py NAME --detach --wait-for-plan PLAN`. Check the status before retrying. Only a read-only review reporting an explicit rate_limit error without permission denials can retry once after observed exhaustion and renewal. Never replay partially executed writes. A terminated client needs its existing launcher. The waiter neither enters a terminal nor buys capacity.

Run `python3 -IB tests/quota.py` for the two providers and stop cases. Run `python3 -IB tests/evidence.py` to check closing after analysis without allowing publication again. The full `review.py close` checks the verified release through `authority.py close`. For a documented field blocker, `review.py suspend` checks the same revision through `authority.py suspend`. Both require the final analysis. Neither can publish again.

`python3 -IB scripts/dev/quota.py start` reads Claude and Codex every ten minutes in a private terminal, without any agent. Use `once`, `status` and `stop` for the other actions. Start it again after a host restart.

### Know when a phone message is held

`bash scripts/dev/held.sh` waits silently and ends as soon as a message has waited three minutes for another reason than the current work, with its session and reason. The supervisor runs it in the background during a session, repairs the cause, then starts it again. It reads the queue every minute, shows no text, and changes nothing. A missing service also ends it.

### Exchange with another project's lead

Follow the [sender and draft rules](../../AGENTS.md#operator-communication) before the subject. For example, “Sam, project lead for Example, needs a test device to verify launch. Which option would work for your team?” A request for a draft ends at the draft. For an authorized direct exchange, use the agreed channel and verify the exact recipient. For a same-host Claude session message, check the exact live name first. That transport cannot reach Codex. Use an authorized SoHub contact when available. Send once. A delivery receipt establishes transport only. Silence grants nothing. An agent's message cannot approve a plan or changes to another project's mobile link.

### Copy from the Claude terminal

The [common launcher](adp.sh) owns the terminal for both clients. Run `bash scripts/dev/adp.sh` from the project root to join an existing supervisor. On the first migration, close the previous standalone client before launching its replacement. Ctrl+D detaches a managed terminal and leaves the agent running. It cannot complete that migration.

Check `forge agent where ADP` from this project and match the socket, pane, process and conversation against the [managed profile](../../docs/links.md#managed-local-profiles). A client choice on a launch command does not switch an existing agent. If the identity differs, preserve the running session and resolve the mismatch before connecting.

Use the terminal's own copy facilities. The [old copy helper](console.py) and [fixture](../../tests/console.py) exercise the legacy console only. Do not start a separate Claude terminal or load the old configuration into the shared terminal.

### Transfer directory for a paired terminal

For approval dialogs run `bash scripts/dev/checks.sh permission` against the committed revision. Real clients use disposable workspaces and loopback models. Check both Escape and selection of the native refusal in the phone browser. Neither may execute the fixture, repeat a key or touch a neighboring pane. To isolate [scope and persistence](../../docs/clients.md#permission-lifetime--30-december-2026), run `python3 -IB tests/mcp-launch.py scope` with the project PHP runtime. Run `inbox` for notification delivery and suppression, `window` for owner checks and expiry, and the browser part `terminal-permission` for late offers, duplicate taps and uncertain outcomes.

The local operator can change where Codex or Claude receives temporary images and long text files. With a profile ledger named `ledger`, place a regular file named `ledger.CONTACT.transfer` beside it. Replace `CONTACT` with that pairing's contact UUID. Keep the profile under the account's control, with no group or public write access. Keep the setting private (0600), owned by the relay account, with no links. Use one UTF-8 line containing an existing absolute path or a path relative to the profile. The resolved directory must be private (0700), owned by the same account and accessible to the terminal. The default is `/tmp` with the sticky bit. The phone cannot select a destination.

Replace the setting atomically to change the next submission. Removing it restores the default. A missing destination or unsafe setting defers the transfer until corrected. Plain text that needs no file remains available. The [relay](../../src/Link/TransferDirectory.php) resolves one absolute destination before downloading the first attachment and uses it for the group. Leave the old directory in place until the previous turn ends. Cleanup after a relay restart checks the original directory, private file identity and contents. Replaced files and older checkpoints without ownership evidence require local inspection.

Run `php tests/transfer.php` to check two contacts, a configuration change during a transfer, cleanup after restart and refusal of unsafe destinations.

On 29 December 2026 both Codex CLI 0.180.0 and Claude Code 2.1.358 forwarded native MCP image content to a local test model. Claude also wrote a separate client-managed image under its own tool results and annotated the response with its location. Deleting a relay transfer does not delete the client's copy. Keep client storage private. For a terminal cue too long to include local paths, the relay refers to the image IDs through `sohub_message` and `sohub_photo` instead.

Use `bash scripts/dev/checks.sh pictures` for the integrated journey. It adds policy and routing tests, including private MCP access to an active picture through both terminal clients with a local model. Check for `sohub_photo` by name on an already running session. Publishing code alone cannot change an inventory loaded at startup.

### Load a new delivery observer

A relay-only reload leaves the Python supervisor running. For a registered Forge profile with an outdated supervisor use `python3 -IB scripts/dev/reload-supervisor.py check NAME` and then `python3 -IB scripts/dev/reload-supervisor.py apply NAME` from the serving checkout under the continuity scope. The guard must already be running. This operation interrupts one verified managed supervisor for normal recovery. An anonymous turn buffer, a pending submission, a changed target or a missing recovery frame stops the operation. Check each contact, relay and heartbeat before moving to another profile. On an uncertain result use [the diagnostic](../../docs/relay-check.md) first. Never stop the client or start an additional registration. Run `python3 -IB tests/links.py` and [the observer exercise](../../docs/link.md).

### Replace a relay without a new approval

A normal termination of `scripts/link.php` closes the pairing. To load new relay code, run `python3 -IB scripts/dev/links.py reload NAME`. It refuses a recent submission, interrupts only that relay, and succeeds when the supervisor has recovered the same contact, deadline and pending answers. `links.py list` reports a relay older than the installed code.

After a session is closed from the phone, `python3 -IB scripts/dev/links.py start NAME` offers it again. The phone continues the same thread when the name and conversation are unchanged.

## Specification audit

Follow [specification maintenance](../../AGENTS.md#specification-maintenance) and the [entry format](../../docs/guides/evolution.md). Run each command from the checkout being reviewed.

- `python3 -IB scripts/dev/specs.py --base REV` compares the working tree with the commit immediately before the lot. Use the plan base again for delivery. Without `--base` the comparison starts at HEAD and misses earlier commits. Use a clean checkout of the reviewed revision for final verification.
- `python3 -IB tests/specs.py` runs positive and negative checks in disposable Git repositories.

The audit reads the documentation index, specifications and guides. Use simple inline Markdown links with relative paths and plain heading fragments. It checks local destinations, domain indexes, entry fields, uniqueness, lost IDs and replacement chains. It includes new non-ignored files. Commit needed files before relying on a fresh checkout. External destinations, arbitrary Markdown syntax, raw private sources and actual behavior remain outside this check.

Inspect the printed code and configuration changes even if the command succeeds. Record the [review](../../docs/guides/review.md) or a reason for no specification impact. Compare requests received since the baseline with the private record. The script cannot detect a need never entered or prove that a status change was justified. It runs on demand and grants no authority.

## Repeatable checks

The impact map binds feature discovery and denials to `feature-api`, progress
and recovery to `work-client`, account layout to `account-page` and field
dictation to `spoken-input`. Trace their transitive consumers before selecting
checks. For a speech asset registration the shared HTTP adapter admits only
the exact insertion and an optional version change. Broader edits need a new
impact analysis. A full account browser check covers structural style changes.
The reviewed patch digest uses full Git object identifiers. Local abbreviation
settings and clone size therefore cannot change it for the same diff.

The `session-mcp` group exercises [relay recovery](../../tests/workstation-exchange.py).
After a break between emission and acknowledgement, restart from the saved
receipt. Repeat only the original proof. Refresh progress independently and
reject a reminder tied to a superseded report. These checks cover protocol
recovery. They cannot establish that an external assistant rendered the message.

For a resumed delivery, the [fixture owner](fixtures.py) initializes a local
database template in the private source pool once. Only matching source
copies can use it. Each test group starts its own copy on a distinct Unix
socket. Migrations, seed data and connection state never return to the
template. Restore exercises and single-group runs stay independent.

Under pressure, inspect the current run's phase, receipt and scratch directory.
[Runner checks](../../tests/test_budget.py) distinguish an interrupted process
group from a late browser profile write. The owner stops its group before
removing its own profile. A hard kill of the owner or a detached database can
still leave resources. Identify the owner and database state before any cleanup.
Never sweep a shared temporary directory or retry an uncertain delivery.

The `foxie-api` group runs the [private conversation journey](../../tests/assistant-journey.py)
against disposable PostgreSQL data through both HTTP handlers. It uses no
provider or network account. Reuse its lost-response case before live qualification.

Use `bash scripts/dev/checks.sh interactions` for the working copy's form schemas, launch behavior, draft continuation, uploads, agent actions and receipts against disposable PostgreSQL. `bash scripts/dev/checks.sh browser` includes the corresponding rendered flows. For a narrow observation set `SOHUB_BROWSER_ONLY` to an entry from `tests/access/browser.cjs`. Archive checks use the committed revision.

After GO, run one command per step. See [model use](../../docs/governance/effort.md) for private settings, authorized mobile alerts and reconciliation.

| Command | Result |
| --- | --- |
| `python3 -IB scripts/dev/work.py prepare` | From a clean approved baseline, create the private work checkout once. Stop if it already exists. |
| `python3 -IB scripts/dev/work.py audit` | In the work checkout, check changed paths and headers since the approved base. Review removals and content separately. |
| `python3 -IB scripts/dev/work.py work` | After committing, wait for the selected suites. Inspect the private summary under `local/checks/`. Use `release` or `stable` for the corresponding matrix. This command never publishes. |
| `python3 -IB scripts/dev/effort.py` | In the primary checkout, show observed totals and gaps without reading message content into the report. |
| `python3 -IB scripts/dev/budget.py preview` | Compare with the approved plan budget locally. |

Exercise [ordered mobile messages](../../docs/protocol/batch.md) with `php tests/terminal-batch.php` and `php tests/access.php --batch` in the disposable database environment. The first checks native handoff and locking. The second covers server correlation, rejection and the combined image and plan. Both run in the release matrix. For the mobile scenarios use the `archives` and `guided` browser parts.

For continuous directory, inbox or history changes run `bash scripts/dev/pressure.sh run` with the project PHP runtime, dependencies, psql and a locally available PostgreSQL 18 image on rootless Docker. It uses a disposable, networkless database on a private socket with one CPU and 512 MiB. Never run the load on an installed database. Two application processes each perform 50 openings. Reject missing or misordered messages, loss of a backend, recovery or a retained revoked segment. Compare peak cgroup bytes and per-reader times across runs on the same host.

Use `bash scripts/dev/pressure.sh explain` separately to inspect planning memory, execution time and temporary blocks on one opening per reader. Instrumentation affects the workload. The application limits join reordering within each transaction, computes authorized session membership once and bounds recent candidates per direction before loading content. Recheck both the common page and filtered reads if these constraints change.

### Checks by impact

Both supervisors review the complete diff from the approved base through the clean candidate, including deletions, moves and consumers. Use `python3 -IB scripts/dev/matrix.py plan release` to preview the selection. Run `python3 -IB scripts/dev/work.py release` for delivery. Explain the effects, relevant checks and exclusions in the private `review.impact`. Confirm them in the [independent review](../../docs/governance/lot-review.md#review-a-branch). The gate checks for a nonempty explanation. The reviewer verifies its meaning.

| Changes | Required evidence |
| --- | --- |
| Documentation alone | No tests. Inspect the sources, links, wording, affected requirements and counterexample. Keep the path audit, specification audit, independent review, approval, version and [ledger](#acceptance-ledger). Record `review.checks` as `{}` and omit `matrix` and `matrix_digest`. No deployment. |
| Recognized supervision scripts or their tests | `tooling` runs the offline Python groups and checks the runner syntax. This includes editing the executable checks launcher without changing its mode. |
| Only the phone browser scenario | `browser-phone` uses the real browser fixture with exactly the phone case. Combine it with tooling for a mixed change. |
| Web stylesheets | Web and phone archives, plus tooling for a mixed tooling change |
| Other application changes | [Contract review](../../docs/governance/impact.md#before-execution) before running tests. Bind the rationale and affected consumers to the approved revision. |
| Empty or uncertain scope, including hidden configuration, links and executable modes | Full selection. An invalid base or dirty candidate stops delivery. |

The [selector](matrix.py) accepts ordinary non-executable Markdown under docs and notes, the root README and the two development guides. It excludes hidden paths, agent instructions and operational inputs. The [delivery gate](evidence.py) recalculates the selection and verifies proof identities. A focused application delivery requires the reviewed API and version checks, every other affected contract and separate deployment authority. Stable checks retain the wider policy.

Release and stable runs share an advisory lock on the supervisor checkout, identified by `sohub.supervisorRoot` in isolated clones. A competing run stops before any suite starts. Wait for the first result.

### Release check cost

1. Preview the selection. Record cumulative active development and test preparation separately with `python3 -IB scripts/dev/check_time.py set DEVELOPMENT --preparation PREPARATION` in seconds. Count delegated effort once by contributor.
2. Use [work.py](work.py) and [checks.sh](checks.sh). All supervised clones share one clock. Investigate long execution and excessive preparation. Elapsed machine time alone never disqualifies a check.
3. Run `python3 -IB scripts/dev/check_time.py report` after each development. Follow the [cost review](../../docs/governance/effort.md#development-retrospective). Preserve failures and identify the remaining evidence.

The clock covers the managed test processes, including manifest checks, failures and retries. Account separately for direct fixtures and any extra test preparation outside those processes. Inspection of sources, provider counters and private evidence does not exercise the application.

Across revisions only an isolated change to `tests/access/phone.cjs` can retain the original proofs of independent client, terminal, outage, console, restore and tooling groups. The source must be an ancestor with unchanged other tracked inputs, context and log identity. A more recent failed or interrupted attempt invalidates reuse. Browser evidence cannot cross this change. A different scope, changed dependencies or unavailable observations require fresh evidence.

For an approved repeat of the same candidate, use `python3 -IB scripts/dev/work.py release` in the same checkout. The private summary records new direct proofs, input status and inventory time in milliseconds. Stable inputs permit saving a proof for each direct success still backed by the latest unaltered private log. Missing observations or changed inputs prevent saving proofs. A change during reuse stops acceptance. Investigate an unexpected zero count before repeating an expensive run. Do not copy or manufacture proofs.

Composer can update package access times even in offline read-only mode. This changes inode status time without changing contents or modification time. The [archive and client installer](renewal.py) copies the offline package files to a private temporary directory and checks the effective cache path before each install. A link inside the copy or a configuration redirecting it stops the install. Keep sufficient temporary space for the package files of each concurrent suite. The [matrix](matrix.py) still inventories the original cache. It omits `CODEX_TOOL_CALL_ID` from both the effective suite environment and its fingerprint because this launcher identifier changes on every invocation. Thread, session, approval and all other exported inputs remain subject to the existing checks.

The [work receipt](work.py) reports actual attempts, including failed attempts. `suite_seconds` sums those attempts. `retained_seconds` sums the recorded durations of reused checks. Neither is wall time. Compare elapsed `seconds` separately. The [offline exercise](../../tests/matrix.py) selects 13 suites at seven seconds each. One failure and its retry cost 98 suite-seconds. After correction a full repeat would cost 91. Rechecking twelve valid proofs leaves seven suite-seconds of new execution. This example excludes inventory and scheduling time.

The disposable HTTP server has a separate startup deadline. Its loopback check stops when the process exits, backs off between attempts and records setup time. The [browser entry helper](../../tests/access/browser-open.cjs) gives a cold document and its first visible control one [shared deadline](../../tests/access/browser-policy.json). The account, launches, peer dialogues and progress cases log the time to DOM readiness separately from the time to that control. A refused navigation fails immediately. Apply the document deadline to the sign-in reload. Capture standalone and signed-in cards separately with their own rendering limit. Keep per-action and API timeouts separate. Check the helper with `node tests/browser-health.cjs` through the project runner. A successful timing sample cannot replace the assertions on the real screen.

Between application starts the scheduler reads Linux pressure averages over ten seconds when available. It allows one application suite if CPU contention reaches 50%, full memory stalls reach 5% or full I/O stalls reach 20%. These scheduling thresholds are heuristics. Existing work can finish. Missing signals impose no extra wait and the default remains at most two application suites. Use `python3 -IB tests/matrix.py`, `python3 -IB tests/test_work.py` and `python3 -IB tests/evidence.py` for offline regression checks.

A [resumed delivery](../../docs/governance/test-cost.md#resumed-deliveries) reserves each group before starting it and reports a failure on the first attempt. Correct the cause before resuming.

The matrix runs each terminal suite alone, then up to two application suites at a time. Three concurrent client checks failed on r37 and passed alone. Check the sequence with `python3 -IB tests/matrix.py`. Terminal suites already start parallel clients. Keep the Android build separate on a constrained host. Use recent recorded durations to estimate the run. Rerun real clients for changes to the relay, connection method, peer adapter, client version or the terminal, peer and channel scenarios themselves. A matching client record on the exact candidate keeps those suites selected for verification. Only the [latest valid evidence](../../docs/governance/changes.md#29-december-2026--resuming-release-checks) can skip actual execution in a repeated release run. `matrix.py work` runs only what the changes touch, during the work and never as proof of a delivery. `matrix.py stable` adds the long endurance. `matrix.py plan MODE` prints the choice without running it. A suite that fails runs once more alone and is named in the result. Correct an unstable case, never ignore it. Run the five-client terminal exercise alone before any overlapping suites.

From the checkout under test, use `bash scripts/dev/checks.sh ACTION`. The runner loads the optional private runtime, resolves Playwright once, creates isolated PostgreSQL clusters when needed and retains private exit records and screenshots under `local/checks/`. It requires the existing local tools and a populated Composer cache. No Forge services or real model endpoints are used.

| Action | Source and outcome |
| --- | --- |
| `status` | Working tree, assignment states and latest ten test summaries, including run IDs |
| `review NAME` or `log RUN` | Completed review or last 40 lines of one run |
| `window` | Same-device thread continuity, history bounds and withdrawal against the working tree |
| `browser` or `account` | Current checkout including local edits, using its own installed dependencies |
| `archive` | Full acceptance on committed HEAD |
| `terminal` | Committed Codex foreground child, busy queue, drafts and safety guards |
| `codex` or `claude` | Committed mobile renewal exercise with HTTPS, images and a synthetic model |
| `outage` | Committed discovery outage, simulated push and revocation |
| `console` | Launch command, then mouse copy and wheel through two real nested tmux with the real Claude client |

Use separate processes for independent exercises. Wait for the end record and verify the revision before attributing a result. An interrupted launch or an incomplete log is inconclusive.

For legacy Codex history on the development host use `python3 -IB scripts/dev/history.py check COUNT` with the independently verified number of earlier messages. It matches unique original user events to transmitted ledger records, live process identity and server attempts. `apply COUNT` requires approved history work and a verified deployment. It inserts only missing thread associations in one transaction, checks the resulting viewer projection and refuses conflicts. The host, source phone, actor and organization must match. It never outputs transcripts or identifiers. Rerunning the same operation is safe.

### Review evidence

Run `python3 -IB scripts/dev/review.py plan` before proposing work, `work` in the working checkout after each lot, `release` before publication and `close` before archiving the approval. These commands read private records and report counts without prompts. Keep the private approval's `review` object with the original `started` Unix time, `minutes` range, `alternative`, `observation`, `independent` review outcome, tested `counterexample` and full reviewed `revision`. The publication and deployment checks require the four written findings for the verified commit. Update the review after changes. Keep outstanding items in `follow_up`. Mark a closed record `resolved` only after all such items have evidence or a recorded disposition.

The timing alert compares successful deployments of the same kind after at least three examples, using the last five and flagging elapsed times above 150% of the median. Treat this as a signal to investigate. The service replacement and build checks apply to every code-only delivery, including the first one.

### Unattended work

Run `bash scripts/dev/checks.sh status` in the same process namespace as the launcher. An active process must match both PID and Linux start time. A stale record means the runner disappeared or the PID changed. An incomplete one lacks usable identity information. Unverified means the process namespace differs or is unknown. Recheck from the host if the sandbox hides processes. A completed review still needs inspection of its result and diff. Never retry by status alone.

For each supervised closure, record successful final-revision exercise durations in seconds under `review.checks` by exercise name. The next planning review reports medians of up to five recent successes. For parallel runs budget elapsed time using the slowest concurrent path and include setup separately. The release comparison excludes unfinished tracked changes, which remain visible during work.

### Diagnose delayed chat

Run `bash scripts/dev/forge.sh receipts` to separate time before the first attempt, terminal submission and correlated replies. Aggregate classes include untouched, deferred, exhausted and transmitted without a reply. The order report groups waiting messages by the exact source, target and instance, using the earlier-entry rules in HostLink. A blocked message can have several earlier entries. Ages start at acceptance. A missing reply or an old observation cannot establish an earlier terminal state. The query is read-only, time-limited and prints no message, client or device identifiers. See [profile maintenance](../../docs/links.md#replacing-an-observer-during-a-local-task) and verify the terminal independently before any switch.

### Agent routing

- At launch, include the output of `python3 -IB scripts/dev/agent.py startup` in the agent instructions. See the [guide](../../docs/agent.md). The development connectors also introduce the mobile channel directly. A first-use check and confirmation record a local routing exercise only. The publisher requires a matching ancestor, verified foreground client, live paired socket, original contact and unchanged guide. In an isolated process namespace the check can fail. Do not select a different profile or copy a credential.
- For a completed additional Codex Bash profile, run `python3 -IB scripts/dev/links.py check-completed NAME` and then `upgrade-completed NAME`. Use `check-upgrade NAME` and `upgrade NAME` only for a single verified follow-up. For the primary profile use `python3 -IB scripts/dev/forge-link.py check-upgrade MESSAGE` and then `upgrade MESSAGE` on a verified active text turn, or use `completed` after completion. Check authorization, registration, exact deadline and original recipient on both sides. A lost handover requires inspection before taking another action.
- Run `bash scripts/dev/checks.sh activity` for message milestones, duplicate and foreign evidence, session activity and budget checks. Run `python3 -IB tests/agent.py` for routing isolation. The complete archive includes both.
- Run `bash scripts/dev/checks.sh recovery` in the isolated candidate for the [original delivery matrix](../../docs/governance/acceptance.md#recovering-an-original-delivery). Use the same CLI and loopback prerequisites as terminal tests. It checks server access, the standalone adapter, interrupted attachment reads and both native readers. Run the browser case `session-sheet` separately for the sender. A focused check cannot replace the release suite.

### Cross-conversation qualification

Run `bash scripts/dev/checks.sh inbox` for late receipts, unopened markers, revoked access, alerts and notification activation. Use `remote` for one browser round trip and `endurance` for 20 switches, 180 for a stable version, with a synthetic inbox and matching names. The exercise keeps its draft, loses one acknowledgement and checks receipt identity and access withdrawal. Repeat on the accepted revision. A synthetic browser or push event cannot establish Android notification delivery.

Use `python3 -IB scripts/dev/agent.py status` in the paired foreground client before an extended remote session. It reports whether the current foreground process and publisher match and whether the separate routing check is current. No message is sent. A sandbox hiding the parent process cannot confirm the channel. The ordinary final reply uses the connector automatically. An unconfirmed check never authorizes selecting another contact.

### Driver recovery checks

Run `python3 -IB tests/driver.py` for pre-registration failure, two consecutive restarts and refusal on expiry, changed clients, incomplete state or a different socket. Use `bash scripts/dev/checks.sh codex` and `bash scripts/dev/checks.sh claude` on a clean revision. Both exercise the real supervisor through `tests/reconnect.py`, terminate only a disposable driver, verify a single unrevoked binding, then continue exchanging messages. Check for the same-contact marker before relying on a successful run. Status alone does not establish a phone receipt.

On a long approved mobile task, follow [the session guide](../../docs/agent.md). After confirming the exact local route, use `agent.py start` with the contact, request UUID and UTC expiry. Supply the objective then the estimate on separate lines. The publisher uses MCP. It never writes terminal input or replaces automatic final answer routing. See `tests/agent.py`, `tests/driver.py` and the Codex and Claude renewal exercises for the refusal and crash cases.

### Live continuity checks

Run `bash scripts/dev/checks.sh terminal` for both real CLI editors with isolated model fixtures, including wrapped drafts and interrupted pastes. Run `bash scripts/dev/checks.sh window` for pairing extension, changed ownership, child failure and controller handover. Use `browser` for report widths, source copy, thaw and history. Use `inbox` for late receipts and notification wake checks. A code deployment and an active host controller upgrade are separate observations. Verify [continuation](../../docs/link.md#automatic-continuation-of-a-live-pairing) in each profile without publishing private status or issuing offers.

### Delivery version

Run `python3 -IB scripts/dev/authority.py version` on the committed candidate before the full suite. The publish and deploy checks enforce the same match between the approved version and the client version in that exact Git tree. Run `tests/authority.py` for missing, stale and ambiguous versions. The account suite independently checks the authenticated response header against the HTML. A currently focused editor can defer a page update until the next safe check.

### Stopping a client exercise

The terminal suite includes `python3 -IB tests/interrupt.py`. A private stand-in is stopped mid-run
with each supported signal. Its process and private directory must disappear. The bridge and the renewal launcher share the
same cleanup handler. The renewal launcher gives the bridge 30 seconds to close the terminal on timeout.
A forced process kill cannot run this handler. Check the exact private socket, process, disconnected
fixture server and ownership before intervening. Never stop a client by its executable name.

### AN checks

- The [agent guide](../../docs/agent.md) covers the stdio server started by `adp.sh` for new clients. Test with `python3 -IB tests/test_mcp_client.py` and run the complete archive to cover the local socket, the session credential and MCP. A client already open keeps its existing tools. Avoid relaunching it while handling a turn.
- `python3 -IB scripts/dev/links.py resume NAME` is an explicit request to return an already registered, uniquely bound thread to Messages. It requires the exact foreground client, live private socket, phone, owner, organization and thread. It never grants access. Start, guard recovery and relay replacement keep the filing. A fresh approval from the phone or attaching to the exact active supervisor through the launcher also requests return.
- `python3 -IB scripts/dev/transfer.py --simulate` exercises the real transfer checks with a fixture caller, local Git remote and simulated reply. See [handover](../../docs/design/handover.md) for stale records, rollback and quota limits. `python3 -IB tests/handover.py` separately exercises the hooks and native identity fixtures.
- [Android checks](../../docs/android.md) separate local file, anonymous web and device observations. `python3 -IB tests/android-check.py` exercises the parser without a device. After building, set `SOHUB_ANDROID_TOOLS` to the same SDK and cache root and run `python3 -IB tests/android-launch.py` for the callback fixture. Use `python3 -IB scripts/dev/version-manifest.py` on a full checkout and `python3 -IB tests/version-manifest.py` for its offline history cases and the channel version check. Match the Claude plugin version to the product without the leading v. A change to the terminal capture scenario reruns the real clients, as checked by `python3 -IB tests/matrix.py`. See [component boundaries](../../docs/android.md#product-and-source-versions) and [the mobile acceptance cases](../../docs/protocol/mobile-au.md).
- Watch available space before long suites. Delete only authorized, verified regenerable products. Preserve private credentials, user data, field evidence, signing material and backups. An empty dependency cache requires a network-enabled build before the next offline build.
## Workstation channel

Follow the [installation and enrollment procedure](../../docs/workstation.md#server-enrollment). The authorized deployment owner can inspect a single untrusted receipt with `python3 -IB scripts/dev/enroll-workstation.py --inspect "$RECEIPT"`. Use `--verified-request` only with the receipt and digest obtained independently from the authenticated workstation administrator. No workstation credential belongs on the development host. Run `bash scripts/dev/checks.sh offers` for the isolated transport and enrollment commands with PostgreSQL and `python3 -IB tests/workstation.py` for the offline probe and ownership checks. Neither command changes a deployed workstation.

## Untimed delivery

For [an approved delivery followed by analysis](../../docs/governance/planning.md#delivery-and-opening-without-a-minimum), use `python3 -IB scripts/dev/evidence.py delivery N` instead of starting the penultimate lot with `start N`. The journal checks position, prior dispositions and the absence of a minimum. The supervisor checks the meaning of the two lots against the approved card. Recheck earlier cases at the integrated revision, then finish delivery and open the final lot normally. Only the shipping gate can precede analysis. A missing opening prevents closure.

An extended exercise above 180 switches requires the explicit `SOHUB_EXTENDED_RUN=1` setting in the scheduled job. The setting does not grant approval. Release and stable checks retain their standard counts. Run `python3 -IB tests/evidence.py` for both controls.

## Bounded diagnostics

Read committed spans together, for example
`python3 -IB scripts/dev/diagnostic.py read scripts/dev/work.py:1-10 scripts/dev/effort.py:1-8`.
The header identifies HEAD and the SHA-256 of the requested spans.
Use `--after DIGEST` with the same spans to suppress identical text. A response
over the body limit fails explicitly. Inspect the working diff separately.

For an existing checks.sh run, use
`python3 -IB scripts/dev/diagnostic.py wait RUN --seconds 120` with its exact
printed run name. Wait once for completion or a deadline, without pasting
the log into the conversation. Exit codes 0, 1, 2 and 3 indicate a finish,
failure or invalid input, pending observation and timeout. Investigate the
original run before retrying. This is diagnostic information only. Only
the signed-off matrix and ledger establish acceptance. Never infer success
from silence or send a private log to another client.
