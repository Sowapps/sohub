# Conversations and delivery

[Current scope](README.md) · [Outstanding differences](../target/conversation.md)

## Sending and replying

[Ordinary text](../../protocol/README.md#acceptance-and-delivery) remains pending by default across request expiry and natural sign-in expiry. The sender can set a separate delivery deadline. Dispatch, forms, answers and agent tasks keep bounded windows. A delivery of uncertain outcome is never automatically repeated and ceases to block later items when its technical window ends. Check [lifetime](../../../tests/message-lifetime.php).

A phone may [recover a legacy reply](../../../tests/access/assistant-late.php) after its old deadline only on the same permitted route. The history flag `recoverable` is a hint. Receipt rechecks both parties and the exact delivery revision. Withdrawal or an explicit sender deadline that has passed prevents recovery. No new send or notification is needed.

The [mobile composer](../../design/composer-r5.html) shows icon-only Gallery and Camera shortcuts in both views when image reception is available and the four-image allowance has space. The round Aa formatting control and supported timing selector appear in the expanded row. Active dictation reserves room for Stop. Check [both layouts](../../../tests/access/session-sheet.cjs).

The [outbox](../../../web/outbox.js) retains recoverable sends across interruption within their authorized context. The same send identity reconciles a lost response. Timing, guidance and forced dispatch remain subject to the target adapter. An earlier waiting message can travel before the forced item. A rightward swipe or message menu quotes a message. The sender can also continue an earlier message of their own.

[Grouped delivery](../../protocol/batch.md) combines up to five eligible consecutive messages already waiting for one recipient when both ends opt in. A ready first item does not wait for a group. Quoted members require negotiated support. Each retains its identity and parent. The head owns native milestones and the correlated reply. Check [retries](../../../tests/access/retry.cjs), [forced delivery](../../../tests/access/force.cjs), [quotes](../../../tests/access/quote.php) and [group boundaries](../../../tests/terminal-batch.php).

The [local delivery adapter](../../../src/Link/LocalDelivery.php) distinguishes waiting, transmission, uncertain input and native evidence. A lost write result cannot justify another submission. An observed activity change alone cannot identify an answer. See [turn checks](../../../tests/turn.php) and [receipt interpretation](../../receipts.md).

## Reading and synchronization

[Contact sharing](../../protocol/conversations.md) controls publication frequency and detail. Local exchanges appear only when shared. Refresh can recover authorized changes after sleep. A private live signal prompts another read. Push is independent. The [recent window](../../../src/Http/RecentWindow.php) supports opening the newest item before older history. Stale state, history, unread status and pending interactions have different lifetimes.

The [editor](../../../web/editor.js) supports formatting, preview, mentions and undo. The reader handles Markdown, source, images, reactions and expandable trees. Drawers expose sessions and interactions. [Alerts](../../protocol/alerts.md) prioritize pending action per contact and reconcile replacement or withdrawal. Exercise [sharing](../../../tests/access/sharing.php), [recent history](../../../tests/access/recent-window.cjs), [editing](../../../tests/editor-compact.cjs), [trees](../../../tests/access/trees.cjs) and [alerts](../../../tests/access/alerts.php).

## Notification destination

The [messaging page](../../../web/app.js) opens an alert for its authenticated view. It requests [one exact contact](../../protocol/continuity.md#exact-contact-selection), keeps the list out of view during verification and retries after a suspended read. A withdrawn or archived destination leaves a way back. A newer tap supersedes the earlier lookup. See the [launch checks](../../../tests/access/launch-cache.cjs), [routing checks](../../../tests/access/push-recovery.cjs) and [remaining handset evidence](../target/conversation.md#cv-006-sustained-conversation-recovery).
