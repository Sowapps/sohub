# Interface guide

## Mobile reading and dictation

[Conversation entry](entree-r15.html) leaves the editor unfocused. Reply
expresses intent to type. Preserve the draft in both cases. Show initial
loading where the first row belongs and use a quiet right-aligned indicator
when retaining content. Keep retry beside the affected item.

[Voice recovery](dictee-r15.html) keeps the reason and the restart action
beside the microphone. Suggest a replacement without altering the field.
Only the parent form can submit. See [decisions](../spec/mobile-decisions-r15.md).

## [Free text and confirmation](champ-r14.html)

Put a microphone inside each eligible free-text field. Preserve its label,
show the stop action while listening and stop on edit or dismissal. For a
single external step show the destination and one confirmation.

## [Account sections](compte-r14.html)

Use named destinations for profile, assistants and security. Pair each
capability with its own action. Separate editing a display name from
changing access, and put full withdrawal last with its impact.

## Session work and permissions

- [Lot history](lots-r13.html) separates a reported completion from a
  parallel lot and a past lot with no closing report.
- [Short work](lots-r14.html#short) occupies one position from explicit
  acceptance to closure. Keep each underlying report accessible in details.
- [Work states](lots-r14.html#states) name a blocker separately from a
  terminal failure or cancellation. Stop the affected arc on each one.
- [Session selection](session-context.md) keeps filter values during
  interruptions. Show measured context separately from shared capacity.
- [Agent sharing](assistant-peers.html#partage) keeps each grant distinct.
  Show the intended parties before the owner confirms the relationship.
- [Paused terminal](terminal-r13.md) keeps the last image available for
  explicit saving or downloading. A new permission needs a new selection.

## [Shared assistant identity](assistant-identity.md)

Keep the provider and access boundary visible beside any personal label.
Mask every entered secret character and update the mask on deletion.

## [Interrupted message](message-recovery.md)

Give a missing body a finite wait tied to the message. Keep its place and
author visible. Only offer a fresh read while recovery is possible. Remove
the action when offline, on expiration or after receiving the body.

## [Wake permission](assistant-wake.php)

Put permission and subscription status beside the existing assistant in the account.
Keep removing the entire grant separate from turning off alerts. Explain what
leaves the service. Show a waiting state until a subscription exists. Subscribing
does not prove a read or a response.

## [Connecting an assistant](assistant-link.html)

Show one next action from verified evidence. Keep the four stages in order on
mobile and desktop. Never request consent when the private route is down.
If evidence ages out, remove action prompts and retain the last observation
as dated information. A visible retry reads status only. Keep the provider's
identity and wake limitations visible after a reply.

Use the [document tile](system.md#chat-documents) consistently for opaque attachments in the chat draft, queue and history. Keep each display name as text. Never preview code as an image or executable content.

Publish workshop screens in French by default, including examples, accessible labels and control states. Keep design notes in English. Place the list loading indicator at the trailing edge, with the label at the start.

## [Progress in a conversation](progress-r8.html)

Keep the sender's position at the start of the lot name. Use the second line for a distinct step or the state if the sender repeats the heading. Reserve space beside both lines for the time and any reported total, even when text grows. A reader can open the original for long text. Never derive progress or numbering from the loaded page.

## [Zooming a terminal capture](terminal-r7.html)

Position the image when the reader enters zoom. For a terminal, start at the lower left where recent output begins. Refreshes must respect the reader’s subsequent pan. Keep this rule local to terminal captures. A photograph has no last line.

## [Respond before the network](directory-r6.html#loading)

Open the destination or show the pending state in the input handler. Target under 100 ms of local response on the measured journeys. Record the first available frame separately. A slow server must never delay this transition. Keep acknowledgement separate from success. Show a failure where it occurred.

| View | Read policy | While updating |
| --- | --- | --- |
| Conversations | Restore the scoped first page. Preload recent unread content with the configured window and bounded concurrency. | Update changed rows only. Preserve focus, scroll and drafts. Never mark a preview read. |
| Devices | Keep the last authorized list for this view. Distinguish my devices, network devices and session links. | Keep rows offline. Update in place. Drop withdrawn rows, including earlier snapshots. |
| Agent shortcuts | Prime presentation on conversation entry, with a binding and freshness limit. | Keep known controls during refresh. Check current rights and revision at execution. |
| Earlier media | Page on demand, cache temporarily within the conversation. | Retain the reading position. Discard obsolete responses. |
| Diagnostics and permissions | Read on demand. | An old result cannot authorize a command. |

Use **Conversations** for the list and **conversation** for a thread. A message is one entry. A session is an agent instance. A network belongs to the selected organization. Derive the network heading from the current workspace. Never substitute a technical ID for its name.

## [Composer focus](composer-r5.html#expanded)

Keep every visible tool in the keyboard order when moving back from the draft. During the browser's focus transfer, the next control must not disappear between blur and focus. When leaving the composer, return to its compact layout without retaining a hidden tab stop.

## [During an outage](maintenance-r5.html#update)

Keep the original address. Announce an update only while a fresh deployment signal is available. If it expires, show the connection problem instead. Check readiness quietly and resume only the interrupted page read. Never ask a person to retry an uncertain write.

## [Agent conversations](peers-r5.html#settings)

Session settings contain one entry. Management names the current session above a compact grant list and separates new grants from existing ones. Give each pair its own full-height history. Preserve the reader's place when loading earlier messages. Confirm withdrawal with the peer name. Never infer delivery from availability or a human read from client retrieval.

## [Reading a shared text file](viewer-r5.html#message)

The recipient decides whether to open the file. Show the relative name with the link so that a label cannot disguise the requested document. A tap checks the current share, with no second confirmation. Never read a file in a preview or treat its text as another action. Keep one way back to the original message available on success, refusal and interruption.

## [One decision with two start times](night-r5.html#choice)

Name the time on each alternative when a decision can take effect now or later. Give each a full touch target. Keep the primary action's existing meaning. Lock all alternatives together as soon as one is sent. Identify the selected option while sending and in its receipt. Never show a scheduling confirmation based on transmission alone. A read-only preview cannot offer a start time.

## [Direct session actions](actions-r5.html#menu)

Open a named offer directly from the menu that contains it. Give an icon-only button the same accessible name and tooltip as its labelled counterpart. Keep familiar controls in place during discovery. Never open a sheet with only Close. A background change must not turn a pending tap into a different action. Recheck the exact selection before revealing details. Keep the latest attempt and any earlier verified result separately dated.

## [Choosing a version](guides-r5.html#guides)

Name the destination and show the retained version beside the offer. Keep the decision with the recipient. Hide actions already satisfied or denied and let someone decline an update without losing the previous version. Replace uncertain actions with a check of the stored choice.

## [Opening an alert](notice-r5.html)

The reader has already chosen the conversation by touching the alert. Verify that exact destination automatically. Show no intermediate list or previous conversation. Leave a way back when the network stalls. Stop at a missing contact without suggesting a namesake. The tap opens a conversation and never grants a permission.

## [Permission follow-up](permissions-r4.html#permission)

Keep the last observed effect above the current native question. Require a new selection even for an identical prompt. Leave the live terminal accessible for independent inspection. An unconfirmed result must remain visible through a retry of the read. Keep delayed observations with the original session. Never replay a decision.

## When to show an action

Apply the [decision to involve the user](../guides/functional.md#when-to-involve-the-user) before adding or keeping a prompt. Show the benefit and effect at the point of choice. When a remote result is uncertain, show the [confirmed stage](../guides/functional.md#evidence-for-remote-actions) and a safe way to check it. For example, a verified package can be ready without a reason to [offer a download](../android.md#offering-a-download).

## [Inherited settings](reception-r3.html#reception)

Show the value that applies at the selected level and name its source per field, including a fallback to another content type. Resetting one field restores its inherited value without changing its neighbours. Keep the destination fixed during edits. Preserve a draft across background updates. A conflict or unknown write result requires a fresh read before another save. Never repeat a write automatically.

## [Partial delivery](receipt-r2.html#message)

Give each claim its own evidence. Receipt of a pointer, complete text retrieval and work beginning are distinct. A reply still takes precedence. Keep an unconfirmed read explicit in details even after an intervention or a start. Show recovery guidance only for the current live endpoint. Protect the original request from accidental resubmission. Never infer a read from elapsed time, message size or an open conversation.

## [Approving the displayed revision](approval-r1.html#decision)

Preserve the active tap across history refreshes while the same proposal remains valid. Activate only on a completed tap, click or keyboard action. Dragging, cancellation, a preview and a superseded revision cannot approve a plan. Give immediate feedback inside the button and lock the decision before waiting for a receipt. After a lost response, offer verification of that request only.

## [Answering a terminal permission](permission-r38.html#permission)

Show the exact request and all native labels, including any scope or command prefix, before a response. Keep terminal text inert and separate from the controls. Open without a default. Only the explicit send action transmits the selected choice. Lock the choices on submission or a changed request. Distinguish a queued response, confirmed delivery, refusal and an uncertain result. Never resend automatically.

Suspend input on a hidden, offline or unverified view. Recheck on return. Restore the selection only for the exact same offer. Replace a new offer in place with no selection and explain the change. A check interrupted before submission always requires another tap. See the [recovery example](permission-r38.html#recovery).

## [Correcting a dictation](voice-r37.html)

Capture the selection when recording begins. Wait for actual words before replacing it. Keep typed corrections when clearing a take. Make undo and redo local to the current draft. Identify dictated or mixed text while editing and on the delivered message. A plausible ending such as “Thank you” can be intentional. Leave it available for review.

## [Reading a hierarchy](trees-r37.md)

Put the conclusion in the message and the hierarchy beneath it. The [examples](arborescences.html#dossiers) use lines and indentation to show parentage even without icons. Keep the parent path visible during search. Clearing search restores the reader’s choices. Expanding a branch or opening the sheet never sends a response.

## [Reading and attention](day-r35-alerts.html)

Show a formatted complete preview or a loading state. Do not expose a raw intermediate message. Preserve the reading anchor when media or the keyboard changes the viewport. Keep a plan's current phase distinct from ordinary work. Waiting takes priority over running. Keep completed reports in history.

Use one foreground channel per viewer, defaulting to in-app notices. Keep the current conversation quiet. Defer a covered notice until the dialog closes and recheck relevance. A tap opens the relevant message in context without submitting or downloading anything. Preserve unread status independently.

## [Work in the conversation](work-r34.html)

Keep each untagged report in its message slot, with a compact state line, the original text, its time and the usual message tools. For [tagged reports](etapes-r35-bleu.html), keep the earliest loaded position and use the latest state. Preserve each original in the entry details after completion and when older pages load. Only the current report can expose live controls. Never move a summary to the end of the conversation. Show the age of the current report after five minutes. Keep transient client activity in the session state. A pause and a free client may coexist.

At 320 CSS pixels check the [current blocker](lots-r14.html#hold) inside the original bubble. Measure both the button and the visible reason before accepting the layout.

A current block explains the reason and leads directly to the same decision as the session details, the interaction list and its notification. Present only verified options. Keep information separate from a call to act. A resolved choice stays legible without active controls. Announce a return from a permission hold once and never infer approval from a disappearing prompt.

For code, group the language and copy control in a short header above the original lines. Keep literal examples readable. Use a short inert description for an unsupported client presentation.

Use one notification per conversation. Name a required action in the body
and pair it with the matching icon. An informational update must leave an
outstanding action visible. A tap opens the exact conversation and asks for
review only while the request is current. See [browser alerts](../protocol/alerts.md).

## [Session continuity](sessions-r33.html)

Preserve the focused composer and the attachment strip. A keyboard image joins the strip once without moving the caret. Preserve plain text across rich input. Keep the current send control and do not display a formatting toolbar.

Use the existing live status line for an automatic retry, with the reason and delay. Pause, closure or withdrawal stops it. A brief incident should not fill the conversation with copies. Use the activity entry for the current cause. Separate name and lifecycle in peer history. Put connection differences and quota provenance in session details, with explicit unavailable, old and exhausted states. Keep external link preference in personal settings and keep ordinary links inline. Copy only the text inside a code block.

## [Live comment dictation](voice-r32.html)

Use the existing comment input for partial and final text. Each preview replaces
only the current take, preserving earlier text and the 120 code point limit.
Manual input takes precedence. Closing the editor cancels pending recognition.
Respect the same live transcription setting as the main composer.

## [One-handed chat controls](mobile-r32.html)

The handle and title both move the session sheet. Keep the content scrollable.
Keep timing and conversation sharing together. Put actions above preferences
and removal last. Reply by menu and by swipe both return to the composer on
the same gesture. A new view takes no visible focus on Back. Loading stays above
the log. Current activity scrolls with the conversation. Keep activity distinct
from sent messages and preserve the reader's scroll position.

Show selected reactions first, then recent and frequent choices. Browse the
full catalogue by category. No emoji text field. The optional comment starts
collapsed. The microphone sits beside the comment when expanded.

## [Agent access to saved screens](captures-r32.html)

Put the per-session permission beside Terminal in the details sheet. Use an ordinary labelled checkbox, initially checked, with a short scope explanation. Turning it off stops future reads on this device. Keep it reachable even when live capture is unavailable. A live frame, a deleted or expired image and a capture from an earlier contact are never part of this selection.

## [Activity in the thread](activity-r32.html)

For an ordinary analysis or plan preparation, show the compact chip on fresh evidence of work, even without an operation ID. A detected chip opens session details. A named operation offers its own actions, as in the [operation study](activity-r31.html). Never fabricate a progress request or percentage. Prefer the actual reason for a block over a generic stage. Refresh in place without moving focus. Hide a detected chip on idle, stale, archived or suspended observations. Keep the explicit operation lifecycle independent of terminal freshness.

Use one compact, visually separate status bubble near the latest exchange. Prefer the actual short label and cause of a wait. Fall back only if a client supplies none. Offer quick actions when available. Keep pending, working, waiting and disconnected distinguishable. Remove the bubble for a terminal outcome. Keep any result in the conversation.

## [Folder work and continuity](folders-r31.html)

In the [launch receipt](launch-r7.html#receipt), distinguish acceptance, a successful launcher exit and live presence. Restore the selected receipt on wake. Opening requires an explicit tap and a fresh authorization check of the same contact. Keep a transient outage distinct from withdrawal.

Within Messages, keep the current server and folder selection. Separate live agents from read-only actions and run history. Pin the destination and delivery rule to the offered action. A group selection does not imply a broadcast. Show the receipt before any output. Show the current question in place, keep confirmed answers visible and differentiate a stop request from a confirmed stop. Keep the output page and its copy control together.

A secondary opening lot uses a fine leading rule and tinted surface. Keep its description readable. A quota warning is a single compact link with a dismiss button. Retain the previous cross-tab threshold policy. A pending photo shows its local queue state before connectivity returns. A notification retains the SH silhouette in the status bar and may identify its category in the large artwork.

## [Boréal appearance](boreal-r30.php)

Use Light, Dark and System in a named group with 44 px targets. Mark exactly one choice as pressed, even when System matches an explicit choice. Show the effective mode beside the group. Follow device changes only in System. A shared browser taught us to scope this local choice to the person, independently of message timing permissions and conversation selection. Preserve keyboard focus while switching. Test the same controls on a narrow phone and a desktop in both modes.

## [In-thread tools and status](controls-r30.html)

Keep the conversation visible. An active plan or device job uses one status row under the header. Keep the latest accepted plan separate from proposals and expose progress requests through quick actions. A visible recovery indicator accompanies cached messages. Compare quota treatments without enabling a new alert by default. Keep controls with the object they change, including the code block, microphone and reaction comment.

## [Sending from Android](transfer-r30.html)

Keep the current conversation and composer usable. Show a short local preparation state, then transfer status in the message caption. Only a client acknowledgement earns a tick. Starting that exact request earns the second. Keep uncertain, expired or failed deliveries explicit. Provide full timestamps and meaning from message details.

## [Agents in a folder](agents-status-r28.html)

List only the owner's declared agents in the selected server and folder. Keep the two selectors available even with no conversations. Offer to start one named agent only after observing that it is stopped. Keep its action disabled while awaiting confirmation. A running terminal without a verified conversation offers a read-only check and explains how to recover the link. Open only a verified conversation. Show a server outage in the section even when no agent state is available. One unavailable agent leaves the other actions intact.

## [Device reports](devices-r28.html)

Expand a personal device in place. Name the source and time of the report. Keep APK, loaded web version, notification permission and subscription separate. Say when a value is unknown. A subscription does not establish delivery. Group organization access separately and keep session search, filters and agent details in Messages.

## [Selections, documents and access](controls-r28.html)

Use the existing field presentation unless the author asks for selectable cards. Keep the native choice indicator, allow keyboard selection, and make the whole label a target. Open PDF previews only at the person's request in a separate viewer. Keep the file removable. In the session sheet, collapse agent access into one row per pair. Reveal history and withdrawal together. Place local screenshots and sent photos in one newest-first gallery. A local permission notice names where a decision can be made.

## [Continue on another device](resume-r27.html#source)

Keep sharing below the original form as a quiet 44 px action. Explain which paired devices can edit and the 15 minute limit before sharing. Show [Resume in Messages](resume-r27.html#messages) only while a draft is available. The destination shows the fields and attachment counts. Keep conversation history, files, approval and delivery controls on the original device. When both copies change, let the person choose before replacing their work.

## [First contact, folders and uploads](access-r27.html#hello)

Use the existing header. A recent workstation heartbeat confirms connectivity only. Never infer that an agent is idle. Avoid a technical empty-history sentence. Keep the directory filters collapsed until requested, with an explicit reset. A file belongs to its field. Show a short name, progress, preview, removal and retry in that field. Keep form errors and draft conflicts close to their controls.

## [Agent actions](actions-r27.html)

Separate a new request from tracking. Show the selected session and version before submission. A receipt means the request was recorded. Report a cancellation as requested until confirmed. When a receipt is missing, offer a read-only check. Never resubmit or silently switch versions. A new task leaves the draft and the terminal alone.

Open the same tracking view from the [thread](actions-r27.html#chat) and [Interactions](actions-r27.html#interactions). Localize each recorded event. Only an authenticated task reference can open tracking. Preserve the last visible receipt across a network interruption.

## [Session gestures and playback](session-r26.html#sessionDetails)

Keep the conversation layout. Give the active send mode a short localized name on change, without persistent extra height. Use the same drag behavior on bottom sheets: follow the finger, allow reversal, dismiss only on a deliberate pull. Keep scrolling, text selection, horizontal gestures and Back independent. Honor reduced motion.

Keep one terminal entry and viewer. Use one playback button, tap to toggle and hold for 1, 2, 5, 10, 20, 30 or 60 seconds. Provide the same choices via context menu and keyboard. Start at ten seconds, suspend on departure, save only an explicit snapshot. No timer button or separate live page.

## [Send timing](session-r24.html#modes)

Cycle only through the modes offered by this session. Keep the saved choice separate from the next-send override. Explain a missing client queue in details. An input waiting in the hub can still be changed to guidance. A client queue receipt never means work has begun.

## [Mobile session controls](session-r24.html)

While speech is provisional, send only the words on screen and discard late updates. Keep the next-message override in one row. Make pending actions reachable in the existing drawer. Show the terminal draft on request, never inside chat history. Recover into the composer without overwriting existing text. Clear only the same verified draft, with explicit intent. Stop the live viewer on departure. Keep a single incoming card and its optional report together.

## [Shared quota in chat](quota-r23.html)

Keep quota beside the agent identity within the existing details button. It replaces the chevron. Preserve the status, thread height, touch target and room for the client suffix. Show the most constrained current window. Details identify the shared account, individual windows, observation and renewal times. Match the reported server to the single shared account label for that provider. Show a neutral ring if any period is stale or the account cannot be determined. A reading describes a shared server account as of the displayed observation. Never attribute consumption to a conversation.

## [Visible chat area](chat-r22.html)

Keep the heading and navigation inside the visible phone area after zoom, rotation and return from the keyboard. Preserve browser zoom. Check normal scale first. When the keyboard opens as the reader reaches the last row, keep that row in view. Otherwise preserve the reading position. Let the thread scroll independently of the heading and the composer. If the keyboard leaves too little room for both, keep the controls reachable by scrolling. Never hide a reply menu beyond the right edge.

## [Return after sleep](return-r21.html)

Paint the authorized conversation before synchronization. Reconcile with the configured recent window, five by default. Keep the latest useful message in view unless the reader has moved away. Older messages load on request. Account for read receipts in both the current list and the archive. Keep authorized downloads and outstanding decisions available from Interactions independently of the visible window. A synchronized closed decision stays read-only.

## [Delivery and message details](delivery-r20.html)

Keep message options available while loading. An unavailable body must not hide known facts or allow content actions. Preserve an open menu across refresh. Retain the original request when closed. Never render its submit button again.

## One named action

Use the [action study](action.html) for a request with one named outcome. Show its subject and release above the button. Put any requested fields between them. The thread and the interaction drawer use the same live card. A named action replaces the generic submit button. Only an explicit press submits it. Reading the request, pressing Enter in a field or closing the drawer makes no decision. Show receipt or closure in place of the action. Never claim that a deployment ran.

## Mobile control

The existing review shortcut must work after a cold start with five visible messages. Use one bounded page of authorized interactions. Keep the history cursor and scroll position unchanged. Opening it uses the [same plan detail](plan-title.html) as the drawer. An expired question remains readable in the drawer with no active answer control.

Use the [plan title](plan-title.html) as the visible name. Omit internal identifiers and the initial revision, including in history. Identify later revisions by number and keep approval bound to the exact proposal.

For [active delivery](intervention.html), distinguish waiting in the hub, a native queue, an intervention request and confirmed client input. State when earlier messages have priority. Never imply interruption from a queue observation. For [Android recovery](android-au.html), state which step failed and offer a deliberate way to open the public home page. Never embed raw errors or private data.

## One plan decision and one cancellation per press

The [AX study](controls-ax.html) supersedes every second plan action in the earlier studies. The operator requires GO alone. Use the normal composer for amendments. Keep historical answers readable and hide every decision on a superseded plan. Keep the same semantics in the drawer.

A permission may block the terminal during work. Always expose Cancel in the running session's details. Report dismissal only after observing the prompt close. A command with no observed effect stays unconfirmed. Identify connection and availability failures separately. Keep the result with its original session. Never replay a press or automatically dismiss a permission.

Follow [session controls](session-au.html) for immediate cancellation. Do not rely on an activity label to enable a command. An unavailable session gets immediate feedback, never a delayed keystroke. A sent command and a confirmed dismissal are different outcomes. Keep the delivery queue intact. A persistent unknown screen creates at most one temporary image in the authorized foreground thread.

## One destination and an explicit fallback

Use the [interaction detail](drawer-au.md) from both the shortcut and the list. Only “View in conversation” moves the chat. Return to the same list position. Keep text and actionable links usable without layout hints. Use the [Android recovery screen](android-au.md) if the browser handoff fails. Do not silently close or retry in a loop.

## One reply, one decision

Use the [message study](message-at.html) for a reply with several sources, media and an interaction. Text stays independent, with Markdown and its original source. Show each source as a separate quote link before the body, then the image rail and one interactive card. The normal controls and time belong to the whole bubble. Hide only a generated legacy fallback, never the author's introduction. Keep the latest version of a pending plan reachable after subsequent text. A shortcut opens the drawer without approving. A resolved or obsolete card has no active GO.

See also [archive counts](archives-at.md) and [availability](quota-at.md). A count is a separate navigation target. A quota observation is distinct from a live session state.

## Follow the finger and show where a message waits

An operator found that a panel which switches only on release feels abrupt. The [drawer motion study](drawer-ar.md) guides the transition. A visible page follows the finger and settles or returns on release. A canceled gesture selects nothing. Keep a tappable alternative, reserve system edges and allow vertical scroll, selection and reply gestures.

An interruption requested from a phone can reach a client as a separate follow-up when local input joins the same turn. In the [delivery study](delivery-ar.html), the receipt names the last confirmed step. Explain a separate queue in message details only after the client confirms it. Never conclude from a busy indicator that the client accepted, interrupted or processed anything. Never show a local contribution to explain a wait.

## Recent conversation and tools

Follow [conversation continuity](recent-aq.md), [drawer navigation](drawer-aq.md) and [listening](voice-aq.md). A person can answer the latest authorized message while older rows load. Keep previews distinct from read receipts. A results panel never approves anything. Listening must leave the writing width intact.

Operator decision, 25 December 2026. Every new or changed screen follows this guide before it is delivered. The [visual system](system.md) gives colors, sizes and layouts. This page gives behavior. Add a rule here as soon as a use shows a new one, with the case that taught it.

## What is on screen is true

- **Never the former content in place of the new one.** A change of list, search or conversation shows at once the last known version of the right content, or an empty place that says it is loading.
- **Not loaded yet is not missing.** Say missing only when the server says so. A quoted message that is older than the page is read on its own.
- **One conversation is one session**, in every list, count and history. How the computer is connected is technical and never appears.
- **A known screen comes back as it was**: same rows, same place, no loading sign. Only what changed is drawn.
- **The first screen shows at once** when the app opens, from the last known list, then updates.
- **A count belongs to what the person can open.** Opening it clears it.

## The app does the work

- **It tries again by itself**, further and further apart, and never asks the person to do it.
- **The first failures stay silent.** Only a lasting one is worth a word, and it says that the app keeps trying.
- **An error says its cause and what comes next.** An ended sign-in, an update in progress, a silent server and a removed access are four different texts.
- **After an interruption everything resumes alone**: reads, drafts, waiting messages.
- **Someone who uses the app stays signed in.**

## Every action answers

- **A visible result, always.** An action without one, such as a copy, shows a short confirmation.
- **The result shows at once.** The network confirms it afterwards.
- **One request at a time.** A second touch, a pull and the regular refresh join the one already running.
- **What cannot be undone asks first.** Nothing else does.

## Under the finger

- **Nothing moves while a finger rests on it.** The new content waits until it leaves.
- **A long press opens the useful actions of any item**: a session, a device, a picture, a message. Add the menu with the item.
- **A gesture is a shortcut.** The same action stays in a visible menu.
- **What a person corrects is never overwritten** by something the app is still writing.
- **A control shows its real state.** The microphone looks open only when it hears.
- **An option of writing shows while writing.** At rest, the bar keeps what opens a message.
- **A gesture that stops halfway does nothing.** One that goes through finishes its move: the item leaves completely and its place closes.
- **A screen comes from somewhere**: a conversation from the right, the list from the left, in less than two tenths of a second.
- **Reading comes first.** The editor and the keyboard step aside while the person scrolls the thread. Without the focus the editor keeps one line, with or without a text.

## Words and marks

- **Short, in the person's words**, without internal terms.
- **An icon instead of a word** when it is known by everyone, with a name for assistive technology.
- **Solid lines only.** No dash, dot or decoration that nobody asked for.
- **Margins hold while the content scrolls.** No text is cut by an edge.

## Before a delivery

Look at the screen on a narrow phone. Scroll it once, touch it once, cut the network once, change list once. Each time, ask if what is shown is true and if the person has something to do that the app could do.

## Keep the chat still

- A rotating status ring or a shaking retry indicator must never make the page scroll sideways. Check intermediate frames and the narrowest screen while both the list and the conversation are visible. Scrolling inside a long code sample remains possible.
- A revised plan stays in its own card. Preserve the visible position, any unrelated discussion and previous approvals. Replace an open revision only with a newer version from the same source. The GO belongs to the revision that was shown.
- On sign-out, discard protected lists before drawing a previous identity. A failed connection is not a sign-out.
- Live dictation may correct a recognized name only in text it still owns. Preserve manual corrections and words outside that span.

## Resuming a conversation and sharing a separate dialogue

An explicitly resumed session belongs in Messages as soon as its identity is verified. Explain a missing history without suggesting the device must authorize again. A background reconnection must not undo the person's filing. A local permission remains local. The owner chooses two sessions in the conversation details. Show only their explicit exchange, its participants and a way to revoke. Do not mix it into the personal timeline.

## Publishing a preview

Run `python3 -IB scripts/dev/check-share.py NAME.html REVIEWED_FILE` on the actual reviewed copy. Check authenticated browser access when available. A local render or anonymous login redirect alone cannot establish that the web server can read the file.

## Informed consent for peer messages

Before a grant, explain who is notified, what is shared, who can review it and whether the notice authorizes anything. Keep the existing revoke action reachable.

## Inspecting a paused terminal

Keep the session sheet and its existing order. Separate returning to the live terminal from cancelling an agent request. State what is still available while input is paused. See [return to live](terminal-r29.html).

## Presence, tools and device inventory

[Presence study](presence-r29.html). A workstation awaiting first contact, a stopped heartbeat and an ended session need different explanations. Put last evidence in details. Never infer an agent's readiness from a channel heartbeat. Offer only useful menu destinations, retaining previous tasks. Group personal devices, shared access and session links separately. Access entries never look like inspectable hardware.

## When an interaction closes

Keep the original request intelligible in the thread and its detail view. [Inactive requests](requests-r29.html) remain visible with the same button labels, disabled controls and the reason below. Withdrawn, superseded and expired requests never suggest a new decision. An uncertain submission still has its separate receipt check.

## Reactions on a direct message

[Reaction study](reactions-r29.html). Keep the line under the message compact. Show distinct symbols and a slightly separated speech bubble only when a comment exists. Do not copy the comment into the message, preview or notification. A tap opens the details, as does React in the message menu. Both paths use the same editor. Show comments with their authors, allow more than one emoji per participant, and protect the other person's entry. No badge, alert or delivery transition follows a reaction.

## Theme preview and icon ownership

The [blue Boréal reference](boreal-r30.php) supersedes the earlier indigo prototype. SSO keeps its own identity. Compare the same conversation and controls. A different palette must not rearrange them. Show default and secondary lots using a small difference in emphasis, equally legible. The project assigns the meaning, which must also be written in the lot label.

Look up the shape in the [icon catalog](../../web/icons.php) before adding a control. Give each drawing a singular name and keep its geometry and optional view size in one entry. Describe each application action separately in that drawing’s `uses` map. For example, `device` illustrates the devices list. Playback and reopening a session both use `play`. Add another use to an existing drawing whenever it fits. Check the rendered result in the [gallery](boreal-r29.php#icons). The static tests reject duplicate paths and ambiguous action names. Reviewers check the meaning of each drawing name.

Keep the accessible name on the control. Progress, quota and countdown rings display live data. The launcher mark and identity provider remain separate.

Render the [workshop source](boreal-r30.php) from the project root with `php docs/design/boreal-r30.php`. Publish only the rendered HTML. The icon gallery and example conversation use the same paths as the app. Run `python3 -IB tests/icons.py` and the browser parts `boreal` and `theme` for static geometry and computed color pairs. Contrast checks cover sampled text, symbols and input boundaries in Chromium. They do not measure other native renderers.

## [Unopened recent history](recent-r29.html)

Prepare the five newest messages on a fresh directory observation, even if another device already acknowledged delivery. Keep the current chat, draft and reading position. While offline, show only a short, matching in-memory excerpt for an unvisited conversation. Preserve the existing offline indicator. A preview never marks a message opened. Refresh on recovery. Drop a preview after expiry, withdrawal or an identity change.

## [One task from every entry point](tasks-r29.html#request)

Show the latest existing request for this action version separately from the form for a new one. The receipt, question, result and drawer open the same current tracking view. Changing screens or inspecting a result never sends a request. Preserve the focused field while the revision is unchanged. When another screen answers, replace the stale editor with the accepted response. A refusal removes the detail, including values and controls.

## [Session controls and read-only plans](pilotage-r36.html)

Render message links inline. The user's external link preference applies to the original link. Keep protected destinations on their existing path. Place compact terminal and cancel controls beside each other close to quota, ahead of settings. Hide terminal controls on workstation channels with no terminal. Always retain Cancel on terminal sessions, including during unknown activity or without capture. Keep the tracking caller and its reading position on Back. A consultation shows the latest known result with its age. Requesting an update is a separate gesture. A preview keeps a visibly disabled GO with its reason directly below. Unavailable scheduling explains why, without offering a false confirmation.

## Progress in the conversation

The operator confirmed the [fixed-height blue lot states](etapes-r35-bleu.html) on 31 December. A plan start alone is insufficient. Offer the reference's three tracking levels in session details. Use the server setting unless the viewer selects grouping by lot or by plan. Switching detail levels only changes presentation. An update can withdraw a control from an open sheet. Never turn a review into a send while the sheet is open.

Reserve one entry at the chronological position of each lot. Update its short description and icon in place, keeping a two-line height even for a short label. Use informational blue for active work and pair color with a distinct status icon. Keep an ordinary response separate. With lot-level reporting selected, a refresh or a repeated event must not add another entry. Expose a current blocker directly on the affected entry and through the session menu. Never reactivate an obsolete decision from history. Verify both themes, all states, larger text, multiple lots interleaved with replies and a reconnect before accepting implementation.

[Paired side drawers and bottom sheet dismissal](navigation-r37.md) · [Workshop target](navigation-r37.html)

[Compact draft tools](editor-r37.md) · [Workshop target](editor-r37.html)

[Declared folders](explore-r37.md) · [Workshop target](explore-r37.html)

[Agent start](launch-r37.md) · [Workshop target](launch-r37.html)
