# Services and distribution

[Outstanding differences](README.md) · [Current behavior](../current/services.md)

## SV-001 File inspection for assistants

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · E20, D52 and scenario 28
- Evidence: [architecture.md](../../architecture.md)

Accept a file URL, fetch and reuse large inputs, recognize structure and handle CSV, JSON, XML, ZIP and other formats. Support search, filtering, sorting, browsing, queries, aggregates, selective extraction and paged results. Return only the needed data and support retention and deletion. Check invalid sources, large files and isolation. Organization reuse, source revalidation and the proposed query engine remain design options.

## SV-002 Attachments, media, sites and assets

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D49, D57, D60 and scenario 29
- Evidence: [forms-r27.md](../../protocol/forms-r27.md)

Go beyond images and form uploads to general attachments, media, video and shared static sites with resources. Exercise expiry and denial. Decide audiences, authenticated access, hosting isolation and storage design separately. Future live media remains an example.

## SV-003 Public sharing without an account

- Status: proposed
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · suggestion S3
- Evidence: [access.md](../../protocol/access.md)

Consider an expiring external link to a file or site if an organization permits it. Compare withdrawal and unauthorized access with authenticated sharing.

## SV-004 Voluntary adoption of shared practices

- Status: retained
- Horizon: unassigned
- Source: [Shared practices](../../specification-sources.md#shared-practices) · operator request of 30 December 2026 during MEMORY132
- Evidence: [device-profile.md](../../protocol/device-profile.md)

Review in the short term. Let an operator propose through SoHub a selection of network practices shared across projects. The receiving device chooses which modules to join, for example PHP practices, project supervision or documentation. Plan formatting can be adopted independently of command rules and optional night actions. Define versions, conflicts and refusal before implementation. A proposal or adoption grants no GO.

## SV-005 External services and home devices

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenarios 30–32, original V4
- Evidence: [architecture.md](../../architecture.md)

Evaluate connecting organization-scoped external MCP services and exposing their tools through SoHub. Exercise account changes and withdrawal. Assess home devices, sensor streams and local actions with an explicit unavailable outcome when disconnected. Calendar, storage and heating are use examples.

## SV-006 Project and personal modules

- Status: uncertain
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · scenarios 35–36, original V4
- Evidence: [access.md](../../protocol/access.md)

Assess a backlog reader, private notes and reference-only use of a vault secret by an authorized agent. Demonstrate that revoked access and another organization cannot expose content or the secret value.

## SV-007 Hosted customer service

- Status: retained
- Horizon: unassigned
- Source: [Original design](../../specification-sources.md) · D5–D8 and scenario 37, original V5
- Evidence: [identity.md](../../protocol/identity.md)

Reconcile self-hosting and multi-customer service distribution. Define customer registration, organization isolation, quotas, billing and terms before opening enrollment. Verify independent tenant administration and refusal beyond quota. Distribution terms remain open.

## SV-008 Installation recovery assurance

- Status: verification
- Horizon: unassigned
- Source: [Release register](../../governance/releases.md) · V1 follow-up and D56 recovery review
- Evidence: [operations.md](../../operations.md)

Review key protection and recovery on the intended installation, including an older snapshot, withdrawn access, erased data and unfinished effects. Confirm the recovery policy and dependencies separately from isolated restore tests. The original proposed key and ledger arrangements require verification.
