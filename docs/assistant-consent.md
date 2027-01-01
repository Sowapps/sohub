<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Personal assistant consent

A person can approve the dedicated client from a current account sign-in
on a PC or a phone. The installation selects the organization, account and
phone contact at registration. Approval cannot redirect the conversation to
a second phone. Existing authorized views of that phone and a fresh sign-in
on it see the same thread. A browser without that pairing can manage
consent in the account but cannot read or send as the phone.

The personal conversation works when the registered peer has ended.
Contact with that peer requires a separate selection and a live match at
both approval and code exchange. An unavailable peer cannot be substituted.
Event delivery is a separate choice subject to receiver configuration.

Only new personal consents use the account sign-in independently of the
phone view. The authorizing sign-in must still be valid when the code is
redeemed. Natural browser expiry leaves the grant usable for 30 days
from approval or the latest successful rotation. Rotation does not extend
either browser session. Directory consents and earlier chat grants keep
their original deadlines. Expiry requires fresh consent.

Explicit sign-out of the authorizing session or original phone session,
account withdrawal, provider revocation or reuse of a refresh token ends
the connection. Loss of the registered pairing, account, organization or
owner permissions also blocks the corresponding access. Reconnecting
after withdrawal creates a separate contact with no inherited conversation.
See [isolated checks](../tests/access/assistant-account.php).

## Private connection check

Bind the exact registration as `:client_id` and the beginning of the test as
`:since`. The read-only query counts active connections and personal
messages in that interval. A reply must identify its incoming parent.
These counts do not identify a particular assistant, prove a turn started
or show that anyone read a reply. Use a fresh interval without unrelated
traffic when testing. Only the counts may appear in the report.

```sql
WITH active AS (
    SELECT r.organization_id, r.phone_id, ch.contact_id
    FROM assistant_registration r
    JOIN assistant_channel ch ON ch.client_id=r.client_id
    JOIN assistant_consent a ON a.id=ch.consent_id
    JOIN app_grant g ON g.consent_id=a.id AND g.revoked_at IS NULL
        AND g.client_id=r.client_id AND g.organization_id=r.organization_id
    JOIN access_context c ON c.id=a.context_id AND c.client_id=r.client_id
        AND c.represented_id=r.owner_id AND c.source_id=ch.contact_id
    WHERE r.client_id=:client_id
        AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=ch.contact_id)
)
SELECT (SELECT count(*) FROM active) AS connections, count(*) AS incoming,
    count(*) FILTER (WHERE EXISTS (
        SELECT FROM message reply WHERE reply.in_reply_to=m.id
        AND reply.organization_id=m.organization_id
        AND reply.source_id=m.target_id AND reply.target_id=m.source_id
    )) AS answered
FROM active JOIN message m ON m.organization_id=active.organization_id
    AND m.target_id=active.contact_id AND m.source_id=active.phone_id
WHERE m.created_at>=:since AND NOT m.silent
```
