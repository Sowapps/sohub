# Hosts, folders and terminals

[Outstanding differences](README.md) · [Current behavior](../current/hosts.md)

## HO-001 Reach a launched agent on other hosts

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · E16 and scenarios 15, 24–26
- Evidence: [session evidence](../../protocol/launches.md#session-evidence-from-r7)

Prove the [current launch path](../current/hosts.md) on two independently registered physical hosts, including the first reply and loss of permission. Determine remote provisioning, foreground and background lifetimes, rejoin after an instance change, offer expiry and participant delegation. Retain whole-network targeting separately from one host, first available and all group members.

## HO-002 Interactive terminal

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D17, D24 and scenarios 16 and 23
- Evidence: [terminal-live.cjs](../../../tests/access/terminal-live.cjs)

Study a declared, integrated terminal with free input in the selected folder and measurable echo below the original 300 ms target under load. Establish input authority and reject a switched session. Capture viewing and guarded prompt replies do not provide this capability.

## HO-003 Machine and folder model

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D28, D41 and D60
- Evidence: [launches.md](../../protocol/launches.md)

Review the proposed common model for servers, workstations and home hosts, project folder declarations, command ownership and terminals managed by a link. Confirm which powers each host can expose. A fixed inventory of particular machines is outside the product design.

## HO-004 Server state and telemetry

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D50 and D59
- Evidence: [connections.md](../../connections.md)

Clarify server health, the owner of the telemetry source and how to distinguish independently measured state from a host's declaration. Test stale or conflicting observations before treating either as current health.

## HO-005 Silence alert

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S2
- Evidence: [connections.md](../../connections.md)

Consider a separate alert after a declared interval without telemetry. Distinguish an unavailable observer from an actual outage.

## HO-006 On-call escalation

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S4
- Evidence: [alerts.md](../../protocol/alerts.md)

Consider sending a server alert to one on-call recipient and moving on if nobody claims it. Check simultaneous claims and a late first response.

## HO-007 Fault and recovery alerts

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S5
- Evidence: [alerts.md](../../protocol/alerts.md)

Consider alerting a chosen group on a server fault and recovery. No milestone or automatic trigger is agreed.

## HO-008 Conversation at creation

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#agent-lifecycle)
- Evidence: [Current receipt and session evidence](../current/hosts.md#one-start)

A person starts an agent and sees its conversation directly in the ordinary list as soon as it is created, including while it starts. Selecting that entry opens the same thread. There is no separate recovery journey in normal use. Distinguish creation, an accepted run, a reachable recipient and actual response. Keep failure or uncertainty visible. A rejected request creates no apparent live agent.

Supervisor interpretation to test: correlate a pending entry across reloads and replace its state in place on fresh evidence. Check a delayed start, immediate failure, duplicate receipt, return from another device and two concurrent starts with the same label. One run cannot produce duplicate entries or follow an unrelated instance. Keep the existing receipt for diagnostics.

Agents remain referenceable across old conversations and relationships with permanent agents. Test dozens of older entries and two identical display names. An archive or changed link must not silently retarget a relationship or grant access. Decide how to organize old entries, when a resumed agent retains its identity and which relationships need renewed approval before fixing a lifecycle policy.

## HO-009 Simple launch and initial context

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#agent-lifecycle)
- Evidence: [Existing launch contract](../../protocol/launches.md#starting-one-declared-agent-in-r37)

Start with a client choice such as Codex, an applicable effort and useful preset values. A routine launch works without advanced setup. Preserve the operator's preference to show a relevant fixed value as disabled if such settings exist. Expose deeper choices only where a client and its host support them. Test a host with one fixed profile and a second with several allowed choices. Refuse stale or unsupported values without silently substituting another agent.

Retain optional starting context and selection of shared rules, SoHub functions and permitted server services. Decide defaults, how to select rule subsets, and who may grant each operation. Membership in a rule set grants no service rights. A client cannot widen the authorized profile. Check a revoked service immediately before use.

Open design choice: distinguish context supplied at creation from a first message composed during startup. The supervisor proposes holding that message for the intended thread until its writable recipient is verified. Check delayed binding, cancellation and reconnection without losing or duplicating context. Never route a pending message by label. The present contract accepts no prompt or arbitrary argument.
