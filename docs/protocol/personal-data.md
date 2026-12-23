# Personal data boundaries

| Purpose | Holder and data | Personal download |
| --- | --- | --- |
| Sign-in | Installation account, password hash, login sessions, invitations and sign-in events | Own profile and dated events. No password, invitation or credential. |
| Access | Memberships, application permissions, delegation and devices | Active organizations, allowed apps, own devices and assistant grants. No other member records. |
| Communication | Organization storage, directed messages, delivery evidence and audit | Authored text and creation date within current memberships. No recipient identity, other person's messages, delivery secrets or audit aliases. |
| Notifications | Encrypted endpoint and device context | No endpoint, signing key or subscription material. |
| Recovery | Installation backup and separately stored keys | No backup or private key. |

The export derives the person from the active account session. It cannot select another person. Text can contain information voluntarily written by its author. There is no automated free-text redaction. Avoid leaving the download on a shared device.

## Closed account erasure

Closing an account cuts off access. A separate private installation console operation removes data. It requires a closed account and a reviewed minimum message age in days for **every** membership. There is no default. No live policy has been approved. The synthetic exercise uses zero days to make test records immediately eligible.

Stop writers before erasure. Supply a private JSON object on standard input with `actor_id` and `message_retention_days`, an object keyed by organization UUID with nonnegative integer values. Use `php scripts/erase.php --review` to validate the scope and count messages. Only after human approval of the scope, shared-history treatment and applicable retention requirements, use `php scripts/erase.php --apply` with that same input. It rechecks eligibility in a serializable transaction. A single held message prevents the entire operation. Neither operation is exposed to web, API or MCP clients.

The operation removes the profile, password, login records, account grants, invitations and subscriptions. It revokes derived contexts and replaces affected device and contact labels. It removes the person's audit alias mapping and keeps the integrity chain. Disabled identifiers, delivery evidence and reply links remain for referential integrity. Authored or represented text becomes an ellipsis. Other authors' text is unchanged, even if they quoted a previous message. The operation cannot recall downloaded data, device caches, external client transcripts or old backup bytes. Govern those copies and deletion schedules separately.

Create a new trusted recovery point after erasure, before permitting any recovery. Earlier logical copies stay isolated. The [recovery procedure](../install.md#reopen-a-dedicated-postgresql-cluster) reapplies committed changes including erasures through the last trusted point.
