# Acceptance refinements

These refinements come from operator feedback and the acceptance review through 25 December 2026.
They clarify existing journeys and development practice without adding V1 implementation credit. IDs remain stable across releases.
The [executable index](acceptance.md) carries the concrete procedure and test for each ID. Archive private provenance separately.

- `compose.single` A sole Send fills the usable row between margins while shared controls keep their own targets.
- `compose.compact` At 320 by 340, 360 by 380, 393 by 430 and 800 by 325 the editor and Send remain reachable without scrolling the page.
- `draft.slow` Neither the previous draft nor a later authorized edit is silently overwritten.
- `draft.media` Text, reference and four previews are restored for the intended contact without submitting anything.
- `directory.focus` The second row updates its count and the first retains focus.
- `delivery.mixed` The phone can identify a withheld answer without receiving the mixed response or private instructions.
- `history.depth` The newest five eligible messages appear in order by default and the narrower setting is respected.
- `navigation.back` Back restores the directory and retry never substitutes a similarly named contact.
- `navigation.tabs` All authorized tabs keep their names and sequence across the three views.
- `directory.reading` Returning restores the previous reading position instead of jumping to the bottom.
- `directory.pending` A progress state replaces the empty result until discovery resolves.
- `connection.retry` The selected contact is recovered once and an unrelated session never opens.
- `identity.password` The change step precedes normal use and the previous password stops working.
- `identity.account` The eligible organization is used directly and the account action is identifiable.
- `identity.feedback` The pending state is visible and duplicate submission is blocked.
- `design.layout` No horizontal page overflow and wide views use the intended desktop layout.
- `session.guide` The explicit choice resets without overriding older messages or a local decision.
- `agent.route` The verified caller can publish a separate update and the automatic final reply is never duplicated.
- `session.handoff` A fresh grant is required and access is never extended silently.
- `agent.boundary` The protected pane is unchanged and no automatic local approval occurs.
- `directory.parallel` The tab indicates new activity without displaying unrelated content and the indicator persists until opening.
- `release.runtime` The release uses the current runtime without replacing unrelated services.
- `release.revert` The previous compatible revision is restored and an incompatible rollback is refused.
- `process.approval` The project guard rejects it without broadening the plan.
- `process.trace` The acceptance check fails before release qualification.
- `process.forecast` The comparison reports the changed scope and flags unjustified time reuse.
- `protocol.version` The unsupported operation fails without changing the existing contract.
- `protocol.identity` The conflict is refused and the accepted transmission remains unique.

## Mobile continuity and supervised recovery
- `recovery.driver` Only the original server-verified session can return.
- `recovery.answer` One answer reaches the original request without a repeated input.
- `recovery.sequence` The three queued messages survive with their original attachments and ordered replies.
- `recovery.frame` The previous complete frame remains private to its binding.
- `recovery.proof` Only exact delivery evidence can advance the same attempt without another submission.
- `terminal.boundary` The empty cursor row matches only the exact wrapped input.
- `agent.begin` Only the confirmed contact accepts the explicit progress update.
- `thread.successor` Only one authorized successor with matching history can restore composition.
- `thread.retention` The prior draft stays separate and the new editor starts empty.
- `thread.gaps` One quiet history note replaces misleading delivery errors.
- `thread.guidance` The pending guidance indicates its position and stays distinct from a failure.
- `thread.heading` One status and a readable header leave room for full-width controls.
- `thread.earlier` The original reading position survives and the header carries no history button.
- `thread.preview` Authorized previews load and denied data stays hidden behind a text action.

## 24 December · Live continuity and mobile reports

- `editor.interruption` Only an exact unsubmitted paste is withdrawn and the next input can proceed.
- `editor.concurrent` Every divergent draft remains untouched and no receipt is invented.
- `editor.outcome` Only current terminal failure evidence frees the next message without redispatch.
- `editor.wrapping` A recognized editor reports a draft while unfamiliar frames stay unconfirmed.
- `lease.renew` The same credentials gain one bounded extension with one audit entry and intact order.
- `lease.denial` Any mismatch, expiry or revocation blocks continuation.
- `lease.exit` The next driver uses the committed deadline without asking for a second pairing.
- `lease.handover` Only a resumed pairing can retain its own anonymous checkpoint.
- `report.links` Targets are touchable, literal code stays inert and source copy preserves markup.
- `report.layout` Phone descriptions stack legibly and wider tables keep column alignment.
- `report.safety` Only safe links are active and cell content survives the source round trip.
- `status.reason` Details and the message show the same current reason and remove it when stale.
- `status.start` A single bounded retry keeps the full intent and stops on a binding change.
- `resume.thaw` Read current history immediately and keep the draft without reviving stale state.
- `resume.notification` Retry a transient wake once and suppress duplicate or unauthorized notices.

## 24 December · Conversation entry, draft return and delivery checks

