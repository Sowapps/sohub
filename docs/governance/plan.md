# First release · planning baseline

**22 December 2026 · design review against 3acf464.** On a phone the operator should be able to manage devices and access, select an existing Codex session on the development host, send one text message, see its actual status and receive the linked reply. This requires the complete foundation plus the first direct messaging path. Production installation belongs to infrastructure after its migration.

## Evidence at the starting revision

Eleven of eleven foundation scenarios reviewed below. No full scenario signed off in this review. The references are existing partial checks or design evidence. They use synthetic identities or isolated services. A source review gives no new delivery credit. Changes outside the revision are excluded.

| Foundation case | Existing evidence in the repository | Proof still required before acceptance |
| --- | --- | --- |
| 1 · Account and phone | `tests/pairing.php`, one-use challenge | Sign in on a PC, review both devices and organization, activate the phone once. Reject reuse, expiry and changed candidate. |
| 2 · Delegated MCP | `tests/mcp.php`, transport and tool visibility | Real delegated client at intended audience. Revocation must deny the next call during a session. |
| 3 · Personal token | `tests/http/`, shared registry | Issue a scoped token and compare equivalent API and MCP results with real credentials. Reject a different audience. |
| 4 · Identity | `src/Application/Context.php`, synthetic actors | Connect an SSO client and a direct service. Distinguish actor, represented person and current organization. |
| 5 · Installation locks | `tests/administration.php`, storage guards | All four combinations through actual registration and pairing. Refuse an uninvited user. |
| 6 · Isolation and roles | `tests/administration.php`, concurrent administrator removals | Exercise web, API and MCP with two organizations. Retain one usable administrator at each level without implicit content access. |
| 7 · Operations | `tests/backup.php`, `tests/migrations.php` | Fresh installation, upgrade, recovery elsewhere and rollback. Prove an old snapshot cannot reactivate a withdrawal. |
| 8 · Ownership | `tests/revocation.php`, device and point revocation | Verify private and shared listings, revoke during an open connection and deny reconnection. Repeat on the terminal when available. |
| 9 · Scope and rate | `tests/admission.php`, `tests/versioning.php` | Prove token expiry, fixed targets after catalogue growth, revocation and throttling across all interfaces. |
| 10 · Personal data | `tests/audit.php`, journal integrity | Export only authorized data for one participant, erase it, expire journal data and check recovery. |
| 11 · Language and offline | `web/locales/`, `tests/web.php`, browser shell | Select French and English. Disconnect, show age, retain an unsent draft and prevent cross-account disclosure or automatic replay. |

The initial messaging tests cover direct acceptance, concurrent operations, linked replies, queue recovery, host dispatch and guarded simulations. Read-only tmux observations and discovery by real clients do not establish safe live input. The first release journey has **zero of one** verified physical phone round trips.

## Proposed development order

Active engineering time is a provisional planning range. Exclude waiting for inputs, infrastructure, external review, production and a new solution if the terminal experiment fails. Re-estimate from measured results after the first time box. These are milestones for approval, not authorization to implement.

| Lot | Starting point → observable result | Estimate |
| --- | --- | --- |
| A · Feasibility and baseline | Simulated submission → documented pass or no-go per real client in a disposable session. Establish the exact permissions and possible failure before any live use. Inspect container prerequisites via scoped scripts. | 30–60 min |
| B · Identity and access | Test contexts → approved real account journeys, invitation, grants, scoped tokens and enforced access matrix on all three interfaces. Cases 2–6 and 9. | 2–4 h |
| C · Devices and web | Challenge and limited shell → rendered approved screens, pairing, revocation, working phone session, languages and offline behavior. Cases 1, 8 and 11. | 1–2 h |
| D · Data and operations | Storage primitives → installation, migration, rollback, restored withdrawals, export, erasure and retention. Cases 7 and 10. | 1–2 h |
| E · First messaging path | Simulations → registered host, safe direct handoff, automatic refresh and one real phone round trip. Requires A to pass and the relevant B–D gates. | 1–2 h |
| F · Development acceptance | Disposable composition → persistent isolated development site, independent review, counterexamples and recovery rehearsal. | 30–60 min |

Total conditional estimate **6–12 active hours**. A failed gate leaves that lot open. Do not equate time spent, prototypes or scenario coverage with acceptance.

### Proposed first autonomous lot

Stop at one hour. First spend up to 10 minutes checking the approved branch, available host permissions and client versions. Spend up to 35 minutes looking for a single submission operation owned by the client that can prove the conditions in the [delivery review](../protocol/conversations.md). Spend the remainder recording the result, failure evidence, current estimate and recommendation. Stop early if a prerequisite is demonstrably unavailable. Use isolated synthetic accounts and sessions only. Never interact with an operator session.

A development website requires a distinct persistent composition. Use a scoped script to check engine access, project isolation, PHP image and routes before starting services. Keep fixtures and private data outside the web root. Verify browser, API and MCP access through the development gateway, database persistence, worker recovery, update and rollback. Use the existing test launcher separately. No production credentials or deployment changes.

## Decisions and dependencies

- Obtain the referenced approved account specification. It defines sign-in, consent, account and account administration. The received summary does not contain those complete pages and rules. Confirm organization selection, consent and personal-token scope, reserved actions and invitation delivery before B.
- Confirm recovery policy, retention periods, acceptable data loss and recovery time before D. Verify the engine access path and development route before F. A test-only composition cannot provide that route.
- The messaging priority changes the original full second-release sequence. Start with existing sessions. Keep optional group policies, automatic pickup, question-specific input, detail filters, cross-organization sharing, free terminal use, session launch, native packaging and file transfer outside the pilot.
- Reconcile two timing conflicts with the operator. Device revocation is foundational but a terminal appears later. A shared HTML file is mentioned in second-release tests while file storage comes later. Preserve both counterexamples for the first release that exposes the relevant surface.
- Before a public service, validate final addresses and identity, real remote MCP clients, mobile notification delivery, operating capacity and recovery with infrastructure. Before third-party distribution, resolve product naming, licensing and redistribution review. These are separate decisions.

## Design review evidence

[Responsive previews](../design/index.html?p=23) cover the original eleven screen roles and thirteen additional states or examples. Check the [design system](../design/system.md) and [protocol examples](../protocol/exchanges.md) together. The original source documents and private comparison results are kept outside the public tree. The design has had a self-review. An independent review and operator acceptance remain open.
