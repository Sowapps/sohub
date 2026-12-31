# SoHub product specifications

[31 December decisions and open needs](decisions-2026-12-31.md) · Operator requirements, supervisor choices and proposals by domain.

For a message missing from a running agent, start with [delivery](current/conversation.md), follow the [recipient binding](current/sessions.md), then compare the [read evidence](current/reception.md) with the [open reception needs](target/reception.md). A visible notification alone answers none of those checks.

The [current specification](current/README.md) describes observable behavior and limits. The [target specification](target/README.md) covers outstanding differences, including missing evidence. The [source inventory](../specification-sources.md) explains the original decisions and gaps. The [history](history.md) keeps the reasons for changes. The [release register](../governance/releases.md) owns version scope and progress.

| Domain | Current | Target |
| --- | --- | --- |
| Accounts, organization grants, device consent, API and MCP | [Identity and access](current/access.md) | [Open items](target/access.md) |
| Pairing, renewal, peer messages, workstation and relay | [Agents and connections](current/sessions.md) | [Open items](target/sessions.md) |
| Text, code, images, files, receipts and recovery | [Receiving content](current/reception.md) | [Open items](target/reception.md) |
| Ordering, replies, synchronization, editor and alerts | [Conversations and delivery](current/conversation.md) | [Open items](target/conversation.md) |
| Plans, progress, typed answers, permissions and tasks | [Decisions, forms and actions](current/interactions.md) | [Open items](target/interactions.md) |
| Entry, installation, background operation and dictation | [Web, Android and speech](current/mobile.md) | [Open items](target/mobile.md) |
| Inspection, launch, terminal access and telemetry | [Hosts, folders and terminals](current/hosts.md) | [Open items](target/hosts.md) |
| Deployment, modules, file services and hosted use | [Services and distribution](current/services.md) | [Open items](target/services.md) |

Follow a decision from its source to the current behavior, the remaining need and the named check. An original scenario describes an intended use. The scope of an implementation or decision can cover only part of it. Examples, proposed mechanisms and the original V2–V5 outline do not establish release assignments. See the [guides](../guides/README.md) for recording a change.