- `chat.entry` The composer has focus and the peer name has no outline.
- `chat.margins` Both directions use 94% of the mobile thread between 9 px insets, the focused field keeps 12 px and desktop retains 78% between 36 px insets.
- `chat.keyboard` Request the keyboard only for the original active tap and preserve the current control and text selection.
- `chat.jump` The original becomes visible and remains in view after the resize.
- `draft.previous` Opening the same chat again restores the old reply and images without resending either draft.
- `draft.duplicate` Each editor keeps its own draft and cannot claim another active editor.
- `queue.measure` The three transmissions reach the native queue in order before work ends and retain correlated answers.
- `queue.thaw` Keep the next draft and deliver each item once in order after recovery.
- `lease.repeat` The same driver and pairing advance twice without another offer or duplicate receipts.
- `lease.viewer` A correlated reply can complete but a new direct message, lease advance and unauthorized wake cannot.
- `client.release` Reject missing, stale or ambiguous versions and keep an active editor during a pending update.

## 24 December · Personal settings and delivery choices

- `settings.personal` Messages, Devices and Settings retain their order and the account and notification controls precede Administration.
- `settings.authority` Personal actions remain available and administrative actions are absent.
- `timing.account` The account follows the same person across devices and refuses the wrong view or actor.
- `timing.contact` A second conversation stays unchanged and restoring inheritance resumes the account mode.
- `timing.once` Only the first message omits guidance and the other keeps its original mode.
- `timing.available` The switch stays hidden and ordinary messages remain sendable without steering.
- `timing.mobile` The switch remains touchable without a new row and the focused field retains its width.
- `timing.sync` The user can send during synchronization and a confirmed change is never applied twice.
- `timing.conflict` One conditional update succeeds and the other requires review before replacing the current choice.
- `sharing.background` The sheet closes without waiting and both views reconcile a single authorized change.
- `sharing.recovery` Old or divergent choices require review and withdrawn rights prevent the write.
- `timing.erasure` No private contact ID appears in the export and erased preferences stay removed without affecting another account.

## Mobile continuity · v1.1.0-r1

- `settings.groups` Messaging, notifications, devices and account access are grouped by purpose, icons identify personal settings and administrative actions stay separate.
- `timing.bolt` One 44 px bolt distinguishes both states by shape and color while account inheritance and the next-send menu still work.
- `sync.warning` Only a sustained failure shows a single subtle hint, while offline and first-load errors remain explicit.
- `inbox.navigation` The matching preview and a brief link update without changing the draft, current filter or active conversation.
- `inbox.recent` Show recent scoped excerpts while checking and replace them with authorized history, discarding withdrawn content and late responses.
- `inbox.unread` Only displayed authorized items count as opened, and duplicate or retrospective messages trigger no extra notice.
- `retry.backoff` Automatic retries slow down, recheck uncertain sends and resume on connectivity without changing the original reference or order.
- `retry.throttle` The server deadline survives reload and permanent errors never trigger another automatic send.
- `retry.photo` The photo keeps its bytes, message ID, reply and deadline, no following text overtakes it and no duplicate is created.
- `retry.expiry` The job stops and the queue cannot silently move to a successor or change delivery mode.
- `settings.version` An automatic update waits until the in-memory edit has synchronized.
- `logout.concurrent` Exactly one global revocation succeeds and the stale writer stops without a second event or changing another account.
- `publish.recovery` Only one identical retry is allowed for the unchanged sender, key and deadline, with no replay on explicit stop.
- `push.recheck` The settings recover without enabling notifications on their own and a stale alert is suppressed.
- `capture.host` The host returns one PNG through the server and the user can enlarge and download it without sending a chat message.
- `capture.access` Only the requesting authorized view can read once, a withdrawn grant stops delivery and an invalid host or payload fails.
- `capture.expiry` Expired tickets cannot be read, the worker purges abandoned bytes and the viewer clears the image on timeout or close.

## Claude on the phone, plans and quotas · v1.1.0-r2

- `editor.claude` An idle Claude is recognized with or without focus, while work, permission prompts, drafts and typed spaces are refused.
- `queue.hold` A waiting phone message or GO is renewed up to a day, and an expired, attempted, withdrawn or untypable one is not.
- `queue.reason` The receipt names the observed reason and returns to neutral when the observation is old.
- `sharing.default` New sessions start continuous with progress, another choice is respected and a renewal keeps its setting.
- `names.client` The browser name ends with Codex or Claude once, and the stored name used for maintenance is unchanged.
- `options.explained` The missing choice is named with its reason and no inactive control is offered.
- `capture.label` The action says what it shows, that it takes a picture and when the picture is cleared.
- `plan.approval` Only the current version is approved once, a text reply or newer version sets GO aside and the composer stays available.
- `quota.visibility` Each provider and account stays separate, unknown is never zero and nobody else can read the values.
- `quota.alert` One alert per threshold and period announces the lowest threshold, without any agent, purchase or reset.
- `toast.countdown` The ring and the six-second timer pause together and reduced motion keeps a still ring.
- `sync.indicator` The refresh control shows a distinct shape per state, keeps the reason readable and ignores a quick success.
- `sheet.inset` The handle starts 8 px below the edge and the title follows without a larger gap.
- `timing.stable` Identical data writes nothing in the open list and a real change still applies.
- `manage.commands` Fixed actions preview first, leave a receipt, print no content and refuse an ambiguous session or missing authority.
- `backup.verified` Only an archive that decrypts and contains the core tables is reported as verified.

