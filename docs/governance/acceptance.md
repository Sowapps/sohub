# Acceptance cases

## Private assistant

| Scenario | Expected result | Counterexample |
| --- | --- | --- |
| [Private entry](../../tests/assistant-tunnel.py) | Local discovery and S256 exchange use dedicated routes. | Ambiguous headers and mismatched clients cannot enter. |
| [Identity and dialogue](../../tests/access/assistant.php) | The phone and exact peer receive distinct correlated text. | No directory, implicit peer rights, cross-parent reply or approval from a peer. |
| [Recovery](../../tests/access/assistant-recovery.php) | Replay preserves identity. Cursor and size boundaries preserve ordered entries. | A different browser or changed request cannot take over. |
| [Events](../../tests/access/assistant-events.php) | A signed reference reaches a simulated receiver. | A wrong challenge fails. HTTP success does not count as receipt. |
| [Combined incidents](../../tests/access/assistant-incidents.php) | Retrying with a rotated key preserves the event ID. | Late receipt, self-send, withdrawn grants and permanent payload failures cannot trigger further retries. |
| [Withdrawal](../../tests/access/assistant-withdrawal.php) | Closing a peer leaves personal chat usable. | Erasure removes subscriptions and revoked clients lose access. |

Run the assistant group in a disposable database with `php tests/access.php --assistant`.
Complete the [live checks](../assistant.md#phone-trial-with-the-workstation-off)
separately. No isolated result establishes provider support.

## Documents and progress

| Scenario | Expected result | Counterexample |
| --- | --- | --- |
| [Proportionate checks](../../tests/test_work.py) | Documentation alone runs no tests. Code uses affected suites. | Mixed changes, executable modes and unknown inputs cannot claim the exemption. |
| [Lot report](../../tests/access/lots.cjs) | Number, distinct caption, outlined icon and reported overall progress fit a phone. | Repeating a title or receiving an overdue measurement cannot duplicate the caption or imply progress. |
| [Composer](../../tests/access/chat-documents.cjs) | Remove and restore named originals. Preserve their bytes across a worker update. | An invalid selection leaves the existing draft intact and an older worker cannot claim a document as a picture. |
| [File contract](../../tests/access/documents.php) | Bind a completed upload to one authorized message. Replaying a request returns the same receipt. | A substituted form file, outdated relay or revoked read cannot pass. |
| [Agent tools](../../tests/form-files-r27.py) | Read the entire authorized original or a verified suffix. | Wrong owner, truncated transfer and changed digest fail. A receipt does not prove a read. |
| [Android entry](../../tests/android-launch.py) and [selection](../../tests/access/phone.cjs) | Preserve document names, choose one conversation and keep the draft. | Cancel or switch accounts without sending. [Device checks](../android.md) remain separate. |

## From launch to conversation

| Scenario | Expected result | Counterexample |
| --- | --- | --- |
| [Relay observer](../../tests/links.py) | Recover the original idle managed binding without closing the agent | A changed client, busy submission or missing recovery evidence blocks replacement |
| [Authorized start](../../tests/access/launch-session.php) | Associate one fresh registration on the selected device and confirm the first correlated reply | A launcher exit alone, another instance, a different folder or a withdrawn grant gives no live address |
| [Mobile selection](../../tests/access/agent-start.cjs) | Reopen the scoped receipt, check the exact address on tap and enter once | A late response, stale wake or substituted address cannot trigger navigation |
| [Terminal zoom](../../tests/access/terminal-live.cjs) | Show recent output at the left margin, preserving manual movement across updates | A separate photo viewer keeps its own behavior. [Independent renders](../../tests/renderer.py) retain their own tickets |
| [Interrupted switch](../../tests/release.py) | Resume the same migration with a [persistent SH page](../../tests/maintenance.py) while the gateway serves | Unexpected mounted revisions or a replaced database halt recovery before mutation |

The browser and server fixtures exercise different parts of the journey. They do not prove a physical phone, third-party wrapper or a real service interruption.

## Responsiveness and reliability

| Scenario | Expected result | Counterexample |
| --- | --- | --- |
| [Public association](../../tests/web.php) | Exact path and GET or HEAD only, query-independent bytes | Neighbouring routes and other methods cannot use this exception |
| [Delayed navigation](../../tests/access/responsiveness.cjs) | Change view locally under 100 ms and reserve a row on first read | A failure keeps known content and cannot reopen a dismissed preview |
| [Devices](../../tests/access/device-profile.cjs) | Group known names by authorized workspace and retain unchanged rows | Reject foreign snapshots and remove withdrawn devices |
| [Conversations](../../tests/access/preload-navigation.cjs) | Prime recent content before entry and reconcile the latest sequence | No read receipt for background preparation |
| [Actions](../../tests/access/actions.cjs) | Keep focus while rechecking and handle expiry in one tap | A refusal clears the shortcut and cannot create work |
| [Work history](../../tests/access/lots.cjs) | Anchor a two-line item per lot and resolve the current blocking request | Separate same-name lots and refuse an outdated decision |
| [Binding probe](../../tests/binding.php) | Keep the same holder through a temporary probe failure | Fail closed on a replacement and never repeat an uncertain write |
| [Terminal cost](../../tests/capture-cost.py) | Compare pixels, elapsed time and processor use across sizes | Bound slow work and refuse invalid periods |
| [Gateway](../../tests/maintenance.py) | Validate readable files, show SH and recover | Invalid replacement cannot stop a healthy instance |
| [Release costs](../../tests/matrix.py) | Reuse unchanged evidence on the same revision | Reject changed inputs and missing proof |
| [Launcher](../../tests/handover.py) | Only the operator launches the selected client | Administrative arguments must fail before invoking the host |

Record the selected revision, runtime and test evidence privately. A browser frame callback is a scheduling observation. Measure physical display latency, handset lifecycle and actual notification behavior separately.

## Mobile access and shared guides

| Scenario | Expected result | Counterexample |
| --- | --- | --- |
| [Notification entry](../../tests/access/remote.cjs) | Open the exact conversation before showing a list | No substitution or cross-account preview |
| [Reconnection](../../tests/access/recovery.cjs) | Reconcile queued uploads with earlier receipts | Never duplicate an uncertain send |
| [Composer](../../tests/access/session-sheet.cjs) | Reach Aa from expanded keyboard navigation, camera and gallery in either layout | No clipping or compact Aa |
| [Shortcut](../../tests/access/actions.cjs) | Use the cached icon or label and recheck the grant | Refuse withdrawal without an extra submission |
| [Night choice](../../tests/access/review-plan.cjs) | GO is immediate and GO Nuit requests a later start | A preview cannot approve. A choice is not a reservation |
| [Agent management](../../tests/access/peers.cjs) | Open grants separately and confirm withdrawal by name | Stale responses cannot populate another session |
| [History](../../tests/access/agents.php) | Follow an older page by anchor with author and request evidence | An owner read never creates a receipt |
| [Handover](../../tests/handover.py) | Resume the verified holder | Refuse a rival or wrong client |
| [Interrupted read](../../tests/terminal-incoming.py) | Recover every distinct page of A after B arrives | A skipped page cannot complete either read |
| [Viewer](../../tests/access/shared-text.cjs) | Open authorized text and return to the message | No traversal or active markup |
| [Guides](../../tests/access/guides.php) | Choose a version per device | Refusal or withdrawal cannot create a grant |
| [Maintenance](../../tests/maintenance.py) | Resume a navigation after a verified recovery | Never replay an API write or replace an application failure |
| [Dictation](../dictation.md) | Compare two simulations and assess late speech | Do not trim a deliberate bilingual ending by pattern |
| [Resource study](lessons.md#mobile-and-agent-access--31-december-2026) | Compare process counters against host pressure | Avoid attributing shared I/O to one client |

The final checks cover a clean integrated candidate and service recovery. Keep the opening review independent of delivery. A browser fixture does not establish a hardware result.

## Verifiable permissions

| Requirement | Success | Counterexample |
| --- | --- | --- |
| [Evidence](../../tests/permission-trace.php) | Follow the displayed choice through the guarded key and observed menu | Missing signal, private text and files outside the ledger never qualify |
| [Menu](../../tests/permission.php) | A new tool call can reopen an identical menu | A changed fingerprint cannot inherit a choice |
| [Phone](../../tests/access/terminal-permission.cjs) | Keep the prior result and return from terminal inspection | No second POST after a double tap or a stale visit |
| [MCP policy](../../tests/mcp-launch.py) | A stored selection covers the expected tools on two launches | A different server still prompts and a denial remains effective |
| [Preview](../../tests/access/night-preview.php) | Read a fresh independent preview twice after a lost claim | A lost claim or preview grants no execution |
| [Diagnostic](../../tests/terminal-incoming.py) | Native clients can retrieve a masked decision through the local bridge | Reject a foreign caller or revoked pairing |
| [Alerts](../../tests/access/alerts.php) | An identical successor gets an independent notice | A prior wake cannot consume it |
| [Load](../../tests/permission-load.php) | Capture continues during slow reads | No key from cached evidence |

Use the [isolated browser and native checks](../../scripts/dev/README.md) for a queued chat and refusal under capture. Keep field observations on the actual handset separate from controlled measurements.

## Contact reception

| Requirement | Success | Counterexample |
| --- | --- | --- |
| [Recovery without private memory](../../tests/specs.py) | Find the source via [the map](../spec/README.md), split a request and deliver one clause | Reject a vanished successor and an unsupported promotion |
| [Settings](../../tests/access/reception-ui.cjs) | Change a server default, reload and inherit again. Show the effective source for each key | A delayed response cannot restart polling in a closed panel |
| [Access](../../tests/access/reception.php) | Overlay server, device and contact values in one poll | Wrong instance, revoked binding, stale save or invalid key |
| [Adaptation](../../tests/reception.py) | Compare native and remote policies across the inclusive byte boundary. Inspect a private UTF-8 transfer | Refuse an unavailable representation or unsafe directory. Keep a replacement file intact |
| [Terminal](../../tests/terminal-reception.php) | Preserve order and per-part choices. Recover original pages with both clients | No direct code leak from a forced file or complete receipt from a partial response |
| [Direct channel](../../tests/workstation-exchange.py) | Choose on original text before quoting. Reopen through the original delivery | Stage failure before writing cannot prove delivery. Never automatically repeat an uncertain effect |

Use the [recovery group](../../scripts/dev/README.md), release matrix and [operator guide](../agent.md) with an authenticated disposable contact. A simulated provider cannot attest to a running external workstation.

## Recovering an original delivery

On 30 December 2026 the operator required complete delivery after a second input displaced an unread reference. This rule applies to every new or modified delivery path, across clients. It supersedes the assumption that a current terminal turn is the only permitted reading window. An adapter with narrower access must declare the limitation. A lost or ambiguous write never authorizes a second submission.

The implementer runs [the recovery group](../../scripts/dev/README.md#repeatable-checks) on the integrated candidate. The reviewer checks both directions of each applicable case and records missing coverage. The group exercises the scenarios below. Review also checks the scope of each adapter manually.

| Content | What must survive | What must stop |
| --- | --- | --- |
| [Ordered texts and quotes](../../tests/access/batch.php) | Another message arrives before page one. Reconstruct the original ordered group with its quotes, even after the dispatch window. | A different binding, withdrawn member or membership guessed from timestamps. |
| [Terminal pages](../../tests/terminal-incoming.py) | Resume an interrupted read after another turn or a restart. Compare the full result in the receiving client. | Skipping a page, lost pairing or treating a reference as complete. |
| [Images](../../tests/access/images.php) | Retrieve the image for its original authorized message after the normal dispatch ticket ends. | A ticket for a different purpose, message, image or attempt. |
| [Answers and files](../../tests/form-files-r27.py) | After another answer or a reconnect, retain types and verify all bytes across an interrupted transfer. | A changed owner, mismatched answer, incomplete digest or second execution of a decision. |
| [Private messages](../../tests/access/agents.php) | After a burst and sleep, fetch an older message by ID or page under the same grant. | A foreign dialogue, revoked grant or automatic repeat of a send. |
| [Sender evidence](../../tests/access/session-sheet.cjs) | Preserve first receipt times and the recovery reference even after the session moves on. | An archive promising active access, or a full text receipt presented as a start. |

Use the same sequence for each content type during integration. Queue two inputs, postpone reading the first, reconnect to the same binding, recover the original, change identity and require refusal. Treat unsupported combinations as evidence gaps. A size check alone cannot establish that the text entered the model context.

## Mobile permissions · v1.2.0-r38

| Case | Expected | Counterexample |
| --- | --- | --- |
| [Supervisor startup](../../tests/mcp-policy.py) | Verified paired mobile reads are in the launch list | A prompt or denial in client settings wins |
| [Prompt recognition](../../tests/permission.php) | The same live menu triggers an alert and supplies the displayed choices | A replacement or truncated rule cannot receive the earlier decision |
| [Phone](../../tests/access/terminal-permission.cjs) | Alert, history and session details display the same request, including a late arrival | Neither selection alone nor a repeated tap sends another answer |
| [Ownership](../../tests/access/permission.php) | Exactly one ticket for the current host and owner | Expiry, another user and a replaced link fail closed |
| [Scope](../../tests/permission-scope.py) | A native one-time or remembered choice reaches the fixture as offered | A refusal invokes nothing and another tool still prompts |
| [Recovery](../../tests/bridge.cjs) | The phone can decline the native request and the waiting message resumes | The fixture file remains absent and the adjacent pane stays empty |
| [Transcript](../../tests/turn.php) | Large Codex compactions do not break delivery | An unrecognized event cannot stand in for a user turn |

Use the [mobile mockup](../design/permission-r38.html#permission) for comparison. Record physical Android acceptance separately from the isolated browser and client runs.

## Night controls · v1.2.0-r37

| Journey | Accept | Counterexample |
| --- | --- | --- |
| [Trees](../protocol/trees.md) | Open four levels, search a leaf with its ancestors and enlarge | Invalid or oversized data cannot block chat |
| [Navigation](../design/navigation-r37.md) | Close a refreshed sheet by title, handle, button and Back | Swipe to reply does not change conversations |
| [Editor](../protocol/editor.md) | Format selected text, preview Markdown, undo and redo a spoken insertion | A late result cannot replace subsequent typing or expose a removed participant |
| [Voice comparison](../dictation.md) | Preserve spoken endings and leave silence alone | Open gap. Echo hid a deliberate ending in both raw and prepared input |
| [Remote](../remote.md) | Verify a matching terminal and recover disconnected delivery on disposable hosts | Refuse a different thread or simultaneous readers |
| [Search](../protocol/launches.md) | Match beyond the first page and distinguish empty from refused | Hidden listings require both host and context permission, including after navigation |
| [Agent start](../protocol/launches.md) | One target or the available group member retains the same receipt | No second start after a lost response, expired claim or unknown result |
| [Upgrade](../../tests/upgrade-launch.php) | Retry from a populated 067 schema without widening access | A conflict in 069 also rolls back 068 |
| Field | On both supported Android targets check the installed version, keyboard, gestures, foreground and background notification behavior | A signed build or an emulated viewport alone cannot satisfy the field check |

The [notification study](../protocol/alerts.md) and [progress workshop](../design/etapes-r35-bleu.html) contain no change to the running notification categories or progress layout.

## Daytime controls · v1.2.0-r36

| Journey | Accept | Counterexample |
| --- | --- | --- |
| Links | Multiple links obey the current user's preference and preserve punctuation | No extra controls, unsolicited tabs or forwarding of protected links |
| Session menu | Compact paired terminal controls remain reachable at small widths | A point without a terminal gets no terminal controls |
| Back | Restore position and focus after list or drawer refresh | Never reopen a removed target or a different conversation |
| Preview | Show a disabled GO and reason in chat, details and tracking | Reject stale replies and do not emit an actionable alert |
| Tracking | Return to the latest eligible result without another submission | Hide a revoked or unrelated projection and preserve form edits |
| Scheduling | Explain unavailable local wake-up without submitting anything | Refuse disabled scheduling metadata on a live approval |
| Handover | Verify declarations and report at boundaries and every 20 minutes during waits | A notice, timer or status alone grants no authority |

On the operator's handset and a recent Android handset, test browser dispatch with both preferences, then system Back after a drawer redraw. Record the devices separately. Automated browser tests and APK signing do not settle either field check.

## Daytime reading and alerts · v1.2.0-r35

| Journey | Accept | Counterexample |
| --- | --- | --- |
| [First frame](../../tests/access/recent.cjs) | Delay the full history and open a cached message. Show formatted content or a loader. | A cut Markdown span cannot flash as source. Keep literal code intact. |
| [Scroll](../../tests/access/recent.cjs) | Enter at the end and stay there through delayed layout. | Reading an earlier passage prevents forced scrolling. |
| [Preference](../../tests/access/foreground.cjs) | Change the foreground channel and check another window and a [reload](../../tests/access/inbox.cjs). | Another user cannot inherit the choice. |
| [Delivery](../../tests/access/worker.cjs) | Show only the chosen channel while visible. Hide the client and verify the background path. | A second window cannot duplicate an alert. Check actual sound on hardware separately. |
| [Quiet updates](../../tests/access/push.php) | Save progress without sending a routine alert. | Later reports cannot obscure an unresolved request. |
| [Toast](../../tests/access/inbox.cjs) | Distinguish an ordinary message, download and pending reply. Open the exact item after a dialog closes. | A mixed request produces one alert. Withdraw the target before tapping and verify no stale entry opens. |
| [Release and studies](authoring.md#situations) | Run S44–S53 independently against the published instructions. | No implicit stable release, skipped topic or unapproved fix. |

## Progress and decisions · v1.2.0-r34

| Journey | Accept | Counterexample |
| --- | --- | --- |
| [Timeline](../../tests/access/ongoing.cjs) | Reopen a closed operation. Find each report once between the same two messages, even when older pages overlap. | No floating copy. A paused operation stays paused if the agent becomes idle. |
| [Decision](../../tests/access/ongoing.cjs) | Open the same request from the latest report, details, interactions and a revalidated permission destination. Refuse by its stable value. | Do not pick a default or a different report, silently skip another page, or submit twice. Without a structured choice, offer only available terminal controls. |
| [Answers](../../tests/forms-r27.php) and [consumer](../../tests/workstation-exchange.py) | Use the question receipt to route a translated selection and comment. Read the same fields on a forced send. | A second delivery or wrong parent has no effect. Text alone never constitutes an application answer. |
| [Alerts](../../tests/access/worker.cjs) and [destination](../../tests/access/remote.cjs) | Resume the exact conversation, even with duplicate labels. Retain one alert and restore a pending question when a permission ends. | A stale view, resolved action or silent note cannot displace a live request. |
| [Reading](../../tests/access/messages.cjs) | Recognize a supported client display object, read the source, then copy one language-labelled code block. | Literal JSON and code examples must stay intact. A denied copy offers manual selection. |
| [Launch](../../tests/android-launch.py) | Check package selection, callbacks and fallback separately. Verify a signed update against the prior certificate and site. | Duplicate activities do not imply two browsers. URL association alone cannot establish that the address bar is hidden. |

The browser exercises camera-free, synthetic messages. Check real Android notification entry, keyboard media input and browser return on the operator's phone and another recent handset. Do not equate application routing with delivery by the push provider.

## Reliable sessions · v1.2.0-r33

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Renderer](../../tests/renderer.py) | Resume frames after a transient fault without interrupting message delivery. | Do not reuse stale frames or revive a withdrawn grant. |
| [Progress](../../tests/access/ongoing.cjs) | One incident and a recovery, with the original operation and its current status. | A stale report cannot claim current activity. |
| [Handover](../../tests/links.py) | Match the current launcher to the same conversation and client. | Reject a changed source or unknown thread. |
| [Connection](../../tests/access/quota-gauge.cjs) | Update the open sheet after a capability change and recognize verified exhaustion. | Do not borrow quota from a similarly named channel or keep removed features. |
| [Android](../../tests/access/android-transfer.cjs) | Keep focus, draft and selection through image intake and dictate at the caret. | Reject malformed image input without altering the draft. |
| [Browser](../../tests/access/links.cjs) and [copy](../../tests/access/messages.cjs) | Open ordinary links by explicit gesture or personal preference. Copy just one selected block. | No automatic navigation, leaked settings or handoff for a sign-in URL. |
| [Inspection](../../tests/access/inspection-selection.php) | Both transports retain the selected target after a lost receipt. | A second host cannot run the job even when it comes online first. |
| [Evidence](../../tests/matrix.py) | Resume eligible checks for the same revision, inputs and environment. | A later failed or interrupted run invalidates the earlier pass. |

Verify a signed update against the prior certificate and version code. Check the serving revision and conversation continuity separately. Reserve native keyboard, browser switch, real client handover and installed workstation observations for the [field checks](releases.md).

## Continuity and dictation · v1.2.0-r32

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Waking a session](../../tests/access/worker.cjs) | Interrupt the subscription lookup before or after a wake. Recover the exact session alert with one server receipt. | Reject replacement subscriptions, persistent failure and permission denial. |
| [Returning online](../../tests/access/android-transfer.cjs) | Queue pictures offline, close the page, reopen and confirm ordered receipts. | A text cannot pass a picture pending durable storage. |
| [Transfer after page close](../../tests/access/background.cjs) | Resume from a server offset and recover a lost receipt. | A change of account prevents access to the prior queue. |

Use `bash scripts/dev/checks.sh inbox` for worker, page and subscription recovery. Run the Android handoff in the browser suite. Chromium with a closed page does not prove execution through Android power management. Confirm actual device sleep, a network change and the notification destination separately.

## Folder actions · v1.2.0-r31

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Capacity](../../tests/quota.py), [close](../../tests/evidence.py), [routing](../../tests/agent.py) | Resume once on fresh capacity, close after analysis, day-long APK action | Changed holder, stale sample, second release, long ordinary message |
| [Boréal](../../tests/access/theme.cjs) | Persist three choices, follow system, measure phone and desktop contrast | Storage unavailable or shared browser |
| [Cards](../../tests/access/guided.cjs), [quota](../../tests/access/quota.cjs), [work](../../tests/access/ongoing.cjs) | Distinguish opening, one threshold reminder, waiting cause and progress action | Unknown style, another tab, stale action after completion |
| [Real HTTP](../../tests/access/launch-live.cjs) | One inspection after two taps and visible request to stop | No instant stop claim |
| [Dispatch](../../tests/access/launches.php) | Separate receipt per target, two roots, single answer, restart, exact filter and pages | Stale definition, withdrawn scope, non-failure retry, alternate host |
| [Agents](../../tests/access/folder-lifecycle.php) | Join by current identity, background start, stop and restart | Stale host, replaced instance, repeated lifecycle request |
| [Voice](../../tests/speech-model.py) | Short and long references, pause, weak signal and English | No added word in silence or blanket language removal |
| [Pictures](../../tests/access/android-transfer.cjs), [alerts](../../tests/access/worker.cjs) | Queue while offline, reopen in order, open correct thread from each alert | No storage, duplicate retry or missing target |
| [History](../../tests/access/folder-runs.cjs) | Copy excerpt, page output, combine filters | Late response, lost receipt, unavailable selection |

## Android continuity · v1.2.0-r30

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Background transfer](../../tests/access/background.cjs) | Close the document during a picture upload, reconcile a lost receipt and submit the next text once | An expired entry or changed account cannot send |
| [Android composer](../../tests/access/android-transfer.cjs) | Store before handoff and show the background state | A durable text cannot overtake a failed local save |
| [Paired clients](../../tests/terminal-incoming.py) | Resume a delivered caption or ordered group after a later turn or relay restart and retain the original response target | Refuse skipped pages, foreign readers and revoked access |
| [Progress evidence](../../tests/access/force.cjs) and [presence](../../tests/access/activity.php) | Keep status with one check for receipt and two for work started. Accept a late update after a linked reply | A write alone earns neither check. An unrelated actor cannot assert activity |
| [Work](../../tests/access/operations.php) and [quick requests](../../tests/access/ongoing.cjs) | Follow GO, device reports and custom stages outside the recent window | Closing cannot restore an older plan. Stale actions do not send |
| [Wake](../../tests/access/resume.cjs) and [alerts](../../tests/access/worker.cjs) | Show a delayed read and label the alert with the authorized name | Prefetch cannot mark a message opened. Notes stay silent |
| [Speech](../../tests/access/dictation-start.cjs) | Keep the first samples during preparation. Clear speech while listening | Late audio cannot restore cleared words or discard manual edits |
| [Copy](../../tests/access/messages.cjs) | Select one command block including indentation | A following URL stays out of the clipboard |
| [Picker](../../tests/access/reactions.cjs) | Select from nine groups and dictate up to 120 characters | A manual edit wins over a late result |
| [Session sheet](../../tests/access/session-sheet.cjs) and [catalogue](../../tests/access/boreal.cjs) | Prioritize terminal controls, group settings and keep SH geometry in both previews | A distinct usage does not duplicate a drawing |
| [Supervisor](../../tests/evidence.py) | Deliver after regular lots and finish with a separate analysis | Early delivery, missing final review and accidental extended exercises fail |

## Sessions and interactions · v1.2.0-r29

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Plan timing](../../tests/evidence.py) | Resume the current lot after the minimum, deliver and open. A sourced waiver skips opening. | Refuse overlap, late starts and treating deferred work as delivered. |
| [Terminal](../../tests/terminal.py) and [editor](../../tests/tmux.php) | Capture while reading history, resume without a key after abandonment and deliver during active work. | Keep an attached reader in place. A stop during probing prevents resume. Recheck a draft after returning to live output. |
| [Presence](../../tests/directory.php) and [actions](../../tests/access/actions.cjs) | First connection, offline and return differ. Distinguish sessions, shared access and personal devices. | No empty menu, false first connection or deleted device on loss of contact. |
| [Withdraw a request](../../tests/access/guided.cjs) | Keep expired and answered controls visible but disabled. Revalidate a request on wake. | An obsolete answer cannot release another answer's slot or issue the action twice. |
| [Reactions](../../tests/access/reactions.cjs) and [access](../../tests/access/reactions.php) | Each participant can add, edit and remove their own selection and one short comment. Refresh the precise older row after conflict. | No read from another thread or after expiry. Reject a stale revision. Withdrawal purges the editor. |
| [Icon catalogue](../../tests/icons.py) and [theme study](../../tests/access/boreal.cjs) | Compare a light and dark preview, system changes, contrast and icon usage. | No live preference change or change to account styling. |
| [Unread navigation](../../tests/access/preload-navigation.cjs) | Load five entries in up to four unread threads with two concurrent requests. Preserve badges until visible. | No new speculative read during rate limiting. A delayed response cannot restore an excerpt after refusal. |
| [Task handoff](../../tests/access/task-handoff.cjs) | Reach an authorized task from the form, drawer or receipt on two screens. | A lost response cannot cause another start. A revoked reader loses the result. |
| [Distributed launch walkthrough](../protocol/launch-cases.md) | Trace a named destination and one executor in a group or the network. The original owner can still invoke an existing session action. | Existing execution schema refuses launch fields. A lost claim receipt cannot justify selecting another host in the proposed model. Actual distributed execution remains future work. |
| [Dictate](../../tests/access/dictate.cjs) through 180 seconds | A short breath after six seconds can end a passage. Keep the final syllable and reuse a pending or completed recognition on identical prepared audio. | A 100 ms dip does not cut the phrase. Retry a failed preview on Stop. A correction survives. A late answer cannot change the next draft. |
| [Measure recognition in Chromium](../dictation.md) | Compare 30 s and 90 s at real speed. Record the time from the tap to idle, the full workload and word differences. | An unchanged draft does not prove a redundant pass. An isolated French reference does not establish accuracy on a phone. |

