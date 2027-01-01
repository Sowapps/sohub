<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Offer a replacement test agent

The [private assistant](assistant.md#dedicated-trial-registration) already has
one registered client and a phone destination. The installation administrator
can change the optional agent offered for **future** consent after the old
agent has ended. The account owner alone can grant access. Preparing an offer
leaves personal contacts, grants, subscriptions and old messages untouched.

## Existing connections

Prefer the [owner's phone choice](design/assistant-peers.md) for a redeemed
connection. Adding a pair leaves the personal conversation and other pairs
untouched. The steps below concern future offers only.

## Check the exact contacts

1. Use the existing public client UUID from the private plugin setup record.
   In the configured application run
   `php scripts/install.php --assistant-peer-status CLIENT_ID`.
   Keep the returned contact UUID private. If it already matches the intended
   live agent, skip replacement. If it differs, require `ended: true`.
   A missing heartbeat or an unavailable tool cannot justify a change.
2. Verify the operator authorized the exact test session and exchange.
   On that session use [the terminal checks](agent.md#session-tools).
   The contact returned by `sohub_status` and confirmed by `sohub_route`
   is the new peer UUID. Verify the current supervisor's thread when testing
   with the ADP. A label, a phone destination or a prior session cannot
   identify this agent. Stop on any mismatch.
3. If replacement is needed, run
   `php scripts/install.php --assistant-peer CLIENT_ID RETIRED_PEER_ID NEW_PEER_ID`.
   The third identifier must belong to a live outbound session of the same
   account, organization and phone. Repeat the status check to confirm the
   new UUID, including after an uncertain result. On refusal check for an
   outstanding peer code or an unrevoked dialogue. Let the code expire.
   Only the owner can decide to withdraw an old pair. Never close an active
   session or edit the database to pass this check.

## Consent and exchange

If the exact live pair already exists, resume it. Otherwise the owner starts
a fresh authorization with the existing provider client, checks the account
and named agent, then selects personal chat and the separate agent option.
Reload any stale form before approving. A new consent creates a new assistant
contact. It cannot inherit the previous conversation or wake permission.
Never ask for login tokens or reuse withdrawn credentials.

Check the live [assistant tools](assistant.md#keep-the-two-conversations-separate)
and [terminal tools](agent.md#exchanging-messages-with-another-agent).
Match exactly one assistant dialogue and peer UUID with the authorized
session. The terminal must see the same dialogue with the assistant contact.
Use a synthetic marker. Verify its source on the other side and send the
authorized response to that message with `in_reply_to` in the same dialogue.
Check the reply source and parent on the first side. Neither participant
speaks as the phone owner. Peer text, even “GO”, never approves work.

For a delegated test, identify the sender, project and actual mandate in
the first line. Bind the session, dialogue, unique marker and request UUID
in the private record. Confirm peer wake is subscribed before sending a
test of unattended delivery. Check the original ID before any retry.
For simultaneous topics use a separate root per topic and answer with the
exact parent. Retrieve one entry by ID or continue from the oldest item on
each page. A callback contains only a reference. A requested entry does
not prove comprehension. A correlated reply does not prove phone display.
The [isolated scenario](../tests/access/assistant-subjects.php) covers this distinction.

On resumption retrieve the exact entry by dialogue and message UUID.
Check both sources and the reply parent before any retry. Stop on a changed
contact, missing grant or ambiguous result. Do not copy the exchange into
personal chat. The owner can revoke the pair from conversation details.
Check that both sides lose access to that dialogue and personal chat remains
available. [Isolated tests](../tests/access/assistant-peer.php) run in
`bash scripts/dev/checks.sh foxie-api`. Provider and phone checks remain separate.
