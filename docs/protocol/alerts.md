<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Browser alerts

## One current alert per conversation

The browser uses the contact as the replacement tag, including for a
permission, a reply request and a work result. A current permission takes
precedence over a reply request, and either takes precedence over information.
A later update of the same kind replaces its predecessor. Silent notes never
qualify. Quota has a separate destination. Actions use an explicit localized
label as well as distinct artwork. No prompt, response, command, summary or
message identifier belongs on the lock screen.

On a visible page, receipt, resume or change, the worker can recheck displayed
alerts. It sends the original view header, subscription endpoint and up to
16 pairs of contact and category to the existing push endpoint with action
`current`. The response contains validity flags in the same order. A cleared
permission may also return its index in `restore_reply` and a generic localized
`reply_title` when a question still needs an answer. Restore that alert silently
on the same conversation even after a worker restart. No wake, receipt or read
is consumed. A deferred receipt keeps an alert eligible.
Opening the message, resolving or replacing a request, expiry and loss of
access retire the corresponding category. A disconnected device can retain a
stale notification until its next authorized check.

On tap, a controlled messaging window must confirm the same view through a
private port before receiving the target. Otherwise open the app with its
original view and contact in the fragment. A permission tap adds the hint
`permission=1`. The app removes the fragment and checks the exact contact
in the authorized directory, retrying after suspension. No name or successor
can replace a missing target. Only a fresh permission observation can request
a review. Opening the alert never submits a decision.

Exercise [replacement and taps](../../tests/access/worker.cjs), the
[same-name journey](../../tests/access/remote.cjs), [read and resolved
messages](../../tests/access/push.php) and [incident withdrawal](../../tests/access/alerts.php).
Verify lock-screen presentation, sleep and handoff on an opted-in handset
separately.

## Work reports

[Work reports](operations.md) in `running` or `waiting` stay in the normal
inbox and history. This includes independent openings and the first report
after a GO. They never trigger Web Push. The server filters them before
choosing a delivery, so a newer update cannot hide a result, an ordinary
message or a question. It checks again on wake and retry. A browser checking
an older `start` or `progress` notification can retire it through `current`.

A `waiting` report alone requests no reply. A separate form or permission
request retains its own priority. The policy uses structured state only.
Words such as “running” and percentages in an ordinary message have no effect.

Reports of `completed`, `failed` or `cancelled` follow ordinary priority,
coalescing, expiry, consent and receipt checks, including directly after GO.
The provider receives only a bodyless wakeup. Once the server verifies the
exact delivery again, it can return `phase: "result"` and a localized
description alongside the authorized session name and destination. The
notification omits message text, work title, label and percentage. A tap
opens the original view and contact.

Check [wake selection and replay](../../tests/access/push.php) alongside
[synchronized work history](../../tests/access/operations.php).

## Permission alerts

A browser that already opted in to Web Push receives a bodyless wakeup when a
session it owns waits for a local permission decision. Nothing about the
session, the request or the endpoint is carried by the push.

### Eligibility

A `session_activity` row is an alert only when all of these hold at check time:

- `state = 'permission'`, `intervention` is not null and
  `observed_at >= statement_timestamp() - interval '15 seconds'`;
- the row matches the current `SessionWindow::OWNED` session of that contact,
  by `contact_id` and exact `instance_id`, and the session is not closed;
- the session has the caller's organization, actor and source, and the caller
  context is still allowed that contact, and is a web or phone view without
  representation or delegation.

The check runs on every worker tick and again on `wake`. Once the state clears,
expires or loses any condition, there is no alert.

### Delivery

With migration 075, a relay reporting a matching live menu uses its current random driver UUID for `incident` and sends `permission_offer: true`. The latter requires a permission observation and an explicit incident. Sampled hints without a structured menu remain compatible. The binding persists through private receipt cleanup. Apply the server update before restarting relays.

For bound offers, selection, wake retries and visible-notice checks all require an open, unexpired offer on the live control generation. Choosing an option ends the alert even during handoff. A different offer with identical wording gets its own alert without changing the prior receipt. The wake returns an additional opaque `notice` comparison token scoped to the view, contact and incident. The worker keeps it in notification data and echoes it only to `current` for that permission. It grants no access. Older workers check by contact. Offline devices can clear old notices only on a subsequent successful check.

See the [relay checks](../../tests/permission.php), [two identical prompts](../../tests/access/alerts.php) and [worker cleanup](../../tests/access/worker.cjs).

- `web_push.last_intervention` holds the last incident announced to a
  subscription. The announced array retains concurrent active incidents. A new `intervention` value sends one push; the same value never
  sends another, whatever the observation time. Re-enabling the same
  subscription in the same view keeps it.
