<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Browser alerts

## One current alert per conversation

The browser uses the contact as the replacement tag, including for a
permission, a reply request and a work update. A current permission takes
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

[Work reports](operations.md) share ordinary message priority, coalescing,
expiry, consent and receipt checks. A later report may replace an earlier
notification. The provider receives only a bodyless wakeup. After checking
the exact delivery again, the server can return a generic `phase` and a
localized description alongside the authorized session name and destination.

| Phase | Report |
| --- | --- |
| `start` | Independent opening or first active report on a GO |
| `progress` | Further running or waiting report on that opening |
| `result` | Completed, failed or cancelled, even directly after GO |

GO alone announces no start. No text, work title, label or percentage goes
into the notification. A tap opens the original view and contact. The large
icon can show a play symbol, three dots or a finish flag. The separate
status badge keeps the plain SH silhouette. Check both on a real device
since the browser and operating system decide which artwork to display.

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
