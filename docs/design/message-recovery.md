# Reading an interrupted reply

[French mobile states](message-recovery.html) · [Visual system](system.md#message-recovery)

The reader opens a conversation before the inbox has delivered the text.
Use the existing receipt and scoped history flow. A successful empty inbox
does not prove a message was read. Show a short wait for at most five seconds
from the first display, even through redraws. Continue automatic receipt
processing. Display the authorized text as soon as it arrives.

On interruption explain the missing text in the bubble. Offer one optional
read while the server still confirms recovery, online and outside a server
cooldown. Recheck the same message in this visit. A manual read never
repeats an outgoing message, a choice or a plan. Without evidence, on
expiry or after a refusal, explain unavailability and omit the button.
An offline reader gets the connection state immediately. Leave drafts,
other messages and archive placeholders intact.

Check a narrow viewport with large text in both languages, focus, touch,
offline recovery, a late answer after navigation and an expired message.

The bundled [read policy](../../web/read-policy.json) sets the web request
timeout and initial message wait together in milliseconds. It is read on
page load. The deployment owns this file. A missing or invalid timeout
prevents rendering the shell. Restore the matching build and reload the page.
