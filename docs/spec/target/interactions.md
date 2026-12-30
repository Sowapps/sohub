# Decisions, forms and actions

[Outstanding differences](README.md) · [Current behavior](../current/interactions.md)

## IN-001 Compact progress by lot

- Status: blocked
- Horizon: v1.3.0
- Source: [Release register](../../governance/releases.md) · 29–30 December, r34–r38 and r1–r2
- Evidence: [etapes-r35-bleu.html](../../design/etapes-r35-bleu.html)

Await the operator's separate visual decision. Keep each lot in chronological position with an icon and at most two lines, updating in place from the creator or observed state. Retain the requested choice of detail, a direct action for an actual blocker and a safe fallback for old reports without lot IDs. Verify resumed history, two identically named lots, an intervening reply and a replaced request. Existing lot identity alone does not deliver this view.

## IN-002 Operation state and progress requests

- Status: retained
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r29–r34, activity and quota review
- Evidence: [operations.md](../../protocol/operations.md)

Verify sender adoption, client support for a native progress request and the distinction between ordinary activity and executing an approved plan. Review waiting, blocked, failed and complete states, a possible timeline, labels, plan style and the quiet quota gauge versus a transient reminder. The exact visual treatment remains undecided.

## IN-003 Decision taps and live permissions

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · 30 December, freeze and r38 follow-up
- Evidence: [terminal-permission.cjs](../../../tests/access/terminal-permission.cjs)

On a physical handset investigate repeated plan approval taps separately from prompt delivery. After interruption verify a single resolution of the original request, unchanged native options and no key on a replaced menu. Recheck a real approval wait and refusal on both clients.

The 30 December 2026 permission review also requires a comparison of the operator's two adjacent decisions with native events after restart. Cover unchanged prompts, identical consecutive prompts, a different next tool and a lost response. Verify remembered grants on a fresh instance separately. Do not equate transport acceptance with execution.

Check the [mobile follow-up](../../design/permissions-r4.html#permission) against an unchanged screen, a second call with identical options and an unrelated tool. Verify direct terminal access while the prior decision remains uncertain and no second tap is sent automatically.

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