## Messages during work and session lists · v1.1.0-r3

- `message.signin` A sent message stays deliverable for a day after a natural end, and never after a sign-out or a withdrawal.
- `message.withdraw` Only the author removes a message still waiting, and the app says when it is too late.
- `message.long` The whole text reaches the agent through a private file that is removed after its turn.
- `guide.turn` The client records the exact input before it counts as received, and anything unproven keeps waiting.
- `session.file` Filing only changes the list, keeps the connection and shows new messages in a counter.
- `session.close` Closing needs a confirmation, ends every exchange and keeps the history readable.
- `session.thread` The new connection continues the same thread, and another name or conversation continues nothing.
- `toast.retry` The new message is still announced once reading works again.
- `preview.key` The next preview asks for the key again instead of staying disabled.
- `wake.reconnect` The page reads again within seconds, keeps the draft and recovers by itself.
- `reload.full` The same conversation returns with its complete history and draft.
- `queue.images` Every message arrives once in its original order with its own files.
- `logout.single` The sign-out waits and succeeds instead of failing with the access still open.
- `capture.parallel` The second window waits its turn and a lost response returns the same picture request.
- `relay.reload` The older relay is reported and reloaded with the same contact and pairing.

## Nothing held without a reason · v1.1.0-r5

- `hold.draft` A text left at the computer never blocks the phone, and Claude restores it after the message.
- `hold.scroll` A terminal left in its history returns to the live screen before the next delivery.
- `hold.hint` A message proposed by Claude is not taken for a draft, and a real draft stays protected.
- `message.force` Forcing hands over the message and every earlier one in order, never one that a session may already have.
- `message.byline` Each message shows who wrote it and when, with the date when it is older than today.
- `network.false` A wrong offline report changes nothing while the server answers, and a real outage still shows.
- `plan.keep` A text after the card keeps GO, and only a newer version of the plan replaces it.
- `sync.solid` Every state of the refresh control is a solid circle, and offline it can still ask the server.
- `feed.image` The reply after reading images reaches the phone, and input from another agent stays private.
- `request.busy` A request refused only by a short lock succeeds, and a long outage is still reported.
- `sync.retry` One touch on the refresh control is enough when the first request is refused for a moment.
- `link.shell` A Claude opened from an interactive shell receives the phone and replies like one started directly.

## One conversation, one session · v1.1.0-r6

- `session.lost` The silent session is ended and continued, and a session that still reports is never cut.
- `session.single` One conversation stays on one row with its whole history, and two live sessions stay apart.
- `unread.opened` The counter clears with the last message shown, never beyond it.
- `paste.space` The whole text is submitted once, and an incomplete paste alone in the editor is withdrawn.
- `link.neighbour` The link survives and every stop writes its reason.

## No reply lost · v1.1.0-r7

- `reply.parallel` The final reply reaches the phone, and a private summary never does.
- `reply.background` The answer reaches the phone that follows the conversation, its internal notice does not.
- `queue.unsent` It returns to its place in the queue, three times at most, and one that a person could still send never does.
- `session.heal` The silent one ends by itself and one row remains with the whole history.
- `post.live` The update goes to the listening one, and two listening ones are refused.

## Gestures and one session · v1.1.0-r8

- `composer.fold` The editor folds and gives the keyboard back, then opens with the same text and caret, and never folds for a scroll of the app.
- `message.copy` A visible confirmation follows the copy, and the native selection works in the enlarged text.
- `list.hold` The menu opens without opening the item, and closing a session still asks first.
- `list.swipe` Only a long horizontal move acts, and closing still asks first.
- `list.pull` Only a long pull reads the list again, with a solid circle until the answer.
- `message.resend` The failed one leaves once as a new message, and the uncertain one never offers it.
- `session.resume` The next one resumes the same access from private memory with its pending reply, and a normal end leaves nothing.
- `session.reopen` Only the same conversation of the same person returns, after its own approval, and nothing opens otherwise.
- `picture.keep` It stays between the messages on this device only, and another person never sees it.
- `card.facts` A plan card shows every fact in full, with author, time and options below it.
- `sheet.edge` The top margin of a session sheet holds while it scrolls.
- `paste.race` An Enter pressed during the withdrawal of a message never sends it twice.
- `picture.glyph` A picture of the terminal draws arrows, brackets and colored dots.
- `checks.shares` The complete acceptance runs in independent shares without losing an exercise.