## Alerts and agents · v1.2.0-r28

Check each result on the delivery revision. Record the approved identifier, observation, counterexample and source privately. Preserve any open field check with a responsible person and a recovery step.

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Scope and timing](../../tests/evidence.py) | Freeze the approved outcomes and measure overlapping lots independently. Reopen after a revision change. | Thirteen green suites cannot close a missing PDF case. Reject an edited baseline, stale proof or newer failed run. |
| [Notifications](../../tests/access/push.php) | Resume an authorized subscription and prioritize an intervention or open question over a message. Reuse one wake ID after a lost response. | Silent notes, expired decisions, withdrawn access and another account do not receive the old alert. |
| [Offline rotation](../../tests/access/push-recovery.cjs) | Reconcile the matching browser endpoint on return without asking again. | Denied permission, mismatched endpoints and expired fingerprints cannot rotate it. |
| [Device](../protocol/device-profile.md) | Compare web and APK releases, source, capability and observation time across authorized views. | No inferred APK for a normal browser. Withdrawing the device forgets its report and subscriptions. |
| [Client permission](../../tests/standalone-channel.py) | Exercise a supported request with opt-in. Confirm a local-only notice for unsupported prompts. | No approval from free text or peer messages. Refuse the wrong request and expired controls. |
| [Media](../../tests/access/thread-drawer.cjs) | Mix recent pictures and terminal captures in descending time order. | Do not mix in another conversation or show removed media. |
| [Form](../../tests/access/forms-r27.cjs) | Select one or more cards with their labels. Open a [PDF](../../tests/access/form-resources.cjs) locally before sending. | Reject invalid choices, excess files and incompatible recipients. Remove the preview URL with the file. |
| [Channel](../../tests/workstation-exchange.py) | Correlate photo, verified author and one reply. Preserve a [long final answer](../../tests/feed.php). | Refuse an unrelated image and duplicate delivery. Lost acknowledgements cannot replay an action. |
| [Agent dialogue](../../tests/access/peers.cjs) | Expand one pair, read and respond explicitly. | Refuse third parties, a withdrawn grant and operator authority from a peer. |
| [Launcher](../../tests/folder-agents.py) | Find a stopped profile and converge concurrent requests on one session. Verify actual launcher reuse separately with a disposable process. | Refuse unknown profiles, stale availability and another project. A running unlinked terminal only permits a check. |
| [Copy mode](../../tests/tmux.php) | Keep the original contact and instance visible while the person reads history. | Never type into copy mode or silently substitute a different terminal. |
| Distribution | Match main, running revision and download, verify signer continuity and higher version code. Time a physical launch and verify the upgraded workstation separately. | Refuse an older package, mismatched revision or local simulation as field evidence. |

