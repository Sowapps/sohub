# Decisions, forms and actions

## IN-011 Assistant actions and files

- Status: approved
- Horizon: v1.3.0-r13
- Source: [Night decisions](../decisions-2027-01-01.md#night-review-and-carried-requests)
- Evidence: [Current behavior](../current/interactions.md)

Deliver a structured question, form and plan. Reject obsolete, replayed and peer decisions. Isolate documents, verify recipient access and revocation and explain client limits.

## IN-012 Lot closure and shared rules

- Status: approved
- Horizon: v1.3.0-r13
- Source: [Night decisions](../decisions-2027-01-01.md#night-review-and-carried-requests)
- Evidence: [Current behavior](../current/interactions.md)

Separate completion of one lot from completion of the plan. Preserve simultaneous work and flag missing reports. Give adopted versioned plan and night guides to authorized agents. Report lot number, operation type and measured percentage separately from deployment details.

The operator clarified during execution that each short operation outside a plan
also needs one durable progress record, updated in place through its final state.
Require an explicit update from every agent, keep its identifier across restarts
and remind the author of an overdue update. Verify concurrent lots independently.
Animate only running work. A completed lot turns green while its siblings continue.
Never infer success from silence. Automatic enforcement outside the current reporting
contract remains unassigned.

[Outstanding differences](README.md) · [Current behavior](../current/interactions.md)

## IN-002 Operation state and progress requests

On 1 January the operator reported an overloaded plan field. Verify on a phone that the progress field contains percentages only. The supervisor chose to put the target version and deployment context in the accompanying text. This requires no new interface approval or schema change for the sender.

- Status: retained
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r29–r34, activity and quota review
- Evidence: [operations.md](../../protocol/operations.md)

For the 31 December mobile report, verify the r8 [two-line entry](../../design/progress-r8.html) on an upgraded phone. Confirm a numbered lot, distinct step and overall percentage after loading earlier pages, the open arc and state when a sender repeats the title, and the absence of unknown numbers and stale estimates. Preserve the plan grouping option, original messages, access checks and recovery in details.

Verify sender adoption, client support for a native progress request and the distinction between ordinary activity and executing an approved plan. Review waiting, blocked, failed and complete states, a possible timeline, labels, plan style and the quiet quota gauge versus a transient reminder. The operator approved the two-line [progress sample](../../design/etapes-r35-bleu.html). Verify reporting on upgraded clients separately.

## IN-003 Decision taps and live permissions

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · 30 December, freeze and r38 follow-up
- Evidence: [terminal-permission.cjs](../../../tests/access/terminal-permission.cjs)

On a physical handset investigate repeated plan approval taps separately from prompt delivery. After interruption verify a single resolution of the original request, unchanged native options and no key on a replaced menu. Recheck a real approval wait and refusal on both clients.

For the next pair of real adjacent decisions, compare [the local record](../../protocol/permission-evidence.md) after restart with what the operator saw. Verify the retained receipt during terminal inspection and a new notification for the second request. Separately verify any remembered grant on a fresh authorized instance of the same client. Keep unchanged menus, identical successors, unrelated tools and a lost reply open for handset comparison after restart. Controlled [r4 cases](../../governance/acceptance.md#verifiable-permissions) cannot establish what an earlier client remembered.

## IN-004 Other permission providers

- Status: retained
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r34, client-specific requests
- Evidence: [permission.md](../../protocol/permission.md)

Have another capable adapter declare its own choices and verify the outcome against the exact original request. Refuse an unavailable choice and preserve workstation limits. An activity report does not supply native options.

## IN-005 Wider action execution

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D25, D45 and scenarios 13, 17, 24–26
- Evidence: [actions.md](../../protocol/actions.md)

Extend beyond one paired agent to declared folder and server operations, including authorized system administration. Verify identical typed inputs on desktop and phone, API and MCP selection, immediate tracking, background work and resumption. Exercise one executor under contention and multiple permitted hosts. A changed offer or unknown outcome cannot start another effect.

## IN-006 Interaction design assumptions

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D38–D39
- Evidence: [forms.md](../../protocol/forms.md)

Review the generality of asynchronous tracking, time limits and declarative form restrictions for new action providers. An implementation on current adapters cannot confirm those original assumptions for every client.

## IN-007 Automation and reminders

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D29, D58 and scenario 27
- Evidence: [actions.md](../../protocol/actions.md)

Clarify personal reminders, scheduled actions, delegation, missed occurrences and suspension on loss of rights or departure of an author. A supervisor's own night scheduling is a separate workflow.

## IN-008 Assistant reminders

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S7
- Evidence: [actions.md](../../protocol/actions.md)

Consider whether a connected assistant may propose or set a reminder for a person and what consent, revocation and expiry it would require.
