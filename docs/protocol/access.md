# Connected hosts and access management

The [registry](README.md) is authoritative. All changes below require a fresh authorized context, a scoped request UUID and an unexpired write deadline. Use the same ID and body after response loss. A conflicting retry fails. Successful replays return the original reference without repeating an effect or disclosing a credential again. Keep the receipt and audit reference in the same transaction. Credentials are presented once, stored as digests, limited to a single organization, audience and expiry, and kept out of logs.

An authorized person in the web client may enroll an organization host on a visible organization device. The caller must administer that organization and have the operation grant. The existing identity adapter is responsible for a genuine interactive login. API and MCP programs never inherit management operations.

`services.enroll.v1` takes a device ID, name and credential expiry. The device must be active. A service has its own actor, host contact, access context and API credential. Its authority is limited to host operations for explicitly assigned sessions. It cannot inherit the enrolling user's grants. Revoking the device cuts off the host. A pinned pane is an observation only.

## Session lifetime

Only the host can register a locally selected pane. The host generates a fresh instance UUID for each binding and never sends screen text, socket paths or selection commands. `sessions.register.v1` accepts this UUID, a name and a deadline within the host lifetime. It returns a contact ID, the new context ID and a one-time MCP credential restricted to correlated replies. Only the interactive context that enrolled the host gets the new target. The host cannot select another user or device. A reply still requires dispatch evidence. No input writer is implied.

Use `sessions.end.v1` with that exact contact and instance pair. End the binding on loss of the local observation. Never follow a replacement by name. An interrupted host must leave the session to expire if termination cannot be confirmed. Registration retries reuse the original request and never recover the secret.

## Device withdrawal

`devices.remove.v1` requires a device ID and the top-level expected revision from the directory. Only an authorized person may remove their own device or a visible shared device they administer. The same transaction ends contacts, active contexts, host assignments and MCP sessions. The result states whether the calling context itself was disconnected. An already revoked credential cannot authenticate to retrieve a receipt. Independent devices retain their access.

## Members and installation locks

`members.list.v1` returns the active organization's existing people with membership and role revisions. No global user directory, invitation or content grant is involved. Authorized administrators may use `members.status.v1` to suspend or restore membership and `members.role.v1` to switch between member and organization administrator. A suspended person's previous access stays withdrawn after restoration. Installation administrators may administer roles in the selected organization without acquiring message access. Every change checks the displayed revision. The last usable administrator cannot be removed.

Only a directly authenticated installation administrator with the relevant grants may read `installation.locks.v1` or change the independent registration and device switches with `installation.configure.v1`. Reopening registration leaves account invitation requirements in force.

## Personal tokens

A person with the issue grant chooses one current organization, one audience (API or MCP), one supported read operation and an explicit set of targets. The first supported operations are `devices.list.v1` and `contacts.list.v1`. No wildcard or future target is included. This is a deliberately bounded first implementation. A token never inherits write access. Adding an operation to the catalogue does not enable it for existing tokens.

`tokens.issue.v1` takes the program name, mandatory expiry, audience, operation and target UUIDs. The credential has its own program identity and represents its owner. Current owner membership, operation grants, target grants and active resources still apply. The session that issued the token need not remain signed in. Scope changes require a new token. The program shares the issuing request budget. `tokens.list.v1` displays the holder's unwithdrawn credentials, fixed scope, expiry and most recent authenticated use. `tokens.withdraw.v1` accepts the immutable token ID and ends outstanding MCP sessions. Only the holder may perform these operations in the interactive web client.

## Phone association

The web client starts a one-use challenge from an authorized device. The phone signs in independently and submits the reference, code and device name. Its authenticated context supplies the candidate identity. The same person and organization must match on both sides. A failed proof consumes an attempt. A separate review shows both devices and the organization. Confirmation binds the exact pending context to a new personal device and contact. Recheck both sessions and the installation lock at confirmation. Use the existing granted operations and targets. Never treat a code as a login. Installation and Web Push require independent user choices.

### Web reception

An authenticated browser with history and inbox access asks for up to 20 queued messages with `messages.inbox.v1` for one authorized contact. The receiver is always its own contact and current instance. Existing host assignments and previous attempts are excluded. Both sides must still be authorized. Reading this response alone changes nothing. After decoding the text, the browser sends `messages.receive.v1` with the delivery ID and expected revision. Recheck both sides before committing receipt, then refresh normal history. Never infer a read, terminal acceptance or user interaction.

### Optional browser notifications

The browser registers its endpoint at the same origin under the current view. Origin checks apply to every change. An opaque, sealed subscription binds one view. The worker sends a bodyless [Web Push](https://www.rfc-editor.org/rfc/rfc8030) request with [VAPID](https://www.rfc-editor.org/rfc/rfc8292) only to explicitly supported services. No user text leaves the installation on this path. A wakeup checks the signed-in context, subscription and pending delivery again. Clicks carry the view and contact in a fragment, cleared on arrival. The client must find the contact again in its authorized directory. Neither event means the message was received.

### First organization host

An administrator on an enrolled phone or computer can explicitly request a new organization device during host enrollment. Choose exactly one of `device_id` and `create_device: true`. The latter checks the installation lock and creates the device, assignment, service and credential in the same transaction. The hub assigns all identifiers. The grant belongs to the interactive context that performed enrollment. To message a session from the phone, enroll the host there. An already authorized desktop's targets are never silently copied to the phone.