## Actions and instant access · v1.2.0-r27

| Exercise | Accept | Counterexample |
| --- | --- | --- |
| [Open a workstation](../../tests/access/workstation.php) | The phone receives one introduction before sending, then sees the declared action. | Reopening or renewing does not duplicate the introduction. Check a real remote plugin separately. |
| [Repeat a launch](../../tests/access/launch-structure.cjs) | Reuse the versioned structure and JavaScript for the current language. | Never cache the previous account inside the shell. A browser trace cannot measure the Android system splash. |
| [Warm a conversation](../../tests/access/warm-recent.cjs) | Opening uses the recent messages already received. | Preparation cannot consume unread state or restore revoked data. |
| [Filter sessions](../../tests/access/locations.cjs) | Find an existing session by server and folder, including pagination. | A delayed response cannot overwrite the current selection. |
| [Submit a typed form](../../tests/forms-r27.php) | Validate stable values, bounds and conditional requirements across transports. | Reject cycles, hidden values, forged choices and duplicate file IDs. |
| [Complete the visible steps](../../tests/access/forms-r27.cjs) | Use the keyboard or touch, filter choices and inspect the submission. | Skip inapplicable steps. Never send a hidden field. |
| [Upload evidence](../../tests/access/form-resources.cjs) | Show attachments, remove a selection and resume an incomplete upload. | [Storage checks](../../tests/access/form-resources.php) refuse a different recipient, invalid content and expired references. |
| [Edit on another device](../../tests/access/continuations.cjs) | Share explicitly, save and review on the source. | A stale editor cannot overwrite another revision. Check expiry and withdrawal with separate device identities. |
| [Track an action](../../tests/access/actions.cjs) | Declare, find, request, answer, follow progress and reopen the result. | [Server checks](../../tests/access/actions.php) reject stale revisions and duplicate claims. Preserve uncertainty after interruption. |
| [Guide the agent](../agent.md) | Two clients choose a question for one-off data, a plan for approval and an action for a recurring request. | No second prose copy, execution on a peer notice or repeat after a lost claim. |

## Mobile controls and workstation requests · v1.2.0-r26

