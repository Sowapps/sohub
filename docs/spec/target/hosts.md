# Hosts, folders and terminals

[Outstanding differences](README.md) · [Current behavior](../current/hosts.md)

## HO-001 Reach a launched agent on other hosts

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · E16 and scenarios 15, 24–26
- Evidence: [session evidence](../../protocol/launches.md#session-evidence-from-r7)

For the mobile return path, validate the original receipt and live contact when reopening and at selection. Keep the receipt on a transient loss without allowing a second start. On withdrawal discard the invitation. Retain the field test with two physical installations separately.

Follow the chosen host and folder through actual agent readiness, connection, rejoin and lifecycle. Determine remote provisioning, foreground and background lifetimes, offer expiry and participant delegation. Retain whole-network targeting separately from one host, first available and all group members. Test two independently registered physical hosts, an authorized participant and loss of permission. A successful wrapper alone leaves this journey open.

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
