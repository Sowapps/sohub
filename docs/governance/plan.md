# First release · planning baseline

[Stable v1.0.0 scope and remaining checks](v1.0.0.md) · The estimates and checkpoints below describe earlier revisions.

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

## Plan B · approved scope

The initial baseline was 33 of 60 behaviors. The target is 45 of 60. The [register](v1.md) tracks delivered behavior. Historical estimates were withdrawn after [review](lessons.md).

| Lot | Outcome | Initial estimate |
| --- | --- | --- |
| B1 | Reusable supervision tools and lessons | 15–25 min |
| B2 | Enroll and authenticate a host | 25–45 min |
| B3 | Register and display a live session | 30–50 min |
| B4 | Exercise the mobile round trip under the existing input rule | 30–55 min |
| B5 | Remove a device and cut off its access | 25–40 min |
| B6 | Manage membership, roles and installation locks | 40–65 min |
| B7 | Issue, authenticate, constrain and withdraw personal tokens | 45–75 min |
| B8 | Integration checks, actuals and follow-up | 20–35 min |

Administration is reserved for authorized people. Personal credentials are limited to one organization and fixed permissions. A safe real-world handoff remains an independent acceptance gate.

**Total estimate 3 h 50 min–6 h 30 min · V1 55% → 75%.**

## Terminal feasibility results

**22 December 2026 · lot A completed with a negative result for automatic typing.** Baseline `179de9b` passed 665 checks using a private PostgreSQL database, HTTP and synthetic identities. The [tmux test](../../tests/tmux.php) also exercises a non-echoing local reader. The count of verified physical phone round trips remains zero.

| Experiment | Observation | Decision |
| --- | --- | --- |
| tmux 3.6 with Codex CLI 0.179.0 and Claude Code 2.1.347, disposable profiles and loopback model fixtures | Each client received the intended UTF-8 sample once in the happy path. A neighboring pane received nothing. | Transport works in a controlled test. This gives no input ownership guarantee. |
| A second producer types between observation and submission | On both clients, even the frame captured immediately after a local input was identical to the earlier frame. The two samples appeared concatenated in the same editor with an unchanged binding. Neither draft was submitted. | Reject screen-based automatic typing. Keep the delivery pending before any possible effect. |
| Codex native queue with a private authenticated app server and the CLI running inside tmux | The model fixture saw the queued message as a separate user input with the draft still visible. During a held turn the message waited in the observed interval, then ran after release while the draft remained. | Reject under the empty-editor rule. Queue acceptance is insufficient evidence of delivery, origin or permission to act. |
| Local Docker preflight | Test configuration valid. The development account could not query the local engine, including outside the execution sandbox. | Local database tests can continue. Image availability, container execution and hosting remain unverified. |