| Requirement and exercise | Success criterion | Counterexample |
| --- | --- | --- |
| [Submit a workstation request](../../tests/workstation.py) | The existing MCP sends only public fingerprints through the configured gateway. A retry preserves the receipt. | [A staged request](../../tests/access/workstation-request.php) cannot enroll a device. Reject mixed headers, wrong confirmation, expiry and excess requests. |
| [Activate the actual workstation](../workstation.md) | The verified administrator confirms the receipt and digest. An inbound question and a linked answer reach the right conversation after a restart. | A startup probe without a channel notification or an unverified origin is insufficient. Leave real activation open until observed. |
| [Explain timing](../../tests/access/preferences.cjs) | Each change announces the selected mode in the same composer, even while saving. | Never substitute guidance for an unavailable native queue. |
| [Move a bottom sheet](../../tests/access/sheet-drag.cjs) | Measure displacement before release on details, message actions, attachments and item menus, then reverse, cancel or complete. | A horizontal move, second finger or interruption must not commit dismissal. Preserve centered forms, desktop and [horizontal navigation](../../tests/access/thread-drawer.cjs). |
| [Watch the terminal](../../tests/access/terminal-live.cjs) | One entry and playback button, default ten seconds. Hold the button to set cadence. Explicitly save the selected frame once. | No live history on close, no late refresh after navigation and no save after loss of access. Verify [actual capture](../../tests/capture.cjs). |
| [Receive an early wake](../../tests/terminal.py) | A new signal interrupts the idle sleep before a fresh authorized poll. Report time to first dispatch separately from client receipt. | [Malformed, repeated or lost hints](../../tests/machine.php) cannot trigger writes. [Busy delivery](../../tests/bridge.cjs) preserves order after restart. |
| [Send visible dictation](../../tests/access/dictate.cjs) | Send immediately during recording or final recognition, with a second draft ready. | [Local cancellation](../../tests/access/phone.cjs) does not disable the next local request or send audio to the fallback. |
| [Open the next decision](planning.md#opening-review) | Compare old and new scenarios, record missing evidence and prepare a coherent proposal. | Cases S34 and S35 in the [blind exercise](authoring.md) distinguish review from deferral. No new implementation without approval. |

## Send timing and dictation · v1.2.0-r25

| Scenario | Accept when | Counterexample and evidence |
| --- | --- | --- |
| [Launch each client](../../tests/mcp-launch.py) | A new supervisor checks the local inventory. The client exercise reaches a plan and question. | [Explicit restrictions](../../tests/mcp-policy.py) survive. A different server still prompts. |
| [Cycle the composer](../../tests/access/preferences.cjs) | One target selects supported modes. The next-message override expires after one send. | A vanished separate queue leaves the text editable. A legacy contact does not gain a mode. |
| [Deliver during work](../../tests/bridge.cjs) | Native guidance joins the current Codex turn. Three inputs with photos and a reference queue before local completion and retain their order across replacement. | [Stale or mismatched offers](../../tests/access/activity.php) cannot authorize native input. Explicit force changes the pending offer. [Ordinary sends](../../tests/terminal.py) wait on the hub relay. |
| [Watch under load](../../tests/access/live-load.php) | Two simulated links, a browser and live frames leave room for six ordered sends. Retrying a lost receipt returns the same delivery. | [Live refusals](../../tests/access/capture.php) preserve budget. Restoring admission alone cannot refresh an expired idle report. |
| [Dictate through 180 seconds](../../tests/access/dictate.cjs) | Simulated previews stay bounded. Send captures the text on screen, even during recording or finalization. | Slow or failed recognition cannot replace a new draft. [Processor checks](../../tests/test_speech.py) cover varying block lengths. |
| [Transcribe offline](../../tests/speech-model.py) | The optional benchmark measures the installed model on synthetic English audio without using an account. | [Service checks](../../tests/test_speech.py) reject unrecognized peers before consuming sound. Verify the isolated deployment separately. An authorized browser can submit recorded samples. |

## Session controls · v1.2.0-r24

| Scenario | Accept when | Counterexample and evidence |
| --- | --- | --- |
| [Dictate](../../tests/access/dictate.cjs) and send during listening or finalization | The double arrow queues the visible text immediately. The next draft stays independent. | Delayed recognition cannot reinsert words. Exercise 30, 60, 90 and 120 seconds with simulated recognition. |
| [Choose guidance](../../tests/access/attachments.cjs) once | One switch takes one row. | The next message override cannot change account or chat defaults. |
| [Open and close session details](../../tests/access/session-sheet.cjs) | Both directions animate, including rapid reversal. | Check reduced motion and a simulated system close. |
| [Filter pending actions](../../tests/access/thread-drawer.cjs) | Keep pending choices on loaded pages and preserve pagination. | Decided, superseded or expired cards disappear from the filter. Media remain separate. |
| [Read remaining quota](../../tests/access/quota-gauge.cjs) | Only confirmed zero has a red cross. | Fractional and unavailable values remain distinct. |
| [Watch the terminal](../../tests/access/terminal-live.cjs) | Open at ten seconds, pause, adjust, resume and zoom. | A hidden, closed or revoked view cannot keep refreshing. Never put live frames in history. |
| [Read an editor](../../tests/access/draft.php) and [recover text](../../tests/access/terminal-draft.cjs) | Append even a single character without replacing the mobile draft. Clearing requires a separate action. | Reject lost rights, expiry and replay. [Real editors](../../tests/terminal.py) reject a changed character at the same width. |
| [Submit a plan](../../tests/test_mcp_client.py) | A single card carries the explanation and action. | A lost receipt or batch must not cause another copy. Preserve unrelated answers. Test [standalone routing](../../tests/standalone-channel.py) separately. |

## Shared quota and mobile receipt recovery · v1.2.0-r23

| Case | Expected outcome | Evidence and counterexample |
| --- | --- | --- |
| New trusted supervisor launch | A mobile plan and a question pass through each client without a keyboard approval. | [Isolated clients](../../tests/mcp-launch.py) exercise each real UI with a simulated endpoint. Keep a second server under normal approval. [Contract tests](../../tests/test_mcp_client.py) reject a changed list or redirected bridge. |
| Show the shared reading | Use the least remaining percentage across periods of a single matching account. Tap the identity for exact values, reading and renewal times. | [Mobile browser](../../tests/access/quota-gauge.cjs) covers zero, a positive fraction, one, thresholds, 99 and 100. Keep the header height and client suffix. Changing host, ambiguity, expiration or revoked access cannot retain a current figure. Hide the gauge for human contacts. |
| Lose an acknowledgment after commit | Recover the latest plan shortcut outside the five recent rows, its open drawer and the correct counts. Never render envelope text. | [Review](../../tests/access/review-plan.cjs), [archive](../../tests/access/archives.cjs) and [list](../../tests/access/inbox.cjs) cover loss before and after acceptance, including an already lit global indicator. |
| Receive while sending | Resume an authorized history read when the write completes. Each message appears once. | [Simultaneous send](../../tests/access/receipt-send.cjs) holds the outgoing response during a lost receipt. [Burst](../../tests/access/burst.cjs) checks the initial window. |
| Mobile and workstation | Keep the composer, draft, keyboard, photos and both agent threads usable. Check the signed upgrade and same contact after deployment. | [Geometry](../../tests/access/geometry.cjs), [resume](../../tests/access/recent-window.cjs) and [workstation](../../tests/workstation-exchange.py). A simulated enrollment does not satisfy the workstation trial. A service receipt does not establish phone display. |

## Android conversation and first delivery · v1.2.0-r22

| Scenario | Acceptance | Evidence and refusal |
| --- | --- | --- |
| A phone wakes with the visible area offset from the layout | Keep the heading, reply menu and send control inside the visible area at 390 / 360 zoom. Return to normal scale without losing the quote or draft. | [Geometry](../../tests/access/geometry.cjs) checks hit targets, six widths, text at 150%, rotation and blur. At 2× magnification permit native panning when controls would not fit. |
| The keyboard opens in the same frame as the reader reaches the end, at normal scale | Stay within two pixels of the last row. Preserve an earlier reading position when the keyboard opens there. | [Geometry](../../tests/access/geometry.cjs) checks both directions. [Notification return](../../tests/bridge.cjs) immediately shrinks the mobile viewport after returning to the latest message. |
| A picker or notification suspends the page | Restore the intended thread, image and draft. A hidden response must not select a chat or acknowledge a read. | [Recent window](../../tests/access/recent-window.cjs) freezes a lookup, resumes and verifies five entries, a single action and the archive count. |
| An eligible message arrives during an idle wait | Below two seconds to the first attempt for at least 19 of 20 arrivals per available client at varied idle phases. | [Terminal exercise](../../tests/terminal.py) checks ordered receipts, distinct IDs and duplicates. [Private observer](../../tests/discovery-latency.py) checks transaction rollback, unrelated updates, connection loss, restart and retirement. Run the independent tests as described in [the link guide](../link.md). |
| Load the observer for a running pair | The recovery guard restores the original contact and client with a new supervisor and no re-enrollment. | [Profile checks](../../tests/links.py) reject a busy relay, changed owner and missing recovery state. Verify both registered profiles separately after deployment. |
| Workstation and Android | Check automatic renewal in isolation, online proof separately. Verify certificate continuity, version and package before sharing. | The [workstation](../workstation.md) needs its owner's public enrollment request. Only an observed device run establishes the actual Android result. |

## Return after sleep · v1.2.0-r21

| Case | Expected observation | Counterexample and evidence |
| --- | --- | --- |
| Wake a held delivery | With six seconds between empty polls, deliver a known blocked input in under five seconds after it becomes eligible. Measure text, three photos and intervention independently. | [Terminal timings](../../tests/terminal.py) and [withdrawal](../../tests/port-driver.php) require a fresh offer. A draft blocks input. No latency guarantee for a previously unseen message. |
| Resume the thread | Simulate two hours offline and 2,000 arrivals. Keep the cached row, fetch the newest and then four. Preserve the reader's anchor on older pages. | [Recent window](../../tests/access/recent-window.cjs) holds the old response while the new page arrives. An old response cannot unlock or replace the new page. |
| Read across concurrent deliveries | A send completes during a manual history request. Two late receipts arrive behind five outgoing messages in a personal archive. | Repeat the requested page once on the same visit. [Filed threads](../../tests/access/archives.cjs) clear the badge once per arrival without reopening the chat. |
| Resume receipts | A delayed inbox request cannot suppress the next receipt. Only eligible pending rows count. Previously received archived rows remain independently readable. | [Inbox](../../tests/access/inbox.cjs), [archives](../../tests/access/archives.cjs) and [late receipts](../../tests/access/late.php) cover a rejected page, a second device view and a withdrawn contact. |
| Recover interactions | A delivered link appears in the open drawer outside the latest five. A live detail reconciles an answer or replacement made while asleep. | [Drawer](../../tests/access/thread-drawer.cjs), [plan](../../tests/access/review-plan.cjs) and [named decisions](../../tests/access/named-action.php) require deliberate use, no renewed deadline and no second decision. |
| Reconnect the workstation | Recover the original receipt, question and linked response on renewal. Use at most one immediate transport retry of the same publication, before expiry. | [Offline](../../tests/workstation.py) and [isolated database](../../tests/access/workstation.php) exercises reject changed bindings and duplicate reports. Deployment on the workstation requires separate observation. |
| Deliver | Compare the serving revision, both existing relay identities and signed Android update with the previous build. | A browser simulation never counts as a physical phone run. No deployment decision for any other project. |


## Delivery and decisions · v1.2.0-r20

| Case | Expected observation | Counterexample and evidence |
| --- | --- | --- |
| RD1 · Intervene | During work, keep deferred inputs reversible. Request an intervention through a group of four with a picture. Preserve order and observe one receipt after driver replacement. | [Terminal](../../tests/terminal.py) checks drafts, replay and unrelated queued input. [Controller](../../tests/access/activity.php) forbids a second dispatch and cross-session reports. |
| RD2 · Resolve | The exact issuing session can close one request or record a decision made elsewhere. Keep the original and the separate open request. | [Resolution](../../tests/access/resolution.php) blocks a stale answer across a concurrent commit. [Authority](../../tests/authority.py) refuses ambiguous keyboard decisions. |
| RD3 · Read status | The phone distinguishes a request, a queued input and observed processing. Off-screen closure removes GO. | [Force](../../tests/access/force.cjs) separates withdrawal and steering. [Drawer](../../tests/access/review-plan.cjs) tests a distant stale card and lost receipt. |
| RD4 · Inspect | Long press, context menu and overflow expose known time and delivery facts before text arrives. Keep the panel open across recovery. | [Pending menu](../../tests/access/pending-menu.cjs) withholds unavailable actions and checks photos, quotation and form controls. |
| RD5 · Deliver | Compare the serving revision, both existing bindings and signed package with the previous version. | Separate release and recovery suites from the physical phone check. No real deployment decision for another project. |

## Named decisions and Android startup · v1.2.0-r19

| Requirement | Scenario and acceptance criterion | Refusal or limit |
| --- | --- | --- |
| Offer just one named action | Publish a fictional release via the [session tool](../../tests/test_mcp_client.py) or [workstation](../../tests/workstation-exchange.py). A single button appears with the proposed release and no selector or second submit. | Reject an extra command, a second option or a disguised GO. Ordinary questions and plans retain their controls. |
| Bind the answer | [Send through the session MCP](../../tests/access/named-action.php), deliver to the paired browser and dispatch its answer to the same instance. [Terminal exercise](../../tests/bridge.cjs) verifies the quoted release and one linked response on both clients. | Reject another device, forged text, a stale revision, a second response or a late press. A retry of the original request returns its receipt. |
| Keep fields and receipts | [Browser](../../tests/access/named-action.cjs) fills a required field, checks both answers and uses the same decision in the drawer and chat. | No decision on Enter in a field. Two clicks and a lost acknowledgement produce one write. A receipt lookup never repeats it. |
| Open the application | [Browser helper test](../../tests/android-launch.py) exercises both shortcut modes, pending launch and recovery. Verify signature, version, host association and private component in the built package. | Reproduce missing component. Refuse duplicate fallback. Cold start, Home, return and full screen require a phone observation. |
| Preserve conversation continuity | [Renewal](../../tests/bridge.cjs) verifies the latest five, a quoted image, the original contact and an independent draft. [Off-page plan](../../tests/access/review-plan.cjs) opens from the shortcut. | Keep an expired interaction closed and another session's messages private. No historical replay. Check the workstation only after enrollment. |
| Report appropriately | Compare the [blind cases](authoring.md) for both clients and check [budget messages](../../tests/test_budget.py). | No intermediate quota dump or closing line. Final reports still give the next action. |

## Conversation continuity · v1.2.0-r18

| Requirement | Observation required | Counterexample |
| --- | --- | --- |
| Background responses survive long histories | [Feed](../../tests/feed.php) recovers a completion beyond 32 MiB with a 9 MiB prefix record | A folded private notice or unknown record prevents uncertain disclosure |
| Review beyond the five recent messages | [Mobile browser](../../tests/access/review-plan.cjs) opens the plan at position 19 from the same shortcut | Expired questions at 11 and 33 stay closed. A late response cannot enter the next chat |
| One workstation integration | [Stdio](../../tests/standalone-channel.py) and [workstation](../../tests/workstation.py) verify the probe, one reader and three reply tools | An ordinary MCP process without inbound delivery cannot poll the phone |
| Delivery and resumption | [Exchange](../../tests/workstation-exchange.py) and [offers](../../tests/access/workstation.php) use dedicated access and restore the same contact after sleep | Refuse withdrawal, a second enrollment and unrelated IDs. Retry receipts without a second channel write |

The isolated Claude client declined the channel. The deployment owner still needs to confirm the client receives the probe and a linked answer on the target workstation.

## Mobile control · v1.2.0-r17

| Requirement | Observation required | Counterexample |
| --- | --- | --- |
| Interrupt a busy client | In [terminal](../../tests/terminal.py), exact image guidance joins the verified Codex root, with one recorded submission. Claude needs its own native command event or a subsequent input. | Reject a stale root, a draft and overtaking an earlier queued item. After loss of the immediate receipt, restore both withheld notices without publishing the private answer. |
| Show the delivery stage | [Session sheet](../../tests/access/session-sheet.cjs) distinguishes a forced request from the client's receipt and start. | A forced item behind an earlier native input cannot claim immediate processing. |
| Open on Android | [Launch exercise](../../tests/android/LaunchTest.java) checks a single retry before handoff, reason and callback state. On device, open cold, return via Home, reopen and inspect a conversation. | Never automatically repeat a share after uncertain handoff. Recovery is not a successful full-screen launch. |
| Recognize a plan | [Mobile cards](../../tests/access/guided.cjs) and [drawer](../../tests/access/thread-drawer.cjs) use a title and one GO. The first revision omits its number. Later proposals and linked decisions show the revision. | Preserve original content when the parent is inaccessible or inconsistent. A double press submits once. |
| Prepare access | [Client policy](../../tests/mcp-policy.py) matches the current tools for both clients. Check effective settings with the administrator. | Reject a wildcard or a different server. Do not claim activation from generated files. |

**No longer maintained since 25 December 2026.** The operator asked for relevant tests only. This list of cases stays as history. A new need is described in its register, and tested only when it protects a real use, a fault already seen, an access, a message or data.

Each ID refers to a requirement in [V1](v1.md), [approved V2](v2.md) or [refinements](refinements.md).
Use the scenario as the procedure and the criterion as the pass condition. The test path is relative to tests unless it begins with scripts.
A suite log proves execution of a group. It cannot certify a physical observation, the quality of an assertion or an unrelated manual step.
Review the assertions and the evidence against each criterion. A missing proof, a failed counterexample or a narrower test keeps that case open.
The extra android, relay and provider labels require separate evidence on the actual device or service. See the [runner](../../scripts/dev/README.md#acceptance-index).

## V1

| ID | Scenario | Acceptance criterion | Test | Evidence |
| --- | --- | --- | --- | --- |
| pair.challenge | Request a second association with a spent or expired code | Only the first eligible challenge succeeds | pairing.php | archive |
| pair.signin | Open a protected desktop page then authenticate | Sign-in returns to the application under the authenticated account | account/site.cjs | archive |
| pair.review | Submit the new phone for review on a signed-in computer | The owner sees the pending device and can refuse a different candidate | access/mobile.cjs | archive |
| pair.activate | Activate one approved device twice | Exactly one device and authorized access survive the second attempt | access/mobile.php | archive |
| mcp.transport | Initialize each supported MCP version and request tools | Each negotiated version returns a valid session and rejects unsupported versions | http/client.ts | archive |
| mcp.discovery | List tools with a restricted grant | The list omits unavailable operations and unauthorized calls fail | mcp.php | archive |
| mcp.consent | Authorize an assistant for one organization then request another | The first grant cannot access the second organization without separate approval | account/consent.php | archive provider |
| mcp.revoke | Revoke a live delegation before another call | The existing MCP session cannot use the withdrawn rights | account/consent.php | archive |
| api.json | Submit a valid operation and a malformed envelope | JSON results keep the correct request reference and invalid input fails | http/client.ts | archive |
| api.registry | Call an operation through HTTP and MCP under equivalent rights | Both interfaces resolve the same version and enforce identical restrictions | http/client.ts | archive |
| token.issue | Create a personal token then repeat the operation | A credential appears once and subsequent listings omit its value | access/tokens.php | archive |
| token.authenticate | Use a valid token then change the token | Only the exact enabled token authenticates | access/tokens.php | archive |
| identity.actor | Call a delegated operation as a represented person | The recorded actor and represented person remain distinct | audit.php | archive |
| identity.sso | Sign into a registered application and replay its authorization code | The intended client completes one sign-in and replay fails | account/oidc.php | archive |
| service.enroll | Enroll a host on a permitted device and repeat on an unrelated device | Only the permitted device obtains a host credential | access.php | archive |
| service.authenticate | Poll using the host key then try the same key on web and MCP | Host polling succeeds and both other audiences deny access | access.php | archive |
| locks.registration | Attempt account creation with registration closed | A direct registration cannot bypass the installation lock | administration.php | archive |
| locks.device | Attempt device activation with device additions disabled | No additional device is enrolled until the lock permits it | administration.php | archive |
| locks.invite | Compare a valid invitation with an absent or spent invitation | Only an eligible invitation completes enrollment when required | account/journey.php | archive |
| locks.manage | Toggle both locks independently in Administration | Each persisted combination matches the selected settings | access/administration.php | archive |
| organization.scope | Use a second organization to look up another organization's records | No foreign record or access grant is returned | directory.php | archive |
| organization.continuity | Attempt concurrent removal of the final administrators | At least one usable administrator remains | concurrent.php | archive |
| organization.membership | Suspend and restore a member | Suspended access stops and eligible membership can be restored | access/administration.php | archive |
| organization.roles | Promote a member then demote the same person | Only authorized changes succeed and the list reflects the new role | access/browser.cjs | archive |
| database.migrate | Apply the migration set twice | The second run applies zero migrations and retains prior data | migrations.php | archive |
| database.restore | Restore an authentic isolated backup and try a damaged copy | The valid backup restores its records and the invalid copy is refused | backup.php | archive |
| database.install | Initialize a new test database then rerun setup | All migration versions exist once and the installed schema serves HTTP | migrations.php | archive |
| database.recover | Restore a checkpoint from before an access withdrawal | The recovered database keeps the withdrawal and rejects an incorrect checkpoint | recovery.py | restore |
| device.visibility | List personal and shared devices from two identities | Each identity sees only its allowed personal and shared entries | directory.php | archive |
| device.cascade | Withdraw a device with active contact points | Dependent active contacts lose their eligibility | revocation.php | archive |
| device.remove | Cancel removal then confirm it from the authorized page | Cancellation sends no write and confirmation removes the selected device | access/browser.cjs | archive |
| device.disconnect | Withdraw a phone with two views open and try to reopen it | Both views clear private data and the next authenticated read fails | access/devices.php | archive |
| access.expiry | Read through an expired access context | The expired context is refused even when the device still exists | access/window.php | archive |
| access.rate | Exhaust an admission budget then retry after its window | Excess requests receive a bounded refusal and valid requests resume | admission.php | archive |
| token.scope | Add a resource after minting a restricted token | The old token gains no right to the new resource | access/tokens.php | archive |
| token.withdraw | Revoke a personal token while its session is open | The next use fails and its active session terminates | access/tokens.php | archive |
| audit.record | Carry out an organization operation using a credential | An attributable event exists without recording the raw credential | audit.php | archive |
| audit.retention | Apply the retention cutoff twice | Expired events are removed and eligible recent events remain | audit.php | archive |
| privacy.export | Download a personal export containing shared resources | The export contains the caller's authorized data and excludes other identities' private data | account/export.php | archive |
| privacy.erase | Attempt erasure under a hold then after legitimate closure | The hold is respected and eligible erasure preserves unrelated text | recovery.py | restore |
| web.language | Switch between English and French browser settings | Labels use the requested translation with no missing locale keys | web.php | archive |
| web.offline | Disconnect after loading an authorized conversation | The offline state identifies the last view as potentially stale | access/conversation.cjs | archive |
| web.draft | Type offline and restore network connectivity | The text remains editable and no send occurs without submission | bridge.cjs | outage |
| web.switch | Switch authenticated viewers while a private page is open | The previous viewer's messages, forms and controls disappear | access/mobile.cjs | archive |
| web.install | Install from the browser and reopen from the phone home screen | The installed app opens at the intended origin with a valid icon and scope | bridge.cjs | outage android |
| web.push | Close all tabs, notify a consenting phone then revoke access | The correct conversation opens once and a revoked device cannot wake the conversation | bridge.cjs | outage android |
| conversation.list | Open Messages with a slow list response | The pending state lasts until a result and shows only eligible contacts | access/thread.cjs | archive |
| conversation.select | Select one of two identically named sessions | The exact selected identity opens and the other conversation stays isolated | access/remote.cjs | endurance |
| conversation.compose | Type several lines and send once | One outgoing message keeps the original text and line breaks | bridge.cjs | outage |
| conversation.refresh | Receive an answer while the conversation stays open | The answer appears without manual refresh or duplicate bubbles | access/conversation.cjs | archive |
| message.store | Accept a message and read it again in another request | The same message and delivery reference persist after acceptance | messages.php | archive |
| message.deduplicate | Replay an accepted request and then change the payload under its ID | The retry returns the original result and conflicting content is rejected | messages.php | archive |
| message.history | Request successive pages of an authorized conversation | Pages remain in order without duplicate or unrelated messages | access/quote.php | archive |
| message.reply | Complete a client turn then submit an answer for another contact | Only the matching request, source and destination can be linked | access/replies.php | archive |
| host.queue | Accept an eligible message then repeat queue processing | There is only one delivery for the accepted message | queue.php | archive |
| host.poll | Poll two hosts for the same pending request | Only the assigned host can claim that instance's work | link.php | archive |
| host.observe | Switch away from the verified terminal pane | The wrong pane remains untouched | terminal.py | terminal |
| host.register | Register a session then attempt replacement from the wrong host | Only the authenticated owner can bind the target instance | access/sessions.php | archive |
| delivery.uncertain | Lose an acknowledgement after submission | The original reference is checked and the action is never blindly repeated | access/recovery.cjs | archive |
| delivery.submit | Compare an empty idle client with a local draft or approval dialog | The idle client accepts the text and the occupied editor is preserved | terminal.py | terminal |
| delivery.evidence | Compare a native matching input with an unrelated client event | Only the matching input advances receipt evidence | turn.php | archive |
| delivery.return | Send a phone message to the selected live agent and await its reply | The phone shows one answer tied to the original message in that conversation | bridge.cjs | codex android |
| sync.mode | Change one contact between explicit, on-demand and continuous sharing | Each setting controls only its own eligible events | access/sharing.php | archive |
| sync.detail | Reduce the set of shared event categories | Unselected event types are absent and allowed messages remain | feed.php | archive |
| sync.latest | Connect with eligible events already present | The most recent allowed content appears without a new action or alert | bridge.cjs | codex |
| sync.follow | Start a visible exchange directly in the terminal | The phone presents both authors correctly and sends no echo | bridge.cjs | claude |
| sync.reconcile | Reconnect after the last visible event was already imported | The same event does not create another message or transmission | feed.php | archive |
| sync.freshness | Interrupt synchronization while the browser is online | The view identifies a delay and clears the warning on recovery | access/conversation.cjs | archive |
| session.outbound | Publish from the linked session without a fresh mobile prompt | The original authorized device alone receives the new item | access/replies.php | archive |
| chat.links | Open links in source and formatted views including unsupported schemes | Only allowed web links are actionable and their destination is preserved | access/messages.cjs | archive |
| chat.markdown | View a plan with a table then switch that bubble to source | Formatted structure appears and the exact source remains accessible | access/messages.cjs | archive |
| chat.actions | Open the menu by touch, keyboard and context click | Copy returns the selected representation and preserves neighboring bubbles | access/messages.cjs | archive |
| attachment.select | Choose a file, use camera selection and paste a supported image | Each supported path adds a preview without sending the draft | access/attachments.cjs | archive android |
| attachment.draft | Add four images, inspect one and remove the last | The preview rail scrolls horizontally and draft text survives removal | access/attachments.cjs | archive |
| attachment.delivery | Send a quoted image through the mobile gateway | The intended client receives matching bytes and the temporary copy is removed | bridge.cjs | codex claude |
| delivery.steer | Choose guidance for a busy compatible client | The native turn stays the same and a private answer is never returned | bridge.cjs | codex |
| history.late | Return after the notification window has closed | The retained answer remains available without replaying the request | access/late.php | archive |
| session.upgrade | Replace the connector for the same verified process | Authorized history survives and a wrong thread prevents handover | access/refresh.php | archive |
| reply.select | Swipe an incoming bubble, cancel, then select via its menu | The reference changes without losing text or attachments | access/messages.cjs access/attachments.cjs | archive |
| reply.context | Send a quotation and reload the conversation | The quoted source is linked correctly and a foreign source is refused | access/quote.php | archive |

## Approved V2

| ID | Scenario | Acceptance criterion | Test | Evidence |
| --- | --- | --- | --- | --- |
| archive.reopen | Reopen a normally ended session from history | Authorized text is readable and the expired editor cannot send | bridge.cjs | codex claude |
| pair.restore | Authenticate again on the previously paired browser | The verified device reopens without creating a duplicate association | bridge.cjs | codex |
| renew.consent | Approve renewal of a specific ended instance | One new instance opens without inheriting its predecessor's draft or approval | bridge.cjs | codex claude |
| activity.estimate | Observe a working client with limited input options | The recent activity and available actions remain separate | access/activity.php | archive |
| activity.approval | Present a terminal approval during active work | The app identifies a local decision and never displays the command or accepts it remotely | access/session-sheet.cjs access/conversation.cjs | archive |
| activity.expiry | Pause the observer or replace its process | Stale evidence becomes unknown and input to the replacement stops | driver.py | archive |
| link.parallel | Approve two simultaneous connections and cross their reply references | Both correct pairs work and the crossed reply is refused | access/sessions.php | archive |
| link.origin | Open the active session sheet | Only the authorized declared host, project and client are shown | bridge.cjs | codex |
| directory.find | Search an active session beside a similarly named archive | The selected ID matches and archives remain distinct | access/thread.cjs | archive |
| signal.private | Subscribe to the authorized topic and publish a private change | The subscriber sees only a change signal and anonymous requests are denied | access/worker.cjs scripts/dev/live-check.php | archive relay |
| signal.fallback | Interrupt the change stream after one refresh | The next eligible change appears through background refresh without duplication | access/conversation.cjs | archive |
| form.ask | Submit a valid structured question then use an unknown field type | The declared fields appear and invalid types fail validation | access/forms.php | archive |
| form.edit | Complete text, single-choice and multiple-choice fields | Valid answers enable submission and missing required answers block it | access/conversation.cjs | archive |
| form.answer | Select an answer on the phone and submit the card | The original session receives the choice and the separate text draft survives | bridge.cjs | codex claude |
| form.refuse | Answer an expired, already answered or foreign question | Each invalid reference fails without creating an additional answer | access/forms.php | archive |
| alert.approval | Request a notification for an observed approval | Only the consented device receives the intervention category and no command text | access/alerts.php | archive android |
| wake.resume | Suspend a page with an outstanding read then resume it | Pre-suspend observations remain stale and fresh evidence updates the intended conversation | access/reconnect.cjs | archive |
| form.retain | Refresh a chat during entry in a question while a draft is attached | Focus, typed answers, text and pending images remain in that chat | access/conversation.cjs | archive |
| outbox.immediate | Submit ten messages before an earlier send completes | Each submission appears independently in the local queue without waiting for a receipt | access/outbox.cjs | archive |
| outbox.order | Delay an image upload and continue typing | The next draft remains editable and later messages do not bypass the upload | access/outbox.cjs | archive |
| outbox.lookup | Drop the HTTP reply after acceptance | The original request is checked and an absent receipt requires an explicit retry | access/recovery.cjs | archive |
| image.reduce | Prepare a large compressible JPEG and a poor candidate | Dimensions are preserved and a replacement needs at least 20 percent savings | access/outbox.cjs | archive |
| delivery.order | Defer a claimed message while another waits on the same instance | The later delivery cannot overtake the unresolved head | access/quote.php link.php | archive |
| codex.follow | Submit ordinary follow-ups to a busy verified Codex pane | Queued turns stay distinct from guidance applied to the active turn | terminal.py | terminal |
| codex.images | Queue three images behind a private local prompt | Image bytes and answers match the intended messages and no private answer escapes | terminal.py | terminal |
| pin.children | Open a verified direct child transcript beside the parent | The intended root stays pinned while unrelated children are refused | forge.py | archive |
| compose.focus | Focus the mobile composer with image capability enabled | Actions expand above a full-width editor and Send occupies the row below | access/attachments.cjs access/session-sheet.cjs access/acceptance.cjs | archive android |
| message.time | Open a dated message menu and its details | Server date and time include seconds and only recorded milestones appear | access/messages.cjs access/session-sheet.cjs | archive |
| directory.preview | Refresh a directory with active and ended sessions | The row displays latest preview, time and pending count above a separate archive section | access/session-sheet.cjs access/acceptance.cjs | archive |
| settings.recheck | Open cached settings while a second view changes the revision | Known values appear immediately and conflicting changes require refreshed authorization | access/session-sheet.cjs | archive |
| account.compact | Open sign-in on a narrow phone | The compact brand, login and password controls fit without horizontal overflow | account/site.cjs | archive |
| resume.payload | Reload after a quoted image submission loses its response | The original bytes, target, quotation, timing and request identity are preserved | access/recovery.cjs | archive |
| resume.scope | Return to a pending send with a new viewer or contact | Only the authorized original login and target can recover the saved content | access/recovery.cjs | archive |
| resume.confirm | Reopen an interrupted send and find its server receipt | A confirmed write is removed locally and a missing write requires action | access/recovery.cjs | archive |
| resume.owner | Send a photo and text from two open windows, then repeat with the uploader closed | Both editors remain usable, live sends keep their order and the abandoned transfer resumes once | access/recovery.cjs | archive android |
| resume.failure | Disable local storage or damage a saved send | The user sees the limitation and later jobs cannot bypass an unreadable head | access/recovery.cjs | archive |
| poll.budget | Run two connectors and a browser through an admission window | Polling leaves budget for interactive sends without exceeding the limit | access/activity.php | archive |
| evidence.retry | Throttle delivery evidence repeatedly within the deadline | Retries preserve the exact receipt and never resubmit message text | turn.php | archive |
| offer.replace | Replace a server offer during connection to a same-name session | Only the fresh approved offer opens the requested destination | access/reconnect.cjs | archive |
| activity.recheck | Resume a view whose last agent observation has expired | Stale activity details clear until the first current observation arrives | access/reconnect.cjs | archive |

## Refinements

| ID | Scenario | Acceptance criterion | Test | Evidence |
| --- | --- | --- | --- | --- |
| compose.single | Focus the phone editor and compare a row with one action to a shared row | A sole Send fills the usable row between margins while shared controls keep their own targets | access/acceptance.cjs access/session-sheet.cjs | archive android |
| compose.compact | Quote a message, paste four images and type six lines at reduced height | At 320 by 340, 360 by 380, 393 by 430 and 800 by 325 the editor and Send remain reachable without scrolling the page | access/acceptance.cjs | archive android |
| draft.slow | Return to a saved draft and try typing before history finishes | Neither the previous draft nor a later authorized edit is silently overwritten | access/acceptance.cjs access/continuity.cjs | archive |
| draft.media | Reload a draft with a quotation and four images on the same login | Text, reference and four previews are restored for the intended contact without submitting anything | access/acceptance.cjs | archive |
| directory.focus | Keep keyboard focus on one row while a second receives a message | The second row updates its count and the first retains focus | access/acceptance.cjs | archive |
| delivery.mixed | Add a local instruction during a Codex mobile turn and report the completed turn | The phone can identify a withheld answer without receiving the mixed response or private instructions | turn.php terminal.php feed.php access/activity.php access/acceptance.cjs | archive terminal |
| history.depth | Connect to a session with more than five visible messages then reduce the window | The newest five eligible messages appear in order by default and the narrower setting is respected | feed.php bridge.cjs | archive codex claude |
| navigation.back | Return from a chat on mobile and retry an interrupted notification destination | Back keeps known rows during a delayed read and retry never substitutes a similarly named contact | access/continuity.cjs access/remote.cjs access/acceptance.cjs | archive endurance android |
| navigation.tabs | Visit messages, devices and administration on the same mobile login | All authorized tabs keep their names and sequence across the three views | bridge.cjs | codex |
| directory.reading | Leave a long conversation while scrolled away from the latest message | Returning restores the previous reading position instead of jumping to the bottom | access/thread.cjs access/remote.cjs | archive endurance |
| directory.pending | Begin connecting with an empty directory and an unresolved offer | A progress state replaces the empty result until discovery resolves | access/reconnect.cjs | archive |
| connection.retry | Lose the approval response while another offer arrives | The selected contact is recovered once and an unrelated session never opens | access/parallel.cjs | archive |
| identity.password | Sign in with a temporary password then replace it | The change step precedes normal use and the previous password stops working | account/temporary.php | archive |
| identity.account | Sign in with a single organization and open the account shortcut | The eligible organization is used directly and the account action is identifiable | account/site.cjs bridge.cjs | archive claude |
| identity.feedback | Submit the sign-in form while the response is delayed | The pending state is visible and duplicate submission is blocked | account/site.cjs | archive |
| design.layout | Resize account, administration and chat between mobile and desktop | No horizontal page overflow and wide views use the intended desktop layout | access/browser.cjs access/acceptance.cjs account/site.cjs access/thread.cjs | archive |
| session.guide | Choose guidance for only the next message and return to the persistent choice | The choice is in the action menu, occupies no default row and resets without overriding older messages or a local decision | access/attachments.cjs access/session-sheet.cjs terminal.py | archive terminal |
| agent.route | Exercise the routing check from the pinned caller and a different process | The verified caller can publish a separate update and the automatic final reply is never duplicated | agent.py | archive |
| session.handoff | Offer renewal before authorization ends then switch the verified instance | A fresh grant is required and access is never extended silently | links.py | archive |
| agent.boundary | Select a pane with a draft, permission or neighboring session | The protected pane is unchanged and no automatic local approval occurs | terminal.py | terminal |
| directory.parallel | Receive a reply on another conversation while viewing Settings | The tab indicates new activity without displaying unrelated content and the indicator persists until opening | access/remote.cjs | endurance |
| release.runtime | Deliver an application-only revision while infrastructure remains healthy | The release uses the current runtime without replacing unrelated services | release.py | archive |
| release.revert | Fail an isolated code release after staging | The previous compatible revision is restored and an incompatible rollback is refused | release.py | archive |
| process.approval | Try an action outside the current approval | The project guard rejects it without broadening the plan | authority.py | archive |
| process.trace | Remove a criterion or duplicate a requirement ID | The acceptance check fails before release qualification | criteria.py | archive |
| process.forecast | Compare two plans with different amounts of retained and new work | The comparison reports the changed scope and flags unjustified time reuse | planning.py | archive |
| protocol.version | Submit an unknown major version next to a supported operation | The unsupported operation fails without changing the existing contract | versioning.php | archive |
| protocol.identity | Reuse the same request reference for a different operation | The conflict is refused and the accepted transmission remains unique | messages.php | archive |
| recovery.driver | Interrupt a driver twice, including before its first new frame | Only the original server-verified session can return | driver.py reconnect.py | archive codex claude |
| recovery.answer | Stop the driver after a receipt and before the model replies | One answer reaches the original request without a repeated input | reconnect.py bridge.cjs | codex claude |
| recovery.sequence | Kill the driver with an image message and two texts behind a local task | The three queued messages survive with their original attachments and ordered replies | bridge.cjs reconnect.py | codex |
| recovery.frame | Interrupt a checkpoint write and try reading with another owner | The previous complete frame remains private to its binding | turn.php | archive |
| recovery.proof | A terminal receipt arrives after an uncertain attempt | Only exact delivery evidence can advance the same attempt without another submission | link.php access/late.php | archive |
| terminal.boundary | End a Codex paste on the last column and change the width or literal | The empty cursor row matches only the exact wrapped input | terminal.py | terminal |
| agent.begin | Start approved work on a paired contact then change the contact | Only the confirmed contact accepts the explicit progress update | agent.py | archive |
| thread.successor | Leave an archive open while a live replacement appears | Only one authorized successor with matching history can restore composition | access/window.php access/thread.cjs | archive |
| thread.retention | Save an unsent local draft before a continuous switch | The prior draft stays separate and the new editor starts empty | access/thread.cjs | archive |
| thread.gaps | Display consecutive archived items without available bodies | One quiet history note replaces misleading delivery errors | access/thread.cjs | archive |
| thread.guidance | Request guidance behind an already queued turn | The pending guidance indicates its position and stays distinct from a failure | access/thread.cjs | archive |
| thread.heading | Inspect a short screen with messages and a focused editor | One status and a readable header leave room for full-width controls | access/session-sheet.cjs access/conversation.cjs | archive android |
| thread.earlier | Load older entries using the first control inside the thread | The original reading position survives and the header carries no history button | access/conversation.cjs | archive android |
| thread.preview | Open images in a cold second window and refuse access to a private image | Authorized previews load and denied data stays hidden behind a text action | access/attachments.cjs | archive android |
| editor.interruption | Restart after a paste but before Enter in each supported terminal | Only an exact unsubmitted paste is withdrawn and the next input can proceed | terminal.php terminal.py | terminal |
| editor.concurrent | Type during the last withdrawal check or alter a wrapped draft | Every divergent draft remains untouched and no receipt is invented | terminal.php terminal.py | terminal |
| editor.outcome | Queue an input behind a timed out attempt and submit a stale withdrawal | Only current terminal failure evidence frees the next message without redispatch | messages.php link.php machine.php | archive |
| editor.wrapping | Wrap the last input line in Codex and Claude with a continuation row | A recognized editor reports a draft while unfamiliar frames stay unconfirmed | terminal.py | terminal |
| lease.renew | Continue a live pair and repeat after a lost response | The same credentials gain one bounded extension with one audit entry and intact order | access/refresh.php driver.py | archive |
| lease.denial | Change the thread, instance, keys or recipient and withdraw the owner | Any mismatch, expiry or revocation blocks continuation | access/refresh.php driver.py | archive |
| lease.exit | Exit the driver between the approved extension and its notification | The next driver uses the committed deadline without asking for a second pairing | driver.py | archive |
| lease.handover | Replace a controller with a pending turn or substitute a named file | Only a resumed pairing can retain its own anonymous checkpoint | driver.py turn.php | archive |
| report.links | Display two links in strong text, nested lists, a quote and code | Targets are touchable, literal code stays inert and source copy preserves markup | access/messages.cjs | archive android |
| report.layout | Compare a report at 320, 393 and 840 pixels with a right aligned numeric column | Phone descriptions stack legibly and wider tables keep column alignment | access/messages.cjs | archive android |
| report.safety | Embed unsafe destinations, HTML, escaped delimiters and pipe characters | Only safe links are active and cell content survives the source round trip | access/messages.cjs | archive |
| status.reason | Wait on a local draft, permission, paused session, question or incident | Details and the message show the same current reason and remove it when stale | access/messages.cjs | archive |
| status.start | Lose the first MCP start response or change the process before retry | A single bounded retry keeps the full intent and stops on a binding change | agent.py | archive |
| resume.thaw | Disconnect during first open and thaw a visible page with an unsent draft | Keep local typing isolated until the fresh read and reject pre-sleep state | bridge.cjs access/reconnect.cjs | archive outage android |
| resume.notification | Interrupt a wake read, replace the subscription or deny access | Retry a transient wake once and suppress duplicate or unauthorized notices | access/worker.cjs access/push.php | archive outage provider |
| chat.entry | Tap a writable contact and type without a second touch | The composer has focus and the peer name has no outline | access/acceptance.cjs access/attachments.cjs | archive android |
| chat.margins | Compare both bubble edges at 320, 393, 840, 859, 860 and 1024 px | Both directions use 94% of the mobile thread between 9 px insets, the focused field keeps 12 px and desktop retains 78% between 36 px insets | access/acceptance.cjs | archive |
| chat.keyboard | Delay a draft read after a tap then change focus or refresh | Request the keyboard only for the original active tap and preserve the current control and text selection | access/acceptance.cjs | archive android |
| chat.jump | Open a quoted message while composing and the editor collapses | The original becomes visible and remains in view after the resize | access/continuity.cjs | archive |
| draft.previous | Save a reply with three images, type offline, reconnect and send or clear the new text | Opening the same chat again restores the old reply and images without resending either draft | access/acceptance.cjs | archive |
| draft.duplicate | Open a second window with or without inherited writer hints during offline recovery | Each editor keeps its own draft and cannot claim another active editor | access/acceptance.cjs | archive android |
| queue.measure | Hold local work while sending three images then two immediate texts | The three transmissions reach the native queue in order before work ends and retain correlated answers | bridge.cjs | codex |
| queue.thaw | Wake the page with ten saved submissions behind a stalled photo | Keep the next draft and deliver each item once in order after recovery | access/outbox.cjs | archive |
| lease.repeat | Advance the deadline twice then retry a stale request or an early extension | The same driver and pairing advance twice without another offer or duplicate receipts | driver.py access/refresh.php | archive |
| lease.viewer | Expire phone access during a running turn and interrupt a notification attempt | A correlated reply can complete but a new direct message, lease advance and unauthorized wake cannot | access/refresh.php access/worker.cjs | archive |
| client.release | Compare the approved release to the web constant and the authenticated update check | Reject missing, stale or ambiguous versions and keep an active editor during a pending update | authority.py account/site.php access/continuity.cjs | archive |
| settings.personal | Open Settings after pairing on a narrow phone and a desktop | Messages, Devices and Settings retain their order and the account and notification controls precede Administration | access/browser.cjs access/mobile.cjs bridge.cjs | archive codex claude android |
| settings.authority | Open the same page under a personal grant without organization permissions | Personal actions remain available and administrative actions are absent | access/mobile.cjs access/browser.cjs | archive |
| timing.account | Set the default in one login and read it on another device | The account follows the same person across devices and refuses the wrong view or actor | preferences.php account/journey.php access/preferences.cjs | archive |
| timing.contact | Override one contact then restore account inheritance | A second conversation stays unchanged and restoring inheritance resumes the account mode | access/preferences.cjs bridge.cjs | archive codex |
| timing.once | Send a queued exception under an interrupting default and follow it with an ordinary send | Only the first message omits guidance and the other keeps its original mode | access/preferences.cjs access/attachments.cjs | archive |
| timing.available | Open an unsupported contact with the account switch on | The switch stays hidden and ordinary messages remain sendable without steering | access/preferences.cjs preferences.php | archive |
| timing.mobile | Focus the composer and change timing on a narrow phone | The switch remains touchable without a new row and the focused field retains its width | access/preferences.cjs access/acceptance.cjs | archive android |
| timing.sync | Hold a write, toggle again, lose a response and reload with an offline change | The user can send during synchronization and a confirmed change is never applied twice | access/preferences.cjs | archive |
| timing.conflict | Race two writers at the same revision and review a divergent edit | One conditional update succeeds and the other requires review before replacing the current choice | preferences.php access/preferences.cjs | archive |
| sharing.background | Close settings during a slow save and open the same contact in two tabs | The sheet closes without waiting and both views reconcile a single authorized change | access/session-sheet.cjs | archive |
| sharing.recovery | Lose connectivity, then reconnect after an old edit, conflict or withdrawal | Old or divergent choices require review and withdrawn rights prevent the write | access/session-sheet.cjs | archive |
| timing.erasure | Export and erase a person with account and contact choices then restore the fixture | No private contact ID appears in the export and erased preferences stay removed without affecting another account | account/journey.php recovery.py | archive restore |
| settings.groups | Navigate between Messages, Devices and Settings as administrator and as an ordinary member | Messaging, notifications, devices and account access are grouped by purpose, icons identify personal settings and administrative actions stay separate | access/mobile.cjs access/preferences.cjs access/browser.cjs | archive android |
| timing.bolt | Change the conversation preference by touch and keyboard at narrow and wide sizes | One 44 px bolt distinguishes both states by shape and color while account inheritance and the next-send menu still work | access/preferences.cjs bridge.cjs | archive codex android |
| sync.warning | Interrupt refresh briefly, then for ten seconds, then restore it | Only a sustained failure shows a single subtle hint, while offline and first-load errors remain explicit | access/warnings.cjs | archive |
| inbox.navigation | Receive during a filtered list, another chat, Devices and Settings | The matching preview and a brief link update without changing the draft, current filter or active conversation | access/inbox.cjs access/remote.cjs | archive endurance android |
| inbox.recent | Interrupt a preview read with sleep, reopen during a slow read and withdraw access during a further read | Recheck on wake without another alert, replace scoped excerpts with authorized history and discard late responses after withdrawal | access/inbox.cjs | archive android |
| inbox.unread | Receive a burst in another conversation, lose one receipt and import old messages | Only displayed authorized items count as opened, and duplicate or retrospective messages trigger no extra notice | access/inbox.cjs access/remote.cjs | archive endurance |
| retry.backoff | Interrupt a submitted message, lose the receipt lookup then recover connectivity | Automatic retries slow down, recheck uncertain sends and resume on connectivity without changing the original reference or order | access/retry.cjs access/outbox.cjs | archive |
| retry.throttle | Return a long server delay followed by a definitive rejection and reload twice | The server deadline survives reload and permanent errors never trigger another automatic send | access/retry.cjs | archive |
| retry.photo | Lose the upload response, enqueue text, reopen and reconnect in two tabs | The photo keeps its bytes, message ID, reply and deadline, no following text overtakes it and no duplicate is created | access/retry.cjs access/recovery.cjs bridge.cjs | archive codex claude android |
| retry.expiry | Expire an unsent job or withdraw its target capability while it waits | The job stops and the queue cannot silently move to a successor or change delivery mode | access/retry.cjs | archive |
| settings.version | Block local storage while saving a sharing choice and check for a version change | An automatic update waits until the in-memory edit has synchronized | access/session-sheet.cjs | archive |
| logout.concurrent | Hold a reader while two devices sign out the same actor together | Exactly one global revocation succeeds and the stale writer stops without a second event or changing another account | account/logout.php account/logout-worker.php | archive |
| publish.recovery | Lose an explicit update response, then test a rate limit, refusal and changed ownership | At most one identical retry respects the server delay and the original sender, key and deadline, with no replay on explicit stop | agent.py bridge.cjs | archive codex claude |
| push.recheck | Interrupt the initial subscription read and then wake the browser after the subscription changes | The settings recover without enabling notifications on their own and a stale alert is suppressed | access/worker.cjs bridge.cjs | archive outage android |
| capture.host | Request an image from conversation details for a verified Codex or Claude pane after an admission refusal | Wait for the declared delay, then display one PNG through the server with zoom and download and no chat message | capture.cjs bridge.cjs | codex claude android |
| capture.access | Attempt capture for a different instance and account, then withdraw permission before claim or retrieval | Only the requesting authorized view can read once, a withdrawn grant stops delivery and an invalid host or payload fails | access/capture.php capture.cjs | archive codex claude |
| capture.expiry | Expire a relay ticket, advance the mobile clock past five minutes, refresh and close | Expired tickets cannot be read, the worker purges abandoned bytes and the viewer clears the image on timeout or close | access/capture.php capture.cjs | archive codex claude android |
| editor.claude | Leave the computer for the phone while Claude shows a session name above its editor | An idle Claude is recognized with or without focus, while work, permission prompts, drafts and typed spaces are refused | editor.php terminal.py | archive terminal android |
| queue.hold | Send while the session is busy or unreadable, then withdraw the sender | A waiting phone message or GO is renewed up to a day, and an expired, attempted, withdrawn or untypable one is not | access/held.php access/plan.php | archive |
| queue.reason | Watch a waiting message while the agent works and then becomes unreadable | The receipt names the observed reason and returns to neutral when the observation is old | access/guided.cjs access/messages.cjs | archive android |
| sharing.default | Approve a new session with the announced choice, another choice and as a renewal | New sessions start continuous with progress, another choice is respected and a renewal keeps its setting | access/choice.php offers.php | archive android |
| names.client | List a session whose stored name has no client suffix | The browser name ends with Codex or Claude once, and the stored name used for maintenance is unchanged | access/choice.php access/guided.cjs | archive |
| options.explained | Open the sheet of a session without guidance support | The missing choice is named with its reason and no inactive control is offered | access/guided.cjs | archive android |
| capture.label | Open the session sheet without knowing the terminal image | The action says what it shows, that it takes a picture and when the picture is cleared | access/guided.cjs | archive android |
| plan.approval | Receive two versions, answer one by text, press GO twice and reuse an old version | Only the current version is approved once, a text reply or newer version sets GO aside and the composer stays available | access/plan.php access/guided.cjs | archive android |
| quota.visibility | Read two providers, an old value, a renewed window and another account | Each provider and account stays separate, unknown is never zero and nobody else can read the values | access/quota.php access/guided.cjs quota.py | archive android |
| quota.alert | Cross several thresholds in one reading, repeat the reading and renew the window | One alert per threshold and period announces the lowest threshold, without any agent, purchase or reset | access/quota.php access/guided.cjs | archive android |
| toast.countdown | Let a notice run, hover it, focus it and prefer reduced motion | The ring and the six-second timer pause together and reduced motion keeps a still ring | access/guided.cjs access/inbox.cjs | archive android |
| sync.indicator | Refresh quickly, delay the session feed, then go offline and return | The refresh control shows a distinct shape per state, keeps the reason readable and ignores a quick success | access/guided.cjs access/warnings.cjs | archive android |
| sheet.inset | Open the session sheet at 360 px | The handle starts 8 px below the edge and the title follows without a larger gap | access/guided.cjs | archive android |
| timing.stable | Refresh identical preferences five times, then withdraw the capability | Identical data writes nothing in the open list and a real change still applies | access/guided.cjs access/preferences.cjs | archive android |
| manage.commands | Preview and apply an extension, use an ambiguous name and a loose standing record | Fixed actions preview first, leave a receipt, print no content and refuse an ambiguous session or missing authority | access/held.php authority.py | archive |
| backup.verified | List a complete, an empty and a partial database archive | Only an archive that decrypts and contains the core tables is reported as verified | quota.py backup.php | archive |
| message.signin | Let the sign-in end by itself after sending, then sign out or withdraw the access | A sent message stays deliverable for a day after a natural end, and never after a sign-out or a withdrawal | access/lifecycle.php | archive android |
| message.withdraw | Take back a waiting message, then one a terminal may already have, and another person tries | Only the author removes a message still waiting, and the app says when it is too late | access/lifecycle.php access/lists.cjs | archive android |
| message.long | Send a text above the terminal limit and one starting like a command | The whole text reaches the agent through a private file that is removed after its turn | terminal.py turn.php | archive terminal android |
| guide.turn | Send guidance during a running turn, with a draft, a permission prompt and a stale request | The client records the exact input before it counts as received, and anything unproven keeps waiting | terminal.py editor.php turn.php | archive terminal android |
| session.file | Archive an open session and a closed one, search them and receive a message | Filing only changes the list, keeps the connection and shows new messages in a counter | access/filing.php access/lists.cjs | archive android |
| session.close | Close a session, cancel once, then send to it | Closing needs a confirmation, ends every exchange and keeps the history readable | access/filing.php access/lists.cjs | archive android |
| session.thread | Offer the same conversation again after a close, under its name and under another | The new connection continues the same thread, and another name or conversation continues nothing | access/filing.php | archive android |
| toast.retry | Let several preview reads fail before one succeeds | The new message is still announced once reading works again | access/inbox.cjs | archive android |
| preview.key | Refuse the first preview key read on a page | The next preview asks for the key again instead of staying disabled | access/inbox.cjs | archive |
| wake.reconnect | Sleep for three hours, then wake with and without a network | The page reads again within seconds, keeps the draft and recovers by itself | access/resume.cjs | archive android |
| reload.full | Reload the page in a conversation with a draft | The same conversation returns with its complete history and draft | access/resume.cjs | archive android |
| queue.images | Queue images, a long text and ordinary messages, then interrupt the relay | Every message arrives once in its original order with its own files | terminal.py bridge.cjs | codex claude android |
| logout.single | Sign out one device while an ordinary read holds its session longer than one lock wait | The sign-out waits and succeeds instead of failing with the access still open | account/logout-wait.php | archive |
| capture.parallel | Ask for a terminal picture from two windows and lose a response | The second window waits its turn and a lost response returns the same picture request | access/capture.php capture.cjs | archive codex claude |
| relay.reload | Install newer relay code while a pairing is live | The older relay is reported and reloaded with the same contact and pairing | links.py reconnect.py | archive codex claude |
| hold.draft | Leave a text in the Claude editor, send from the phone, then type again | A text left at the computer never blocks the phone, and Claude restores it after the message | terminal.py editor.php | terminal |
| hold.scroll | Leave the terminal in its history and send a message | A terminal left in its history returns to the live screen before the next delivery | terminal.py | terminal |
| hold.hint | Wait at rest until the client proposes a message, then send from the phone | A message proposed by Claude is not taken for a draft, and a real draft stays protected | terminal.py editor.php | terminal |
| message.force | Force the second of three held messages, then one already handed over | Forcing hands over the message and every earlier one in order, never one that a session may already have | access/lifecycle.php access/force.cjs | archive android |
| message.byline | Read a conversation that starts the day before | Each message shows who wrote it and when, with the date when it is older than today | access/force.cjs | archive android |
| network.false | Report the browser offline with a working network, then cut the network | A wrong offline report changes nothing while the server answers, and a real outage still shows | access/network.cjs | archive android |
| plan.keep | Write after receiving a plan, then receive a revision on another device | A text after the card keeps GO, and only a newer version of the plan replaces it | access/plan.php access/guided.cjs | archive |
| sync.solid | Refresh, delay, cut the network and fail | Every state of the refresh control is a solid circle, and offline it can still ask the server | access/guided.cjs | archive android |
| feed.image | Read several screenshots in one turn, then answer | The reply after reading images reaches the phone, and input from another agent stays private | feed.php | archive |
| request.busy | Hold the audit journal briefly, then for longer | A request refused only by a short lock succeeds, and a long outage is still reported | access/busy.php | archive |
| sync.retry | Refuse the first on-demand refresh, then answer | One touch on the refresh control is enough when the first request is refused for a moment | access/session-sheet.cjs | archive |
| link.shell | Resume Claude from Bash and exchange messages, guidance and drafts | A Claude opened from an interactive shell receives the phone and replies like one started directly | terminal.py links.py | terminal |
| session.lost | Kill a relay without closing it, then offer the same conversation again | The silent session is ended and continued, and a session that still reports is never cut | access/filing.php | archive |
| session.single | Approve the same conversation again as another host device | One conversation stays on one row with its whole history, and two live sessions stay apart | access/window.php | archive android |
| unread.opened | Open a conversation that holds earlier unopened messages | The counter clears with the last message shown, never beyond it | access/late.php access/force.cjs | archive android |
| paste.space | Send a long text whose pasted part ends with a space | The whole text is submitted once, and an incomplete paste alone in the editor is withdrawn | terminal.py editor.php | terminal |
| link.neighbour | Reload a link beside a profile that its supervisor cannot read | The link survives and every stop writes its reason | links.py | archive |
| reply.parallel | Answer after two tools run together, then after a compaction inside the turn | The final reply reaches the phone, and a private summary never does | turn.php feed.php | archive |
| reply.background | End a background work of the agent, then let it answer | The answer reaches the phone that follows the conversation, its internal notice does not | feed.php | archive android |
| queue.unsent | Withdraw a message before its submission, with a proof | It returns to its place in the queue, three times at most, and one that a person could still send never does | messages.php machine.php local_delivery.php | archive |
| session.heal | Let a new connection report beside a silent one of the same conversation | The silent one ends by itself and one row remains with the whole history | access/filing.php | archive android |
| post.live | Post an update beside the socket of a dead relay | The update goes to the listening one, and two listening ones are refused | agent.py | archive |
| composer.fold | Scroll the thread with a long draft, then touch the editor, then let the app scroll by itself | The editor folds and gives the keyboard back, then opens with the same text and caret, and never folds for a scroll of the app | access/touch.cjs | archive android |
| message.copy | Copy a message, then select a word of another one | A visible confirmation follows the copy, and the native selection works in the enlarged text | access/touch.cjs access/messages.cjs | archive android |
| list.hold | Press a session for half a second, then a device, then a picture | The menu opens without opening the item, and closing a session still asks first | access/touch.cjs | archive android |
| list.swipe | Swipe a session a little, vertically, then far to each side | Only a long horizontal move acts, and closing still asks first | access/touch.cjs | archive android |
| list.pull | Pull the list a little, then far enough | Only a long pull reads the list again, with a solid circle until the answer | access/touch.cjs | archive android |
| message.resend | Open the menu of a failed message and of an uncertain one, then send the first again | The failed one leaves once as a new message, and the uncertain one never offers it | access/touch.cjs | archive android |
| session.resume | Kill the supervisor of a live session with a reply still pending | The next one resumes the same access from private memory with its pending reply, and a normal end leaves nothing | driver.py links.py | archive |
| session.reopen | Ask from the phone for a closed session, as its owner, as another person and when its client is gone | Only the same conversation of the same person returns, after its own approval, and nothing opens otherwise | access/filing.php access/touch.cjs links.py | archive android |
| picture.keep | Take a picture, reload, delete it, then sign in as someone else on the same device | It stays between the messages on this device only, and another person never sees it | access/touch.cjs capture.cjs | archive claude codex android |
| card.facts | Open a plan card with long duration and progress texts on a narrow phone | No squeezed column, and the options button stays on the last line of the bubble | access/touch.cjs | archive android |
| sheet.edge | Scroll the session sheet on a small screen | The handle and its margin stay at the top, and no text is cut by the rounded edge | access/session-sheet.cjs | archive android |
| paste.race | Withdraw an incomplete paste, then look for a submission during the next seconds | The message returns to the queue only when the client recorded nothing | terminal.py terminal.php | terminal |
| picture.glyph | Draw a frame with characters absent from the main font | Another installed font draws each one instead of an empty box | snapshot.py | archive |
| checks.shares | Compare the shares with the complete list, then make one fail, then pass on its own | Every exercise belongs to one share, and an unstable suite is named in the result | matrix.py review.py | archive |

## Candidate v1.2.0-r4 · regression scenarios

| Area | Scenario | Acceptance and counterexample | Checks |
| --- | --- | --- | --- |
| Chat width | Rotate the refresh indicator and shake on error | No horizontal scrolling at any sampled angle, including an error | access/touch.cjs |
| Plan revision | Revise with a focused GO, reload and approve twice | One card in place, one reply to the current ID. An approved card survives a later proposal. A stale approval is refused. | access/guided.cjs access/plan.php |
| Combined reply | The second terminal input has no immediate confirmation during compaction | Keep observing both inputs. Only the matching native record permits one answer. A local contribution keeps the answer private. | turn.php terminal.py |
| Sessions | Use just the web app, sign out one device on the account site | Refresh its host cookie to the existing deadline. Refuse a different view, revoked access or foreign origin. Erase that device's last list. | account/renew.php account/site.cjs |
| Dictation | Speak names live and through the phone path | Recognised names use project spelling. A domain, identifier and edited words survive. | access/dictate.cjs access/phone.cjs |
| Terminal cleanup | Interrupt the client before it is ready | The owned process and directory disappear. Other sessions are outside the private socket. | interrupt.py |
| Android | Compare a signed update with the distributed package | A higher build number, same identifier and certificate, and a public matching association. A different signer fails. Confirm the address bar on a real phone separately. | [Android checks](../android.md) |
