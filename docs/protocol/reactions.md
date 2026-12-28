# Direct message reactions

Both sides must retain the direct conversation. A person needs send and history. A registered session needs current send access and its exact owner. Only delivered, available messages on that route qualify. Read access alone cannot reveal an annotation. Missing `reactions` in history means unavailable, an empty list means no visible annotation.

Read `messages.reactions.v1` with `message_id`. Each entry has `mine`, `revision`, `emojis` and an optional plain-text `comment`. The two sides never share a revision. Use zero only if there is no own entry. An empty own entry preserves its revision after removal. The peer does not see that empty entry.

Write `messages.react.v1` with a fresh `request_id`, UTC `expires_at` within five minutes, `expected_revision` and `input` containing the message ID, the full selection and optional comment. Each distinct emoji is one symbol, including joined sequences. Each participant’s `emojis` array may use up to 16,384 bytes of compact JSON with non-ASCII characters escaped. This leaves room for both selections in the text and structured copies of an MCP receipt. A comment requires at least one emoji and takes at most 120 Unicode code points on one line. An empty array removes the selection and comment.

Access to both sides must still be valid after waiting for a lock. On a conflict or an uncertain write, read the current state before deciding what to do. Never replay an uncertain write automatically. If the hub recognizes an identical request, it returns current data without restoring older edits. Only when a later edit has replaced that write does the result also include `superseded: true`. The current own revision must then exceed `expected_revision + 1`.

The MCP aliases are `sohub_reactions` and `sohub_react`. Use the advertised route fields and pass input fields at the top level, with `request` for the write UUID. Neither lookup nor replacement changes a delivery, unread badge or decision. The history projection invalidates on change without a new message or push. Withdrawing the message removes annotations and their retry records. See [integration cases](../../tests/access/reactions.php) and [browser cases](../../tests/access/reactions.cjs).

## Shared picker

The picker uses the 3,944 fully qualified sequences from [Unicode Emoji 17](https://unicode.org/Public/17.0.0/emoji/emoji-test.txt), in source order within each group. The derived data includes the Unicode license. To refresh, group the fully qualified code points in that file by the nine non-component groups, check their count and test each group's boundaries. Fonts on an older device can lack individual glyphs.

Any input can mount the same picker with selected symbols, a toggle callback and localized group labels. Reactions rank selected symbols first, then three recent and frequent choices. Only a confirmed edit updates the tab's per-view ranking. This vocabulary contains no recipient, message or comment. The microphone uses the current speech provider. Closing the sheet or typing prevents a late result from replacing manual text. The 120-character limit also applies to dictated comments.
