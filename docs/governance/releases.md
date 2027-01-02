# Release scope and deferred work

## v1.3.0-r15 · Development release

The [r15 decisions](../spec/mobile-decisions-r15.md) add four mobile
increments, growing the scope from 69 to 73 outcomes. The r14 result of 68/69
now counts as 68/73 (93%). The implementation reaches 72/73 (99%).

- Conversation entry leaves the editor unfocused. An explicit Reply still
  targets it and preserves the draft.
- Message loading waits are bounded. Only a recoverable row offers retry,
  which never sends another reply. Withdrawn access does not expose content.
- A stalled dictation can be recovered without replacing edits or submitting
  the form. Retry starts a new recording. No audio is kept for replay.
- A fresh dictated passage may offer an optional spelling from a permitted
  project name or the current contact. Typed text and code are not rewritten.
  This does not add a vocabulary to the speech provider.

Shared assistant identity remains outstanding. Verification on a real Android
device and of each speech provider's accuracy is pending.
Browser checks cover the application behavior separately. See the [mobile target](../spec/target/mobile.md). This entry
provides no APK or tag and does not claim a deployment.

## v1.3.0-r14 · Day candidate

[Operator decisions](../spec/decisions-2027-01-02.md#approved-outcomes)
add ten independent outcomes. The r13 baseline of 58/59 now counts as
58/69 (84%). The implementation reaches 68/69 (99%) with feature discovery,
a stable compatible catalogue, live access explanations, delivery diagnostics,
work recovery, short operations, reminders, explicit closure, account
sections and dictated free text. Individual assistant identity remains
unproven with shared credentials. No rights change follows from discovery.

Verify live catalogue refresh, the phone display and the real microphone
independently. The speech service can miss readiness checks under load.
Retain [focus and speech recovery](../spec/target/mobile.md), message
retries, vocabulary and better error presentation outside this scope.
No change to the signed application or stable publication is requested.

## v1.3.0-r13 · Approved scope

The [night decisions](../spec/decisions-2027-01-01.md#night-review-and-carried-requests)
add 18 journeys to the 41 implemented at r12. Baseline 41/59 (69%).
Count connection recovery, phone access, multiple peers, dialogue, wake,
personal return, lot tracking, projects and services, structured decisions
and documents. The next four cover individual identity, filters, alerts and
capture controls. The final four cover delegated probes, guide retrieval,
context usage and client setup. Studies, tests and documentation earn no credit.
Check the physical phone and provider independently before claiming acceptance.

The r13 integration contains 58/59 implemented journeys (98%). The remaining
one is independently verifiable assistant identity. Renaming a shared consent
does not identify the client. A provider with an independent binding or a
dedicated grant per assistant is needed. Separate the [observed personal
exchange](../../notes/handover/fox149-studies.md) from live peer acceptance.
The latter still needs an exact pair, a peer subscription and a fresh receipt
on the intended phone. No real pair was added by migration. Hardware checks
and installation on third-party profiles remain outstanding.

Keep the [dictation vocabulary](../spec/target/mobile.md) and [reporting
obligation](../spec/target/interactions.md#in-012-lot-closure-and-shared-rules)
for follow-up outside this denominator. No stable publication is implied.


## v1.3.0-r12 · Replies after an absence

1 January 2027. Five approved journeys extend the prior 36 to 41 (88% baseline).
Wake recovery, ordinary message lifetime, late phone delivery, bounded recovery
feedback and authorized peer exchange. Separate implementation from provider
renewal, proof on a physical phone and permission to open a live peer conversation.
See [AC-008](../spec/target/access.md#ac-008-private-assistant-connection).
Implementation reaches 41/41 (100%). See [ordinary text and legacy replies](../spec/current/conversation.md#sending-and-replying)
and [separate consent](../spec/current/access.md#separate-agent-offer).
Browser checks cover offline, recovery, loss of access and expiry. The actual
phone and the renewed provider exchange need separate observations. No APK change.

## v1.3.0-r11 · Assistant wake

1 January 2027. Two journeys added to 34 (34/36, 94%). Separate wake
permission on an existing contact and verified provider-supplied
destinations with account-backed delivery bring implementation to
36/36 (100%). [Decision](../spec/decisions-2027-01-01.md#event-delivery-on-an-existing-connection).
The [first live subscription and reply](../spec/current/access.md#optional-assistant-wake)
are verified. [Renewal and mobile recovery](../spec/target/access.md#ac-008-private-assistant-connection)
remain separate from implementation progress.
No new APK functionality. No production rollout or stable release.

## v1.3.0-r10 · Durable private assistant

The [approved change](../spec/decisions-2027-01-01.md#durable-connection)
adds four journeys to the 30 delivered with r9. Track unattended transport,
renewable account consent, guided recovery and verification of dialogue
through the connected service separately. Baseline 30/34 (88%). Keep the
[live evidence](../spec/target/access.md#ac-008-private-assistant-connection)
separate from implementation. Development host only.

All four paths are implemented (34/34, 100%) on the candidate. The
[private service](../assistant-service.md) requires an operator-owned
credential and billing evidence before activation. Consent, registration
compatibility, reply after renewal, Dot identity and unattended wake on
the actual provider remain open. No Android package change.

## v1.3.0-r9 · Private assistant candidate

1 January 2027 · The approved [private experiment](../spec/target/access.md#ac-008-private-assistant-connection)
adds three backward-compatible journeys to r8. Start at 27 of 30 (90%).
Count a renewable private grant, independent dialogue with recovery and
revocable event delivery separately. Keep the provider, phone and actual
wake observations separate from implementation. No stable publication.
The [wider assistant request](../spec/target/access.md#ac-006-personal-assistant-without-a-running-workstation)
remains unassigned outside this experiment.

The candidate implements all three journeys locally (30 of 30). [Live qualification](../spec/target/access.md#ac-008-private-assistant-connection) still requires a workspace and phone. [Decision recovery](decision-memory.md), [continuation](continuation.md), [monitoring](monitor.md) and [test selection](impact.md) change the workflow without adding product journeys.

Implementation reaches 30 of 30 (100%) for the SoHub side. The
[qualification cases](acceptance.md#private-assistant) cover isolated
credentials and a simulated destination. Access from the intended workspace,
assistant identity, phone display and automatic wake remain unverified.
There is no Android source change or new installation requirement.

## v1.3.0-r8 · Documents and progress

31 December 2026 · Starting from r7, three added journeys bring the baseline to 24 of 27 (89%). The candidate implements 27 of 27 (100%) through [chat documents](../protocol/chat-documents.md), authorized retrieval by [local and remote agents](../agent.md) and [sharing into one Android draft](../spec/current/mobile.md#sharing-into-a-draft). These are compatible additions to the 1.3 line. Corrected progress rendering, proportionate checks and profile isolation do not add journeys. No stable publication.

[Acceptance](acceptance.md#documents-and-progress) separates browser, client, server and Android integration from the physical phone. Upgrade receiving relays before sharing documents. Keep the workstation upgrade, handset/provider behavior, overlapping old foreground tabs and [open file scenarios](../spec/target/services.md#sv-011-general-document-intake) under observation. Earlier open items remain in scope for later decisions.

## 31 December intake after r7

Documentation only. The [source register](../spec/decisions-2026-12-31.md) and [design practice](changes.md#31-december-2026--establish-the-need-before-design) leave v1.3.0-r7 at 24 of 24 (100%). No new build, deployment or installation. Review the following differences before assigning work.

| Horizon | Outstanding scope |
| --- | --- |
| Unassigned | [HO-008](../spec/target/hosts.md#ho-008-conversation-at-creation) and [HO-009](../spec/target/hosts.md#ho-009-simple-launch-and-initial-context) · Conversation at creation, initial context and launch settings |
| Unassigned | [AC-006](../spec/target/access.md#ac-006-personal-assistant-without-a-running-workstation) and [AC-007](../spec/target/access.md#ac-007-provider-connection-and-wake-experiment) · Personal assistant access and a proposed provider experiment |
| Unassigned | [SV-011](../spec/target/services.md#sv-011-general-document-intake), [SV-010](../spec/target/services.md#sv-010-inert-storage-and-explicit-use) and [MB-006](../spec/target/mobile.md#mb-006-share-a-document-into-a-conversation) · General documents, inert handling and incoming Android shares |
| Unassigned | [SV-012](../spec/target/services.md#sv-012-extensible-service-offers) and [SV-014](../spec/target/services.md#sv-014-media-production) · Additional network services and a media proposal to evaluate |
| Later | [SV-013](../spec/target/services.md#sv-013-apply-client-integration-settings) · Apply and verify client settings |

Keep [physical launch evidence](../spec/target/hosts.md#ho-001-reach-a-launched-agent-on-other-hosts), [external caller checks](../spec/target/access.md#ac-001-external-caller-compatibility) and all earlier outstanding items separate. A scoped review cannot settle them.

## v1.3.0-r7 · From launch to conversation

31 December 2026 · Three additional journeys cover verified presence after a start, return to the correct conversation and terminal zoom. The starting scope is 21 of 24 (88%, previously 21 of 21). Implemented 24 of 24 (100%). [Acceptance](acceptance.md#from-launch-to-conversation) distinguishes simulated hosts and browsers from physical installations. Supervisor continuity and migration recovery add no functional journeys. No stable publication or native Android change. Keep [physical host verification](../spec/target/hosts.md#ho-001-reach-a-launched-agent-on-other-hosts) open.

## v1.3.0-r6 · Responsiveness and reliability

31 December 2026 · Five added journeys cover immediate navigation, network devices, preloaded conversations, transient relay recovery and gateway continuity. With the [approved lot display](../design/etapes-r35-bleu.html) the baseline is 15 of 21 (71%, previously 15 of 16 or 94%). Implemented 21 of 21 (100%). Check [acceptance](acceptance.md#responsiveness-and-reliability) separately from field evidence. No stable publication. Supersedes earlier pending visual decisions. Access checks, performance studies and verification costs do not change this denominator.

The operator requested a [bottom-left origin for zoomed terminal captures](../spec/current/sessions.md#se-006-terminal-zoom) on 31 December. Keep it separate from capture speed. No Android code change requires user intervention in r6.

## v1.3.0-r5 · Mobile access and shared guides

31 December 2026 · The approved scope expands from seven journeys to sixteen. The baseline moves from six of seven (86%) to six of sixteen (38%). Nine additions cover direct notification entry, compact and expanded composing, cached agent shortcuts, a separate night decision, grant management, exchange history, authorized document reading, guide adoption and maintenance recovery. Fifteen of sixteen are implemented (94%). The pending visual decision on lot progress remains separate. Studies, packaging and tests do not increase that percentage.

See the [acceptance evidence](acceptance.md#mobile-access-and-shared-guides), [upgrade order](../install.md#upgrading-to-v130-r5) and [operating risks](lessons.md#mobile-and-agent-access--31-december-2026). Check physical device entry and the first gateway switch separately. Keep the [two dictation modes](../design/voice-r5.html#full) under study. The common Android build changes version only. The compatible additions keep the minor target relative to v1.2.0. No stable publication.

## v1.3.0-r4 · Verifiable permissions

30 December 2026 · A seventh journey adds a traceable mobile decision through adjacent native menus and a check of the actual MCP policy. This expands the baseline from five of six (83%) to five of seven (71%). Six of seven journeys are implemented (86%). Check the [acceptance cases](acceptance.md#verifiable-permissions) separately from implementation. The separate visual decision on lot progress remains open. Keep the minor candidate relative to v1.2.0. No stable tag.

Follow [evidence on the host](../protocol/permission-evidence.md) and [field verification](../spec/target/interactions.md#in-003-decision-taps-and-live-permissions). Review [direct notification entry](../spec/target/mobile.md#mb-002-background-delivery-and-visible-alerts) in the night plan. Packaging keeps the common version. [Offer an APK](../android.md#offering-a-download) only when useful or requested.

## v1.3.0-r3 · Contact reception

30 December 2026 · A sixth journey adds [configurable reception](../spec/current/reception.md) to the original recovery path. The baseline changes from four of five (80%) to four of six (67%). With the additional journey implemented, five of six (83%) are implemented. The remaining journey needs separate visual approval of progress messages. No stable publication. The additive protocol and settings retain the minor target relative to v1.2.0.

See the [contact settings study](../design/reception-r3.html), [adapter contract](../protocol/reception.md), [upgrade order](../install.md#upgrading-to-v130-r3) and [acceptance](acceptance.md#contact-reception). The Android package keeps the same native behavior. A workstation installation and its tool inventory must be checked separately.

The [product map](../spec/README.md) tracks current behavior and remaining differences across releases. Retain [unread references and future representations](../spec/target/reception.md) without a version. Review [modular network practices](../spec/current/services.md#voluntary-adoption-of-shared-practices) in the short term. Neither a shared guide nor a new delivery transport is activated by this work.

## v1.3.0-r2 · Original delivery recovery

30 December 2026 · The operator added original retrieval across message types as a fifth journey. This changes the baseline from three of four (75%) to three of five (60%). The implementation target is four of five (80%). The separate visual approval of progress messages remains open. This candidate keeps the existing presentation for those messages and the v1.2.0 stable baseline.

Recover the same delivered group after interruption, including quotes, photos and typed answers. Resume interrupted attachment reads with the original identity. Page private exchanges under their current grant. Distinguish references, complete text receipts and native processing. See [acceptance](acceptance.md#recovering-an-original-delivery), [installation order](../install.md#upgrading-to-v130-r2) and the [message details](../design/receipt-r2.html). No new stable tag or native Android behavior.

## v1.3.0-r1 · Mobile control candidate

30 December 2026 · Start from v1.2.0. The optional lot identity in work reports is an additive contract, so this line targets a minor release. Verify unchanged terminal prompts after an interruption, renewed workstation dialogues, per-lot history identity and grouped replies with a single plan decision. Keep the existing progress presentation until separate visual approval. No stable publication is implied.

## v1.2.0

30 December 2026 · The operator selected the functionality of v1.2.0-r38 for the stable tag, including the [v1.1 work](v1.1.md) without a separate v1.1.0 release. Web, the [workstation connector](../workstation.md) and [Android](../android.md#product-and-source-versions) share this version. The APK advances the installation code with the same signing identity. No native behavior changes from r38. The shared [review rules](../../AGENTS.md#code-quality) also apply to maintenance work.

Follow the [installation guide](../install.md) and apply migrations through 070 before switching services. From r38 there is no new migration. Refresh the installed channel and check its version at the next launch. Keep the r38 recovery precautions below. The operator approved a Git tag only. Production rollout and a GitHub Release are separate decisions.

Retain all open cases below. Verify on a physical phone that a live terminal permission remains answerable while its menu is unchanged. An unavailable or replaced request must not send a key. Compare progress entries with the approved design on a resumed conversation. Simulated client checks cannot establish these handset results.

After this freeze, start fixes at v1.2.1 and apply the [version rules](../../AGENTS.md#release-decisions) before choosing the next candidate. Historical approval statements below apply to their own dates.

## Mobile permissions · v1.2.0-r38 development candidate · 30 December 2026

The paired owner can answer a recognized Codex or Claude terminal permission from a notification, chat history or the session menu. [The live request](../protocol/permission.md) shows the native choices and their actual scope. An explicit selection and submission are required. No prompt text is added to chat. A client without a terminal adapter cannot offer this control. Check [client differences and launch reads](../clients.md) and [acceptance cases](acceptance.md) before relying on the feature.

Apply migration 070 before starting the server and worker, then reload the paired relays. The schema adds ephemeral requests and control identifiers. For recovery, stop new control requests and relays, let outstanding decisions expire and verify their disposal. Use a forward fix or a release that recognizes migration 070. The r37 migration check refuses the newer database. Never restore or replay pending decisions. Existing terminals retain their original startup settings. The release includes the Codex relay recovery fix for large transcript compactions. No stable release is authorized.

Retained for follow-up after the operator's 30 December reports: investigate repeated taps on plan approval separately from permission delivery, preserve reply references in grouped messages, review transfer and terminal recovery, and resolve relative Markdown links within shared folders. Assess a viewer before editing. Review loading indicators, attachment boundaries and composer layout against shared UX rules before changing those screens.

## Night controls · v1.2.0-r37 development candidate · 30 December 2026

[Tree messages](../protocol/trees.md) support optional icons, expansion and search. Refresh session tools before relying on the new field. The [navigation](../design/navigation-r37.md) and [compact editor](../protocol/editor.md) keep replies, Markdown, mentions and [dictated edits](../dictation.md) in the conversation. Spoken endings with echo still need work.

Check [remote binding](../remote.md) on an isolated installation first. Neither a direct channel nor a new remote terminal silently takes over an existing channel. [Folder search and one-agent starts](../protocol/launches.md) require migrations 068 and 069. Apply both before the new readers and workers. Existing profiles grant neither hidden names nor agent starts. Keep both new grants disabled during a rollback. Stop new workers and reconcile outstanding starts first. Older readers cannot safely interpret an agent profile or a hidden run. Use the reviewed recovery procedure if such rows exist.

[Notification categories](../protocol/alerts.md) remain a design study. [Fixed progress rows](../design/etapes-r35-bleu.html) await visual approval. Retain the request to add a selected proposal to the night plan through a dedicated action. Keep that action distinct from the existing explicit GON instruction. Carry mobile hierarchy and visual density feedback into the next workshop. Pending evidence includes physical Android checks and real remote host integration. [Acceptance](acceptance.md) and [quality observations](../protocol/peer-test.md) accompany this candidate. No stable publication.

## Daytime controls · v1.2.0-r36 development candidate · 29 December 2026

Links use the reader's existing preference. The terminal controls sit next to usage. Tracking returns to its source and can show the latest eligible result directly. [Read-only plans](../protocol/plans.md) close approval and explain unavailable scheduling. No scheduler is installed. Refresh a running client's tool catalogue before relying on new fields. Check [mobile acceptance](acceptance.md) separately from the APK build. No stable publication.

Retain the approved tree presentation for a later plan, including optional icons, expansion, search with ancestors and agent guidance. Evaluate notification categories from actual delivery paths before adding settings. Keep the optional remote terminal, editor, dictation and workload studies in the night reserve. The compact progress mockup still awaits visual approval.

## Daytime reading and alerts · v1.2.0-r35 development candidate · 29 December 2026

The reader formats the first usable preview and preserves the reading position through delayed layout. [Foreground alerts](../protocol/alerts.md) can use in-app notices, system notifications or neither. An open conversation keeps its updates in the thread. Routine progress remains silent. A notice prioritizes an outstanding reply over a file, checks access again on tap and opens the corresponding item.

Deploy migration 067 before the application. Check the [acceptance cases](acceptance.md) and verify visible and locked behavior on the operator's Android device and a recent device separately. The compact progress mockup is still awaiting review. No stable publication.

## Stable target · 29 December 2026

The operator selected **v1.2.0** as the next stable release, including the completed v1.1 scope. The latest stable tag remains v1.0.0. The [v1.1 register](v1.1.md) still measures 59 of 59 items. It does not measure readiness for v1.2.0. Keep this baseline for the approved day plan. Set the new denominator from the agreed freeze scope before reporting a v1.2.0 percentage.

Use the [release decisions](../../AGENTS.md#release-decisions) with the [numbering scheme](#delivery-numbering). After a v1.2.0 freeze, corrections start at v1.2.1, compatible additions raise that target to v1.3.0 and breaking changes raise it to v2.0.0. The decision to publish a stable release is separate.

### Pending checks and follow-up

- Keep reports in chronological order. The operator wants one compact entry per lot with an icon and at most two lines, updated in place by the creator or from observed state. Keep a direct action for an actual blocker. Retain the requested user or server choice of detail. Wait for visual approval before changing this display.
- Review the [editor reserve](#retained-work-for-the-next-decision) and assess whether clients can identify dictated passages, including edited or mixed input. Study corrections without retaining audio by default. Include all [nightly studies](../../AGENTS.md#nightly-studies).

## Progress and decisions · v1.2.0-r34 development candidate · 29 December 2026

[Reports](../protocol/operations.md) stay in the conversation. The current report can lead to a [declared request](../protocol/activity.md#reviewing-a-blocked-request). An observed terminal permission does not supply native choices. Retain the need for other clients to declare their own options and confirm execution against the original request. Keep the existing workstation restriction in place. [Form answers](../protocol/forms.md) preserve stable values through forced dispatch. Coordinate upgrades of the optional [local channel](../channel.md).

One [alert](../protocol/alerts.md) represents each contact, with priority for action. The reader distinguishes client presentation objects from literal code. [Android](../android.md) diagnostics distinguish the browser from the expected origin. The [acceptance cases](acceptance.md) separate local browser and JVM checks from an installed application. No stable release. The v1.1 implementation denominator stays at 59.

### Retained work for the next decision

- Distinguish an agent executing an approved plan from ordinary work. Associate the status with the current operation. Keep waiting, blocked, completed and failed outcomes visible without treating every active client as a running plan. The exact visual treatment remains open.
- Keep the message editor compact. Consider a collapsible Markdown toolbar, formatting for selected text, preview, local mentions, dictation at the caret or over a selection, undo and redo. Retain image input on two Android devices. Code blocks belong in the reader for now. Keep the existing actions entry. Do not add a separate emoji shortcut, slash commands, file references or a code editor.
- Retain the initial render, reading position, opposing edge drawers, message reply gestures, focus and Close controls from r33. Test cold launch, resumption, navigation and notification withdrawal on a phone.
- Evaluate launching an agent on a named authorized host or the first available group member. Study remote project browsing with search, optional hidden files and explicit access failures, independently of message composition. Keep the separate whole-network targeting requirement in the register.
- Keep the remaining r33 field checks and longer exercises under load, handover and interrupted uploads. Recheck old alerts when connectivity returns.

## Reliable sessions · v1.2.0-r33 development candidate · 29 December 2026

A [terminal renderer](../relay-check.md) can recover while the message path remains active. Check the [holder identity](../links.md) before following a restarted process. Keep prior grants separate. [Activity updates](../protocol/operations.md) need a fresh report and a supported return path. Use the [connection table](../connections.md) for missing features and quota readings.

See [Android keyboard intake](../clients.md#android-keyboard-image-intake--v120-r33), [browser handoff](../protocol/mobile-au.md#external-links-in-messages), [copy blocks](../agent.md#session-tools) and [host selection](../protocol/launches.md). The [checks](acceptance.md) distinguish browser coverage from field acceptance. Keep the current v1.1 implementation denominator at 59. No stable publication.

### Next scope review

- One current notification per conversation. Replace withdrawn, read or superseded content. Distinguish an action awaiting a response from information without relying solely on color. Check the exact destination on cold start, resume and an already open chat, including several sessions with the same label. Keep notes silent by default.
- Display formatted messages from the first visible frame. Allow a short initial loading indicator. Settle the initial position at the end after layout, reserve media space and preserve intentional scroll or a targeted reply. Continue loading from local history during refresh.
- Open the session list from the left edge and attachments and interactions from the right. A swipe on a message still replies. Exercise diagonal movement, vertical scroll, system back and cancellation one at a time. Avoid a visible focus ring on the annex title at touch entry. Preserve keyboard focus and screen reader context. End each bottom sheet with a reachable Close control.
- Retain the r32 field cases including a real handover, actual terminal permission delivery, remote image receipt, current peer authorization, Android sleep, genuine keyboard image input on two device targets and browser switching. A successful automated case cannot close one of these. Review enriched editor uses separately before extending the draft model.

## Continuity and dictation · v1.2.0-r32 development candidate · 29 December 2026

Retain for the next scope review

- Check [managed profile recovery](../links.md) across supervisor handovers for both clients. Require proof of the same original conversation and a current grant. A different holder must keep its own pairing.
- Prefer a native MCP progress request when advertised. Consider a timeline of updates inside an activity entry. Verify the actual installed tool contract before relying on it.
- Let the user open a link in the external browser once or choose that destination by default. Check Android and web handoff separately.
- Group recurring development commands behind a small number of documented launchers with bounded subcommands. Verify that long-running scripts use a stable checkout and that a real approval wait reaches the phone.

The [outbound inspection exercise](../protocol/launches.md) uses a separate host process with no database driver. A second physical machine remains unverified. Keep actual workstation tools, OS image receipt and Android sleep separate from [automated results](acceptance.md).

The v1.1 implementation denominator remains 59. No stable publication. [Work indication](../protocol/operations.md) also uses fresh terminal observations. Verify [the actual MCP contract](../agent.md#reporting-a-long-operation) on the connected client. An earlier client can keep the old tool schema. The [branch review](lot-review.md) now includes the next step of each user journey.

Track peer notification in busy clients, private attachment access and contact transfer directories, prompt detection, scoped terminal history, continuous sharing after reconnect, mobile navigation, reactions and streaming dictation. Reserve field exercises for an isolated outbound host, the actual workstation and background Android transfers. Preserve physical acceptance separately from automated evidence.

## Folder actions · v1.2.0-r31 development candidate · 28 December 2026

One web, workstation and Android candidate. The v1.1 denominator remains 59 implemented needs. No stable publication. See [scenario checks](acceptance.md).

- [Folder inspections](../protocol/launches.md) are opt-in. No grant, target, directory or fan-out is enabled by migration. Exercise isolated hosts first. Real remote provisioning, persistent terminal lifetimes and delegated participation require a separate decision.
- [Boréal](../design/guide.md) applies to SoHub with the same SH paths. Account pages keep their identity. Appearance is local to this user and browser. The notification illustration can distinguish phases, while the status badge stays SH. Verify on a locked handset and check the reported version after installation.
- [Progress](../protocol/operations.md) uses a compact bubble for one ongoing operation. Validate source labels and the new card and quota treatments with the operator. Test offline photos on physical Android, including a network change during suspension.
- [Dictation](../dictation.md) has repeatable short, long and low-noise reference cases. Compare real French substitutions and unwanted trailing English on each provider with consent. A clean reference run cannot settle a user report.
- Retain for the next design review the three-state lightning button outline, visible category shortcuts instead of the emoji category select, and live partial text for dictated comments. All future dictation surfaces should stream text by default and protect manual edits. Keep the existing selected, recent and frequent order.
- Verify the authorized remote channel on its actual workstation independently of local fixture tests. No remote installation, new operator rights or automatic peer approval.

## Android continuity · v1.2.0-r30 development candidate · 28 December 2026

One web, workstation and Android candidate. The v1.1 implementation denominator stays unchanged. No stable publication decision. See the [acceptance exercises](acceptance.md).

- The browser worker can continue a locally committed Android send while the page is closed. Observe real locked-screen transfer, connectivity changes, return and notification delivery before claiming device acceptance. A session name can be visible on a locked screen.
- Paired agents can [read long input](../agent.md#reading-a-long-mobile-message) via the updated bridge. Require the active route and every page before marking start. Keep the written status with both check marks. [Work reports](../protocol/operations.md) need adoption by the sender. A GO alone proves approval.
- The [interaction study](../design/controls-r30.html) covers progress, dictation and code blocks. Reactions use a shared picker and a short comment recorder. Keep the [blue Boréal study](../design/boreal-r30.php) separate until the operator chooses a palette. No theme or account branding change.
- Next speech evaluation should compare French substitutions, unsupported words during silence and spurious trailing English on each provider. Preserve intentional mixed-language speech. Check the eraser and delayed responses separately.
- Retain the r29 launch, plan style and quota decisions for their own reviews. Compare the quiet gauge with the transient reminder and verify user preference before changing the default.

## Sessions and interactions · v1.2.0-r29 development candidate · 28 December 2026

Keep one candidate for web, workstation and Android. The v1.1 implementation denominator stays unchanged. No stable publication decision. See the [acceptance cases](acceptance.md).

- Keep authorized terminal viewing available while reading history. Return to live output explicitly or when a reader has left. Distinguish an offline workstation from its first connection. Separate devices from sessions and hide empty action menus.
- Keep retired decisions readable and inactive. Support [reactions](../protocol/reactions.md) with an optional short comment, prepare recent unread threads without opening them and link forms to task tracking. Reduce repeated [dictation](../dictation.md) work.
- Constrain the optional [minimum duration](planning.md#optional-minimum-duration) to regular lots. Delivery and opening stay distinct.

### Assignment criteria

- For the next mobile study, make delayed startup and long-wake loading visible inside the thread. Check that the first progress notice after approval actually reaches the phone.
- Study a reusable full emoji picker with selected, recent and frequent choices first. Compare a compact microphone beside and below the reaction comment. Use a single icon identity per drawing, with separate documented uses and singular names for a single depicted object. Preserve the SoHub mark across themes and compare a less violet accent.
- The [Boréal preview](../design/boreal-r29.php) and icon catalogue support a design decision. Apply a theme to SoHub and save light, dark or system preferences only after approval. Keep the account service independent.
- Retain the compact distinction between regular and secondary lots. Define the shared default, a discoverable purpose and project-specific uses before changing the plan schema or rendering. The preview illustrates a secondary opening lot.
- Next Android work should test durable background transfers, restart and ordering, with the session name as notification title. Keep the existing status icon. Evaluate a small event marker on the main icon in expanded notifications where supported. Verify visibility, priority, operating system permissions, live speech quality and version reporting on an updated handset.
- Verify a real workstation reconnect after the channel is updated. Existing clients may need to refresh tool discovery. The isolated relay exercise reproduces abandoned history. It cannot identify the original viewer disconnect.
- [Distributed launches](../protocol/launches.md) remain a design for a later release. Select lifetime and offer policies with the operator before building it. Require two independently registered hosts and an authorized participant before claiming acceptance. Retain the original folder, service and delegation journeys separately.

## Alerts and agents · v1.2.0-r28 development candidate · 28 December 2026

One web, channel and APK candidate. [Acceptance](acceptance.md) separates reproducible results from real phone, provider and updated workstation observations. The v1.1 denominator is unchanged. No stable release decision.

- Restore existing notification consent on return. Keep notes silent, distinguish a normal message from an open decision and report [personal device observations](../protocol/device-profile.md). Verify real background delivery, revocation and cold start on an updated Android handset.
- Verify [direct channel](../workstation.md) photos, sender, peer tools and the explicitly offered permission subset on an updated workstation. Keep other local decisions on the client. A protected operator decision still needs independent verification.
- Selectable cards and local PDF preview complete two missing r27 controls. Verify the viewer and keyboard on the phone.
- [Launch](../links.md) only a declared, stopped agent. Verify each additional project with its owner before declaring it. Keep session choices in Messages and personal devices in Devices. Revisit organization access wording and grouping with a larger inventory.
- Recheck notification navigation across a change of login. Keep the list as the fallback when the original view is no longer authorized. Investigate provider changes without a previous subscription and recover only on proof of consent.

## Actions and instant access · v1.2.0-r27 development candidate · 28 December 2026

One version for the web client, workstation and Android package. [Acceptance](acceptance.md) covers first contact, startup reuse, recent conversations, server and folder selection, [forms](../protocol/forms-r27.md), [continuations](../protocol/forms.md#continue-on-another-screen) and [declared actions](../protocol/actions.md). The previous v1.1 implementation denominator stays unchanged. No stable publication decision. The controls guide existing agents. They do not start a new process.

### Remaining work and assignment criteria

| Need | Evidence required for delivery |
| --- | --- |
| Start a session from a server and folder | Confirm the common launcher's authorized interface with its owner. Test one start, reattachment and refusal on a second project. Keep the existing terminal and conversation intact. |
| Workstation parity | Confirm the upgraded channel on a real workstation. Identify the sender from the verified binding, separately from the client’s channel label. Add chat photos and delivery controls only where the client can actually support them. Retain the protected decision requirement. |
| Workstation dialogue | Expose peer discovery, reading and explicit sending on the direct channel. Verify an authorized pair, a third party refusal, revocation and absence of forwarding or implicit approval. Today a notice alone has no reply path on that channel. |
| Android startup and background reception | Measure a physical cold launch, the system splash and the first usable conversation. Confirm the latest five entries are ready when opened, including after offline recovery. Preserve unread status until visible. |
| Additional interaction components | Assess further visual controls against concrete use cases. Keep arbitrary code, remote execution and submission from a secondary device outside this candidate. |

Earlier entries below record their original scope. Reconcile open items with this table and the acceptance cases at the next review.

## Mobile controls and workstation requests · v1.2.0-r26 development candidate · 28 December 2026

Scope covers the [session preview](../design/session-r26.html), delivery wake-up, immediate dictation, [workstation requests](../workstation.md), and the [opening review](planning.md#opening-review). Use one version across the web, workstation and Android package. No stable release decision or change to the v1.1 denominator. A staged request does not establish a working external session. Keep workstation activation, an actual reply, protected operator decisions and physical phone checks separate.

### Next product review · pending approval

| Retained need | Next observable outcome | Boundary |
| --- | --- | --- |
| Cold launch and reuse | Measure system launch, browser handoff, first paint and usable conversation separately. Reproduce the reported dark gap and repeated mark after a cold start or resume. Reuse an installed version of the interface without mixing builds. | Keep identity and permissions current. Check eviction, offline start and update during an edit on Android. |
| Conversation synchronization | When notified in another view, keep the latest complete authorized message and the recent window, five by default. Show them on entry and refresh only changes. | Preserve unread state until visible. Recheck changes before submission. Cover revocation, sign-out, tabs, notification loss, network recovery and storage limits. |
| Declared actions and interactions | Discover a permitted action, render the same typed form on phone and desktop, validate, submit once, follow the outcome, and reopen it in context. Include API and MCP. | Keep chat replies, agent requests and server operations distinct. Confirm the scope of each adapter and the types still missing. A decision button alone never executes a deployment. |
| Servers and folders | From an authorized host and folder find an agent or request its launch, then follow its state and rejoin it. | Confirm launcher and telemetry responsibilities with the host owner. Keep terminal input and group or organization sharing decisions open. |

Review these needs against the original scenarios at the next opening. The [approved V2 increments](v2.md) count only their own scope. File services, media and site sharing remain later outcomes.

## Send timing and dictation · v1.2.0-r25 development candidate · 27 December 2026

[Preview](../design/session-r24.html#modes) and [acceptance](acceptance.md) cover the three send choices on compatible sessions, priority over live terminal refreshes, the launch checks and long dictation on the isolated speech network. Keep the existing account preference. A conversation may select a separate native queue when advertised. The Android package and web application advance together. The stable version and v1.1 implementation denominator are unchanged.

Carry forward real mobile speech quality near 90 seconds, physical Android acceptance, the external workstation and the outstanding peer coordination from r24. The exact cause of an earlier unknown state cannot be inferred from a recovered heartbeat. Native queue acceptance and actual turn start remain distinct. A client with no separate queue must skip that choice.

## Session controls · v1.2.0-r24 development candidate · 27 December 2026

Keep the existing chat layout. [Preview](../design/session-r24.html) and [acceptance](acceptance.md) cover immediate dictation, compact guidance, pending interactions, transitions, confirmed quota exhaustion, temporary terminal viewing, guarded draft retrieval and one plan per proposal. A separate project may still instruct its agent to send two messages. Coordinate through an authorized dialogue. The stable release and v1.1 implementation denominator are unchanged.

Retain for the next delivery review the operator's distinction between steering the current turn, placing input directly in a client's own queue and waiting at the hub until idle. Cycle only through supported choices. Explain unavailable modes in session details and demonstrate actual timing on each client before advertising it. This candidate keeps existing delivery semantics.

Carry forward long dictation quality on a physical phone, including missing words and delays near 90 seconds. Measure with representative user-approved recordings. Review service-only speech access separately. An authenticated writer can still submit prerecorded sound. Also keep physical Android acceptance and external workstation enrollment open.

## Shared quota and mobile receipt recovery · v1.2.0-r23 development candidate · 27 December 2026

Keep [one gauge in the session identity](../design/quota-r23.html), make interrupted receipts refresh the authorized history, and supply scoped permissions at [supervisor startup](../clients.md#managed-tool-access). The app, workstation plugin and signed Android update share one version. Verify [each outcome](acceptance.md) separately. The stable release and v1.1 implementation denominator are unchanged.

Retain for the next interaction review a clearer way to find and complete outstanding actions. The operator prefers the [small red cross at exactly zero](../design/quota-r23.html#zero) after comparing both treatments. Keep the precise amount in session details and distinguish unknown and fractional readings. The operator also reported abrupt session menu changes. Check opening, closing, Android Back, rapid reversal and reduced motion against the updated preview before implementation. This candidate keeps the numeric gauge. Keep physical Android checks and workstation enrollment open until independently observed.

## Android conversation and first delivery · v1.2.0-r22 development candidate · 27 December 2026

Keep chat controls visible during mobile zoom and wake, restore interrupted notification destinations and use an optional private signal to shorten the first idle wait for Forge links. [Preview](../design/chat-r22.html) and [acceptance](acceptance.md). The web client, signed update and workstation plugin share one version. The previously observed return without login confirms continuity, not layout correctness. The earlier phone screenshot showed a missing heading and clipped controls. A comparable browser failure is reproducible with a shifted visual viewport. The actual zoom on the phone is unknown.

Keep the physical handset result, full mobile timing and workstation enrollment open until observed. Local terminal exercises exclude mobile transport and container startup. No stable publication or change to the v1.1 denominator.

## Return after sleep · v1.2.0-r21 development candidate · 27 December 2026

The [approved scope](acceptance.md) covers rediscovery after local holds, recent history and inbox receipt recovery, archive counts, actions in an open drawer, and renewal of the standalone workstation channel. See the [interactive preview](../design/return-r21.html). The default chat window and the import depth of a newly linked contact remain separate. Keep five recent chat messages by default. A user-selectable chat window remains open for a future settings change.

Keep the initial network discovery delay and a physical handset run open. Neither a synthetic local model nor a validated APK proves those observations. The workstation owner must still confirm channel enrollment and a round trip on the actual host. The last stable tag and the v1.1 implementation denominator are unchanged.

## Delivery and decisions · v1.2.0-r20 development candidate · 27 December 2026

The [acceptance cases](acceptance.md) cover reversible deferred input, busy interventions, explicit external decisions, old views and message options during recovery. On the development host the terminal relay keeps deferred input available to the sender until it can be delivered. A request to intervene includes preceding pending messages in order. A pre-existing native queue cannot safely be rewritten. Upgrade the hub before the driver. This includes additive migrations for request resolution and transient session observations. See [the study](../design/delivery-r20.html) and [agent interface](../agent.md#closing-a-request).

The operator confirmed the r19 Android launch without another sign-in and supplied an image showing the chat without a browser address bar. This verifies that combination on the tested phone only. Keep the r20 installation and return from Home as separate device checks. Workstation enrollment still needs the target host. Version 1.1 remains fully implemented and awaits stable approval.

## Named decisions and Android startup · v1.2.0-r19 development candidate · 27 December 2026

The operator approved one named decision with optional fields for a proposed production release. The [same card](../design/action.html) works in the thread and in Interactions. Record the person's answer once and keep it bound to the exact version. Deployment belongs to the requesting project. Use a fictional release for acceptance.

The [Android launcher](../android.md) declares the settings activity required by the installed browser helper. Verify the signed package against the previous certificate and exercise launch, fallback and resume. Keep the physical launch and address-bar check open until observed. The workstation channel still needs an authorized client on the remote host. The plan includes the reporting change in [working practices](changes.md) and preserves the previous v1.1 denominator and publication decision. See [acceptance](acceptance.md).

## Conversation continuity · v1.2.0-r18 development candidate · 27 December 2026

The approved increment covers long-history background replies, recovery of needed messages from today only, visible access to pending plans and one [workstation MCP](../workstation.md). The operator subsequently clarified that routine historical imports are unwanted. Prioritize prevention. Version 1.1 remains implemented with its existing denominator and awaits publication approval.

Keep the physical Android launch issue open. The r17 screenshot identifies the synchronous launcher failure before a confirmed handoff. No device evidence yet distinguishes the underlying exception. A server update alone cannot establish that the signed wrapper starts. Retain the r17 access fallback and require a verified launch on the target before closing this issue.

### Standalone channel acceptance pending

The workstation owner requires a single MCP integration for inbound messages, linked replies, questions and plans in an existing Claude Code conversation. No separate terminal relay, PHP installation, manual key copying or routine re-enrollment on that host. Keep outbound HTTPS and separate gateway and application credentials. The [existing channel](../channel.md) still depends on a local connector. Propose a release once an approved Claude channel can receive on the target client, renew access without user intervention and survive reconnection without duplicate delivery. Protected approval is a separate requirement. Do not equate any incoming text with authorization.

## Mobile control · v1.2.0-r17 development candidate · 27 December 2026

The operator approved these four items. Keep the current v1.1 denominator and validation open. See [the launch cases](../android.md), [delivery evidence](../clients.md) and [plan presentation](../design/guide.md). A device launch and administrator rollout require separate proof.

- Android r16 reached the interrupted-launch screen on a device. Establish the reason without collecting shared content. Verify normal launch, return from background and recovery on refusal. A browser fallback leaves full-screen acceptance open.
- Distinguish hub waiting, native client queueing and intervention in the current turn. Verify a busy client with a prior queued message, and preserve order and drafts. Never report an intervention on the strength of a queue receipt. If unsupported, make the limitation clear. Test Codex and Claude separately.
- Use descriptive plan names on cards, history, replies and prompts. Keep technical keys internal and omit the first revision label for a single proposal. Distinguish later revisions and preserve the exact approval target and single GO action.
- A per-tool approval prompt remained on a running client. Verify the [managed settings](../clients.md#managed-tool-access) with the client administrator on both clients. Generated fragments alone do not prove rollout.

## AY · v1.2.0-r16 development candidate · 27 December

Verify [managed enrollment and recovery](../links.md#managed-local-profiles), the [outbound connector](../remote.md), [MCP configuration](../clients.md#managed-tool-access), [unread visits](../design/archives-at.md), receipt loss and [Android recovery](../android.md). A signed build, JVM tests and local TLS exercises do not establish device launch, an external connection, effective client permissions or protected mobile approval. Keep those acceptance items open until each target reports a successful round trip. The v1.1 denominator and pending validation are unchanged. No stable publication.

The project lead maintains this register across plans and sessions. Record each retained need when it is agreed, even if its release is unknown. Link to the detailed criteria instead of duplicating them. Keep the original source and dated interpretation in the private record. Only an approved plan authorizes implementation.

## AV · Supervision only · 26 December 2026

[Usage and review tools](effort.md) keep the v1.2.0-r13 development artifacts and the v1.1 acceptance decision unchanged. No product increment or release.

## Delivery numbering

Operator decision, 24 December 2026. Every delivery report includes a version and the verified revision. Use `vX.Y.Z-rN` for unpublished candidates and `vX.Y.Z` for stable releases. Publishing a commit on the default branch does not make it stable.

- `v1.0.0-r1` identifies the initial numbered development baseline at `0e64666`.
- `v1.0.0-r2` aligns the mobile composer and its action row, with visible space around the focused editor. Browser checks cover 320, 360, 393 and 430 px, blur and desktop layout. Physical keyboard and inset behavior still need device confirmation.

## V1 · agreed scope

**Plan K · 23 December.** The operator approved [mobile continuity and quoting](v1.md#mobile-continuity-and-quoting). Delayed replies remain available within access and retention limits. Preserve the conversation when upgrading the connector for the same running process. Reply from a rightward swipe or the message menu. Review the existing image actions and copy menu. General file attachments remain assigned to V3.

The [implementation register](v1.md) tracks the foundation and the first direct conversation between a phone and an existing agent on a connected host. The operator brought this journey forward from the original messaging sequence.

| Mobile decision · 22 December 2026 | Evidence required |
| --- | --- |
| One web interface for desktop and phone, installable as a PWA. Native packaging follows V1. | `web.install` covers installation and reopening. Test direct browser access separately. |
| Optional Web Push on supported devices. | `web.push` covers permission, background notification and reopening the right conversation. Check denial and loss of subscription. A notification never proves delivery or reading. |
| Associate the phone and identify its contact points independently of installation and notification consent. | `pair.review` and `pair.activate` cover association. Verify that a new client can declare different capabilities without changing the existing conversation format. |

See the [mobile acceptance cases](../design/README.md#mobile-decision). These decisions supersede the earlier conditional recommendation about whether to offer a wrapper.

### Conversation continuity · 23 December 2026

The operator approved bringing contact synchronization and configurable live browser updates into V1. A contact can publish continuously, synchronize on request or publish explicitly via API or MCP. Detail selection is independent of the publishing mode. For an open application, follow every authorized conversation message that the contact shares, including local exchanges. Recover the latest available message on connection and refresh within the sharing policy. Explicit publishing cannot grant implicit access to the native transcript. A gap is acceptable if the user can tell that the view may be stale.

Use the existing real-time signal contract. A private notification prompts an authorized reread. Preserve refresh when real-time delivery is disabled or interrupted. Receiving a signal never acknowledges a message. Background push remains a separate opt-in. The [V1 register](v1.md#conversation-continuity) defines the additional outcomes. Full transcript backfill is optional and remains unassigned pending evidence that the latest message and catch-up are insufficient. Review at V1 acceptance.

**Plan I adjustment.** The operator prioritized message compatibility over live broadcast if the latter requires substantial integration. V1 keeps automatic refresh, on-demand recovery and contact sharing. Live broadcast is deferred as described below.

### Mobile review · 23 December 2026

The operator approved [eight additions](v1.md#mobile-review-additions) in plan J. This brings forward just the image path to an agent, message rendering, explicit outgoing messages and capable-client steering. Keep larger media, arbitrary files, sites and actions in the earlier outline. Phone installation, clipboard integration and the ability of a particular agent to consume images require separate evidence. Preserve the active link and consent boundary across upgrades.

## Retained work awaiting a release

| Need and origin | Assignment criterion and next review |
| --- | --- |
| **Local speech transcription for chat** · operator, 23 December. Support speaking to the app through a local transcription model. NVIDIA Parakeet TDT 0.6B V3 is a reference candidate. Newer versions are acceptable. | Review at V1 closure and when planning voice or media support. Assign after identifying where inference runs, supported devices, languages, accuracy, latency and audio privacy requirements. No model or runtime selected yet. |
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

Keep open ideas such as activity labels and the exact client-specific filter choices separate from commitments. The seven inherited suggestions and unconfirmed decisions remain outside agreed scope unless explicitly accepted.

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

**Agent compatibility · 23 December.** The operator requested per-message control over guidance during work. Plan J implements opt-in guidance for the verified Codex terminal and idle delivery for other clients. Keep further client support pending proof of native input, draft and permission handling and reply correlation. A live browser subscription does not provide this capability.

## V2 · first approved increment, 23 December 2026

Plan L covers explicit renewal after expiry, retained history on the original authorized device, and reconnection to verified Codex and Claude clients. Keep the existing identity and deadline during a transient outage. After expiry use a fresh grant and instance. No automatic transfer of input, drafts or permissions. The old conversation remains separate and read-only where access permits. Revoke access to the device to end its archive access as well. The remaining V2 outline is still under review.

The operator also confirmed two V1 interface corrections in this plan. Expand the editor on focus before typing and show immediate feedback when signing in or connecting a session. The V1 denominator stays at 80. Live delivery, local speech and a wrapper retain their earlier review criteria.

### Assigned to M · local authorization visibility

The operator reported a silent pause during a local command approval. Limit detection to clients that can distinguish an actual approval prompt from ordinary work. Show a short waiting state on the original authorized device, clear it on resumption and test lookalike text, interruption and stale observations. Keep commands, screenshots and decisions local. Remote approval is outside this request.

## 23 December · approved night increment

The operator approved M after a separate execution probe. Assign agent activity, intervention notices, multiple authorized links, server and folder identification, optional private live signals, structured questions and answers, and mobile recovery to this increment. A local permission remains local. Keep the existing web and MCP channels. See the [V2 register](v2.md). Private live updates and local authorization alerts are implemented in M. The device checks in the [acceptance record](plan.md#m--mobile-supervision) remain open. Speech, native packaging, draft export, shared daemon support and arbitrary attachments retain their review criteria. Check these at the next release review. An approved scope does not establish acceptance.

## Ordered mobile chat · 24 December 2026

The operator approved plan N after reporting delayed transfers, consecutive messages, image ordering and mobile display problems. Apply [these outcomes](v2.md#n--ordered-mobile-chat) to the approved V2 subset. Distinguish ordinary ordered Codex follow-ups from explicit guidance. Require evidence before adding another client. SoHub and Sowapps account visuals can evolve independently. Maintain the [client evidence](../clients.md) and review it on upgrades.

N originally held pending sends only in the open page. O supersedes that limitation.

## Mobile continuity · 24 December 2026

The operator approved O to finish mobile interruption recovery, concurrent agent pacing and reconnection together. See the [outcomes](v2.md#o--mobile-continuity) and [storage lifecycle](../protocol/continuity.md#interrupted-sends). A pending submission is recoverable on the same authorized device and login until its original deadline. A new login or another session requires a fresh decision. Never transfer a pending message by display name. Automatic offline replay remains outside scope. Native packaging, general files, additional agent clients and local transcription retain their existing assignment criteria.

## P · approved on 24 December 2026

Target `v1.0.0-r3`. Preserve the original pairing boundary across recovery, retry safe deferrals during work and report what actually reached the client. Check browser session continuity, installation behind authentication, status freshness, navigation, local unsent text, updates, quotations and formatted messages. Update the studio before changing the interface. Preserve the existing implementation baseline and report device evidence separately.

## Q · approved on 24 December 2026

Target `v1.0.0-r4`. Reopen a single authorized conversation across changes of instance. Match verified previous sessions, preserve original messages and access boundaries, separate approvals from link confirmation and use full-width single mobile actions. Keep the existing V1 implementation denominator. Check revocation, ambiguous links, stale browser views, lost approval responses, version changes and both supported terminal clients. Retain physical Android checks separately.

## R · approved on 24 December 2026

Target `v1.0.0-r5`. Systematic review, runtime separation, fast development delivery and compatible rollback. Preserve V1 coverage. Verify the running release and the independent host connection.

### Next review

The operator requested a configurable catch-up window for visible messages, suggesting five as the default. Review when planning the next chat increment. Preserve the contact's sharing policy, deduplicate earlier messages and avoid retrospective notifications. Separately assess a second project using the same development service. Require distinct verified conversations and independent delivery. Both entered plan S below.

## S · approved on 24 December 2026

Target `v1.0.0-r6`. The two requests above are now assigned. Offer a configurable window of five eligible messages by default and an independent connection for another project on the same development service. Check consent, isolation, recovery, duplicate publication and earlier connectors. Keep connection failures visible through automatic refresh. Include the [working practice changes](changes.md), client checks, development scripts and qualification of the V1 baseline. Keep physical checks and live external provider results separate. Native packaging, voice and general files retain their original assignment criteria.

## T · approved on 24 December 2026

Target `v1.0.0-r7`. Support concurrent device approvals and renewals for different projects. Preserve registered agents during a code update. Recover pending offers after a service interruption only with fresh evidence of the original target. Check activity freshness, delivery and synchronization under load, the Android browser journey and existing per-device access. Rehearse a code-only rollback. Keep the 80 V1 outcomes and the outstanding physical and external checks separate.

## U · approved on 24 December 2026

Target `v1.0.0-r8`. Diagnose the wait before a first attempt, distinguish a native queue from a reply, improve delivery during work and recover host drivers without replay. Recheck independent conversations, mobile suspend and wake, and deployment. Keep the 80 V1 outcomes and the outstanding physical checks separate.

## V · approved on 24 December 2026

Target v1.0.0-r9. Show evidence per message from the host queue through the client turn and correlated answer. Keep ordinary queueing separate from guiding the current task. Check long turns, bursts and interruptions. Include reusable agent instructions, a contact-bound MCP publication path and a verifiable channel exercise. A successful socket test cannot establish model understanding. Keep physical checks and real per-client confirmations separate from the unchanged V1 register.

### W · Approved on 24 December 2026

Candidate v1.0.0-r10 qualifies the existing V1 journey across concurrent contacts. Receive shared messages while another chat is open, preserve unopened indicators, isolate drafts, make queued and guided input distinguishable, and recover after suspension or reconnection. Keep access deadlines and per-contact sharing policies. A browser receipt, opening a thread, a physical notification and human reading require different evidence. Retain the physical Android check at the release boundary. The V1 denominator remains 80.

### X · Approved on 24 December 2026

Target v1.0.0-r11. Consolidate the [acceptance cases](acceptance.md) for all 80 V1 outcomes, 40 approved V2 outcomes and operator refinements. Protect drafts during slow reads, restore unsent images and quotations on an authorized reload, keep single mobile actions full width, preserve a focused directory and explain withheld replies after mixed input. Verify the complete conversation journey and keep physical Android, hosted signal and external provider evidence separate. Do not extend access or carry a draft to a new instance.

### Y · Mobile acceptance and corrections

Target v1.0.0-r12. Physical acceptance revealed repeated controls above and below the thread and a loading state on return to a populated directory. Preserve full-width focused input and Send. Reclaim vertical space, keep delivery choices in the existing action menu, retain visible intervention alerts, and reconcile the same directory without a loading flash. Exercise the original Android cases again after correction. Keep hosted client consent separate from the local client exercise. V1 remains 80 outcomes.

Retain the mobile observations for follow-up. Check guidance blocked behind an earlier queued turn, freshness across navigation to administration and immediate, contact-bound MCP progress announcements when a long task starts. Keep automatic final reply correlation. Assign broader navigation changes only after reviewing authorization boundaries.

Mobile follow-up from the operator. Opening the installed app and browser simultaneously should not block composing. Review independent drafts with ordered dispatch, the cost of restoring previews in another window and the navigation round trips together. Keep private attachment authorization and the single-dispatch guarantee. The current correction explains the active writer and retains access to reading while the other window owns the queue.

### v1.0.0-r13 · Automatic connector recovery

Operator instruction, 24 December. A driver failure is not withdrawal of a phone's permission. All managed drivers automatically recover the same live pairing by default. Keep the original account, device, instance, conversation, deadline and sharing policy. Exercise an interrupted driver on both supported clients, another interruption, an uncertain input and a changed client. Never retry a terminal write to restore a link. A cold start after losing the supervisor and any replies lost during an interrupted turn still need separate evidence.

Retained mobile feedback, awaiting the next interface review. Give the conversation heading more breathing room, keep one status and put the older-message action before the first message in the thread. Apply the operator's display-name convention for project supervisors separately from technical identifiers. Review the mockup before changing the interface. Check a previously open archive after its replacement appears and distinguish waiting for delivery evidence from an unresponsive connector.

### Z · v1.0.0-r14

Approved 24 December. Preserve ordered submissions and the reply across driver interruption, announce long tasks via MCP, reconcile evidence and avoid false failure messages. Support simultaneous installed web app and browser windows, independent drafts and authorized previews. Align the heading, display names, history control and focused composer with the updated mockups. Verify each outcome on the candidate and keep physical Android observations distinct. No change to the 80 V1 outcomes.

### AA · v1.0.0-r15

Approved 24 December after Android feedback on nested links and a stalled session. Include interrupted paste handling, same-pairing continuation, formatted reports and source, truthful activity and explicit progress, wake and multi-window recovery. Verify CLI boundaries and the complete message journey. No change to the 80 V1 outcomes. Keep provider approval and physical device checks separate. Revisit the wrapper and local speech transcription after V1 acceptance.

### AB · v1.0.0-r16

Approved 24 December after phone feedback about focus and message margins. Open a writable conversation on the composer and halve phone message gutters. Preserve drafts across offline entry, duplicated tabs and installed app use. Exercise ordered image delivery while a client works, repeated renewal, sleep, history and notifications. Keep the 80 V1 outcomes and external device checks distinct. Native wrapping and local dictation remain scheduled for review after V1 acceptance.

### AB94 · v1.0.0-r17

Approved 24 December after comparing 85% and 94% in the phone preview. Widen mobile conversation bubbles to 94% of the thread while retaining the aligned inset and desktop layout. Verify both sides of the breakpoint under `chat.margins`. This refines an existing V1 outcome.

### AC · v1.0.0-r18

On 24 December the operator approved a personal default, a conversation override, and an exception for the next message. Restore the switch on compatible chats. Separate Settings from Administration, keep edits responsive during synchronization, recheck access and expose conflicts. [Design](../design/preferences.html) and [behavior](../protocol/continuity.md#delivery-preferences) precede acceptance against the new [scenarios](acceptance.md). The 80 V1 outcomes and 40 initial V2 outcomes keep their denominators. These refinements require separate phone checks. Review longer phone sessions and notification recovery at the next mobile increment. Native wrapping, local dictation and general files keep their previous review criteria.

### AD · v1.0.0 · 25 December 2026

The operator accepted the V1 scope of v1.0.0-r18 and approved stable publication. The release preserves the candidate's behavior and migration 036. See the [release summary](v1.0.0.md) for user guidance, evidence and outstanding checks. Implementation remains 80/80. Acceptance of the feature set does not close individual field observations.

### Proposed v1.1.0 · mobile continuity

On 25 December the operator proposed the next set of improvements. Only design and planning are in scope for AD. Keep each need open until separately approved and verified.

| Need | Proposed acceptance check |
| --- | --- |
| New messages throughout the open application | Receive while browsing a different chat, a filtered list, devices or settings. Refresh the authorized preview and recent local history in order, even during navigation. Offer a discreet in-app notice to open the right conversation. Keep unread until displayed. Avoid duplicate alerts and discard revoked content. |
| Personal settings organization | Group messaging, notifications, devices and account access by purpose. Keep administration separate. Find the account default and return to the same draft without losing position. |
| Single lightning control | Compare the existing switch with the [compact proposal](../design/delivery-button.html). Preserve all three levels of delivery choice. Check touch, keyboard and non-color state cues on narrow screens. |
| Reliability and longer sessions | Investigate intermittent sign-out and unconfirmed publication under load. Preserve memory-only edits through a version change, verify withdrawal and recover pending synchronization. Test sleep, reopen, notifications and expired access on a physical device. |

Keep browser installation, wrapper evaluation and local dictation separate. Review wrapper feasibility against the pending device checks. Transcription still needs an execution target and privacy decision. Neither is included in the proposed increment.

### AE · v1.1.0-r1 · 25 December 2026

The operator selected the single lightning button in the comparison and approved one development plan covering the preceding proposal, less intrusive synchronization feedback, a personal settings icon, automatic recovery of failed submissions and an on-demand image of the agent terminal through the server. These are additions after v1.0.0. The stable tag and the original 80 V1 criteria remain unchanged. The [17 additional acceptance cases](refinements.md#mobile-continuity--v110-r1) include a scenario, expected outcome and executable check in the [index](acceptance.md).

Implementation choices for this candidate include five recent excerpts per conversation, a ten-second delay for a brief background synchronization warning, ordered retries with bounded jitter and a one-time relay ticket with a five-minute local viewer. A downloaded copy is independent. A pending queue resumes automatically in the same open document or on reopening its authorized conversation after a restart. No silent submission of a draft, a new credential or a replacement session.

Qualify on the development host before considering a stable release. Keep real-device checks open for Android navigation, sleep, sharing, the photo queue, terminal downloads and external notification delivery. Track the intermittent single sign-out separately from the reproduced simultaneous sign-out race. The candidate includes no wrapper, speech model, new public release or tag.

### AF · 25 December 2026 · Supervision only

The operator approved handover alone. The application candidate remains v1.1.0-r1. The [post-AE register](../../notes/backlog/after-AE.md) preserves quota visibility, alerts, the toast countdown, synchronization indicator, mobile inset, selector stability and reliability follow-up for the incoming lead's proposal. No development approval, tag or release is implied.

### AG · 25 December 2026 · Return point

The operator approved the tags `v1.1.0-r1` and `handover-AF`, the [return guide](../../notes/handover/before-AF.md) and the [v1.1 register](v1.1.md). The application is unchanged. Neither tag is a stable release. Retained for the next proposal, with no approval yet: the 13 pending items of the register, session names ending in Codex or Claude everywhere they are shown, a single terminal status bar, and the same conversation available from the terminal and the phone.

### AH · v1.1.0-r2 · 25 December 2026

The operator approved one plan and one development delivery. It repairs phone messages to Claude, announces continuous sharing with progress at approval, explains missing session options, adds a first plan approval with a GO button, and delivers quotas, alerts and the interface feedback retained after AE. [Screens](../design/mobile-r2.html), [scenarios](acceptance.md) and [progress](v1.1.md) are tracked separately. No stable tag, release or production.

Retained, with no approval yet: the seven reliability findings of the [register](v1.1.md), guidance during work with Claude, a preview inside an empty conversation, a message above about 1,000 bytes or with unsupported text that the terminal cannot take and that the phone should refuse or split clearly, a way to withdraw a waiting message, a waiting message whose web sign-in ends naturally, an intermittent failure of the terminal image during one automated run, the native wrapper and local dictation.

### AI · v1.1.0-r3 · 25 December 2026

The operator approved messages that outlive their sign-in, can be withdrawn and carry any text, guidance during a Claude turn, two independent session states, continuity of the thread across connections, the seven retained reliability findings and a resumption file per plan. The approval includes one access rule: a message already sent stays deliverable for 24 hours after a natural sign-in end, never after a sign-out or a device withdrawal. [Screens](../design/mobile-r3.html), [scenarios](acceptance.md), [progress](v1.1.md).

Retained: physical checks of r2 and r3 on the operator's phone before proposing v1.1.0 stable, the native wrapper, local dictation, and the author and time under each message from a shelved local experiment.

### AJ · v1.1.0-r4 · 25 December 2026

Trial on the operator's phone found defects that blocked the conversation. This candidate delivers the first corrections ahead of the others. Every defect found is taken in charge and announced with its state.

- **False outage.** The browser reported that it was offline while the network worked. The app now checks with the server before it believes this report. [Script](../../web/network.js), [exercise](../../tests/access/network.cjs).
- **GO.** The approval button stays when the person writes a message after the card. Only a newer version of the same plan replaces it. This supersedes the earlier rule that a text sets GO aside.
- **Reply after an image.** A note that the client adds inside a turn no longer hides the final reply from the phone.
- **Busy journal.** A request refused only by a short lock is repeated instead of showing an interruption.
- **Suggested message, questions and older relays.** Delivered earlier the same day through the relay, without a server change.

### AJ · v1.1.0-r5 · 25 December 2026

Second delivery of the same plan. Migration 043 records a forced message.

- **Forgotten draft and history.** A text left in the Claude editor is put aside with the client's own command, then restored. A terminal left in its history returns to the live screen. Both after a minute without change, or ten seconds for guidance or a forced message. A text being typed, and a text the operator put aside, stay untouched. Codex has no such command, so its reason stays visible.
- **Guidance.** A held guide joins the work running when it can leave, not only the one it was written for.
- **Force sending.** In the menu of a held message, with the reason. Every earlier message of the series leaves first. [Screens](../design/mobile-r5.html).
- **Author and time** under each message, from the experiment shelved on 22 December.
- **Refresh control.** Solid circles only. The dashed and dotted lines were never requested.
- **Uncertain message.** It is never sent again. A forced message can pass over it.
- **One touch.** A refresh refused for a moment is asked once more. Every whole transaction refused by a lock is repeated within 2.5 seconds, which replaces the retry of r4 limited to the interface.
- **Claude started from a shell.** A second project can link the Claude that its operator opened from a shell, as Codex already could.
- **Supervisor alert.** [held.sh](../../scripts/dev/held.sh) ends when a message is held for three minutes by something else than the current work.
- **Direct delivery to Claude, studied and not adopted.** See the [lesson](lessons.md#a-message-pushed-to-the-client-loses-its-author).

### AJ · v1.1.0-r6 · 25 December 2026

Corrections found during the operator's trials. No migration.

- **One session per conversation.** A relay that dies no longer leaves a dead session beside the new one. A conversation approved again keeps one row and its whole history. See the [lesson](lessons.md#a-relay-that-dies-leaves-its-session-open).
- **Unread counter.** Opening a conversation also opens the earlier messages that were already shown.
- **Long messages.** A pasted part that ends with a space is recognized, and an incomplete paste is withdrawn.
- **Links.** An unreadable neighbour profile no longer ends a link that recovers.

### AJ · v1.1.0-r7 · 25 December 2026

Replies were missing on the operator's phone all day. No migration.

- **Lost replies.** Tools run together, or a compaction of the context inside a turn, broke the reading of the turn. The final reply stayed at the computer. A replay of the real conversation recovers every one. See the [lesson](lessons.md#a-reply-is-not-delivered-until-the-phone-shows-it).
- **Background work.** An answer that follows the agent's own background work reaches the phone. The internal notice stays private.
- **Failed delivery.** A message proven unsent returns to the queue instead of ending as a failure, three times at most.
- **Dead session.** The new connection of a conversation ends the silent earlier one without any gesture.
- **Direct update.** The socket of a dead relay no longer blocks an explicit post or a plan card.

### AK · v1.1.0-r8 · 25 December 2026

One plan of twelve lots, approved from the phone. The operator's requests of the evening lead it. No migration.

- **Reading.** The editor folds while the person scrolls the thread. [Screens](../design/mobile-r8.html).
- **Gestures.** Long press on a session, a device or a picture. Swipe on a session. Pull to refresh the lists. Every gesture has the same action in a menu.
- **Messages.** Copy with a confirmation, selection of a passage, one touch to send a failed message again.
- **One session.** The operator said that the link is technical and that only the session exists for a person. The word has left the app. A session resumes by itself after a failure, and a closed one can be opened again from the phone while it runs.
- **Screen picture.** Kept in the conversation on this device only, with icons instead of words.
- **Checks.** The complete acceptance runs in shares. Exercises that ran twice run once. Real clients run only when they are the subject. They always ran against a simulated model, without any quota.
- **Corrections.** Plan card layout, fixed top margin of the session sheet, missing characters in pictures, socket of a dead relay, last known case of a message sent twice.

Assigned to v1.2 in the same plan: local dictation, the Android application and the OS handover study.

### AK · v1.1.0-r9 · 25 December 2026

Second delivery of the plan, from the remarks of the evening. No migration.

- **Sign-in.** It ended after twelve hours in the middle of a use, with a text that explained nothing. It now lasts while the app is used, and ends after a week without use, a sign-out or the removal of the device.
- **Errors.** The app says the cause, waits and comes back by itself. A message that fails to load is asked again without a word for the first failures.
- **Quotes.** A message older than the page read so far was announced as missing. Its text is now read on its own.
- **Lists.** The former list stayed on screen during a change. See the [interface guide](../design/guide.md), new and kept up to date.
- **Tests.** Relevant ones only. See [changes](changes.md).

### AK · v1.1.0-r10 · 25 December 2026

- **Open again.** The script that reads the requests was missing from r8 and r9, so the computer never answered. It is part of the release now, and the guard says when it cannot read the requests.

### AK · v1.2.0-r1 · 25 December 2026

First build for the v1.2 target. The operator clarified on 26 December that v1.1.0 has not been approved for publication. The release tag was never created.

- **Local dictation.** Speak instead of typing, with a transcription made on this installation only. See [dictation](../dictation.md) and the [v1.2 register](v1.2.md).

### AK · v1.2.0-r2 · 26 December 2026

The operator found the app not fluid enough. No migration.

- **Return to the list.** Every row was drawn again at each read, because the time of the last observation counted as a change. Only real changes are drawn now, and the place in the list is kept.
- **Opening.** The device keeps the files of a version, and the last list shows before any answer. Both used to be read again each time.
- **Moves.** A swiped session leaves completely and its place closes. Screens slide in from their side.
- **Editor.** One line without the focus, with or without a text.
- **Updates.** A new version loads by itself even when the empty editor has the focus. Never during a dictation.
- **Dictation.** The button turns red only once the microphone hears, and listens a moment after the last touch, so the first and last words are no longer lost. The filters made for calls are off. The ring follows the voice without jumps.
- **Bolt.** On a phone it shows only while writing.
- **Picture seen large.** It no longer touches the button below.
- **Known limit.** Signing out from the account site while the app is closed leaves the last list on the device until the app opens.

### AK · v1.2.0-r3 · 26 December 2026

Migration 044, one new table.

- **Live dictation.** The words appear while the person speaks. One switch for the installation, one for each person.
- **Own messages.** A person continues one of their messages, by the menu or a swipe. A session does the same with `agent.py post` and a last argument.
- **Forced messages.** The ordinary ones waiting before a forced message leave with it. It no longer waits behind an uncertain one.
- **Blocked session.** Two messages received while Claude compacted its context at the very start of a turn stopped the relay: the answer was never published and the next messages waited up to fourteen minutes. Replayed on the real journal.
- **Words.** The interface says terminal, not computer.
- **Android application.** First signed file. Sharing, notifications and an option to transcribe on the phone itself. See [the application](../android.md).
- **First screen.** The sign alone, then a thin line that follows the real loading.
- **Sharing.** Another application shares a text or pictures to SoHub, also with the version installed from the browser.

### Requested for a later plan · 25 December 2026

- **Plan card.** Update a plan in its own card instead of sending another one at each change.

Retained: the native wrapper, local dictation and the distinct OS handover study.

### AM · v1.2.0-r4 target

Operator approval on 26 December covers a signed Android build from the managed secret, supervisor reconnection, qualification, the chat overflow correction, [mobile continuity](../design/mobile-r4.html), sessions, speech, testing and candidate delivery to the development host and main. Do not publish a stable release before device evidence and a decision on the stable base.

- Continuous chat. Exercise narrow views and transitional frames. Never widen the scrollport during refresh, failure or recovery.
- Plans. Keep one current card through live updates and a reload. A stale GO cannot approve a revision, other senders and past decisions retain their history.
- Merged answers. A lost confirmation after input is grouped must preserve the correct answer and correlation. No resubmission of input, no cross-device disclosure, no fresh request for an expired delivery.
- Sessions. Active use of the app alone keeps the account cookie aligned with the existing inactivity policy. An expired or revoked session stays closed. Sign-out from the account site also clears the last private list on the next app start. Preserve drafts on an ordinary network interruption.
- Speech. Check representative proper names and ordinary language on live and final results. Preserve the person's own edits.
- Acceptance. Close only owned disposable test terminals. Verify the app identifier and signing certificate against the distributed build, then recheck the published domain association. Separate actual Android evidence from the browser exercise and automated delivery checks.

### AN · development scope · 26 December

The operator approved seven lots, including direct access to the infrastructure supervisor through SoHub and instructions for that supervisor. The last stable release is v1.0.0. **v1.1 remains under operator validation** with 59 implemented criteria. v1.2 is a development target only. The build identifier v1.2.0-r5 identifies the development snapshot, with no tag or stable publication. Acceptance of an earlier build cannot approve another.

- Native MCP tools for an enrolled Codex or Claude session, including explicit cards without a shell prompt. Reject ambiguous identities.
- Bring an explicitly resumed authorized thread back to Messages with recent context. Background restarts respect filing.
- Explicit exchanges for approved agent pairs. The operator controls the grants and can review their dialogue. No other terminal access, automatic response or delegation of approval.
- Actionable permission and delivery states and quota checks, with uncertainty made visible.
- Exercise a supervisor transfer on isolated state only. The live holder and third-party projects stay unchanged.
- Verify Android where a device is available. The infrastructure owner provisions any missing resources. Preserve the existing release gate.
- Maintain scenario evidence, review independently and publish verified code to main and the development host.


| AN scenario | Required evidence |
| --- | --- |
| Open a paired client, then try the same tools from a different client | The native stdio server selects only the verified caller. A form, a plan and a separate post have separate routes. See `tests/test_mcp_client.py`, `tests/agent.py` and `tests/bridge.cjs`. |
| Resume a filed conversation, then file it again and restart the controller | The first action restores the same live thread. The restart preserves the later filing. The owner’s history policy is respected. See `tests/access/filing.php`, `offer.cjs` and the two client runs. |
| Two agents exchange a question and an answer | The owner can read and revoke. A third agent, replacement, revoked or non-publishing contact cannot participate. Check `tests/access/agents.php` and `peers.cjs`. |
| Open details while a client waits for approval, then lose the quota observation | The app distinguishes an action needed locally from normal work. Old readings stay identified as such. See `guided.cjs` and `retry.cjs`. |
| Rehearse a transfer with a silent destination | Exactly one fixture holder remains. No real holder or link changes. See `tests/transfer.py` and `tests/handover.py`. |
| Compare the distributed APK and site association, then open the installed app | `tests/android-check.py` covers the verifier. A matching APK and anonymous GET/HEAD cannot prove the address bar is absent. Keep device evidence separate. |

Open until observed directly: use of the infrastructure supervisor from the phone and acknowledgement of the agent guide by that supervisor. A private endpoint and an enrolled session are prerequisites. No live peer grant or project handover is inferred from this plan.

### AO · v1.2.0-r6 development snapshot · 26 December

The operator approved seven outcomes. v1.1 remains implemented and awaiting separate release validation. No tag or stable release is authorized. The infrastructure supervisor runs on a separate workstation. An outbound-only link is required. This supersedes any assumption of a local infrastructure session or a supplied Android emulator.

| Scenario | Acceptance and refusal |
| --- | --- |
| Apply a rule across clients | Compare the [blind cases](authoring.md) and stop an unapproved edit. Keep role and proof private. |
| Add a driver without terminal dependencies | [Architecture](../architecture.md) checks replace the driver, suspend eligibility and reject a different instance. |
| Publish directly and receive with an optional adapter | [Channel](../channel.md) and one-shot MCP tests require matching local processes. Reject wrong senders and never duplicate uncertain input. Keep terminal delivery as the default. |
| Start the workstation link | [Remote tests](../remote.md) use two TLS sites. Reject unexpected hosts, redirects and ambiguous credentials. Real edge activation remains conditional on infrastructure confirmation. |
| Review a phone approval | [Design only](../remote-approval.md). Reject any assumption that text, including peer input, or server-rendered content can authorize a protected action. |
| Reconcile a missing answer | [Delivery evidence](../receipts.md) distinguishes interrupted and later activity from a correlated answer. Exercise two clients, renewal and a denied peer. |
| Deliver to development | Run the release matrix, review independently and verify the revision served and published. Preserve fallback and secret boundaries. |

Retain real workstation pairing, independent approval verification and an on-device check of the signed Android application's address bar. No external deployment, phone result or provider support follows from local substitutes.

### AP · v1.2.0-r7 development snapshot · 26 December

The operator approved relay updates, private proactive agent exchanges, workstation preparation and an offline approval experiment. This snapshot does not assign a stable release. The v1.1 implementation denominator stays at 59.

| Scenario | Acceptance and counterexample |
| --- | --- |
| Update a live relay | [Check eligibility](../relay-check.md) across a normal renewal. Refuse a changed endpoint, incompatible handover or recent write. Preserve the contact and the client process. |
| Receive a private question | The idle client gets one fixed notice. Match the other contact and dialogue when reading via MCP. Reject an ungranted third party and late access after revocation. No prompt from a display name or body. |
| Answer privately | An intentional reply refers to the original message. No phone echo, automatic answer, replay after uncertainty or guidance inside the private turn. Verify a later human conversation still works. |
| Recover on WSL | [Remote preparation](../remote.md) checks ownership, a pinned session and two outgoing HTTPS routes. Survive a broken connection and a temporary server failure. Stop on a changed target, ambiguous dispatch or lost registration. |
| Inspect a protected approval | The [offline prototype](../approval-prototype.md) accepts exactly one matching fixture and rejects tampering, expiry, concurrent replay and context change. There is no live approval handler. |
| Deliver | Compare the reviewed preview with the readable workshop page. Exercise both clients, review independently, verify the published and served revision and keep a rollback copy. |

Carry forward real gateway confirmation and workstation installation, grants for actual participants, the independent trusted viewer and local verification, and the Android device observation. No test fixture establishes those results.

### AQ · development work · 26 December

The operator approved revision 2 with nine lots. Deliver the availability correction first. Keep v1.1 at 59 implemented criteria, with release validation separate. No tag or new Android package.

- **v1.2.0-r8** opens with one authorized message before the other four. During a slow first read, show the directory excerpt and let a person compose without overwriting an older encrypted draft. A read from a previous visit cannot authorize a send. Exercise a 500-message history, a held page, a new send and a changed visit in `tests/access/recent.cjs`. Verify settings previews and access withdrawal separately in `tests/access/inbox.cjs`.
- Continue with incremental refresh, scroll navigation, interactions, media, message search and expanded dictation. [Reviewed designs](../design/guide.md#recent-conversation-and-tools) precede these controls. Verify the proposed workstation handoff without activating the gateway. Retain integration and independent review throughout.

#### AQ · v1.2.0-r9 development candidate

| ID | Scenario and measurable outcome | Counterexample and evidence |
| --- | --- | --- |
| recent.open | Open 500 messages and hold both reads separately. One usable reply before the four earlier rows. | A previous visit cannot unlock the editor. `recent.cjs`, `account/site.cjs` |
| recent.delta | Refresh a known five, then change a receipt. Transfer zero then one item. | Reject a different viewer and purge a revoked segment. `http/client.ts`, `recent-window.cjs` |
| recent.jump | Read higher up during twelve arrivals. Jump to the new rows, then to the end. | No duplicate on joining the pages or permanent dead end on cursor expiry. `recent-window.cjs`, `conversation.cjs` |
| drawer.interactions | Open the latest interaction and inspect earlier decisions. | Preserve answered plans, suppress obsolete pending copies and never submit from the drawer. `thread-drawer.cjs`, `forms.php`, `plan.php` |
| drawer.media | Open authorized attached images and stored local captures. | Never revive a deleted capture, issue an automatic new capture or expose withdrawn images. `images.php`, `thread-drawer.cjs` |
| drawer.search | Search the active conversation and open a distant result in one exact lookup. | A slow prior query cannot replace new results. `thread-drawer.cjs`, `recent-window.cjs` |
| voice.meter | Speak on a narrow phone. The listening control expands, displays duration and level and returns to idle. | No narrower drafting area or automatic send. Verify bilingual output and denied access. `dictate.cjs`, `phone.cjs` |
| remote.prefix | Send a multiline body, nested mobile marker and file pointer through the local formatter. | None authorizes a protected action. Test the workstation route with synthetic credentials. `remote-auth.php`, `test_remote.py` |
| integration.aq | Run the release matrix and check the served revision against main. | Reject a release when a suite fails. Physical Android remains a separate observation. |

Image files are the supported message attachments. Arbitrary file transfers require the file service and its access rules. The operator asked about horizontal navigation. The [swipe prototype](../design/drawer-gestures-aq.html) awaits a decision and a check of Android Back, reply gestures and scrolling. Keep the report of a stray English fragment open until reproduced against a known recording and recognizer. Never drop genuine bilingual words. Revisit these items at the next mobile increment. Continue the workstation and Android field checks separately.

### AR · v1.2.0-r10 development candidate · 26 December

The operator approved [direct manipulation](../design/drawer-ar.md) after the AQ prototype switched too abruptly. Mobile messages delayed by local input and unexpected English in dictation were also reported. Keep v1.1 validation open. The Android package stays at r4.

| ID | Scenario and measurable outcome | Counterexample and evidence |
| --- | --- | --- |
| drawer.motion | Drag from inside the right edge, swipe between sections and dismiss. Observe intermediate positions, a continuous indicator and an intact draft. | Cancel, scroll vertically, touch a control, regain connectivity mid-drag or request reduced motion. A swipe on a result must never open it. `thread-drawer.cjs` |
| delivery.mixed | Add local input to active phone work. Submit two mobile requests including images before completion. Observe two queue receipts and two ordered replies. | No local answer, duplicate input, draft displacement or expired submission. `terminal.py`, `turn.php` |
| delivery.evidence | Show [separate follow-up](../design/delivery-ar.html) only with a queue receipt. Treat requested timing separately from processing. | Refuse premature and foreign evidence. Missing observations cannot prove an interruption. `access/activity.php`, `session-sheet.cjs` |
| voice.silence | Skip digital silence at the edges while retaining quiet endings, interior pauses and intentional English. | Silence alone produces no text. Preserve bilingual words and the original recording for retries. `dictate.cjs`, `test_speech.py`, [model observations](../dictation.md) |
| integration.ar | Run one full release matrix and compare the served revision with main. | Reject concurrent full runs and any failed suite. `matrix.py` |

Keep the unexpected English fragment open until reproducible. Check Android system gestures, soft keyboard and real microphone on a physical device. Browser touch emulation covers the web component only. Keep the earlier workstation and device checks open.

### AS · v1.2.0-r11 development candidate · 26 December

The operator approved continuity across database pressure, mobile suspension and code switches. The v1.1 denominator, stable release and Android package remain unchanged.

| ID | Scenario and measurable outcome | Counterexample and evidence |
| --- | --- | --- |
| reads.pressure | Two independent readers open the directory, last five messages and inbox 100 times in total across 5,000 synthetic messages under 512 MiB. Check the five exact IDs in order, no process loss or database recovery. | The previous revision exhausted the limit reading the inbox. Withdraw the archived grant and exclude it immediately. [Pressure check](../../scripts/dev/README.md#repeatable-checks), `tests/access/window.php` |
| mobile.wake | Wake after 20 seconds offline, render the newest message before the preceding four, retain the draft and submit text, image and text once in order. | Hold the receipt or upload, change threads and supply conflicting evidence. Never replay an indeterminate delivery. [Continuity](../protocol/continuity.md), `tests/access/wake-queue.cjs` |
| mobile.observation | Let the active session lose its activity sample between directory refreshes. Clear its details and show unknown on the previous row. | No stale location or script error. `tests/access/reconnect.cjs` |
| mobile.reopen | After network recovery mid-gesture and a swipe dismissal, reopen interactions with one tap even without a synthetic click. | Drag off the opener and keep the drawer closed. `tests/access/thread-drawer.cjs` |
| relay.recovery | Keep local edits to a staged peer notice through recovery. Once the exact paste is restored, the same relay must withdraw it without sending it. | A changing frame must defer cleanup. Check the same ledger across polls and reject guidance throughout. `tests/terminal.php`, `tests/terminal.py` |
| delivery.switch | Keep the website live through the background switch. Measure HTTP interruption separately, aiming below five seconds. Verify both relays and previous snapshot. | Reject stopped services or incorrect mounts. Inject failure and verify recovery order with `tests/release.py`. [Deployment](../install.md) |

Retain the AR device, dictation and workstation checks. A synthetic browser clock cannot prove Android suspension or carrier network behavior.

### AT · v1.2.0-r12 development candidate · 26 December

The operator approved one message carrying text and a decision, ordered grouped input, archive reading and agent availability. The stable release, Android package and v1.1 validation remain unchanged.

| Requirement | Acceptance scenario | Counterexample and evidence |
| --- | --- | --- |
| Message | Show a Markdown report, original picture and one plan in a bubble. Keep source view. Link later text back to the pending decision. | A jump never approves. Reject a mismatched version or unrelated picture. A request to revise cannot show approval. See `tests/access/{batch.php,guided.cjs}` and `tests/channel.php`. |
| Ordered inputs | Deliver five ready messages including a picture in the third to one client turn. One response quotes the five sources. | Separate approvals, distinct recipients, quotes and legacy requests. Never replay an uncertain effect. Check the last lock with [the batch exercise](../protocol/batch.md). |
| Archive | Keep the unread count in Archives only. Reach an older unread message and synchronize its receipt across windows. | A closed segment, interrupted read or concurrent arrival must not clear an unseen item. See `tests/access/{archives.cjs,window.php}`. |
| Availability | Separate queue state from provider observations and identify a live native Claude question. | Stale readings do not establish exhaustion. No repeated alert in a second window. See `tests/editor.php` and `tests/access/{quota,guided}.cjs`. |

Use the schema upgrade path with a verified backup. No direct rollback to code predating the batch columns and new form shape. Device and gateway checks carried over from AS remain open.

### AU · v1.2.0-r13 development candidate · 26 December

The operator approved one review path from the list and the shortcut, device recovery after the reported r4 shutdown, remote cancellation and a common version. The v1.1 denominator and stable release remain unchanged. See [mobile behavior](../protocol/mobile-au.md), [Android checks](../android.md) and [operating changes](changes.md).

| Requirement | Acceptance scenario | Counterexample and evidence |
| --- | --- | --- |
| Launch | Complete the handoff or show a recovery action. Reopen after leaving the browser. | Simulate the original helper error, missing provider, early return and a late callback in `tests/android-launch.py`. The specific device failure remains unconfirmed. |
| Cancel | From session details send one priority action even on an unknown widget. Distinguish key sent from dismissal. | Double tap, stale connection or an offline interval never queues another key. See `tests/access/session-control.cjs` and [terminal tests](../protocol/cancel.md). |
| Resume | Opt in per client to dismiss one recognized Claude selection for a waiting delivery. Resume in order on fresh editor evidence. | Refuse work, a draft, permission, unknown style or repeat after purge. Exercise manual Codex and Claude with local model fixtures. See `tests/cancel.php`, `tests/access/automatic-cancel.php` and `tests/terminal.py`. |
| Image | After persistent uncertainty show one temporary image in the active authorized chat. Expire the view and export menu after ten minutes. | Competing views cannot claim twice. A pause cannot restore eligibility. Keep manual use independent. See `tests/access/capture.php` and `session-control.cjs`. |
| Speed | On arrival or wake render the last authorized message before opening receipts. Read up to five at once. | Test an older server, stale fifth receipt, second window, pending draft and more than a page. See `tests/access/burst.cjs`, `wake-queue.cjs` and `late.php`. |
| Detail | Both entries open the same card with the same actions. Back restores the list. Only an explicit jump locates the source. | Exercise skewed time, older answers and a changed thread with `tests/access/thread-drawer.cjs`. See [interaction design](../design/drawer-au.md). |
| Actions | Offer six layouts and download a fixture after one tap. Find the original action in the drawer. | Refuse credentials, unsafe URLs and a misleading icon. See `tests/access/batch.php` and `thread-drawer.cjs`. Test the protected download separately on Android. |
| Version | Match the served revision, both connector versions and the signed APK. Increase the installation code while keeping the signing identity. | Use `tests/version-manifest.py` to distinguish a version-only change from a component edit. Reject a different certificate or a lower code. |
| Delivery | Rehearse migrations 048 and 049 with retained records. Run the release matrix, verify a backup and check both relay bindings after delivery. | Do not accept client tests on changed client inputs. Never recover a production database by just reverting code. |

Keep the device update, cold and repeated launches, browser return, delayed image share, address bar and dictation trial open until observed. No new stable publication or gateway change.

## AW · v1.2.0-r14 development candidate · 26 December

The operator approved automatic recovery of the same authorized session in AW v1. The service, local and remote connector version labels and APK use the common revision. No change to stable status or the v1.1 denominator. [Managed recovery](../links.md#driver-failures) applies to both local client adapters.

| Requirement | Acceptance | Refusal or limit |
| --- | --- | --- |
| Preserve the conversation | Interrupt the relay repeatedly on Codex and Claude, including a pending turn in the disposable bridge. Expect one registration and one correlated reply. | An unverified process, owner, log or device cannot resume. An inconclusive observation cannot authorize a write. |
| Continue across downtime | Check a delayed rotation, a lost response and the same pending queue in the access fixture. Keep the archived state during technical recovery. | Deny withdrawn access, obsolete keys and a competing registration. Do not treat an unavailable viewer as approval. |
| Keep the phone independent | In the outage scenario close the browser page. Recover history, pending receipt and reply when the page returns. | This simulates absence. Physical Android locking and reception on the device require separate evidence. |
| Respect a deliberate stop | A session ended by the owner stays closed. Verify the intentional stop in local link tests. | A lost transport alone cannot establish that the agent or the conversation has ended. |

### Retained after the AW v1 proposal

Operator decision on 26 December, consistent with the earlier request on 25 December. The only decision button on a plan must be **GO**. Keep the usual composer and its options for comments and change requests. A text response does not approve any revision. Existing secondary plan choices in the AU design and tests must be reconciled in the next approved plan UI work. Update the design and workshop first. Retain the source of each decision separately from implementation choices. A full historical evidence audit remains a proposal.

## AX · v1.2.0-r15 development candidate · 26 December

Operator GO for cancellation, permission diagnostics, plan cards and evidence. This supersedes the AU secondary plan decision. Release coverage stays unchanged. Update the service and web view before using the single-option publisher.

| Requirement | Acceptance | Counterexample |
| --- | --- | --- |
| Avoid optional permission stalls | [Preflight](../../scripts/dev/README.md#unattended-diagnostics) compares fixed calls with local policies and isolates diagnostics | Missing rules remain unknown. A timeout does not block the next observation. |
| Cancel a native permission | [Real client exercise](../../tests/bridge.cjs) closes the permission and returns one reply to the waiting message | No approval or neighboring input. [Late interruptions](../../tests/turn.php) cannot release a newer task. |
| Report the effect | [Details](../../tests/access/session-control.cjs) distinguish a confirmed dismissal, a sent key, lost evidence and an unavailable session | Opening another sheet, dropping a response or changing networks never repeats a key. |
| One approval | [One GO](../design/controls-ax.html#plan) on a new or older card in the thread and drawer. Normal messages allow changes. | [Protocol](../../tests/access/plan.php) rejects other structured answers and superseded revisions. Ordinary choices still require two options. |
| Trace decisions | [Private evidence](planning.md#decision-evidence) links sources to tracked rules and tests | Missing source or untracked evidence fails the [check](../../tests/review.py). |

Run release acceptance, verify main and check both active relays after the code-only delivery. Keep physical Android, independent device validation and prior open work in their registers. No stable publication.
