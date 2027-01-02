# Identity and access

[Current scope](README.md) · [Outstanding differences](../target/access.md)

## Feature discovery

Authenticated GET `/api/v1/features.list.v1` returns the [feature index](../../../src/Application/FeatureIndex.php)
under `result`, with version and items. Each feature has a stable name, status
(available, partial, unavailable) and a short reason when limited. Request
`?feature=messages` for named access checks. The index describes operations on
this interface only. Resource visibility, local controls and event delivery
need separate evidence. [Coverage](../../../tests/features.php) checks every
operation, a partial grant and refusal to query another actor.

For remote MCP, call `sohub_1_features_list_v1` with `{}` or
`{"feature":"agents"}`. The [transport](../../../src/Http/Mcp/Transport.php)
lists the same compatible tools and schemas across changes to permissions
on the same connection. Presence in the list does not confer any grant.
A known operation refused by the registry returns a tool error. An operation known to SoHub but unavailable on this interface returns
`unsupported`. An unrecognized selector returns `unknown`. See the [tunnel journey](../../../tests/assistant-journey.py)
and [withdrawal](../../../tests/access/assistant-withdrawal.php).

For refusals, keep the original error code, HTTP status and retry flag.
[Recovery advice](../../../src/Protocol/AccessAdvice.php) adds a short reason,
responsible party and remedy. Only a visible, current offer with no online
device can report offline. A hidden resource stays indistinguishable from a
missing one. Use the original receipt to resolve uncertain writes.
[Checks](../../../tests/mcp.php) cover unknown selectors, unsupported tools
and withdrawal after discovery.

## Identity and consent

The account owner may [label a shared connection](../../assistant-identity.md)
at consent or later. [Two grants with the same name](../../../tests/access/assistant-identity.php)
keep separate contacts and message access. [Rotation and withdrawal](../../../tests/access/assistant-account.php)
preserve the distinction. A name identifies no verified individual behind a
shared grant. [Guide checks](../../../tests/assistant-guide.py) distinguish
wake from discovery. [Terminal checks](../../../tests/assistant-service.py)
cover masked key entry. Provider listing and physical phone checks remain separate.

A [dedicated chat registration](../../../src/Identity/AssistantRegistration.php)
binds a new client to one owner, phone, organization and exact registered
test peer. The [consent view](../../design/assistant-consent.php) reserves
a new text contact. The optional peer checkbox does not grant directory,
terminal or project rights. The [isolated check](../../../tests/access/assistant.php)
rejects another organization, phone, owner, callback and unrelated scope.
The identity claim covers the installation only.

