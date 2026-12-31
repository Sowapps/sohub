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

## SV-011 General document intake

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#documents)
- Evidence: [Picker and receiver limits](../current/reception.md#pictures-and-submitted-files)

Extend [SV-002](#sv-002-attachments-media-sites-and-assets) to attach a local document in ordinary chat without a form, file renaming or conversion to an image. Cover text, Markdown, code in different languages, structured data and other documents. Treat this as an open set. Separate what can travel as opaque bytes from what can be displayed, indexed or processed.

Supervisor proposal: share one format policy across chat, forms and [incoming shares](mobile.md#mb-006-share-a-document-into-a-conversation). A form may narrow the selection. State limits on count, size and media types before transfer. Account for missing or misleading names and types, Unicode, duplicate names and mixed selections. Explain each refusal and preserve other items and the draft.

Check the same Markdown bytes under .md with a Markdown type, generic type or no declared type, and source with a script extension. Verify file identity, display name, size, complete content and destination on receipt. Test a valid chat attachment refused by a narrower form, a lost response and cancellation on a slow upload. Preserve ordering, correlate retries to the original send and distinguish stored, delivered, retrieved and actually consumed. A reference alone proves no read.

## SV-010 Inert storage and explicit use

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#documents)
- Evidence: [Existing form file handling](../../protocol/forms-r27.md)

Protect the service and recipients even when the sender is trusted. The following controls are supervisor proposals for acceptance. Keep the original display name separate from an opaque storage identity outside public and executable locations. Treat paths, extensions, declared types, markup and embedded instructions as untrusted. Enforce quotas and validate at each boundary. Never derive a filesystem path or handler from the sender's name.

Check scope at upload, retrieval and preview, including withdrawal during transfer. Expire temporary data and clean up partial copies. Serve unknown data as a download only where authorized. Isolate active content, escape source previews and limit any inspection or extraction. Refuse unsafe paths, oversize expansion, type confusion and cross-organization references. A code file must round-trip without executing on the host or rendering active content for a recipient. Running it requires a separate authorized operation. Decide retention, allowed previewers and applicable scanning requirements before enabling them.

## SV-012 Extensible service offers

- Status: retained
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#network-capabilities)
- Evidence: [Current service boundaries](../current/services.md) · [host starts](../current/hosts.md#one-start)

A device may offer additional services of its owner's choosing, including execution where explicitly permitted. The set of operations is open. Availability depends on what that device can actually run and what it authorizes. Adopting a practice, reading a document or seeing an offer grants no execution right.

Supervisor proposal informed by the distributed media brief:

1. Describe a versioned operation independently of its provider. Expose authorized schemas, examples, formats, native options, implementation, model, license, costs and compatible host instances. A service can use multiple engines and an engine can provide several services. Test adding a service unrelated to media and substituting another adapter through the same contract.
2. Check observation time, CPU, memory, GPU and video memory, storage, local assets, concurrent work and interactive reservations. Distinguish missing, stopped but startable, ready, busy, degraded, offline, unknown and denied. Do not disclose private host inventory through denials. Expired evidence cannot select a ready instance.
3. Respect an explicit target. For automatic selection explain material quality, cost or timing tradeoffs. Test a specific host, one eligible group member and network-wide eligibility without confusing selection with broadcast. Recheck grants and resources at execution. A stopped service needs start authority. Waking a host needs separately configured authority and evidence of readiness. Otherwise wait, offer a compatible alternative or explain refusal.
4. Reuse existing requests, task history and transfers where compatible. Follow durable submission, stages, available progress, safe diagnostics, partial outputs, cancellation, controlled resumption and completion notice. After a lost result or changed executor, reconcile the original request before retrying. Revoke mid-run and verify access to existing outputs independently.

Before implementation decide service registration authority, compatibility negotiation and fair resource allocation. No generic command transport or installation follows from this need.

## SV-013 Apply client integration settings

- Status: retained
- Horizon: later
- Source: [31 December 2026](../decisions-2026-12-31.md#network-capabilities)
- Evidence: [Current opt-in profile and inspection](../../../scripts/dev/README.md#complete-session-tool-profile)

Make SoHub able to apply settings on the selected client. A local script and a managed host operation are alternatives. Neither is selected. The existing render and inspection steps alone do not install settings.

Supervisor proposal: compare client, version, account, profile, bridge identity and effective policy with the intended scope. Show the difference between the normal subset, all reviewed tools and a rule that could include future tools. Require explicit authority for the chosen scope. Stop on unknown policy, denial, unsupported version, wrong bridge or conflicting edits.

Preview the exact non-secret changes. Preserve unrelated settings and a private recovery copy. Apply once, validate syntax and stored values, then check the intended running process after a controlled reload or single restart. Verify a permitted read, refusal on another server and continued operation after relaunch. Check that the same request makes no further change. On failure restore only owned changes, preserve concurrent edits and verify recovery. Keep installation, live client approval, server permissions and operator authorization distinct. Repeat independently for Codex and Claude Code.

## SV-014 Media production

- Status: proposed
- Horizon: unassigned
- Source: [31 December 2026](../decisions-2026-12-31.md#creative-work)
- Evidence: [Existing service boundaries](../current/services.md)

Evaluate the [eight-part proposal and seven creative trials](../media-qualification.md) against [extensible service offers](#sv-012-extensible-service-offers). Begin with one authorized, reproducible render and conversion, including failure and editable sources. Keep professional rights, host capacity, model selection, output quality and every later increment open. A list of candidates or a playable file alone is insufficient evidence.
