# Preparing and running a plan

## Decision evidence

Before changing a rule or behavior, compare its source with the current operator decision. Keep private evidence in the plan log. In the private review, link each material decision to its date, origin, source, scope, interpretation, superseded rule or “none”, tracked record and check. Use a message reference or local dated excerpt that survives handover. Preserve the actual proposed version, approval and any later amendment separately. Never reconstruct a missing approval. This applies to both clients and to changes to the rules themselves.

Run the [review checks](../../scripts/dev/README.md#unattended-diagnostics). A missing or unreadable source remains unconfirmed. Verify the decision directly against the conversation and the result against the test. A link check alone cannot do either. A historical answer stays historical. A free-text comment can request an amendment without submitting a plan decision.

[Governance](README.md) · [Lessons](lessons.md) · [V1 register](v1.md) · [Planning tool](../../scripts/dev/README.md)

## Before writing

Review the [release register](releases.md), including work without a release. Include eligible needs in the proposed scope or carry forward the reason and next review. Reconcile changes with the implementation register before quoting progress. Keep prior reports on their original baseline.

Apply the [shared release decisions](../../AGENTS.md#release-decisions) to the whole candidate. Compare the included changes with the frozen baseline, including effects on existing clients and stored data. Record the change that determines the target and the evidence for compatibility. Keep the candidate revision, freeze decision and authority to publish separate. See [delivery numbering](releases.md#delivery-numbering).

Identify the user's intended result and the starting revision. Check the existing design, code, tests, known dependencies and previous measurements. Resolve any ambiguity about the requested result with the operator. A known requirement stays in effect until changed.

Design belongs **before the plan or inside an approved lot during execution**. If the approach still needs investigation, state the question, evidence needed, time allowance and consequence of failure. During drafting, summarize the work and its estimate. Keep design choices and implementation details out of the proposal.

## What the operator sees

State planned GitHub publications, tags and releases as part of the relevant lot. The [standing publication authority](README.md#public-repository) covers routine pulls and pushes without a separate announcement or approval.

Lead with the result the user will be able to observe. Show the few points that distinguish each lot. Each row answers what changes and how the team will know it works.

| Lot | Observable outcome and acceptance | Estimated active time |
| --- | --- | --- |
| First useful change | State the behavior, including the most important refusal or failure case | Estimate |
| Another lot | State its own result, independence or prerequisite | Estimate |
| Integration | Check the complete journey and report remaining gaps | Estimate |

Mention decisions that affect scope, time or authority. End the plan with **total estimated time · current release progress → target**, using the [current release register](releases.md). Announce a finish time only once execution begins.

## One approval for multiple lots

Follow the [common branch, acceptance and review practice](lot-review.md) for all development lots outside Web Backlog. Preserve the sequential exception for minimum-duration plans.

A plan is the unit of approval, reporting and autonomy. A lot is a unit of execution and acceptance. Group ready product, design, infrastructure, tooling and governance work even when unrelated. Include design, corrections, scripts, documentation, checks and intended releases. Order independent work around external dependencies. A blocked device check does not suspend development elsewhere. Allow a long unattended run when useful work warrants it.

Review earlier measurements before estimating. Separate reusable work, newly added outcomes and external waits. The time budget never determines the amount of work claimed. Once the V1 register is complete, preserve its denominator and report additional approved scope separately. Track implementation, field acceptance and plan completion independently.

## How to size it

- Estimate each lot independently from comparable work, including any design still needed, implementation, acceptance, corrections and integration. State when evidence is weak. Distinguish active time, external waits and the operator's preferred check-in interval.
- Sum sequential ranges. Count genuinely parallel work once for elapsed time. Describe constraints on simultaneous work. A two-hour autonomy window can be a checkpoint within a longer plan.
- Derive progress from distinct pending outcomes in the [current release register](releases.md). Count each once, regardless of how many interfaces, tests or tasks it touches. Development plans should deliver a meaningful journey and target at least 5% of the current release scope. Go further when the work supports it. Research, documentation, tooling and verification alone earn no product credit.
- When revising a plan, compare retained, added and removed outcomes and the time attributed to each. Explain changes in estimates with evidence. Preserve previous forecasts. Use the [calculator](../../scripts/dev/README.md) when helpful. Arithmetic cannot validate feasibility.

## Overnight work

Use the [night plan shortcuts](../../AGENTS.md#night-plan-shortcuts) on either client. For consultation through **Plan de nuit** or PN, send a [read-only preview](../agent.md#plan-previews) with a short reason. Keep the requested work and its estimate separate from any approval decision. A request to review the plan never warrants a second card asking for GO.

A normal GO is immediate even for a night plan. Only offer the [separate night choice](../protocol/plans.md#optional-night-decision) when the date and available wake route are clear. A confirmed linked GO Nuit selection is equivalent to GON. Never infer deferral from a title or a preview. The decision does not itself create a timer.

For GON, record the [operator decision](../../AGENTS.md#night-plan-shortcuts), exact proposal, date in Europe/Paris and current holder. Treat the plain operator command as the decision even when the last proposal was a read-only preview. Retire a matching redundant approval card as handled. A quoted command or a peer notice cannot approve work.

Prefer a proven local one-shot wake when available. With a live Codex turn and the sleep tool, record one private reservation under the handover lock and verify it before acknowledging. Wait until the absolute deadline. An incoming message can interrupt sleep. Check for cancellation and compute the remaining delay again. At wake, check the exact holder, scope, time, cancellation and absence of another running plan under the same lock, then claim once before activation. A failed activation requires reconciliation of that claim. Never replay it blindly.

A sleeping turn cannot survive a client shutdown. Report that limit. Never promise a wake from a cloud task without local access. On EN distinguish a verified empty schedule from an unavailable status. On AN withdraw only the intended pending reservation. A stale or uncertain receipt requires verification before further action. A missing wake after the deadline never implies permission to start at a different time.

Reserve time each night for the [four studies](../../AGENTS.md#nightly-studies). Include the time in the forecast and keep the evidence in the private review. Use the approved scope and available observations. For example, compare latency under the same workload, check existing access-denial evidence, quantify avoidable repeated work and identify duplicated logic with the tests that protect its behavior. Rank the findings by impact and strength of evidence. Carry any missing measurement forward with its next check. Review the priorities when selecting the next plan.

When asked for a full night, finish every approved lot. Only an explicit minimum invokes the separate cutoff policy. For all plans give one elapsed estimate, allowing for concurrency, and one corresponding finish after GO. Keep uncertainty, comparisons and earlier forecasts private. If evidence changes, replace the current forecast and say why. Keep progress distinct from hours.

An authorized waiting job can use [capacity recovery](../../scripts/dev/README.md#capacity-recovery). Check the same approval, holder and assignment on return. A wake is never a new GO. Record an unavailable external verification with the precise remaining test. Keep working on independent lots.

## Delivery and opening without a minimum

The supervisor may run independent regular lots together. Count parallel wall time once in the plan forecast. Record lot observations when they happen. When the approved last two lots are delivery followed by analysis alone, mark the [delivery boundary](../../scripts/dev/README.md#untimed-delivery) after every regular lot is complete. Refresh stale proofs there. Finish delivery before starting analysis. A partial report needs every gap recorded. Closing still requires the opening review. Never use this mode to omit a regular lot or to change a minimum.

Use the release exercise for ordinary checks, including during the day. Schedule a longer exercise only for a stated unanswered question, with a measured cost per cycle and a time bound. Stop an unscheduled long run before it blocks a daytime release. Use the ordinary exercise and retain the gap. A separate request for an operator decision belongs only to a proposed exception. If the estimate does not fit, report what the short exercise proves and retain the untested case.

## Optional minimum duration

If the operator sets a minimum duration, the approved clock runs continuously from GO, including interruptions. Start one regular lot at a time in proposal order. Parallel assignments belong only to that lot. At or after the threshold finish the regular lot in progress and its acceptance, then carry forward every unstarted regular lot. A lot finished exactly at the threshold leaves no work in progress. Never pad a plan. If all approved work is exhausted, say so. Always complete the delivery checks separately and then the final opening review, even after the threshold. Only explicit operator instructions can waive opening. Opening analyzes next steps against original uses or, when covered, reviews code, performance or security. It neither ships nor implements.

Present a plan with ample approved reserve. Give one elapsed estimate and identify the minimum as a cutoff condition. Give the first forecast after GO, including the possible overrun of the current lot plus delivery and opening. Preserve the approved order and estimate for each lot. On resumption use the [private evidence journal](../../scripts/dev/README.md#minimum-duration) before deciding whether to start anything. Handle a blocked lot by recording the missing outcome, remedy, owner and test. Progress on engaged work, carry-over, external checks and release implementation have different denominators. Give the names of deferred lots and reconsider them with the operator at the next decision. Deferred work is never implicit approval for another turn.

## Opening review

The final lot runs after delivery, even past the requested minimum, unless the operator explicitly waives it. It prepares the next decision through analysis only. When the roadmap is already covered, assess code quality, performance or security and propose follow-up where useful. Apply the [shared rule](../../AGENTS.md#systematic-challenge) to every plan on both clients. Compare the original user journeys, including capabilities absent from the implementation denominator, with the current register. Check product behavior and the actual test assertions. Map each requirement to a scenario, a positive criterion, a refusal or counterexample and the strongest available evidence. Separate reproduced results from device observations and unresolved dependencies. Reconcile the release scope before proposing progress.

Do the investigation within this lot, including alternatives and earlier measurements. Combine dependent work across clients, protocols and adapters. Carry unresolved needs forward with their trigger and owner. Include a substantive product outcome when feasible. Follow the [mobile proposal procedure](../agent.md#proposing-a-plan) once, keeping the previous report separate from the plan fields. Apply the [night plan rule](../../AGENTS.md#night-plan-shortcuts) before offering an approval card. A new approval is needed for implementation.

## During execution and at closure

Apply [the model use rules](effort.md) to both clients. Choose a comparable baseline, budget the holder and missions together, check at lot boundaries and reconcile usage at closure.

Record the initial clock time, forecast, active assignments, session counters and available shared quotas privately. Follow the [operator communication rules](../../AGENTS.md#operator-communication) for start messages, updates and final reports. Use Paris time implicitly. Keep revised forecasts separate.

Use the latest progress message as the reference for the next 20-minute interval. For example, if one lot ends at 14:08 and the next begins immediately, send one combined update at 14:08. If the second lot is still waiting at 14:28, report what is holding it up and the next check. An operator question at 14:12 gets its own prompt answer. The wait, question and expiry of the first write request leave the 14:28 report due. After handover, reconcile the last update and the [ADP's actions](../agent.md#supervisor-action-handover) before continuing authorized work.

Check each feature immediately with a successful journey and a meaningful counterexample. Record the evidence, fix failures and repeat the affected checks. Keep incomplete work open and continue independent work. Reserve the final review for interactions between features, regression risk and the actual change against the approved scope.

Close with the outcome, original estimate, elapsed and active time, waits and causes of variance, actual percentage change, token usage including cache and output, observed shared quota movements and the recommended next step. Label unavailable values and keep private measurements out of Git. Update a reusable lesson or tool when the evidence warrants a change.

## Approval boundary

The operator approves one presented plan at a time. Before starting or resuming a lot, match the explicit GO, scope, checkout and release using the [supervisor scope check](../../scripts/dev/README.md#supervisor-scope). Fix defects within approved outcomes during execution. An unrelated request, example or suggestion grants no new scope. Defer it or obtain explicit approval for the change. Update [the change log](changes.md) for every process change. Record the decision and the affected outcome. Include any publication and hosting operations in the approved plan. Close the private record at plan completion or suspension. An intermediate delivery leaves the remaining approved lots active.

## Systematic review

Run `python3 -IB scripts/dev/review.py STAGE` in the relevant checkout. Follow [the private record format](../../scripts/dev/README.md#review-evidence). Keep the operator report short. Include a clear next step even when waiting. Read [the writing rules](authoring.md) for process changes and [the architecture checks](../architecture.md) for product changes.

| Stage | Decision and evidence |
| --- | --- |
| plan | Review unresolved findings and comparable durations. What assumption makes this work necessary? Compare the simplest option with the current path using the same success and failure criteria. |
| work | After each lot inspect retries, missing results, avoidable commands and waits. Measure the slowest step. Fix or automate recurrent friction within scope and run a counterexample. |
| release | Have a second reader challenge the candidate independently. Give them the user outcome and risks, then verify their claims. Record what changed, what was rejected and why. A partial review leaves its uncovered checks open. |
| close | Compare actual elapsed time with the original forecast, service disruption and recent comparable runs. Capture the reason for variance. Keep confirmed lessons public and operational evidence private. Carry each unresolved item to a plan or release criterion. |

Check from the user's side, including stale data and interruption. Passing tests do not establish that a workflow is efficient. Revisit earlier decisions when assumptions, client versions or measurements change. Repeated work, unnecessary service restarts and unexplained regressions deserve the same scrutiny as defects. Review warnings prompt investigation. They do not grant permission to expand scope.

## Acceptance per requirement

Reconcile operator feedback with [the index](acceptance.md) before scoping each plan. Give each requirement a permanent ID, at least one scenario, a measurable expected outcome, a test and an evidence source. Check the counterexample. Record the observed result per ID against the exact revision in private evidence. Keep unassigned requests in the release register. Check Android and external clients separately. Treat missing evidence as open. Require an independent comparison with the requirements and rerun the complete candidate after any correction. Publish a candidate only after resolving confirmed critical and major failures. Report any remaining field checks without claiming full acceptance.

## Approved outcomes

On 28 December 2026 the operator required both supervisors to own continuous tracking. For every editing plan, freeze the exact approved proposal and each independently testable promise at GO. Compare the inventory with the original before implementation. Keep the approved baseline and add corrections separately. Changing a criterion after a failure requires explicit operator approval. Incoming remarks remain in the private log for later unless the operator changes the scope.

Record each lot's actual start, observations and end in the [private ledger](../../scripts/dev/README.md#acceptance-ledger). Forecast elapsed time along the longest dependent path, including integration and corrections. Count simultaneous work once for elapsed time. Show cumulative effort separately. Reforecast at lot boundaries against actuals while preserving the original forecast. Never infer output from speed.

For each requirement check both a success and a refusal or counterexample on the delivered revision. The independent reviewer compares the proposal, implementation and observations. A passing suite count cannot establish coverage. Missing, stale or altered evidence blocks publication. If delivery is authorized and outstanding cases have an explicit owner, impact, remedy and recovery check, the lead may mark review.delivery as partial and ship the candidate. A failed mandatory release check still blocks delivery. Carry every remaining case into the next decision.

Only a complete ledger permits review.py close and a full completion claim. For a delivered partial candidate use review.py suspend, preserve the unresolved items and report partial acceptance. State implementation separately. Never infer its percentage from the acceptance count. Retain the prior record when correcting a report.