The [owner's dialogue view](../../design/assistant-peers.md) also offers
individual session grants on a redeemed connection. [Migration](../../../database/086_assistant_dialogues.sql)
binds only the original consent's exact pair. The phone must select each
additional pair from a current view. An earlier selection cannot restore
access after withdrawal or a rename. [Independent grants](../../../tests/access/assistant-multiple.php)
do not replace personal credentials. The [event check](../../../tests/access/assistant-event-peers.php)
rejects an already claimed notification after withdrawal while another pair stays usable.

Redeeming the authorization code opens the contact on the registered phone.
The [account grant](../../assistant-consent.md) accepts consent from a
different browser belonging to the owner. It remains scoped to the original
phone and organization. A retired peer is omitted. New personal grants
renew for 30 days on token rotation, independent of natural browser expiry.
Explicit withdrawal and sign-out still end access.
The [rights policy](../../../src/Application/AssistantRights.php) limits direct
messages, history and receipts to that contact pair. A separate opt-in
opens one attributed test dialogue. Its messages never count as approvals.
The original [versioned operations](../../../src/Protocol/Operation.php)
bound the rights of an existing grant even if a future group expands.

[Private assistant discovery](../../assistant.md) checks the resource and issuer
separately. A [registered assistant can rotate tokens](../../../tests/account/assistant-refresh.php)
without cookies while the applicable consent and owner rights remain valid. A private
connector can narrow this to its registered client. This local result does
not verify provider installation or a real wake. See the [scope decision](../decisions-2027-01-01.md#private-assistant).

The [registered assistant contract](../../protocol/identity.md) limits delegated access to individually selected device and contact listing operations. [Personal assistant dialogue and wake](../target/access.md#ac-006-personal-assistant-without-a-running-workstation) require separate qualification. The presence of message operations in the registry establishes no such grant.

A person signs in, selects an eligible organization and can associate a phone after reviewing a single-use challenge. Installation, device registration and push permission are separate. A person can own several contact points. Membership controls visibility of shared devices. Personal devices stay private. Registration and adding devices have independent installation locks. Membership changes protect the last usable administrator.

[Enrollment](../../../src/Application/DeviceEnrollment.php) and [management](../../../src/Application/Management.php) implement the [access contract](../../protocol/access.md). Check [pairing](../../../tests/pairing.php), [lock enforcement](../../../tests/administration.php) and [device withdrawal](../../../tests/access/devices.php), including an attempted reuse.

## Calling an operation

The [optional local installer](../../assistant-permissions.md) previews named
session permissions and requires separate confirmation for installation and
restoration. [Disposable profile checks](../../../tests/mcp-install.py)
cover both clients. File verification cannot establish live access.

Web, JSON API and MCP share [registered operations](../../../src/Application/Registry.php). [Tool discovery](../../../src/Http/Mcp/Tools.php) describes compatibility. The caller and represented person remain distinct. OAuth delegation belongs to the selected organization. Personal token scope cannot grow after issue. A direct service acts as itself. The [identity provider](../../../src/Http/IdentityProvider.php) also supports connected sign-in. Calls remain subject to current grants, rate limits, expiry and withdrawal, even for an open connection.

Check [MCP](../../../tests/mcp.php), [token restrictions](../../../tests/access/tokens.php) and [revocation](../../../tests/revocation.php) against the [identity contract](../../protocol/identity.md).

## Personal data

Account controls include password changes, recovery, export and closure. Closure cuts access. Erasure requires a separate private installation operation after retention review. Organization audit records and retention follow the [personal data boundaries](../../protocol/personal-data.md). Compare the [personal controls](../../../web/personal.js), [audit checks](../../../tests/audit.php) and [account tests](../../../tests/account.php). Removing a device invalidates its dependent access. Restoring a database has its own [recovery boundary](services.md).

## Assistant recovery

[Recovery checks](../../../tests/access/assistant-recovery.php) exercise
lost receipts and replies, a 21-item queue, large text across short pages
and the same phone after sign-in. [Recovery instructions](../../assistant.md#resume-after-interruption)
require stable request identities. An unknown new client task cannot
deduplicate different requests by text.

## Optional assistant wake

After the first real exchange the provider extended the personal subscription
beyond its first deadline. This establishes renewal separately from delivery
of a second message. See [renewing a wake subscription](../../assistant.md#renewing-a-wake-subscription)
for expiry and recovery with an unchanged destination.

The [owner's account](../../../web/account.php) can grant or remove
notifications on a connected conversation without replacing its contact.
The [permission checks](../../../tests/access/assistant-permission.php)
exercise refusal, preservation of the text grant and deletion on withdrawal.
The [destination policy](../../assistant.md#optional-events) supports an
exact HTTPS origin or an explicitly configured provider domain list.
Account-backed dispatch survives expiry of the initial browser view while
the account grant and phone binding remain valid.

With a configured receiver and explicit event consent, the
[subscription adapter](../../../src/Infrastructure/AssistantSubscriptions.php)
supports discovery, verification, refresh and removal per stream.
The [queue](../../../src/Infrastructure/AssistantWakeQueue.php) sends
message references. [Local checks](../../../tests/access/assistant-events.php)
distinguish transport acceptance from actual receipt. In the first
[live trial](../../assistant.md#phone-trial-with-the-workstation-off)
on r11 the provider subscribed to the personal stream and accepted one
callback. Authenticated inbox and message reads, acknowledgement and
one matching reply linked to the original message followed. These
observations establish one working exchange through the connection.
They cannot identify an individual assistant sharing it, prove ongoing availability
or establish display on the phone.

## Separate agent offer

The [replacement command](../../assistant-peer.md) verifies that the former
contact ended. The new candidate can be offered for future consent. The
original personal conversation, its subscription and grants stay separate.
[Check the refusal and the offer](../../../tests/access/assistant-peer.php).

## Assistant withdrawal

The owner can end only the named peer exchange or withdraw the whole grant.
The former removes its wake destination and leaves personal chat usable.
The latter invalidates the tokens, removes both wake destinations and
blocks new deliveries, including from an existing phone session. Expiry
also blocks delivery. [Isolated withdrawal and account erasure](../../../tests/access/assistant-withdrawal.php)
cover the two paths. A request already transmitted cannot be recalled.

The [console diagnostic](../../assistant.md#trial-diagnostics) reports
independent grant, subscription, callback, collection and reply evidence
for the latest incoming personal message and the latest active peer
exchange. An assistant inbox selection records only the first lookup of
each returned delivery, without changing its state or revision. Only a
single correlated personal reply can carry a client receipt. Each peer lookup
requires the recipient to request the entry with receipt tracking enabled. None proves display or identifies the
assistant using a shared account.

The [account page](../../design/compte-r14.html) separates profile, assistant
grants and security. A declared name stays beside the provider. Renaming,
changing one capability and full withdrawal use distinct forms. A caller
cannot gain rights through the label.
