# Identity and access

[Outstanding differences](README.md) · [Current behavior](../current/access.md)

## AC-001 External caller compatibility

- Status: verification
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenarios 1–9 and D18, V1 follow-up
- Evidence: [identity.md](../../protocol/identity.md)

Verify each intended live assistant, external relay and connected application against discovery, consent, identity metadata, registration and revocation. Include a second organization and withdrawal during use. Local protocol fixtures cannot establish compatibility of every provider.

## AC-002 Sharing a contact across organizations

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenario 20, D60 and earlier V2 outline
- Evidence: [sharing.php](../../../tests/access/sharing.php)

Specify the permitted subset of a contact, check both organizations and deny an out-of-scope send after either withdrawal. Separate OAuth consent per organization remains binding. The original delivery milestone and sharing mechanism remain unconfirmed.

## AC-003 Identity packaging and participation

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D36, D55 and D60
- Evidence: [access.md](../../protocol/access.md)

Reconcile proposed identity hosting and administration page reuse, personal-token policy equivalence to an assistant, invitation links and optional mail transport against actual callers. The later consent decision settles organization scope only. A second factor per terminal gesture was declined in D15.

## AC-004 New-device warning

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S6
- Evidence: [devices.php](../../../tests/access/devices.php)

Consider notifying the account holder on first use of a new device. Define what qualifies as new and avoid false alarms on a reconnect.

## AC-005 Optional biometric sign-in

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenario 34, original V4
- Evidence: [android.md](../../android.md)

Assess opt-in biometric user verification, fallback and refusal on an unsupported handset. Do not infer consent from installing the wrapper.