- A new incident is sent before regular messages for that subscription; messages
  follow on the next check (10 seconds). Every check moves `next_check`, so
  neither kind starves the other or other subscriptions.
- A failed send restores the previous value and retries after a minute while
  the incident is still eligible. 404 and 410 remove the subscription.
- `wake` returns `{view, contact, intervention: true}` only while the incident
  announced to this subscription is still eligible. A regular message wake is separate. A cleared intervention cannot reopen another alert. After signing in again check notification consent on this device.

## While the application is visible

The default is an in-app notice. In device settings the viewer can select
system notifications or no alerts. The choice is local to this browser and
viewer, shared across its tabs. Browser permission and a current subscription
remain necessary for system notifications. Changing this choice cannot create
a subscription or change the background preference. A conversation already
open in a visible window stays quiet. Web Locks coordinate readers where
available. Unread markers, pending decisions and deferred receipts are
independent of this presentation choice.

After a successful foreground inbox cycle, a page with permission and an
existing subscription may POST `visible` with that endpoint and the current
view to `/app/push`. It renews at most once per ten seconds under normal
polling. The server defers ordinary wakes on this exact subscription for up to
25 seconds. A `hidden` signal releases it early. A missed signal delays a wake
until expiry without advancing a cursor. Requests for terminal approval
still wake the worker. A worker checks only controlled visible application
windows through a private port, matches their authenticated view and
discloses a permission hint to at most one matching window. Hidden, foreign
or unresponsive windows cannot claim a wake. Only a verified pending category
can create a foreground system notification. Platform-generated fallback
notices during an in-flight transition require a real handset check.

The global inbox can include an optional `alert` hint (`reply` or
`message`). It can select one exact history read when the newest five rows
have displaced a question. It authorizes no rendering. Check direction,
contact, unopened state and action validity again. A definitive receipt
refusal in a competing tab is distinct from a lost network response.

See [foreground arbitration](../../tests/access/foreground.cjs),
[worker races](../../tests/access/worker.cjs) and [subscription expiry](../../tests/access/push.php).

### In-app destination

Use a single compact notice with the session name and a category icon.
An unanswered interaction takes precedence over images or a download action,
which take precedence over a plain message. A tap selects the message in
the authorized conversation, including across a settings navigation. It
does not submit a form or start a download. The address identifies a target,
never a grant. When a dialog covers the alert, retain only the address and
category in memory. Recheck the contact and the exact message on close.
Do not announce a resolved question or steal focus from the form.
See [inbox journeys](../../tests/access/inbox.cjs).

## Android channel decision · design only

The installed wrapper declares `DelegationService` in the Android manifest.
The worker uses [showNotification](https://developer.mozilla.org/en-US/docs/Web/API/ServiceWorkerRegistration/showNotification)
with a contact tag and structured state. It does not choose an Android channel.
The [delegation API](https://developer.android.com/reference/androidx/browser/trusted/TrustedWebActivityService)
receives a channel name from the browser. A single category in Android settings
is consistent with that path. The exact label on a handset still needs to be
observed. Browser installations and delegated notifications can have different owners.

Give users one useful distinction. Someone who mutes ordinary traffic should
still be able to hear a question that needs an answer. Evaluate just these
two [Android channels](https://developer.android.com/develop/ui/views/notifications/channels).

| Proposed channel | Eligibility | Never promote |
| --- | --- | --- |
| Messages | Ordinary conversation, attachments, download links, final results | A file or a failure without a requested response |
| Action required | An active request for a human decision, including permissions, questions and plan approval | Read-only plan, revoked or answered request, passive wait |

Notes and routine progress remain silent. Existing quota routing stays independent.
Keep the session title, privacy policy, one live alert per contact and exact
tap target. Never infer intent from the text, icon or translated channel name.
A category selects a user preference. It cannot grant consent or override mute.

Before introducing a setting, prove reliable delivery of the structured class
through the actual browser and wrapper. Keep today's path when the class cannot
be identified. A second sender could duplicate alerts. Avoid it. Preserve
existing user choices during upgrade, including previous opt-outs.

Run `node tests/access/worker.cjs` to check the web baseline. Separately, on
both reference handsets, compare a browser installation with the signed wrapper.
Record the owner and channel of each notice. Mute Messages and send a file,
a question, a newer ordinary message, then resolve the question on another
device. Check the question still alerts once, survives the later message and
retires without a second sound. Repeat with both muted and with the conversation
visible. These are future device tests, not evidence of native routing today.
