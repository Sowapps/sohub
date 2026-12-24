# Sending after a temporary interruption

Plan AE, approved by the operator. [Interactive study](retry.html). Keep the existing chat layout and single composer. Network state belongs inside the affected outgoing bubble, below its content. Do not put an alert bar over the conversation or require confirmation on return.

- Use the existing local bubble, muted status and compact secondary actions. The first message explains the wait. Later messages retain their order and queued label. A photo remains visible while waiting.
- A temporary failure schedules another attempt with jitter around 1, 2, 5, 10, 30 and then 60 seconds. Respect a longer server delay. Return online immediately resumes work unless the server still asks us to wait. Never imply that a local save is a delivery receipt.
- Retry now when safe. Allow cancellation of unsent work. If the receipt is unknown, check it first. Never offer cancellation as a way to recall a possible delivery. Show an explicit stop on rejection, expiry, lost access or unreadable local data.
- A reload restores ordered work for the same authenticated identity and eligible destination. Keep the original deadline, reference, reply, delivery choice and image bytes. If two windows return, use the same request identity and reconcile receipts. No new send authority is implied.
- Acceptance covers lost acknowledgements, network transitions, reload, two windows, server throttling and definitive failures. Check both photo and text order. An already accepted message must appear once.
