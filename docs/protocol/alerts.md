<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Browser alerts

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
  announced to this subscription is still eligible. A regular message wake is separate. A cleared intervention cannot reopen another alert. The browser uses distinct notification tags for ordinary messages and interventions. After signing in again check notification consent on this device.
