<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# How our working practices change

## 2 January 2027 · Isolate browser checks

After cold starts and interrupted sessions on a busy host the operator
approved reducing browser launches and temporary writes. The lead retained
every standalone and signed-in case with [separate contexts](test-cost.md#browser-fixtures).
Check shutdown with [group supervision](../../tests/test_budget.py) and the
browser groups selected by [fixture impact](../../tests/test_impact.py).

## 2 January 2027 · Charge resumed work once

Repeated setup and automatic retries consumed time without changing the
cause of prior failures. The operator approved [cost reservation](test-cost.md#resumed-deliveries)
before each group during recovery. The lead retained the running case,
the original checks and the separate working copies. Check concurrent
reservation and interrupted work with [the clock cases](../../tests/test_budget.py).
Check preparation isolation and single attempts with [matrix cases](../../tests/matrix.py).

## 2 January 2027 · Keep a blocked delivery open

A legacy supervisor could complete a failed delivery and start the opening.
The operator approved [resumption](../../scripts/dev/README.md#continuing-a-blocked-delivery)
with the existing candidate and cumulative cost. The lead retained historical
journals and added a linked revision for a fresh decision on the same plan.
On that revision, delivery must have current passing evidence before its
finish can be recorded. Check refusal, recovery and replay with the
[delivery cases](../../tests/evidence.py) in the supervisor integration group.

## 1 January 2027 · Focus session checks

For the approved session integration the lead added four
[focused groups](test-cost.md) where the previous release selection needed
the wider archive suite. Existing gates and fallback remain in force.
Check the preferred contracts and exclusions with
`bash scripts/dev/checks.sh supervisor-unit`, then compare the release plan
with the reviewed paths before running it.

## 1 January 2027 · Retain completed groups

After an interruption lost a batch summary, the operator approved retaining
each direct success as it finishes. [Release checkpoints](test-cost.md)
replace in-memory-only accumulation. The parent still checks the final
inventory and the latest attempt before accepting results. Exercise recovery
and a changed dependency with [matrix fixtures](../../tests/matrix.py).

## 1 January 2027 · Reconciliation between plans

The operator reported forgotten work after interruption. The lead found
a logo request linked to a generic title and a missing context request.
The [decision procedure](decision-memory.md) now distinguishes read-only
archive discovery from an active review and replaces substring-only evidence
with a unique clause. [Memory cases](../../tests/memory.py) cover missing
archives, headings and repeated text. A peer still checks the meaning.

## 1 January 2027 · Isolated test scripts

An interactive diagnostic waited for operator input. The operator replaced
direct test commands with [dedicated scripts](test-cost.md#script-only-tests-and-diagnostics)
for both clients. The [tooling group](../../scripts/dev/README.md#unattended-diagnostics)
checks fixed script selection, refusal of inline input and interrupted
process cleanup in [the runner](../../tests/test_budget.py) and
[preflight](../../tests/preflight.py). Review one-off scripts separately.

## 1 January 2027 · Private assistant scope

The supervisor extended the transport and chat selections for the
[approved connection](../spec/decisions-2027-01-01.md#durable-connection).
The earlier projection covered only the foreground bridge. The
[selection](../../scripts/dev/impact.py) now includes the private service,
guided workshop and disposable journey. Check the
[path rules](../../tests/test_impact.py) and run the affected groups from
the [launcher](../../scripts/dev/checks.sh). Real credentials are never
part of the automated selection.

## 1 January 2027 · Retain decisions and target checks

The operator required durable source attribution and recovery after context loss.
Use [continuous decision intake](decision-memory.md) on both clients. This
replaces relying on a chat summary or an unverified handoff.

Preparation effort must stay below development effort. A slow test requires investigation, never an automatic cutoff.
Use exactly three categories for both design and reporting. Unit tests isolate one behavior, integration tests exercise collaborators and functional tests cover observed journeys, including end-to-end flows. Report each duration once or mark missing evidence. Follow downstream consequences of changed contracts. For an unchanged service test the new caller's contract. This supersedes the December interpretation that machine time alone should stop checks.

## 31 December 2026 · Original clock decision (superseded)

The supervisor incorrectly implemented the operator's cost constraint as a hard execution deadline. The [shared clock](../../scripts/dev/README.md#release-check-cost) and [development review](effort.md#development-retrospective) now use the January correction. Keep the 80% warning and the low capacity warning at 20% remaining.

Verify clock admission, interruption and warnings with [the budget fixtures](../../tests/test_budget.py). Check phone isolation and mixed changes with [the matrix cases](../../tests/matrix.py) and evidence retention with [the checkout fixtures](../../tests/test_work.py). A phone-only adjustment must leave the native clients idle. A shared relay change must select them. A prose edit needs no test process.

## 31 December 2026 · Checks by impact

The operator removed tests for documentation alone after an application run for an editorial change. For other changes both supervisors justify tests by the effects on callers and behavior. This replaces the automatic integrated run for every editing plan. Follow [checks by impact](../../scripts/dev/README.md#checks-by-impact) from branch review through closure. Keep approval, decision evidence, independent review and stable qualification.

When changing this policy, use `python3 -IB tests/test_work.py` for real Git moves, mode changes, mixed commits and stale receipts. Use `python3 -IB tests/matrix.py` for selection and fallback, `python3 -IB tests/evidence.py` for interrupted runs and `python3 -IB tests/authority.py` for approval refusal. The [preflight fixture](../../tests/preflight.py) uses temporary client profiles so a bridge installed for a different checkout cannot determine its result. Check the real launch separately before unattended work.

## 31 December 2026 · Establish the need before design

The [operator decision](../spec/decisions-2026-12-31.md#design-practice) clarifies the existing specification maintenance rule for both supervisors and contributors, including changes to existing behavior. No earlier rule is retired. A proposed extra step to find a launched conversation exposed a gap between a working recovery path and the intended everyday path. Apply the [framing questions](../guides/functional.md#frame-the-need-before-choosing-a-solution) before design and the [two-way review](../guides/review.md) before acceptance. Enforcement is by review. Check ordinary listing without another prompt, an ambiguous recipient requiring a decision and a forwarded suggestion that grants no rights. The specification audit covers structure only.

## 31 December 2026 · Separate tracking from launch

The operator reserves the ADP launcher for interactive starts and joins. A routine plan opening previously requested permission for the launch script. Use [supervisor tracking](../../scripts/dev/README.md#supervisor-scope) for status, opening, snapshots and transfers. These commands reuse the same holder and receipt checks. The [handover exercise](../../tests/handover.py) verifies both launcher refusals before activating the unchanged pending record and tests concurrent transfers.

## 31 December 2026 · Keeping valid release checks

Following repeated full runs of one candidate with no reusable proofs, the operator approved investigating verification cost and reducing shared load. This supplements [resuming release checks](#29-december-2026--resuming-release-checks) for both supervisors. The [runner](../../scripts/dev/README.md#release-check-cost) replaces direct use of the shared package cache during installation with a disposable copy. It removes the launcher's per-command identifier from the suite environment. Approval, client identity, the complete effective test environment, file identities and bytes still have to match. An interrupted or superseded result stays ineligible.

The two application slots are a ceiling. On a host reporting sustained pressure, the next application suite can run alone. Terminal clients and retries keep their isolation. Every selected suite still needs evidence. [Matrix checks](../../tests/matrix.py) exercise a stable resume, cache mutation, invalidation and reduced concurrency. [Summary checks](../../tests/test_work.py) reject inconsistent proof counts. A simulated saving cannot predict actual elapsed time.

## 31 December 2026 · Start time belongs to the operator

The operator requested an immediate start and a separate control to defer work. This qualifies the single GO rule only for proposals explicitly offering both times. [Ordinary GO](planning.md#overnight-work) starts now. The optional [GO Nuit](../protocol/plans.md#optional-night-decision) transmits GON. The holder verifies reservation separately. A preview stays read-only. Check [the server](../../tests/access/night-preview.php), [the browser](../../tests/access/review-plan.cjs) and [the MCP bridge](../../scripts/dev/sohub-mcp.py) together.

## 30 December 2026 · Optional complete MCP profile

The operator requested a way to authorize the SoHub session tools as a group. The [administrator procedure](../../scripts/dev/README.md#complete-session-tool-profile) supplements the default launch subset. Earlier guidance describing ordinary prompts still applies without the explicit profile. The [policy test](../../tests/mcp-policy.py) checks file safety and conflicts. The [native exercise](../../tests/mcp-launch.py) checks restart, a denied tool and an unrelated server.

## 30 December 2026 · User intervention and remote evidence

The operator required both clients to spare users unnecessary steps and distinguish reported effects from verified ones. The [shared procedure](../guides/functional.md#when-to-involve-the-user) applies to new and retained steps through design, development, review and delivery. The [Android decision](../android.md#offering-a-download) supersedes offering a mobile download by default with every packaged delivery. Versioning and signing remain in force. The remote evidence requirement extends existing receipt checks to each affected action.

Enforcement is by [review](../guides/review.md). Compare an authorized requested download with an unsolicited version-only rebuild. Check a confirmed effect and a missing target receipt against the [audit situations](authoring.md#situations). The [structure tests](../../tests/test_policy.py) check the audit format only.

## 30 December 2026 · Recovering decisions from the repository

The operator required both supervisors to preserve each request from formulation, including needs without a release. To recover the reasoning after a client change, the [shared rule](../../AGENTS.md#specification-maintenance) adds a current specification, a target limited to differences and [guides by task](../guides/README.md). It supersedes reliance on the release register and scattered notes alone for domain recovery. The register still owns release scope and progress.

At each lot boundary the [audit](../../scripts/dev/README.md#specification-audit) checks links and identifier continuity. Run [its tests](../../tests/specs.py). Review determines whether the source supports a change. Check that a suggestion with no horizon remains a proposal and that delivery of one clause preserves the rest. Reject disappearance of an unresolved ID. A later sketch that conflicts with a standing decision requires clarification before implementing the disputed behavior.

The recovery exercise exposed two limits. An unassigned release can still carry an explicit time horizon. A renamed successor could also make a suggestion look approved. The supervisor added relative horizons and a [decision reference check](../guides/evolution.md#adopt-a-proposal) for proposals in the comparison baseline. This replaces a warning alone in that case. The combined split and partial delivery fixture now runs in core acceptance. Review still checks the decision itself and intermediate revisions.

## 30 December 2026 · Reference recovery

Following a missing long input, the operator required a recovery check for each delivery type. The [acceptance matrix](acceptance.md#recovering-an-original-delivery) defines scope, evidence and refusals. The development launcher groups existing fixtures under `checks.sh recovery`. It includes native readers with isolated providers. Review remains responsible for case coverage and for distinguishing observable transport from actual work.

## 30 December 2026 · Code quality across clients

The operator reaffirmed five existing design principles after finding that some survived only as informal practice. Previously a review could cover all files and criteria while omitting a principle. The [shared rule](../../AGENTS.md#code-quality) now applies to both clients and all changes. The [branch review check](../../scripts/dev/README.md#branch-review) requires an assessment for each principle. Run `python3 -IB tests/branch-review.py` and compare situations S73–S76 in the [writing guide](authoring.md). The holder evaluates the substance even when the report passes the format check.

When a decision applies across lots, trace it from its private source to the shared rule, the review step and a counterexample before closing the lot. During handover, check that both clients reach that rule. A private note alone cannot carry a standing decision.

## 29 December 2026 · A single approval for the night

The operator clarified that [GON](../../AGENTS.md#night-plan-shortcuts) both approves the presented night scope and sets a single 23:00 start. This supersedes the requirement for a separate prior GO. Both supervisors apply the same meaning. The [waiting procedure](planning.md#overnight-work) distinguishes a live turn from a persistent scheduler. The first live sleep exercise resumed after an intervening message with one start. Check S64–S72 in [the blind comparison](authoring.md) and verify that neither duplicate delivery nor early wake creates another execution.

## 29 December 2026 · Progress messages, supervisor actions and the night plan

The operator changed the reporting schedule for all supervisors using Codex or Claude. To keep transitions visible without repeated messages, the [shared communication rule](../../AGENTS.md#operator-communication) replaces the earlier instruction to report at each significant change and within five minutes. Report at each lot start and end, combine adjacent boundaries and otherwise report every 20 minutes, including waits. The [example](planning.md#during-execution-and-at-closure) separates reporting from operator replies, transport expiry and live status freshness. Review message timing manually against the private lot record. Compare [S54–S57](authoring.md#situations).

The operator assigned session action management to the [current ADP](../../AGENTS.md#supervisor-actions) so that an approved transfer keeps the intended services available without carrying a task across bindings. This adds an explicit [catalogue check at handover](../agent.md#supervisor-action-handover) to the existing supervisor transfer. The holder reviews identity and declarations. The [task protocol](../protocol/actions.md#delivery-and-state) checks the revision and distinguishes a fresh claim from a replay. Exercise the matching declaration, wrong binding, fresh claim and lost receipt in [S58–S61](authoring.md#situations).

The operator introduced [PN, GON, EN and AN](../../AGENTS.md#night-plan-shortcuts) for both clients to separate consultation from authority to act. A requested night plan now uses the dedicated **Plan de nuit** action and a [closed preview](../agent.md#plan-previews) instead of an unsolicited approval card. The single explicit GO for changes remains required. Check the [night schedule](planning.md#overnight-work) manually. Live scheduling has no verified acceptance yet. The available-scheduler case is hypothetical. Compare [S62–S69](authoring.md#situations), including missing approval and a cancellation after work started.

## 29 December 2026 · Stable target and nightly studies

The operator chose one stable target for both supervisors so that the completed v1.1 work and subsequent changes can ship together. The [release decisions](../../AGENTS.md#release-decisions) replace the 25 December direction to report v1.1 as the current release. Preserve the earlier counts. Stabilize the `v1.2.0` candidate line (r35 and later revisions) until freeze and skip a separate `v1.1.0` release. The standing repository delegation remains unchanged. Stable publication still needs its own explicit decision.

For each later candidate the operator chose the most significant change since the preceding freeze to determine the target. This adds a selection rule to the existing [delivery numbering](releases.md#delivery-numbering). The holder reviews the classification. The [delivery version check](../../scripts/dev/README.md#delivery-version) compares the approved version with the committed client version. Passing it grants no authority to publish. Compare a fix, a compatible addition and a breaking change followed by a fix in [cases S44–S50](authoring.md#situations).

The operator also required [nightly studies](../../AGENTS.md#nightly-studies) for both supervisors. Previously a quality study could wait for an opening review with the product roadmap covered. The nightly review now applies independently of roadmap coverage. Retain the [opening review](planning.md#opening-review) and existing approval boundaries. Review each night's evidence and priorities manually. Compare a complete review with a skipped topic and an unapproved implementation in [cases S51–S53](authoring.md#situations).

## 29 December 2026 · Evidence for an operator journey

The operator reported that progress was implemented in a moving control instead of conversation history. The existing [systematic review](planning.md#systematic-review) applies to both clients. Checking a component in isolation missed the actual destination. The [mobile scenario](../../tests/access/ongoing.cjs) now enters through the notification fragment, verifies the original request, exercises a second visit during an outstanding refresh and submits localized values. The previous internal event simulation missed two failures. The tests do not establish physical Android behavior. See the [acceptance cases](acceptance.md).

## 29 December 2026 · Repeated session and browser checks

The operator asked for fewer narrowly authorized entry points. Both supervisors can use [the existing launchers](../../scripts/dev/README.md#repeatable-checks) instead of constructing several commands to inspect active relays or exercise selected browser cases. This replaces repeated per-profile and per-case calls for the same diagnosis. It does not change approvals. Check a mixed pair of profiles in [the relay test](../../tests/test_relay_check.py) and a failing second browser case in [the work test](../../tests/test_work.py). The [reconnection test](../../tests/test_reconnect.py) accepts additional verified registrations under load only when the expected reply still arrives.

## 29 December 2026 · Resuming release checks

The candidate check exposed a stale manifest in a hidden directory. The holder added an early [version comparison](../../tests/version-manifest.py) to [the release launcher](../../scripts/dev/work.py) for both supervisors. Compare the web version, the installed plugin and the running channel before long tests. Keep the independent archive check. Test a mismatched version in an isolated copy.

The operator approved retaining successful checks on a repeated candidate run. For both supervisors this replaces rerunning every selected suite after one failure. In the same approved checkout run `python3 -IB scripts/dev/work.py release` again. The [release matrix](../../scripts/dev/matrix.py) still selects the complete set under the usual lock. Its `Reused` line and the [private receipt](../../scripts/dev/README.md#acceptance-ledger) distinguish previous successes from this run's checks. Suite durations describe the underlying exercises. The total describes this invocation.

Only a direct success in a finished release run can supply a private proof. The matrix compares the full commit, local approval record, host, client versions, exported environment, runtime, tool binaries, dependency files and caches before and after the checks. It records digests without copying environment values. Missing observations, changed inputs or a later attempt in either checkout require a fresh check. An input change during reuse stops the run. Review any retry separately. Work and stable runs always execute their selected suites. Historical receipts cannot supply proofs for reuse.

The [delivery gate](../../scripts/dev/evidence.py) checks the selected suite list and the original logs of reused results again. Keep the existing review, approval, device and deployment checks. Run `python3 -IB tests/matrix.py` for twelve successes and a thirteenth suite that must run again. Run `python3 -IB tests/evidence.py` for altered logs, later failures and interrupted attempts.

## 29 December 2026 · Shared host acceptance

The supervisor reduced [release concurrency](../../scripts/dev/README.md) after overlapping clients, browsers and the Android build delayed microphone input and exhausted test request budgets. Both supervisors use one client suite beside one application suite, or two application suites without clients. This replaces four simultaneous suites. Run `python3 -IB tests/matrix.py` to check the limits and retry policy. Keep every selected suite and its result. Check the release receipt for each retry and separate device evidence from simulations. A concurrent turn during the cancellation exercise led to a further restriction. Run the five-client terminal exercise by itself. For the other suites keep the two lanes. The fixture waits for the initial text to appear before pressing Enter once.

## 29 December 2026 · Temporary branches

The operator clarified that both `main` and `develop` are permanent. This replaces retaining completed lot branches indefinitely. Apply the [branch lifecycle](lot-review.md) to both clients. Inspect `git branch -avv`, `git worktree list` and `git ls-remote --heads origin` before and after cleanup. For each candidate, `git merge-base --is-ancestor` must prove inclusion in the delivered commit. A failed check preserves the work. This is a manual review separate from the coverage check.

## 29 December 2026 · Independent review per development branch

The operator requires [one exhaustive initial review per branch](lot-review.md) for both clients outside Web Backlog. This replaces reliance on a single final review and on isolated component checks. Integration and the final opening remain separate. The lead checks the report before merging. The [coverage script](../../scripts/dev/README.md#branch-review) tests complete and incomplete reports, stale revisions and omissions. It is a manual check, not a merge hook. A targeted follow-up can clear a localized correction, while a changed access boundary needs a full review.

## 28 December 2026 · Partial delivery review

A field check can remain open after the final analysis. The review used the publication phase a second time and rejected this valid report. Both clients now use the [dedicated suspension check](../../scripts/dev/README.md#untimed-delivery) for this existing operator requirement. The delivery scope, verified revision and mandatory analysis remain in force. Run `tests/review.py` and `tests/evidence.py` for the routing and the refusal to publish again.

## 28 December 2026 · Overnight operation

The operator requested [all overnight lots and a single forecast](planning.md#overnight-work) for both supervisors. This supersedes any inferred overnight cutoff and simultaneous public time ranges. Explicit minimums remain available. Forecasts are reviewed manually. The [capacity and closing checks](../../scripts/dev/README.md#capacity-recovery) test continuation after renewal, refusal on transfer and closing without repeat publication. Download actions should remain available through an absence, within the existing one-day limit. This follows an expired four-minute button. Compare both clients on a full night, an explicit minimum, renewal after handover and a completed delivery.

## 28 December 2026 · Short exercises and untimed delivery

Following the operator's report of an unexpected 55-minute exercise and clarification that opening is analysis alone, [the supervisor practice](planning.md#delivery-and-opening-without-a-minimum) applies to both clients. It replaces unrestricted experimental endurance counts and reopening every earlier lot solely to refresh evidence on an untimed delivery. No change to release coverage, approval, minimum clocks or the scope inventory. [The journal checks and exercise refusal](../../scripts/dev/README.md#untimed-delivery) enforce the structural rules. The schedule and estimate remain human checks.

## 28 December 2026 · Minimum duration and independent opening

The operator requested an optional minimum measured from GO and clarified that delivery and final analysis are separate. For both supervisors, [planning](planning.md#optional-minimum-duration) supersedes overlapping regular lots and completion of the full reserve only for this mode. Opening remains mandatory on every plan unless the operator explicitly waives it. Earlier approvals keep their frozen inventory.

The [evidence command](../../scripts/dev/README.md#minimum-duration) rejects an early delivery while eligible work remains, a new regular start at or beyond the threshold, overlapping lots and unaudited closing. The host supplies the time. Reviewers verify the actual GO time, any waiver and the analysis. Run [schedule tests](../../tests/evidence.py) and compare [R15 examples](authoring.md#situations) independently on both clients.

## Candidate checks · 28 December 2026

The project lead applied the operator's shared version decision to the channel manifest. A candidate still advertised the previous plugin release. The offline version test now compares the two names in the delivered tree. A terminal capture test also rejected a supported three-second delay under moderate pressure. The client matrix now reruns on changes to that scenario, including when a prior client receipt exists. Run [the release checks](../../scripts/dev/README.md) and verify the actual installed plugin separately.

## 28 December 2026 · Reconcile the approved outcomes before reporting completion

The operator required durable tracking after a candidate with passing suites lacked an approved control. For both supervisors, [R14](planning.md#approved-outcomes) supersedes reliance on the overall suite verdict and the sum of concurrent estimates. The approval, publication, deployment and close checks now consult the private baseline or its observations. [Cases S36–38](authoring.md) and [the executable examples](../../tests/evidence.py) distinguish incomplete work from a fully accepted plan. The independent reviewer still compares the meaning of the original request with the evidence.

## 28 December 2026 · Guide agents at the point of choice

The operator asked how agents would discover the richer controls. The [agent guide](../agent.md) and tool descriptions now explain when to choose a single question, plan, recurring action or plain reply. Offer only authorized actions. A declaration gives no execution authority. Without an explicit claim receipt, stop and inspect status. Check the same examples independently on both clients, including a duplicate plan, an uncertain claim, a peer notice and a file from the wrong message. See [the bridge tests](../../tests/task-bridges.py). Existing client permission grants keep their original scope.

## 28 December 2026 · Open the next decision at closure

The operator found that a short next-step line kept recent defects visible while earlier product goals disappeared. The [opening review](planning.md#opening-review) replaces deferring the investigation to a later proposal. Both supervisors apply it at every closure. Keep the final next-step line and the separate approval boundary. Evidence is reviewed by the holder, with blind reading cases S34 and S35 in the [authoring guide](authoring.md). The structural test checks coverage, not compliance.

## 27 December 2026 · Check the actual session tools before unattended work

After unexpected prompts on a resumed session, the operator requested verification on both clients. [Managed tool access](../clients.md#managed-tool-access) now checks the local bridge at startup and the running client's options through [preflight](../../scripts/dev/preflight.py). This replaces reliance on a static tool list alone. Keep explicit prompts and denials. Verify the [client exercise](../../tests/mcp-launch.py) and [policy cases](../../tests/mcp-policy.py) after launcher changes. A tool list cannot establish mobile receipt.

## 27 December 2026 · One proposal per mobile answer

The operator asked for one plan card without repeated prose. For Codex and Claude, the [plan procedure](../agent.md#proposing-a-plan) replaces the general instruction to finish a proposal like an ordinary answer. Include separate commentary only when needed. Check the parent and return mode on the receipt. An independent proposal leaves automatic replies unchanged.

The [session tools](../../scripts/dev/sohub-mcp.py) and [Claude channel](../../scripts/remote/claude-channel.py) share a [check](../../scripts/remote/exchange.py) that rejects a commentary identical to the generated plan text. The agent still checks for paraphrases and chooses the intended parent. Only a confirmed link suppresses a terminal reply to that parent. Verify [linked and independent receipts](../../tests/test_mcp_client.py), [the first ID in a group](../../tests/access/batch.php), [repeated returns after restart](../../tests/channel.php) and [standalone replies](../../tests/standalone-channel.py).

## 27 December 2026 · Mobile operations without a keyboard

The operator reported a native plan prompt on an unattended client. The [shared session procedure](../agent.md#session-tools) replaces the assumption that listing a tool establishes unattended use. The [launcher](../../scripts/dev/adp.py) checks the local tool list for each new SoHub client. An already running client retains its settings. The operator's approval of a plan and individual client access restrictions still apply. The [launch exercise](../../tests/mcp-launch.py) verifies isolated behavior. Review routing and duplicate prevention separately. [Client evidence and limits](../clients.md#managed-tool-access).

## 27 December 2026 · Decisions taken outside the phone

The operator reported actionable cards for already completed plans. [Closing a request](../agent.md#closing-a-request) replaces reliance on the mobile reply alone. The holder matches the external decision and records the exact card. The opening hook in [adp.py](../../scripts/dev/adp.py) checks the selected card format and mobile scope. The session endpoint checks ownership and authoritative state. Neither infers approval from text. [Authority](../../tests/authority.py), [simultaneous answers](../../tests/access/resolution.php) and [the drawer](../../tests/access/review-plan.cjs) cover the boundary. Human review still connects the original operator statement to that ID.

## 27 December 2026 · Progress updates and final reports

The operator asked both supervisors to identify the plan in progress and reserve the next-step line for final reports. This supersedes requiring that line on every message and showing assignment counts or quota readings during execution. Follow the [shared rule](../../AGENTS.md#operator-communication) from the first approved operation onward. Plan estimates and final measurements remain required.

Review human messages against R7, S13–S14 and S28–S33 in the [blind comparison](authoring.md). The [budget helper](../../scripts/dev/budget.py) keeps counters in the local preview and sends only progress when authorized. Verify the [mobile and local outputs](../../tests/test_budget.py) and [case structure](../../tests/test_policy.py).

## 27 December 2026 · Cross-project introductions and terminal ownership

The operator requires both clients to identify the sender before the subject. This replaces purpose-first guidance. For a draft the operator will forward, use third person and let the recipient propose how to meet the need. Review against [the shared rule](../../AGENTS.md#operator-communication) and R12, S26–S27 in [the writing guide](authoring.md). This is a review check. No script grants permission to contact another team.

The infrastructure maintainer's common launcher supersedes the project-specific terminal instructions for both clients. Check [the launcher](../../scripts/dev/adp.sh) and [profile identity](../links.md#managed-local-profiles) before recovery. A verified replacement may resume. A duplicate or different conversation cannot. Project instructions and the tracked handover must stand on their own when client memory is disabled.

## 27 December 2026 · AY · Blockers and handoffs

The operator requires a concrete solution with every blocker. This replaces reports that stop at a symptom. Give the consequence, remedy, owner and recovery check. Record the private handoff in [review](../../scripts/dev/README.md#managed-client-permissions). Continue independent approved lots. See R11 and S24–S25 in [the writing guide](authoring.md) and [the refusal tests](../../tests/review.py). Codex and Claude independently classified all 25 cases as expected.

The infrastructure maintainer enabled the common launcher. This ends the temporary project-specific launch procedure. The [supervisor guide](../../scripts/dev/README.md#supervisor-handover) covers the transition and exact identity checks.

## 26 December 2026 · AX · Unattended checks and decisions

The operator reported that an optional host status command stopped mobile work. Replace ad hoc elevated diagnostics with the [preflight and bounded observations](../../scripts/dev/README.md#unattended-diagnostics). A missing optional reading leaves independent checks running. Keep existing technical permission gates. The operator requires a plan with GO alone, with all amendments in the composer. This replaces the extra AU decision control. The [planning rule](planning.md#decision-evidence) now pairs each interpretation with a private source and tracked check. The holder still compares the original words. Test an unknown policy, a timed-out probe, missing decision evidence and an older plan with a secondary choice.

[Governance](README.md) · [Current planning rules](planning.md) · [Lessons](lessons.md)

For each change to working practices, update the affected instructions and scripts in the same lot. Add a dated entry here stating the source, prior behavior, new rule, reason, scope, verification and superseded instructions. Link the applicable rule or tool, its tests and any follow-up. Keep operator quotes, approvals, host details and raw evidence private. Revisit this log when resuming work. A suggested practice remains a proposal until authorized.

## 26 December 2026 · AW · Preserve managed sessions

The operator requires automatic recovery when an authorized agent is still running. Previously an interrupted relay could report an intentional end. [Profile recovery](../links.md#driver-failures) now checks the pinned client and pending state before continuing. Use the explicit stop command for retirement. Exercise the failure and refusal cases in [the release register](releases.md#aw--v120-r14-development-candidate--26-december). A deliberate closure or access withdrawal still wins.

## 26 December 2026 · AV · Measure delegated work and bound repeated reads

The operator requested a measurable reduction after expensive supervision. Replace holder-only totals and repeated progress reads with [consolidated observations and checkpoint alerts](effort.md) and a [single matrix summary](../../scripts/dev/README.md#repeatable-checks). Keep quota observations separate. Test missing counters, duplicate dispatch, incomplete logs and both clients' decisions. Compare identical evidence before attributing a gain. This changes neither acceptance scope nor product versions. Recheck the target on comparable product work.

## 26 December 2026 · AU · Common version and remote controls

The operator requested a single candidate number after the APK and service diverged. This supersedes referring to a previous package by the new service version. At every packaged delivery, record the [source manifest](../android.md#product-and-source-versions), actual APK digest, code and signer match. A version-only rebuild changes the file without requiring new component logic. Check the actual served files, both connector versions and the package. Keep installation evidence separate. Use the same [agent instructions](../agent.md) with both clients. Prefer an answerable card when a native menu would strand a mobile user. Test both a blocked menu and a refusal on the wrong screen.

## 26 December 2026 · AT · One mobile reply

The operator requested a report and plan together. On a paired terminal, a [confirmed linked plan](../agent.md#proposing-a-plan) now serves as the mobile final for that input. Use the first ID of an ordered group. The previous automatic return remains available for other inputs and unconfirmed posts. A native question is a local decision, never permission to type. Verify restart and isolation with `tests/channel.php`, `tests/links.py` and the [group exercise](../protocol/batch.md).

## 26 December 2026 · AS · Concurrent reads and staged updates

The operator approved a bounded load scenario after database interruptions and a shorter web switch after a 13-second outage. For changes to continuous reads, supplement the small fixtures with the [isolated pressure test](../../scripts/dev/README.md#repeatable-checks). For compatible code updates, replace the previous simultaneous switch with [two stages](../install.md), check the live revision at each boundary and record sampled HTTP outage. Verify failure and recovery with `tests/release.py`. Image and infrastructure changes retain their own paths.

## 26 December 2026 · AR · One full run at a time

The operator approved one integrated run at a time after overlapping runs competed for resources. Previously every clone could start its own full run. The [matrix](../../scripts/dev/README.md) now serializes release and stable runs across supervised clones, leaving targeted work and planning available. `tests/matrix.py` checks refusal while busy and immediate reuse on exit. Keep parallel suites within a single run.

## 26 December 2026 · AP · Verify the serving path

The operator requested automatic relay diagnostics and reported a forbidden workshop document. An active controller does not establish that the current code is running. A local preview also missed a private file mode on a shared page. Before an approved relay reload use [the diagnostic](../relay-check.md), verified against [recovery and refusal cases](../../tests/test_relay_check.py). Before linking any reviewed HTML workshop page, set mode 0644 on that page alone and run [check-share](../../scripts/dev/check-share.py) against the reviewed bytes. Keep private records outside the share. Verify [wrong permissions and wrong content](../../tests/check-share.py). Report authenticated access separately from the anonymous login redirect.

The same review found that an earlier terminal test retained the old total timeout after adding a renewed private exchange. Keep each action deadline. Only that longer scenario adds its 28-second notice wait and 15-second idle allowance. Report slow or failed attempts and require the complete [terminal exercise](../../tests/terminal.py) again after any change to the path, including the terminal, channel and peer scenarios alone. [Suite selection checks](../../tests/matrix.py) verify that a previous client result cannot cover a changed scenario.

## 26 December 2026 · AO · Shared instructions, checks and handover

Operator decisions apply to both clients and future handovers. Earlier reviews verified outcomes while missing a concrete terminal dependency. Enforce the original hexagonal boundaries with [substitution tests](../architecture.md). Review architectural changes with a second client. Apply the [writing guide](authoring.md) even to the rules that govern documentation. Independent answers distinguished an unauthorized edit from a genuine decision. Use [the cases](../../tests/test_policy.py) every time the guide changes.

Replace long operator reports with one outcome per lot and a short next step in every message. The holder summarizes evidence and owns tracking. Use [the private assignment inventory](assignments.md) for both clients and keep blind reviews separate. Verify with [the inventory checks](../../tests/test_assignments.py). Prefer native MCP and a [noninteractive fallback](../agent.md) over manually driving a terminal. The operator's approval and client permissions remain independent.

## 24 December 2026 · S1 · One plan, independent lots

Operator decision. A series of short plans required the operator to stay available between unrelated tasks. One approval can cover multiple topics, deliveries and independent workstreams. [Planning](planning.md) now distinguishes the approval boundary from the work breakdown. A blocked phone confirmation leaves other lots running. A new request outside the approved outcomes is retained for review. The previous direction to defer every correction until another proposal is superseded for defects inside the approved scope.

Check the plan and scope against the private record before resuming. Review each lot against its own acceptance case and record a change of practice before closing the lot. At closure reconcile the full plan, including deferred evidence. [Scope checks](../../tests/authority.py) must reject an unrelated action even while another lot is active.

## 24 December 2026 · S6 · Evidence and estimation

Delivery observation. A detached review can leave a stale running marker and a terminal launcher can exit before isolated tests finish. [Development tools](../../scripts/dev/README.md) distinguish completion from process liveness. Use the runner's completion record, distinguish a different PID namespace from an interrupted job, check identity before counting active work and keep missing counters unknown. The [review](../../scripts/dev/review.py) separates committed changes from unfinished local files. A local interface draft must not imply a published interface change.

Use comparable completed exercises and comparable deployments when forecasting. Include work unique to this plan separately. Check the [review tests](../../tests/review.py) and [assignment tests](../../tests/assignments.py) for incomplete runs, differing revisions and lost workers.

## 24 December 2026 · S3–S4 · Independent host links

Operator request and deployment observation. A single dedicated driver cannot represent multiple projects. [Prepare a verified profile](../../docs/links.md#prepare-a-second-project-supervisor) for each additional supervisor. Check the original binding separately and require device approval for a new one. Never restart another project to obtain a match. See the [duplicate profile tests](../../tests/links.py) and [ownership checks](../../tests/profile.py).

Replacing server containers does not reload running host scripts. During a scoped update check the loaded driver independently. [Driver maintenance](../../docs/link.md) now supports a completed text turn on an existing, verified contact without changing access. This supersedes the assumption that every update needs a fresh pairing. New enrollment, missing evidence and uncertain deliveries still require separate handling. Run the [controller](../../tests/forge.py) and [database checks](../../tests/access/refresh.php) and verify activity again after the switch.

## 24 December 2026 · S7 · Installation evidence

Acceptance observation. Reusing an existing image cannot verify first installation. Run the [disposable runtime check](../../scripts/dev/qualify.py) separately from a normal deployment. Verify initial keys, partial state refusal, a read-only release and a populated schema upgrade. Keep normal code-only delivery and its rollback rules unchanged. Use the schema path when a migration is required. Keep private deployment records out of the public tree.

## 24 December 2026 · T1 · Independent renewals

Operator approval for concurrent sessions. One pending request per account prevented renewing a working project while another project waited. Each pending connection now has its own ID, expiring endpoint and approval. The [profile controller](../../scripts/dev/links.py) supports one scheduled renewal per eligible profile. A server restart can replace a pending request only after the [pipe check](../../scripts/dev/driver.py). The requirement to approve on the correct device remains. A service replacement must preserve registered drivers. Check [overlapping approvals](../../tests/offers.php), [reversed responses](../../tests/access/parallel.cjs), [profile identity](../../tests/links.py) and [interruption](../../tests/driver.py).

## 24 December 2026 · T2–T4 · Evidence for concurrent agents

Acceptance observation. A single terminal and a single response order missed administrative navigation and scheduling failures. Include a reversed response pair, an interrupted request, a busy terminal and suspension in the mobile run. Record delivery and reply intervals separately. Distinguish the running host adapters from deployed server code and preserve active traffic during a code-only change. The [checks runner](../../scripts/dev/checks.sh) includes the scoped offers and window exercises alongside the complete archive. Use the existing [client record](../clients.md) for executable and browser limits.

## 24 December 2026 · U · Delivery evidence

Operator approval for delay diagnosis and driver continuity. Check the [aggregate stages](../../scripts/dev/README.md#diagnose-delayed-chat) before attributing a delay to the server or agent. Compare transmitted items with native acceptance and replies separately. Earlier maintenance required a completed turn on the dedicated profile. An additional profile may now resume one exact queued text under [stricter queue checks](../links.md#replacing-an-observer-during-a-local-task). This exception leaves other uncertain deliveries untouched. See [database refusal tests](../../tests/access/refresh.php) and [terminal tests](../../tests/terminal.py).

## 24 December · Reusable mobile channel instructions

The operator approved reusable agent onboarding and a routing check. Supply the [agent guide](../agent.md) through the connector or the launcher. Keep the receiving project's governance unchanged. Distinguish the connector check from an agent's actual routing response and from receipt on the device. Exercise a wrong contact and a changed process before delivery. Record evidence privately and repeat the check on a new association.

## 24 December · Whole-journey acceptance

The operator requested a single plan across the remote workflow after separate fixes missed the interaction between contacts. Replace single-chat sign-off with a cross-contact exercise alongside the original isolated checks. Include background receipt, suspended refresh, reopening, an unrelated draft and a negative authorization case. A passing browser fixture never establishes physical notification delivery. Keep unresolved device evidence in the release register.

## 24 December 2026 · Acceptance per requirement

The operator requires at least one concrete scenario and measurable acceptance criterion for each requirement. A passing test run alone missed a full-width action and lost drafts. Keep the [acceptance index](acceptance.md) in step with the registers. Require a test path and explicit evidence type. Reproduce failures before the fix, test the change and its counterexample, then exercise the entire candidate after the last edit. Record warnings, failures and physical checks independently. The operator approved these controls in plan X.
A test-only review may close under verification authority. It does not grant release authority. Use a single approval for the planned corrections and integrated rerun. Keep private evidence off public branches.

## 24 December · Delivery and mobile acceptance

The operator requested automatic return for all existing pairings, an explicit announcement when an agent starts a long task, two usable editors and the same conversation layout after installation. Check server permission and a native receipt separately. Include the successful flow and a refusal in the same qualification. Distinguish an injected client failure, an interrupted answer and a queued photo burst. Recheck installed Android independently. Use the existing versioned check launcher, acceptance index and private evidence logs. Preserve each failed attempt when rerunning a check.

## 24 December 2026 · AA · Continuity and reports

The operator reported a silent session and literal Markdown links on Android. Reproduce the actual boundaries in isolated terminals and use a representative full report in the browser. Confirm recovery with the hub, the terminal and the next reply independently. Keep private operational evidence outside the public tree. The [acceptance matrix](acceptance.md) separates the verified software paths from device and provider observations. This adds 15 refinements and leaves the V1 denominator unchanged.

### AF · 25 December 2026 · Shared project supervision

The operator requested a durable handover across native clients. Private daily notes previously carried essential context. [Tracked checkpoints](../../notes/README.md) now preserve transferable knowledge, with one [shared policy](../../AGENTS.md) and a Claude import. A private holder and distinct client bindings replace the Codex-only launcher. Opening a session never transfers the role. The [supervisor controls](../../scripts/dev/README.md#supervisor-handover) compare the active plan against the primary checkout. Keep private approvals separate. Test missing state, divergent scope, conflicting instructions, simultaneous transfers and stale publication with [handover checks](../../tests/handover.py). Independent clean-clone recovery and live phone enrollment are separate acceptance steps.

AF follow-up. The operator selected current Opus at high effort for the interactive project lead. Keep the lead configuration independent of the review helper, preserve it across resume and check the actual response. The [client observations](../clients.md#25-december-2026--interactive-lead-profile) and [profile checks](../../tests/claude-profile.py) cover an upgraded executable, divergent model and wrong effort. This changes neither the application nor the host adapter.

The operator flagged a handover prompt exposing a private tracking step and asking for conditional approval. The supervisor now keeps those steps internal and presents the next plan for a decision only when ready. Review the operator-facing handover message separately from the technical recovery checklist.

### AG · 25 December 2026 · Return point and v1.1 progress

The operator requested a documented return point before the handover, plans whose important information stands out, and progress reported on v1.1 because V1 is already published.

- **Tags.** The push check accepted only a tag on the current commit and any name under the `tag` scope. It refused annotated tags and earlier releases. It now accepts a new tag only when the approved plan names it with its full commit, already on main. This supersedes the unnamed `tag` permission. Moving, deleting or publishing an unlisted tag remains refused. Verify with [the handover exercise](../../tests/handover.py) and [the authority checks](../../tests/authority.py).
- **Progress.** The [v1.1 register](v1.1.md) replaces the V1 percentage in plans and reports. The V1 count is unchanged.
- **Presentation and names.** [Shared rules](../../AGENTS.md) now cover both. Check each plan before showing it.
- **Readable commands.** The operator refused a long inline command that tested, integrated and published at once. One-off steps now go in a short script under `local/`, run one at a time.
- **Waiver.** The operator chose self-review for AG, without a rehearsal of the [return procedure](../../notes/handover/before-AF.md) or an independent review. This applies to AG only.

### AH · 25 December 2026 · Management commands and a sober context

- **Commands.** Reading the queue and extending blocked messages needed handwritten SQL. `forge.sh sessions`, `queue`, `extend`, `quota` and `backup` replace it, with a preview by default and `--apply` to write. A dated operator instruction in the private `standing.json` can authorize `extend` and `backup` between plans. It never authorizes a deployment. See the [guide](../../scripts/dev/README.md#managing-the-running-service).
- **Blocked messages.** The operator requires that a technical fault never expires a phone message. The worker renews it, and the supervisor states the fix with the diagnosis.
- **Relay replacement.** An ordinary termination ends the pairing by design. AH used it by mistake and a new approval was needed. Replace a relay only by an interruption the supervisor recovers, as described in the [guide](../../scripts/dev/README.md#replace-a-relay-without-a-new-approval).
- **Context.** Startup reading filled most of the window. Read the checkpoint and the head of the private log, then only the needed sections. The launcher requests a one-million-token window. Report the context size at plan closure.

### AI · 25 December 2026 · Remarks during work and a resumption file

- **Remarks.** The operator sends remarks while work runs. Write each one in the plan's private `etat.md`, answer in one sentence beside the next command, and continue the approved work. A remark changes the scope only when it says so.
- **Resumption.** Each plan keeps `local/plan-*/etat.md` with its approval, state, remaining steps, findings and remarks. Update it at each lot and read it first after a context compaction.
- **Ownership.** The supervisor resolves unexplained state in the repository. Four uncommitted files had been carried since 22 December as the operator's work. They were an abandoned experiment, now kept in a local branch, and the checkout must stay clean between plans.
- **Relay.** `links.py reload NAME` replaces the manual procedure, and `links.py list` reports a relay older than the installed code.

### AJ · 25 December 2026 · Same comfort after a change of client

- **Client change.** The operator could no longer copy text after the move from Codex to Claude. Codex was launched outside full screen and Claude was not. Before handing a project from one client to another, compare the launch options, the copy, the wheel and the status line, and correct the gaps in the launcher. The operator configures nothing. See the [guide](../../scripts/dev/README.md#copy-from-the-claude-terminal) and its [test](../../tests/console.py).
- **Dedicated terminal.** The launcher now opens Claude in the terminal that the phone link is prepared for. It previously resumed in the current shell, where no link could follow.
- **Plans.** Give the plan at once and put analysis and design inside its lots. Offer all available work in one plan.
- **Other leads.** Project leads exchange directly instead of relaying through the operator. Facts and questions only, never an approval. On the first exchange the OS relay was reloaded before the answer was read. Ask, wait, then act. See the [guide](../../scripts/dev/README.md#exchange-with-another-projects-lead).
- **Bugs.** Every bug found is taken in charge and announced with its state, either corrected or with the lot that corrects it. Keep the list in the plan's `etat.md`. Taking in charge does not replace the approval of the plan.
- **New functions.** A new function requested during a plan waits for a revised plan and its GO, even when the need is urgent. Only the correction of a found defect continues.

### AK · 25 December 2026 · Faster proof, one card per plan

- **Acceptance.** The complete pass took nine minutes, with several exercises run twice. It now runs in shares through `matrix.py`. The operator asked why real agents run in tests. They are the real programs with a simulated model, because their screen and their journal are what SoHub reads. The operator decided that they run when they are the subject, and never as a routine.
- **Messages during a plan.** The operator keeps writing while a plan runs. Record each message in `etat.md`, answer in one sentence and treat it at the end. A fault that blocks the person still comes first.
- **Plan.** From one hour up, write durations in hours. A plan sent to the phone is valid only with its card and its GO button.
- **Important text.** Text written between two tools can stay private in the client. Put what matters in the final reply.

### AK · 25 December 2026 · Relevant tests only

- **Rule.** Operator decision. A test that is not relevant must not exist. No test on fixed content, no exhaustive cover, not even for unit tests. Before writing one, name the real use, the fault already seen, the access, the message or the data that it protects.
- **Words.** Browser tests find a text by its key in the locale, so that a rewording never breaks them. The renaming of one button had failed three suites.
- **Removed.** The index of cases and its checks, and the tests of the planning tools. The launcher and the backup drill run when they changed, and before a stable version.
- **Real clients.** They run when they are the subject. See `matrix.py`.
- **Interface.** Every screen follows the [interface guide](../design/guide.md), kept up to date with each new use.

### 26 December · Closing interrupted client exercises

The operator approved correcting stranded test clients in AM. The renewal launcher previously killed
a timed-out bridge immediately. It now requests orderly shutdown first. Both client runners unwind
their existing cleanup on a stop signal. The [terminal check](../../scripts/dev/README.md#stopping-a-client-exercise)
exercises an interrupted run and fails on a surviving client or private directory.

### 26 December · Explicit resume and native agent tools

The operator approved AN after a shell request for a mobile plan stopped work. The native session tools in [the guide](../agent.md) replace multiline shell input for structured calls. They preserve application authentication, local routing and the client’s own approvals. An existing terminal is reused without starting a second conversation just to change settings.

A deliberate resume restores the same authorized thread without a new phone prompt. A restart of the controller alone preserves filing. Verify both with `tests/access/filing.php`. Read the [handover exercise](../design/handover.md) before considering any real change of supervisor. The exercise only uses temporary state.

### 28 December 2026 · Retiring obsolete interactions

The operator requested a reliable habit of withdrawing obsolete requests and a readable disabled card on late arrival. For both session clients the [closure rule](../agent.md#closing-a-request) adds an issuer check before reporting completion. This replaces reliance on a voluntary cleanup without a checkpoint. Guidance and tool descriptions prompt the issuer. Server serialization and refusal tests enforce one outcome. No script infers the issuer's intent. Check a withdrawn form and an unrelated pending form together, then an answer racing withdrawal. See the [interaction study](../design/requests-r29.html) for the read-only result.