The tested [tmux interface](https://man.openbsd.org/tmux.1#send-keys) sends keys to a pane. The installed Codex app-server schemas for starting, steering and queueing turns expose no atomic empty-editor precondition. A thread ID can identify a conversation across resumptions. It does not prove that the approved instance still owns the terminal. See [Codex app-server](https://developers.openai.com/codex/app-server/). These findings apply to the tested versions. Real permission dialogues, production credentials and other clients remain unverified. No production writer has been enabled.

## Decisions and dependencies

- The approved account pages and their design were received on 22 December. The operator confirmed separate consent per organization. See [account integration](../protocol/identity.md).
- Confirm recovery policy, retention periods, acceptable data loss and recovery time before implementing recovery policy. A test-only composition cannot provide that route.
- The messaging priority changes the original full second-release sequence. Start with existing sessions. Keep optional group policies, automatic pickup, question-specific input, detail filters, cross-organization sharing, free terminal use, session launch, native packaging and file transfer outside the pilot.
- Reconcile two timing conflicts with the operator. Device revocation is foundational but a terminal appears later. A shared HTML file is mentioned in second-release tests while file storage comes later. Preserve both counterexamples for the first release that exposes the relevant surface.
- Before a public service, validate final addresses and identity, real remote MCP clients, mobile notification delivery, operating capacity and recovery with infrastructure. Before third-party distribution, resolve product naming, licensing and redistribution review. These are separate decisions.

## Design review evidence

[Responsive previews](../design/index.html?p=23) cover the original eleven screen roles and seventeen additional states or examples. Check the [design system](../design/system.md) and [protocol examples](../protocol/exchanges.md) together. The original source documents and private comparison results are kept outside the public tree. The design has had a self-review. An independent review and operator acceptance remain open.

## Registered clients and the reply path

**22 December 2026 · B3 and B4.** A browser with a 390 × 844 touch viewport and synthetic web identity selected a newly registered client, sent text and displayed a waiting item. The authenticated host poll returned only the selected instance. The read-only link left the item pending. Closing the pane invalidated the contact. This was repeated on disposable Codex and Claude clients backed by a loopback model fixture. Neither client received any input. A separate [integration test](../../tests/access/replies.php) simulates both delivery boundaries and exercises actual web requests, bearer authentication, MCP replies, replay and history. It rejects early replies and unsolicited messages.

The safe handoff is still open. To accept an input, a client needs to own the editor and perform the instance, idle, permission and draft checks with submission in one indivisible operation. Reading a screen before typing or queueing a separate turn fails that requirement. The return test also needs a real mobile receiver and an authenticated phone. No fallback types into a live terminal.

## Plan B review · 22 December 2026

The implementation register advanced from **55% to 75%** on the unchanged 60-behavior baseline. Twelve additional behaviors passed their scoped checks. The time estimate above substantially exceeded measured work. See the [forecasting lesson](lessons.md).

| Area | Evidence and remaining limit |
| --- | --- |
| Supervision | Planning and usage scripts passed on disposable records. Actual account counters stay private. |
| Host and sessions | Authenticated host, bounded registration, expiry, lost response and reused pane tested. No automatic terminal entry. |
| Delivery | Browser to pending queue with real isolated clients. A separate MCP reply test uses two simulated delivery boundaries. No physical phone acceptance. |
| Devices | Withdrawal cuts off bound web and MCP access. A separate device remains available. |
| Administration | Existing people, roles and both locks tested. Account provisioning and invitations remain open. |
| Personal access | One list operation per token, explicit targets, owner rights, expiry, audience and withdrawal tested. |
| Integration | Clean archive at `1edc699` passed 705 main checks with HTTP, 161 access checks and the separate browser run. The browser run shares setup checks with the access suite. Isolated tmux and planning checks passed. Upgrading a populated schema from version 11 to 16 preserved the sample rows. Repeating the migration applied nothing. Compose validation passed. The local Docker engine was inaccessible. |

This is a self-review. The browser used a synthetic authenticated identity. Account integration, the input guarantee, the live client receipt and the physical phone reply remain open. No independent sign-off is claimed.

## Plan C · V1 completion

The approved sequence starts at 45 of 62 outcomes (72.6%) after mobile scope reconciliation. It targets all 62 in 105–180 minutes of estimated active work. Verify terminal input ownership, then phone association, web delivery and account isolation, PWA and push, identity, data rights and recovery, installation and the physical round trip. Preserve the [open decisions](releases.md) and do independent work while blocked.

**C1 · 22 December 2026.** The installed Codex app-server schema includes a turn precondition for steering, but no editor or permission precondition for starting a turn. In a new isolated run, the native queue waited for the held turn, then reached the local model fixture while the draft remained. An immediate capture after the local input missed that input on both Codex and Claude. An unchanged tmux binding still permitted concatenation. A client adapter must own the editor and decide inside its input loop. Without that facility keep the item pending. No delivery credit.

**C2 · 22 December 2026.** The 28 association checks cover a single-use proof, wrong accounts, wrong candidate, lock changes, replay and the new point. Two Chromium views (320 and 1024 pixels) completed approval and cleared both views after identity replacement. The 166 access checks include a correlated MCP reply with a simulated terminal boundary, competing driver exclusion, stale receipt refusal and successful web acknowledgement. Authentication here is synthetic.

**C3 · 22 December 2026.** Mobile Chromium returned no manifest or installability errors and activated the service worker. The browser test first tried the settings route with no management grant. It now gives the recipient its inbox rights and checks that missing push configuration leaves chat usable. The 178 access checks cover consent, sealed endpoints, destination rejection, a signed wakeup through a fake transport, duplicate suppression and withdrawal. The isolated worker test checks generic text and the scoped click destination. No push provider was contacted. Physical installation, OS permission prompts and delivery with the browser closed remain unverified.

**C4 · account foundation.** The received sign-in, home and people screens replace the earlier placeholder. The original implementation had only a synthetic web identity and membership controls. Account invitations use a one-use link, with the registration lock and issuer privileges checked on acceptance. The 44 checks in the account browser run cover passwords, throttling, approved application access, scope and callback mismatch, replay, refresh rotation, grant withdrawal, securing the cookie, the first PC and signing out. The two logical origins route to a loopback fixture. Redirect navigation is simulated inside the fixture. The browser test exposed missing Origin on form posts under a restrictive referrer policy. Same-origin requests now preserve it. Assistant consent and active grant withdrawal are separate outcomes.

**C4 · assistant consent.** The 68 account checks including Chromium exercise two organizations, the same registered assistant, refusal, wrong resource, separate grants, an active MCP session per organization, immediate termination of one, survival of the other, rights reduction and refused refresh. Adding a second organization exposed accidental first-option selection. The selector now requires an explicit choice when several organizations are available. The tested provider and callback are synthetic. No external assistant was connected. Dynamic registration, remote metadata and recovery of a lost administrator password are still outstanding.

**C5 · 22 December 2026.** The 76 account checks without the browser include private export, an attempted account override, credential exclusion and invalid login refusal. The isolated encrypted archive was created before logout and restored after logout. The source had zero active sessions and the restored copy had one. Both disposable databases were removed without opening the copy. Reopening and erasure under a retention policy remain unresolved. No automatic replay or blanket invalidation has been introduced.

**C6 · 22 December 2026.** A new PostgreSQL 18 database applied 19 migrations, reported a current schema and consistent queue and applied nothing on repeat. Setup produced one usable private invitation, initialized an administrator and refused a second initialization. The worker reconciled the queue. A clean archive installed the locked dependencies from the local Composer cache. Docker Compose validation passed, engine access was denied. The integrated HTTP check identified an empty normal shell response after adding view checks. A dedicated probe header now distinguishes it from a normal request.

**C7 · 22 December 2026.** A clean account initially had no organization device with which to enroll a host. The enrollment form now explicitly offers a new organization device, in one authorized operation. The 88 account checks include the first computer, a second authenticated browser, association, the device lock, duplicate suppression, registration, a targeted pending message and a simulated terminal boundary. Chromium opened the correct conversation, rejected the wrong view, showed one original and one quoted reply, and acknowledged receipt. The initial text assertion counted the quote as a second original. The corrected test checks the outgoing body and the quote separately. The independent tmux exercise registered actual disposable Codex and Claude clients with loopback model servers. Both retained the queued reference without submission, and both contacts disappeared on pane loss. No physical phone or live client receipt.

**Integration follow-up.** Console recovery was implemented and exercised after the initial account review. The previous link, an ordinary member and reuse were refused. Successful recovery closed prior logins. A populated migration from 16 to 20 retained four sample memberships and four devices. On loopback Apache with a temporary HTTPS certificate trusted by the test browser, the real front controller served setup, native redirects, independent logins, device confirmation, host enrollment and service worker activation. A mobile viewport submitted one message to the exact registered disposable Codex instance. The host retained the pending delivery, the model fixture received nothing and the neighboring pane stayed untouched. No real user session was used.

**Account switch review.** On successful authentication as a different person, withdraw the previous browser login and its bound application views. A rejected sign-in leaves the original login usable. Bind account forms to the displayed login, including assistant consent, so an old form cannot operate on a replacement account. Browser and server checks cover success, wrong credentials and stale consent.

## Plan C outcome · 22 December 2026

**V1 implementation moved from 45/62 (72.6%) to 57/62 (91.9%).** The target of 100% was missed. The denominator stayed fixed. The [open outcomes](v1.md) are guarded submission, real client evidence, a physical phone reply, policy-driven erasure and safe reopening after an older restore.

On a clean archive at `75cb632`, [the integration script](../../scripts/dev/acceptance.sh) passed 725 main checks including HTTP, 178 access checks, 28 association checks and 98 account checks with Chromium. Additional browser checks, the notification worker, isolated tmux and planning tools passed. These suites overlap. The independent loopback HTTPS drill on the same archive confirmed native redirects, service worker activation, phone-sized browser enrollment, routing to one pinned Codex pane and cross-device sign-out. The empty-database drill applied all 20 migrations. The older backup reproduced the stale-session problem offline. Docker Compose validation passed but the engine was inaccessible. These results are self-review only.

The tested sender remains unable to write safely to an already open stock terminal client. Keep its deliveries pending. External push, physical installation and assistant interoperability remain unverified. Keep the consent boundary per organization. Future wrapper work remains unassigned pending a native capability requirement or the scheduled mobile release review.

## Plan D · 23 December 2026

The approved plan targets 57/62 (91.9%) to 62/62 (100%) in 55–105 minutes. D1 covers checked Codex input (15–25), D2 native evidence and replies (10–20), D3 Claude compatibility (5–10), D4 erasure and recovery (15–30), D5 integration and phone acceptance (10–20). The operator accepted the residual risk of concurrent typing. This supersedes the earlier atomicity condition without changing the denominator. The physical phone outcome remains open until exercised on hardware. No live data erasure without approved retention rules.

**D1.** On tmux 3.6 and Codex 0.179.0 a loopback model received the wrapped UTF-8 sample once. The permission menu, command, existing draft and busy state prevented input. Local typing between paste and Enter preserved the changed draft, returned unknown and blocked replay. The neighboring pane received nothing. The observer tests still demonstrate that an invisible change can defeat screen inspection. Submission alone is insufficient to infer receipt.

**D2.** An isolated Chromium mobile viewport signed in, paired with a desktop, enrolled the host, sent text to a running Codex session and received one final response over MCP. The link checked the actual user event and matching native completion. The loopback model saw one delivery. Logout disabled access in the other browser. A first run timed out during concurrent database access on a small Apache pool. The passing development run increased test server capacity and used asynchronous commits. Repeat with normal durability in the final suite. This is separate from physical phone acceptance.

**D3.** Claude Code 2.1.347 passed the separate terminal exercise and the full mobile viewport round trip using the default synchronous database settings in an ephemeral private PostgreSQL cluster. Its process record, session UUID, parent chain and end-of-turn marker are client-specific. No new progress credit. The model was a local fixture. No working account was used.

**D4.** A logical copy containing a revoked login was held offline. A physical base backup predating logout and erasure was replayed through independently identified PostgreSQL WAL. The wrong checkpoint did not release service. After authorized recovery, the old login was withdrawn, the erased profile and text remained absent and another author's message remained intact. The console refused an active account, missing organization, invalid period and held message. This implements the controlled recovery case only. No global session invalidation decision or live retention duration is assumed.

**D5 · development checks.** An isolated recovery drill and the browser checks were made reproducible in tests/recovery.py and tests/bridge.py. An existing Codex conversation resumed in direct mode passed. Default daemon startup failed inside the isolated test environment. The link rejects a second writer to the same process, avoids reacquiring unsupported deliveries on every poll and permits one extra discovery read on a transient connection failure. The write disruption checks continue to forbid repeated terminal input.

### Plan D outcome

**V1 moved from 57/62 (91.9%) to 61/62 (98.4%).** The denominator is unchanged. The remaining outcome requires the correlated reply on a physical phone.

A clean archive at `f9aa999` passed 726 main checks including HTTP, 178 access checks, a separate browser run with shared setup, 28 mobile checks, 98 account checks, notification wake and click checks, tmux, turn correlation and planning checks. Migration 020 to 021 on a populated schema and a second migration run passed. The two-cluster recovery drill and both real CLI exercises passed. The HTTPS browser run used normal PostgreSQL commit settings and an isolated model fixture per client. On each run Chromium reported no installability errors. Reconnecting retained the offline draft without sending, an explicit send reached one model and the corresponding final answer appeared once without manual refresh. The selected neighbor was untouched. Cross-device sign-out removed access.

Outstanding acceptance includes physical installation, an external notification with the application closed, remote model behavior and the container run. Compose validation passed, engine access was unavailable. No live erasure or retention schedule was authorized. The wrapper remains assigned to a later release pending the [release review](releases.md).

## Plan F · 23 December 2026

**F1 · session continuity.** V1 remains 61/62 (98.4%). Real tmux, Codex direct resume with its default alternate screen and Claude Code without bare mode passed with isolated model fixtures. Copy mode and synchronized panes used to retire a contact. Both now pause input, preserve the binding and allow the same contact to resume. Tests also rejected drafts, a permission menu, a competing writer and reused coordinates. The neighboring pane remained untouched. The default Codex daemon started outside the sandbox, but its terminal did not hold the conversation log. Keep that configuration unsupported until the terminal-to-thread binding can be verified.

**F2 · repeated turns and interruption.** A long paste in Claude Code appeared as a marker. The link withheld Enter. Smaller verified fragments now preserve one submission. Codex and Claude Code each accepted three turns, including multiline UTF-8, a tab and repeated text with different references. A lost reply confirmation reused the full intent. Concurrent typing during paste produced uncertainty and no additional model receipt. Both HTTPS browser exercises kept an offline draft, disconnected after sending, then recovered the correct quoted reply and six bubbles without duplicate submissions. Model responses were local fixtures.

**F3 · Android viewport and navigation.** The visual system and the [short-screen mockup](../design/index.html?p=31) preceded the implementation. A long draft previously pushed Send below a 360 × 420 viewport. The message log now scrolls independently and preserves the visible message across updates. A French fixture with 31 rows checked older pages, a new message and access to the field down to 320 × 260 with scrolling. The HTTPS exercise used Chromium with an Android device profile and simulated viewport changes on both clients. A valid notification link returned to the designated conversation. An unrelated view opened no conversation. Physical keyboard, installation and external push remain unverified.

**F4 · permission and turn boundaries.** Withdrawing receive access reproduced a bodyless push attempt in the test transport. The worker now checks the same four operations as subscription and wake. Each withdrawal suppressed the attempt and denied wake. Restoring all permissions allowed one wake. The Codex reader also rejects an explicit conflicting conversation or root turn before exposing final text. Both negative cases failed before the fixes and passed afterwards. The two terminal exercises passed again.

**Plan F outcome.** V1 remains 61/62 (98.4%). The clean archive at `9722138` passed 726 main checks, 186 access checks, browser and mobile exercises, 98 account checks, recovery, notification, tmux and planning checks. Both live terminal clients and both HTTPS browser exercises passed with synthetic models. The outstanding phone result requires a physical device.

**Forge development follow-up.** The infrastructure owner assigned a rootless engine, the Compose name `sohub`, port 8101 and three hostnames. The operator approved starting development services, initializing the first account and publishing the verified revision to the public main branch. Private setup and unfinished changes stay out of Git.

**Development acceptance.** The clean application revision `8fc5833` passed 731 main checks including HTTP and both browser-to-terminal exercises. After reorganizing the guides and Compose definitions, the rootless Forge stack started from `e19a504`. A separate disposable Docker project passed 730 main and 186 access checks. The persistent service survived an application and worker restart. Its schema and queue checks passed. The application led to its sign-in form. The API and MCP rejected missing credentials, a foreign Host was refused and the initial invitation remained valid. Public requests reached the Forge sign-in gate. Authenticated browser and host acceptance on that instance still require the operator's login and chosen session. No release tag was created.

## Plan G · Reach the running session from a phone

The operator approved first use, account recovery, responsive administration and the development host connection. The implementation register remains 61/62 pending physical acceptance. Review the visual system and previews before changing screens. Check both the successful path and refusal cases before updating the development host and public branch.

**G1, G2 and G4.** Updated previews first. Six screens passed width checks at 360, 768 and 1280 px. The browser suite checked administration, the directory alongside the conversation and the reduced viewport. Corrected the navigation spacing after inspecting the desktop capture. A platform hint supplies an editable label. Registration requires confirmation. Pairing from another browser still needs the original device.

**G3.** A single workspace opens the first-party client directly. Multiple memberships retain an explicit choice and assistants still require consent. Both browser-to-terminal exercises passed with isolated model endpoints. An installation administrator covering every membership can issue a temporary password to a regular user after verifying their identity. It expires in 24 hours. Old sessions close. The sign-in screen requires replacement before granting a session. Tests rejected self-reset, a regular user, a stale target, reuse, mismatched confirmation and expiry. Existing account passwords were not reclassified.

**G5 · host approval and process binding.** The disposable foreground Codex job used the colored editor under Bash and a resumed conversation. A local draft, permission dialog, running task, copy mode or synchronized window prevented submission. After process exit the target was no longer writable. Simulated Android registered as the first device. The prepared host rejected an unrelated account, wrong offer ID, stale view and reuse. Three requests produced three correlated replies from the isolated model. A separate French run exercised temporary installation credentials, the actual screens and the notification control with test keys. No real push was sent.

**G6 · regression.** The clean archive at `0979b7b` passed 731 main checks, 186 access checks, 167 browser access checks, 28 mobile checks, two mobile browser checks and 110 account checks. Recovery, worker, turn, planning and isolated terminal checks passed. Both browser-to-terminal exercises passed using loopback model servers. Two further simultaneous Claude trials passed on this archive. Earlier concurrent trials intermittently lost evidence of the transcript binding. The adapter reported uncertainty without retrying. Those earlier failures have no confirmed single cause. The disposable container project passed 730 main and 186 access checks.

**Development instance.** The application and worker ran the verified web revision with migration 022 and optional push configured. The database, queue and three development routes passed the host checks. The account remained present. The host controller originally passed Unix seconds to a recipient expecting a date. It now uses one UTC timestamp for both processes, with a regression test covering PHP parsing. The pinned development link reached the waiting state. This proves neither approval on the physical phone nor the return of a real model reply. V1 remains 61/62 (98.4%).

## 23 December 2026 · plan H · mobile return and link stability

**Baseline and target.** 61/62 (98.4%) to 62/62 (100%) conditional on the physical Android exchange. Scope and weights are unchanged.

**Connection.** The waiting controller distinguishes a paused original pane from a replacement. Registration after approval waits for the original pane. Queue discovery and an identical unconfirmed reply can survive repeated transient failures. An uncertain dispatch, submission or acknowledgement still cannot trigger an automatic repeat. Disposable tests covered a paused approval, a changed identity, temporary observation errors, multiple HTTP 503 responses, three distinct model receipts and three correlated browser receipts. Three concurrent Claude fixtures also completed. The cause of the earlier intermittent loss of binding remains unproven.

**Notifications.** A temporary regular Chromium profile with Android emulation closed every application page. The real worker requested its alert from the isolated server, displayed generic text and supplied the correct conversation address. The reopened page acknowledged receipt. A revoked login refused the next wake. The push provider, click activation and model were simulated. The last browser window closing also removed session cookies in a separate test. The browser then received a refusal. Keep account and gateway expiry effective.

**Acceptance.** Read-only tools check development routes and report aggregate receipts. No physical phone confirmation was available. Keep the final exchange and external push open at 61/62 (98.4%).

**Clean archive.** The application suite passed 733 core, 196 access, 177 browser access, 28 mobile, 2 mobile browser and 110 account checks. Both terminal clients passed direct exercises and separate paired browser conversations with loopback models. Recovery, worker, tmux, turn correlation and planning checks passed. The development gateway redirected anonymous traffic to sign-in. The application redirected to the account service and rejected unauthenticated queue reads.

## 23 December 2026 · plan I · contact synchronization

The operator allowed deferring optional broadcast. The revised scope retains six new behaviors, from 61/68 (89.7%) to 67/68 (98.5%). The baseline before adding continuity was 61/62 (98.4%). The remaining physical display check is unchanged. The browser acknowledged a linked reply from a real session. Confirmation of what the operator saw on Android remains separate.

The new adapter shares the latest authorized message, observes subsequent local turns and handles explicit, continuous and on-demand selection. Device tests covered silent snapshots, revision conflicts, wrong hosts, a different instance and deduplication. Separate Codex and Claude browser exercises used real terminal clients and simulated model responses. Both preserved the draft, switched modes and produced one terminal receipt for one phone send. The 360 by 460 viewport had a 44 pixel header and at least 293 pixels of history. Messages, Devices and Administration kept the same authorized navigation.

The archive passed 745 core, 196 access, 177 browser access, 28 mobile, 2 mobile browser and 110 account checks, plus session sharing, worker, turn, tmux, planning and development diagnostics. The development stack applied migration 023 with the existing session still registered. Its original grant remains unchanged. A new approved link is needed to exercise observation there.

## Plan J · Mobile review

J1 · The device confirmed a linked reply. A 13.2 second registration exceeded the former 12 second busy state. A French browser fixture now distinguishes a delayed empty directory, a genuine empty search and a late success. The access exercise refused an unrelated recipient and a legacy session. A disposable direct Codex terminal and synthetic model exercised a private socket, MCP and a paired browser. Two identical explicit submissions produced one new visible message with observation off. The development link predates the new option and remains connected with its original permissions.

J2 · The Chromium message exercise verified table cells, ordered lists, fenced code, an unchanged Markdown source, readable copy, a mobile hold, secondary click and keyboard access. The browser opened only HTTP and HTTPS anchors, rejected embedded credentials and treated HTML as text. Scope is a safe subset of Markdown. The test substitutes a clipboard and cannot establish Android clipboard permissions.

J3 · The responsive editor, icon send button and account navigation passed 177 browser access checks and 110 account checks. Updated the integration selector for the new message body, retaining the original assertion that a quoted message appears exactly once as an outgoing message. The existing navigation and composer outcomes receive no extra credit. The attachment controls require an eligible recipient in J4.

J4 · On a 320 pixel emulated phone the picker, camera capture hint, paste event, four-item scrolling preview and removal preserved the draft. The first upload was interrupted. Only the successful retry issued a message. The API fixture rejected another origin, another viewer, a legacy session, active content, a corrupt hash, an incomplete upload, rebinding, an unrelated host, a modified ticket and an expired attempt. A lost upload response resumed at the committed offset. An erased image stopped resolving before physical purge. Browser automation supplies the photo and cannot verify real camera or clipboard permissions.

J4 · A second fixture exercised the actual TLS gateway configuration over loopback, an emulated phone, PostgreSQL, Apache, nginx and live terminal clients. The Codex and Claude synthetic model endpoints read the expected bytes from a private file referenced by each prompt. The link removed the file after the reply. Both runs reported one correlated message, a silent neighboring pane and successful cross-device logout. This establishes file delivery, not model image comprehension.

J5 · The Codex fixture held a live model request, refused a stale guidance request and a local draft, then accepted the explicit follow-up. Both direct and Bash child variants returned the result against the latest input. An independent emulated phone guided an active local task, received one correlated reply and reverted to idle delivery. The protocol fixture refused a legacy recipient and a timing change under the original request ID. Existing links remain on their registered capabilities.

J6 · The clean application archive passed 745 main checks, 196 access checks, 177 browser access checks, 28 mobile checks, two mobile browser checks and 110 account checks. Recovery, shared sessions, image authorization, push worker, planning and isolated terminal checks passed. The native guidance test compared both turn identifiers. The extended outage test exposed a resize failure, now covered by five viewport transitions. Both client runs then preserved the draft and the latest response across a smaller window, network loss and repeated input.

## K · Continuity and replies

K1 · The inbox can recover retained session text after the delivery deadline. The current sender, device, conversation and revision are checked again. The alert window and execution deadline stay closed. `tests/access.php --late` exercised a six-hour delay before and after queue cleanup, duplicate and stale acknowledgments, withdrawal and a timed-out command. The browser exercise in `tests/access/messages.cjs` replaces a single reconnecting status with the recovered text. Physical lock and unlock remain a separate check.

K2 · The [one-time development link update](../link.md#updating-the-original-development-link) preserves the active exchange. The database exercise rejects a changed issuer, binding, input, expiry, revoked access, repeated refresh and both retired credentials. The new driver replies once to the existing turn. The isolated Codex Bash test resumes an active receipt and accepts subsequent guidance while refusing stale input and a local draft. The browser discovers image controls on an open conversation without replacing draft text. Real Android display remains unconfirmed.

K3 · A rightward swipe, long press, menu button or keyboard action selects a received message. The browser checks a short swipe, cancellation, automatic refresh, rejected send, attachments, transfer retry and outgoing messages. `tests/access.php --quote` checks history, conflict, command guards and server-supplied [reply context](../protocol/exchanges.md#reply-context-in-a-conversation). Both isolated clients received the expected reference and matching image bytes via the gateway. The Codex Bash exercise also delivered explicit guidance to the active turn and verified its reply. The two clients used loopback model fixtures.

K4 · Compared the [composer study](../design/composer.html) to French Chromium captures. The mobile menu exposes reply, Markdown, plain copy and source copy with labelled icons. Checked a 320 px draft with a quote and four images, a 360 px recovered message, the desktop context menu, keyboard and safe links. `tests/access.php --late` distinguishes a [recovered reply](../protocol/continuity.md#retained-replies-after-a-phone-reconnects) from an on-time one. The browser suite passed 177 checks. See [lessons](lessons.md#23-december-2026--verify-the-running-link-and-the-sleeping-receiver).

## L · Renewing a mobile session

L1 · The workshop and mobile browser both expand the empty editor from 44 to 68 px on focus and return to one line on blur. The touch test checks menu selection and draft images across focus changes. Account submission retains the action field, blocks resubmission and resets on page restore. The server connection shows progress during a held request. Both account origins, stale approval, replay refusal, a paused pane and notification reopening passed in isolation.

L2 · `tests/access.php --window` covers opt-in history, expiry, end, distinct same-name registrations, read-only access, cursor isolation and withdrawal. The mobile browser changes a live editor into a read-only thread without transferring the draft to its replacement. A second account cannot restore the first device's grants.

L3 · Both isolated native clients completed reauthentication, same-device reconnection, a separate empty session and a new reply with loopback model responses. The original text remained readable. Browser tests verified image bytes, private file cleanup and a neighboring pane left untouched. Controller checks cover expiry, withdrawal, early shutdown and process replacement. A second local input on the acknowledged Codex turn suppresses ambiguous output.

## M · Mobile supervision

The [approved V2 register](v2.md) counts implementation separately from physical acceptance.

| Journey | Reproducible evidence |
| --- | --- |
| Developer autonomy | Isolated assignments, bounded runs, quota guard and independent review. The scoped link tests exercise ownership, replacement and duplicate binding refusal. |
| Agent state | Both native clients, local model fixtures, idle, work, draft, pause, and real permission menus without keystrokes. A different menu cannot stand in for consent. The access suite covers wrong host, wrong instance, replay and stale evidence. |
| Multiple sessions | Two same-name instances with separate contacts and host credentials. Filter on the project label and check that each host can poll only its own delivery. The profile-controller test uses doubles. |
| Live updates | Private synthetic PostgreSQL event through the relay, hub and gateway. Anonymous reads and public writes fail. Chromium tests a fragmented stream, refresh, preserved focus and polling fallback. |
| Structured questions | API and MCP share the validator. Browser checks cover text, single selection, checkboxes, an expired form, a live refresh and a separate draft with an image. Codex and Claude receive the answer with its reference and return the correlated reply. |
| Intervention alerts | Test subscriptions exercise stale incidents, repeated observations, transport errors, withdrawal and notification routing. Device permission is independent of session authorization. |

Physical Android background delivery, wake latency behind the outer Forge login and the operator's next session approval remain field checks. A successful synthetic test never substitutes for those observations. No action on a remote browser approves a local command.

A second login while the renewed session was still active preserved the authorized route on the original device. Both clients completed a new structured exchange. A separate mobile Chromium run closed all app tabs, injected a push, opened the correct conversation and refused another wake after logout. The test substitutes the push transport. The development stack passed all ten route and process checks and a private end-to-end relay probe.

## N · ordered mobile chat

Approved on 24 December 2026. Preserve the [visual target](../design/flow.html) and design system ahead of implementation. See [the approved register](v2.md#n--ordered-mobile-chat) for the scope change. The V1 denominator stays at 80. The whole V2 release is still open.

| Lot | Evidence |
| --- | --- |
| N1 · mobile flow | Interactive preview checked at widths 320, 390 and 1100. Separate sign-in and chat identities. |
| N2 · immediate sends | [Browser queue](../../tests/access/outbox.cjs) holds a slow first upload, checks ten taps with two images, a fresh draft, a response lost after commit and a failure before commit. The latter requires an explicit retry of the original request. The server tests claimed and deferred heads, mixed reply references and transmission before an answer. |
| N3 · active session | [Terminal tests](../../tests/terminal.py) use genuine local clients with simulated model responses. Hold a local task through ten inputs, protect its private reply, exercise three images during an earlier remote task and test wrapped guidance. Require exact attribution and reject foreign queues, drafts and local approvals. |
| N4 · phone interface | [Browser assertions](../../tests/access/session-sheet.cjs) check archive separation, a preview, message evidence to the second, immediate cached values, competing edits, revision refresh, toolbar geometry and reduced motion. The sign-in check covers branding, field placement, login progress and two origins. |
| N5 · integration | Repeat offline recovery and clean archive checks. Verify aggregate timings, private signal delivery and the correct foreground process. Keep [version-specific observations](../clients.md) and actual device checks separate. |

N kept the browser queue in memory. O supersedes this limit for a current login. A browser shutdown, storage pressure or loss of access can discard unsent items. An older unresolved message can delay later transmissions to that same instance. A physical phone check remains open for Android keyboard behavior, actual JPEG readability and delivery while suspended. A new session proposal still requires consent on the original device.

The combined fixture reached the issuing account's rate limit on an image read and the following deferral. It then exercised recovery with a held local model. All three messages reached transmitted before release, their replies arrived in order and the three private files were removed. The [browser bridge](../../tests/bridge.cjs) exercises this chain with a local barrier, live session registration and a real terminal. The test allows time for a shared budget reset. It provides no guaranteed latency on a physical device.

## O · mobile continuity

The operator approved completion through development hosting in one plan on 24 December. Estimate 30–46 minutes. The [approved V2 subset](v2.md#o--mobile-continuity) grows from 31 to 40 outcomes. V1 remains at 100%.

| Lot | Acceptance |
| --- | --- |
| O1 · workshop | Updated [target](../design/README.md), [system](../design/system.md), [resume](../design/flow.html#resume) and [reconnect](../design/flow.html#reconnect) before UI work. Reviewed at 320, 390 and 1100 px and compared the two implemented states at 320 px. |
| O2 · saved sends | [Mobile browser](../../tests/access/recovery.cjs) verifies sealed text, identical image bytes, one writer, explicit ordered resume, a lost receipt and discard. Interruption cases include account refusal, corruption, expiry, full storage and early navigation. [Web tests](../../tests/web.php) check key isolation. |
| O3 · concurrent hosts | [Admission](../../tests/admission.php) and [activity](../../tests/access/activity.php) check pacing, the unchanged cap and six more sends after a modeled minute. [Machine delivery](../../tests/machine.php) verifies identical acknowledgements after two refusals and a single terminal effect. |
| O4 · renewal | [Browser](../../tests/access/reconnect.cjs) checks offer replacement, a refusal, a lost approval request, same-name contacts and obsolete activity. The database test distinguishes current authorization, another owner and a withdrawn binding. |
| O5 · integration | [Renewal](../../scripts/dev/renewal.py) exercises the installed Codex and Claude terminals against loopback models. The [browser bridge](../../tests/bridge.cjs) loses an upload response after the gateway has stored a quoted image. Reload, compare the reference and expiry, resume and require a correlated reply. Codex recorded seven distinct model inputs and Claude three. A separate outage run verified three Codex inputs, a preserved offline draft, simulated wake and denial after logout. |

These exercises use synthetic accounts and a mobile Chromium profile. Physical keyboard, Android process eviction, browser storage policy, actual push service and operator consent on a running device remain separate field observations. A received notification does not prove that the operator read it.

## Q · Conversation continuity

The [design](../design/flow.html#reconnect) precedes the [mobile exercise](../../tests/access/thread.cjs). Keep history and sending independent. The [server exercise](../../tests/access/window.php) checks incompatible and simultaneous registrations, a missing grant, withdrawn access, cursor isolation and receipt-based recovery. The [terminal exercise](../../tests/bridge.cjs) checks the selected recipient through reauthentication and a new instance. Confirm the exact revision with all six development exercises before publication. Compare the deployed application, worker and relay to the same revision and verify the live link independently. Physical phone behavior stays a separate observation.

## R · Verified code delivery

Challenge the cost of each switch before publishing. [Review checks](../../tests/review.py) cover repeated work and unexpected builds. [Release checks](../../tests/release.py) stage committed content, exclude unfinished changes, reject altered files and exercise recovery after a failed switch. Compare the three application processes and the infrastructure before and after delivery. Confirm the previous code can read the current schema. Keep timings, revision records and live link evidence private.

## S · Development acceptance · 24 December 2026

The retained V1 scope remains 80/80. Both supported terminal clients exercised five eligible messages, a narrower window, renewal and a correlated reply against isolated model fixtures. Populated sharing policies kept their old depth. Expanding a window retained order across pages. Reopening the same verified thread did not duplicate messages. A tested wrong thread and an unfinished queue both withheld driver maintenance. The browser exercise retained refusal feedback through refresh. A fresh runtime passed key creation and restart checks. Two disposable databases exercised recovery with a wrong checkpoint and a valid one.

Keep the second real device approval, physical Android notification delivery and external provider checks separate. Review [client evidence](../clients.md) and [working practice changes](changes.md) before resuming.

## V · Mobile milestones and agent onboarding

The target is [v1.0.0-r9](releases.md#v--approved-on-24-december-2026). Compare the [preview](../design/flow.html#delivery) with browser evidence and a live local queue. Verify that an unrelated session or an unacknowledged message cannot acquire milestones. Keep the contact and device unchanged across maintenance. A long observation beyond the search limit or multiple outstanding receipts prevents automatic maintenance. A session can still receive a burst without rotating its driver. Keep actual agent routing and physical mobile acknowledgement as separate field checks.

## W · Remote work across sessions

Exercise two same-name contacts on one browser, a busy client, a delayed answer, offline recovery, permission prompts, a cold app and a revoked contact. Confirm the [target](../design/flow.html#remote) before changing the interface. Check order, recipient, duplicate prevention and unopened indicators independently of push. Keep ordinary scheduling under the control of each client. Preserve host identity and consent through a code or schema upgrade.
