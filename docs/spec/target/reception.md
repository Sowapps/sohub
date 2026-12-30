# Receiving content

[Outstanding differences](README.md) · [Current behavior](../current/reception.md)

## RX-001 Recipient policy and temporary storage

- Status: approved
- Horizon: v1.3.0-r3
- Source: [Reception brief](../../specification-sources.md#reception) · 30 December 2026, MEMORY132 lot 4
- Evidence: [Recovery matrix](../../governance/acceptance.md#recovering-an-original-delivery)

Apply one effective receiving choice per contact and content type on Codex and Claude terminal relays and the remote MCP channel. Cover text, code, images and form files. A mixed message can use different representations for its parts. Code inherits the text threshold unless explicitly overridden. Keep the local path private. Resolve inheritance and actual reader capabilities before delivering. Preserve the selected recipient's temporary directory wherever a local file can be written. Refuse an unavailable or unsafe destination without silently writing elsewhere.

Demonstrate the selected mode and full recovery of original data after interruption on both routes. Distinguish availability, retrieval and observed reading. Deny a different recipient and revoked access. Never infer reading from a reference or replay an uncertain effect.

## RX-002 Defaults, overrides and help

- Status: approved
- Horizon: v1.3.0-r3
- Source: [Reception brief](../../specification-sources.md#reception) · 30 December 2026, MEMORY132 lot 5
- Evidence: [preferences.cjs](../../../tests/access/preferences.cjs)

After a rendered design, let authorized users change defaults and contact overrides in the app, see the inherited value and restore inheritance. Check persistence after reload and refusal for an unauthorized user. Expose explanations and a side-effect-free simulation to both MCP clients. Compare the integration guide and simulation with the choices actually applied by RX-001.

## RX-003 Unread references

- Status: retained
- Horizon: unassigned
- Source: [Reception brief](../../specification-sources.md#reception) · 30 December 2026, opening review
- Evidence: [batch.md](../../protocol/batch.md)

Assess how to identify an outstanding reference when another message arrives, recover it and expose missing evidence. Compare a partial read with confirmed completion. No automatic resend, acknowledgement or escalation policy has been selected.

## RX-004 Additional representations and transports

- Status: proposed
- Horizon: unassigned
- Source: [Reception brief](../../specification-sources.md#reception) · 30 December 2026, extension examples
- Evidence: [architecture.md](../../architecture.md)

Evaluate content-specific or MIME-based strategies for JSON, CSV, XML, audio, video, archives, documents, action results, logs, sites and resources, trees and arbitrary binary data. Compare a future stream or Git repository with a bounded file. Identify ownership, interruption, authorization and completeness checks without assuming that any example is a committed adapter. Threshold changes, quotas and retention periods remain open.

## RX-005 Field receipt across real hosts

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · r31–r33 and r2 recovery review
- Evidence: [transfer.py](../../../tests/transfer.py)

Compare real image receipt, complete file reads, local paths and later recovery on an authorized remote client. Include interrupted uploads, changed contacts, private attachment access and refusal after withdrawal. An isolated transfer test leaves device and deployed-tool compatibility open.
