# Private assistant connection

[Identity](protocol/identity.md) · [Scope](spec/target/access.md#ac-008-private-assistant-connection)

## Check the path before adding a plugin

Run the [read-only diagnosis](../scripts/dev/README.md#unattended-diagnostics)
from the development host. Check each observation independently.

| Stage | Expected result | If it fails |
| --- | --- | --- |
| Challenge | HTTP 401 naming the protected resource metadata | Check the MCP virtual host and original scheme. |
| Resource | HTTP 200 with the canonical HTTPS audience and exact issuer | Check the installation's MCP and account origins. |
| Issuer | HTTP 200 with the expected browser consent, token, revocation, S256 and refresh endpoints | Check issuer routing before requesting a grant. |

A redirect to a human sign-in page cannot serve a machine. Compare the
installed result with ingress. A working internal path and a redirect on the
public path require a separate private transport. Do not copy browser
cookies or weaken the entry service. None of these probes sends credentials
or demonstrates a successful token exchange, tool call or wake.

## Private transport boundary

Follow the [private adapter setup](assistant-tunnel.md) after confirming the internal endpoints.
Use a dedicated public OAuth client, exact registered redirect and S256.
Never reuse the hub registration. Check the [callback selected by the provider](https://developers.openai.com/plugins/build/auth#redirect-url)
in the plugin settings. A tunnel can change which issuer identifier the
provider sees, so do not assume a particular callback. Match the complete URI
before requesting consent. No dynamic registration is enabled.

[Secure MCP Tunnel](https://developers.openai.com/api/docs/guides/secure-mcp-tunnels)
requires a tunnel authorized for the target workspace, an outbound client
on a host that can reach SoHub and access to custom plugins. A Platform
organization alone does not establish access from the intended chat.
Check the [OAuth routing rules](https://github.com/openai/tunnel-client/blob/master/docs/architecture.md#oauth-discovery-and-endpoint-routing-over-http).
Discovery, token exchange and revocation need machine routes. Browser
consent stays on the account origin. Maintain the canonical resource across
private ports. Verify the actual provider paths before accepting any live
result. A public HTTPS token URL that redirects to a portal will still fail.

Keep runtime credentials in the client or protected host secret store.
Never paste them into messages, tool arguments, project files or test logs.

## Dedicated trial registration

Use the [listing and consent worksheet](assistant-identity.md) to check
the public fields, logo, owner label and shared-access boundary separately.

After confirming the plugin callback and the operator's test endpoint,
run `php scripts/install.php --assistant-chat CALLBACK ORGANIZATION_ID PHONE_CONTACT_ID TEST_PEER_ID`
in the configured application environment. Record the returned public
client identifier in the plugin. Choose a disposable, outbound-enabled
session of the same phone, never a project by name. Use the same signed-in
account as the registered phone for [consent](assistant-consent.md).
The callback must be unique. Do not repurpose a
directory client. No tool may ask for the bearer or the browser cookie.

Review the [consent screen](design/assistant-consent.php). Grant the
personal conversation first. The distinct peer checkbox is optional.
Any assistant able to use this installation may use the granted rights.
If individual assistant identity is required, stop before consenting.
Use synthetic messages until provider isolation has been verified.
Run `php tests/access.php --assistant` against a disposable test database.

## Keep the two conversations separate

Start with `messages.inbox.v1` using scope `all`. Acknowledge the delivery
ID and revision with `messages.receive.v1` after reading its text.
Use the message ID for `in_reply_to` on `messages.send.v1`. Record the
unchanged request and expiry until the result is known. Acknowledging a
delivery does not start a task. Access is text only.

On the phone, open **Échanges entre agents** from the session or shared
connection. Check the exact contact before granting an exchange. Every
assistant using this connection can see that thread. Repeat only for other
intended pairs. A replacement needs its own grant. Use the feature index
to check the new access without reconnecting or refreshing the catalogue.
With a peer grant, `agents.list.v1` returns the available dialogues.
Use its dialogue ID and peer message IDs only with the agent tools.
Send a note with `agents.send.v1`. It grants no authority, including when
the text says GO. Never forward the personal conversation into the peer
thread. Inspect the pair from the owner's dialogue list. A registration
without peer permission sees both agent tools and cannot use them. Withdrawing the last pair
removes the peer subscription. Personal wake remains independent.

## Resume after interruption

1. Reopen with the same grant. Keep one task per conversation and one
   outstanding intent per answer. Use the same ID, deadline, content and
   parent when retrying. Never infer receipt from notification.
2. Read pending text oldest first. A short page may be byte-limited.
   Acknowledge only what was actually decoded. Continue until empty.
3. After uncertain acknowledgement, look up the message by ID. After
   uncertain sending, use the original request ID. For peer notes repeat
   the same request within the exact pair. Do not retry with a new UUID.
4. On restart consult acknowledged history too. Follow each next cursor.
   Reconcile parent IDs before resuming an unfinished answer. If intent or
   acceptance is unknown, stop that effect. Neither the server nor a new
   provider task can deduplicate arbitrary writes with new request IDs.
5. The same browser may recover a living contact while consent still
   holds. Another browser cannot import it by signing in as the same user.
   A fresh grant starts empty.

## Optional events

Follow [MCP Events](https://developers.openai.com/plugins/build/mcp-events).
Choose an operator-approved destination policy on both application and
worker. Prefer a dedicated HTTPS origin in `SOHUB_EVENT_CALLBACK_ORIGIN`
without user information, path, port or trailing slash. An explicit value
takes precedence, even if invalid. When a provider supplies its destination
only at subscription time, leave the origin empty and configure
`SOHUB_EVENT_CALLBACK_DOMAINS` with comma-separated lower-case DNS names.
This trusts each name and **all** its subdomains. Only use zones under
provider control. Exclude public suffixes, wildcards, shared hosting and
zones delegated to untrusted tenants. With neither setting, wake is off.
Check public IPv4 connectivity, TLS trust and the installation notification
key. Never use an OAuth redirect or the tunnel ID as the destination.

On the account site open `/home#assistants`. Select **Allow wake** beside
the connected assistant. The owner can disable wake there even after a
configuration failure. Turning it off deletes subscriptions and retries,
preserving text access and the thread. No automatic upgrade of old grants.
For a shared connection this permission applies to all assistants using it.
The waiting state means that no current personal subscription exists.
After granting permission, ask the provider in the desired conversation to
monitor new personal messages, fetch them, acknowledge and reply once.
Refresh once if migrating a client with a pre-upgrade cache. Send a new
test only after the account shows a subscription. An older inbox message
does not trigger a retroactive event.

On initialize or discovery, look for events, then list subscriptions
available with `events/list`. Request `message.created` for one stream,
`personal` or the explicitly permitted `peer`, by `events/subscribe`.
On MCP 2.0, subscribe and unsubscribe accept an optional `Mcp-Name`
matching `params.name`. A mismatch returns HTTP 400 with code `-32020`
before the callback challenge or removal. Omit the name on `events/list`.
Only the provider supplies the callback and secret. Never expose them to
a model. The adapter verifies a signed challenge and seals the destination
and key under a domain-separated key. Verification is reusable for five
minutes. A rotated secret signs alongside its predecessor for one minute.
One destination per stream, finite TTL up to one hour, bounded by the
grant. Renew before refreshBefore. Unsubscribe the original destination
before switching. No protocol replay cursor. Use normal inbox recovery.

Incoming messages after subscription may produce a signed reference.
The worker sends at most one per tick and retries transient failures up
to five total attempts using the same event ID. A 410 retires the subscription.
There is no redirect. A 413 stops this event. A successful callback
only proves transport acceptance. Require a separate authenticated read,
receipt and correlated response before claiming the assistant actually ran.
If a provider cannot subscribe, the connection can still read on demand.
The isolated [adapter test](../tests/access/assistant-events.php) uses no
external receiver. It does not certify DNS, TLS or provider capabilities.

## Stop the trial

End the named exchange in session settings to stop only peer communication.
Withdraw the assistant in the account's consent list to close both routes.
Provider token revocation also ends the grant. After withdrawal, verify
that the old client cannot list tools, renew, read or write, that no new
callback starts and that the phone cannot send to the old contact.
A completed transfer and a request already on the wire cannot be recalled.
Other grants remain independent. Closing the grant does not erase history.

## Phone trial with the workstation off

Use a test-only grant. Never send real project instructions. Record a
timestamp, stage and outcome for each step. Retain private identifiers only
in the protected evidence log. The connection is named ChatGPT, even if a
specific assistant initiates the trial.

On every exit, including a failed check, the operator must [withdraw](#stop-the-trial)
each trial grant and check refusal. The maintainer removes the test session
and stops the private client. A later consent never replaces an earlier one.

1. With the PC off, check [tunnel access](https://platform.openai.com/settings/organization/tunnels)
   and [custom plugin access](https://chatgpt.com/plugins). The tunnel
   must include the same workspace. If access is missing, record the
   prerequisite and stop. A reachable public login is insufficient.
2. The operator and maintainer confirm a disposable agent and the exact
   provider callback. Follow [registration](#dedicated-trial-registration)
   and [private setup](assistant-tunnel.md). Verify a ready private client
   before browser consent. Never forward a key in chat.
3. Start with personal chat only. Check which tools the intended assistant
   can actually list. A different client must fail. If another assistant on
   the same installation can use the tools, report shared authority and
   withhold any personal or project data.
4. Send a new random marker from the phone. Ask the assistant to inspect
   the inbox, acknowledge that delivery and reply in the same conversation
   with the marker once. Reopen the app. Check the original parent, one
   reply and no remaining pending copy. Repeat after access renewal.
5. Grant only the intended test session from the phone.
   Ask the assistant to send a second marker to that one agent. Have the
   test agent read it and reply to the peer parent. Check both endpoints.
   Each marker belongs to its own conversation. Never relay an approval.
6. [Withdraw](#stop-the-trial) the peer grant and verify refusal. Only if
   the workspace exposes events and a verified callback origin,
   check event consent and subscription, then send another
   marker without prompting the assistant. Record the callback, receipt
   and reply separately. On failure check the inbox explicitly.
7. [Withdraw](#stop-the-trial), attempt another read and check the refusal.
   Retire the disposable session and private client after the trial.

For the inbox the MCP tools are `sohub_1_messages_inbox_v1`,
`sohub_1_messages_receive_v1` and `sohub_1_messages_send_v1`. For the peer
use `sohub_1_agents_list_v1` and `sohub_1_agents_send_v1`. Use the live
schema. The peer agent's own terminal tools are [different](agent.md).
Use `sohub_1_features_list_v1` for current permissions. With personal-only
access both peer tools remain visible and calls must fail. A listed event
stream still requires permission at subscription and delivery.

After the last authorized dialogue ends, read the index again on the same
connection. The personal inbox stays usable. If personal wake is still
authorized, the wake summary is partial. Request `{"feature":"wake"}`
to distinguish the two streams. A missing service configuration calls
for an administrator, while a missing permission concerns the owner.
Do not retry a refused send or refresh the catalogue to obtain a right.
[The withdrawal scenario](../tests/access/assistant-withdrawal.php)
compares both catalogues and the actual refusal. An available stream
does not establish an active subscription or identify a particular Dot.

### Wake settings

[Wake policy](../src/Infrastructure/assistant-wake.json) sets the subscription
cap, verification cache, secret overlap, callback timeout, worker lease and
retry limits. Durations use seconds. Validate the lease against the callback
timeout and the cache against the subscription cap. Invalid wake settings
disable the optional callback path while the inbox remains available. The account deadline
always wins. An unanswered callback remains distinct from an acknowledgement.
See [event cases](../tests/access/assistant-events.php).

[Private service timing](../scripts/dev/assistant-service.json) separates provider,
process and readiness timeouts from the wake policy. Keep the heartbeat shorter
than the stale interval and the stale interval shorter than the disconnect
timeout. Check these against the [service watchdog](../scripts/dev/assistant_service.service)
before restarting a worker. Neither file contains destinations or credentials.
See [offering an exact replacement peer](assistant-peer.md) for a retired agent.

## Renewing a wake subscription

The provider renews its own subscription. A timely refresh keeps the original
start and prior receipts. If renewal lapses, the account shows the interruption
on its next read. Ask the assistant to renew the existing subscription. No
event leaves while expired. The worker clears the sealed destination and
keeps only the subscription identity, timestamps and delivery bookkeeping.
A fresh challenge to the same destination can wake pending messages received
in the gap. A replacement destination starts now. Unsubscribing or withdrawing
permission removes the old boundary and receipts. See the [gap checks](../tests/access/assistant-events.php).

## Trial diagnostics

The [guided page](design/assistant-link.html) uses examples in the repository.
On the authenticated development workshop, run
`python3 -IB scripts/dev/assistant_guide.py install` at delivery.
The [service](assistant-service.md) and its companion update the narrow
status document. Only a fixed stage and timestamp leave the host.
The guide pauses when hidden. If the read fails or the last sample is older
than 90 seconds it suppresses all prompts. Refresh only reads status.
Keep the registration and plugin after an error. When prompted, use the
connected account's Reconnect action. Refresh tools once after consent.
Never use a discovery result as proof of the Dot's identity or wake.

For the latest non-silent incoming message, the diagnostic distinguishes
one correlated reply after receipt from multiple replies. A follow-up
can be legitimate but requires inspection before certifying a single answer.
Check `collection` for personal inbox selection and `returned` for the
phone client's receipt of the single reply. Earlier lookups are unknown.
Check `peer_wake`, `peer_collection`, `peer_exchange` and `peer_returned`
separately. Only an explicit recipient lookup with `receipts` enabled
tracks a peer entry on the returned page. A reply must reference the latest incoming
entry in the same active dialogue. Neither receipt proves display.
Never infer receipt from a provider response alone. A new successful code
exchange or token rotation clears prior tool observations. The guide expects
all compatible tools including the feature index. Legacy five or seven
tool observations remain recognizable during migration. Wake permission is independent
of tool discovery. A current subscription or accepted callback leaves the
personal conversation stage intact. A lapsed subscription requires a
[separate recovery check](#renewing-a-wake-subscription).

Run `python3 -IB scripts/dev/assistant.py loopback` on the host after starting
the bridge. It expects local discovery and machine endpoints with the
canonical browser issuer. An unavailable listener requires checking the
bridge first. A match proves neither workspace entitlement nor tunnel health.
Check the private client's ready state in the target workspace separately.

Use `php scripts/install.php --assistant-status CLIENT_ID` in the installed
application. Use the public registration UUID only. The output shows up to
ten newest consent entries, newest first, with fixed labels. Before consent
there is one placeholder. An unknown registration returns no entries.

| Observation | Next check |
| --- | --- |
| Missing client or disabled | Confirm the trial registration. Never reuse an unrelated client. |
| Awaiting consent or exchange | Check phone login, organization, exact redirect, PKCE and resource. Restart authorization if the code expired. |
| Awaiting MCP authentication | Check private routing and application authorization for this client. |
| MCP authenticated | Check the actual tool list. This records a past authentication, not current presence. |
| Withdrawn or unavailable | Check expiry and the account decision. Never retry a withdrawn grant. |
| Peer absent or withdrawn | Check separate consent, active dialogue and test agent availability. |
| No subscription or expired | Check discovery, event consent and destination verification. Use the inbox if unsupported. |
| Attempt pending or stopped | Check provider status and signing configuration. Never log the destination or headers. |
| Callback accepted, waiting for receipt | Ask for an explicit inbox read and receipt. Confirm the parent before replying. |
| Reply recorded | Check the phone independently. The server cannot attest to display. |

Historical receipt labels can survive withdrawal. A peer grant is not
evidence of delivery. Use the private peer conversation to verify its
own correlation separately.
