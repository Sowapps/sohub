# Release scope and deferred work

The project lead maintains this register across plans and sessions. Record each retained need when it is agreed, even if its release is unknown. Link to the detailed criteria instead of duplicating them. Keep the original source and dated interpretation in the private record. Only an approved plan authorizes implementation.

## V1 · agreed scope

The [implementation register](v1.md) tracks the foundation and the first direct conversation between a phone and an existing agent on a connected host. The operator brought this journey forward from the original messaging sequence.

| Mobile decision · 22 December 2026 | Evidence required |
| --- | --- |
| One web interface for desktop and phone, installable as a PWA. Native packaging follows V1. | `web.install` covers installation and reopening. Test direct browser access separately. |
| Optional Web Push on supported devices. | `web.push` covers permission, background notification and reopening the right conversation. Check denial and loss of subscription. A notification never proves delivery or reading. |
| Associate the phone and identify its contact points independently of installation and notification consent. | `pair.review` and `pair.activate` cover association. Verify that a new client can declare different capabilities without changing the existing conversation format. |

See the [mobile acceptance cases](../design/README.md#mobile-decision). These decisions supersede the earlier conditional recommendation about whether to offer a wrapper.

## Retained work awaiting a release

| Need and origin | Assignment criterion and next review |
| --- | --- |
| **Mobile wrapper** · operator direction, 22 December 2026. Reuse the web UI, preserve browser and PWA access, and expose supported native capabilities through contact declarations. | After V1. Review at V1 closure and when preparing each later release. Use physical-device results and the first required OS integration to propose a concrete release. Review alongside the inherited Android milestone at the latest. Select platforms, technology and permissions separately. |

For the wrapper, assess device information, system sharing, notification integration and device actions. The comparison of mobile architectures establishes no blanket permission or requirement to collect phone data. Keep device association explicit when several clients run on one phone.

## Earlier release outline · pending review

The original design's delivery section provides the following planning references. Check each against the operator's decisions before assigning work. The original Android milestone and the wrapper have separate histories.

| Release | Topics to reconcile |
| --- | --- |
| V2 | Remaining agent and server capabilities, session lifecycle, terminal, dynamic forms, delivery policies, groups and sharing between organizations. |
| V3 | Declared commands and actions, attachments, media, shared sites and assets, file inspection for AI clients, rules and reminders. |
| V4 | External MCP services, modules, home devices, Android integration and biometrics. |
| V5 | Hosted service for additional customers, organization registration, quotas, billing and terms. |

Keep open ideas such as activity labels and message detail filters separate from commitments. The seven inherited suggestions and unconfirmed decisions remain outside agreed scope unless explicitly accepted.

## Review and carry-forward

Before each plan, check the target release and every unassigned item. At each release boundary, reconcile unfinished criteria and propose a release for each eligible need. If an item remains unassigned, retain its reason, next review and assignment criterion. When assigned, move it into the target release with a link to its acceptance criterion and preserve the decision history. At closure record evidence or the next destination. Only an explicit operator decision can retire a retained need.

**22 December 2026 · operator decision.** An assistant allowed to use tools for one organization needs separate consent for another. Bind each authorization and its tokens to the selected organization. Exercise independent withdrawal. This decision covers that boundary only.

## V1 follow-up after the integration run

After plan C, five outcomes remained. After plan D, the [implementation register](v1.md) retains the physical phone reply. Also carry forward acceptance on a physical phone, provider delivery with the app closed, real remote assistant compatibility, identity metadata and registration coverage, key protection review and the container run. These are dependencies or unverified parts of existing outcomes. Keep the installed web client and desktop browser in scope. A native wrapper remains a later release item until its assignment criterion is met.

**23 December 2026 · plan D.** Checked tmux submission replaces the absolute input guarantee within V1. Local draft handoff to mobile remains an operator idea for later review if the agent client can expose the draft and its owner can approve sharing. Never infer consent from a busy editor. Review with the next client capability assessment.

**23 December 2026 · plan F.** Carry default shared Codex daemon support into the next agent compatibility review. Assign it when a trustworthy live client-to-thread association can be checked across changes of conversation. Direct Codex sessions remain in V1. Draft sharing stays unassigned.

**23 December 2026 · development environment.** The isolated Docker run and the persistent development restart passed. Keep the physical Android exchange, closed-app push, real model, identity and key checks open. Review image build time before the next change to the Forge image. Preserve the supported Web5 PHP recipe, the database driver and the Node-free runtime.

**23 December 2026 · plan G.** First-device registration is available on Android and desktop, with an editable platform suggestion. The first-party sign-in skips the sole membership. The owner can change a password, an eligible administrator can issue a temporary credential, and installation owners have console recovery. The prepared host flow requires a registered browser and a private offer to that account and organization. The direct Codex child of a Bash pane can be selected explicitly when its native log is held by that process. This does not cover shared daemon ownership. Keep the physical reply, closed-app notification, concurrent Claude input stability and other pending checks open. No stable tag until release criteria are met.

**23 December 2026 · plan H.** The prepared connection survived a paused approval and repeated discovery failures in isolation. Chromium displayed the private notification with no SoHub page open and an active browser session. Keep physical Android installation, external push through the development gateway, the intended live model reply and confirmation on the phone open. Recheck concurrent client behavior on updates. The wrapper remains separate. No release tag.
