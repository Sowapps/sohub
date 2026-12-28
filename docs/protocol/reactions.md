# Direct message reactions

Both sides must retain the direct conversation. A person needs send and history. A registered session needs current send access and its exact owner. Only delivered, available messages on that route qualify. Read access alone cannot reveal an annotation. Missing `reactions` in history means unavailable, an empty list means no visible annotation.

Read `messages.reactions.v1` with `message_id`. Each entry has `mine`, `revision`, `emojis` and an optional plain-text `comment`. The two sides never share a revision. Use zero only if there is no own entry. An empty own entry preserves its revision after removal. The peer does not see that empty entry.

Write `messages.react.v1` with a fresh `request_id`, UTC `expires_at` within five minutes, `expected_revision` and `input` containing the message ID, the full selection and optional comment. Each distinct emoji is one symbol, including joined sequences. Standard transport size limits apply. A comment requires at least one emoji and takes at most 120 Unicode code points on one line. An empty array removes the selection and comment. On a conflict, review the current state. Retrying the identical request returns current data without restoring older edits.

The MCP aliases are `sohub_reactions` and `sohub_react`. Use the advertised route fields and pass input fields at the top level, with `request` for the write UUID. Neither lookup nor replacement changes a delivery, unread badge or decision. The history projection invalidates on change without a new message or push. Withdrawing the message removes annotations and their retry records. See [integration cases](../../tests/access/reactions.php) and [browser cases](../../tests/access/reactions.cjs).
