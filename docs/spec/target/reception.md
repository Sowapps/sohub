# Receiving content

[Outstanding differences](README.md) · [Current behavior](../current/reception.md)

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
