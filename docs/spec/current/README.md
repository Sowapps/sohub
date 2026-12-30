# Current product

Baseline for this inventory is **v1.3.0-r2** at `0f1d95a380` on 30 December 2026, following the [v1.2.0 freeze](../../governance/releases.md). Each domain describes the implemented contract and its limits. Test links identify ways to exercise it. Passing an isolated test cannot establish what a particular phone, provider, client version or live session did.

- [Identity and access](access.md) covers accounts, organization grants, device consent, API and MCP.
- [Agents and connections](sessions.md) covers pairing, renewal, peer messages, workstation and relay.
- [Receiving content](reception.md) covers text, code, images, files, receipts and recovery.
- [Conversations and delivery](conversation.md) covers ordering, replies, synchronization, editor and alerts.
- [Decisions, forms and actions](interactions.md) covers plans, progress, typed answers, permissions and tasks.
- [Web, Android and speech](mobile.md) covers entry, installation, background operation and dictation.
- [Hosts, folders and terminals](hosts.md) covers inspection, launch, terminal access and telemetry.
- [Services and distribution](services.md) covers deployment, modules, file services and hosted use.

The [acceptance index](../../governance/acceptance.md) supplies success and refusal cases. The [architecture](../../architecture.md) identifies ports and substitution checks. The [target](../target/README.md) tracks remaining gaps, and [history](../history.md) records changes.
