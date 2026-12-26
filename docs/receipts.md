<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Delivery report

`bash scripts/dev/forge.sh receipts` runs [the report](../scripts/dev/receipts.sql) in a read-only transaction. It returns aggregates only: no names, labels, identifiers or content.

## Transmitted without a direct reply

The population is the same as the `Transmitted, no correlated reply` stage: web messages accepted in the last 24 hours, still in the `transmitted` state, addressed to an exact instance with a live host binding in the same organization. A direct reply is a message that references the input and travels from its target back to its source.

Each message is counted once, in the first matching class. The report counts client starts separately. Withholding is explicit client evidence. Other activity must be later than transmission.

| Class | What was recorded | What it does not show |
|---|---|---|
| Reply withheld | The client explicitly withheld the response, for example after local input or interruption | A failure to deliver the input |
| No transmission time | The state is `transmitted` without dated transmission evidence, so later events cannot be ordered | Anything about later events |
| Reply to a later input | The session replied to a later web input of the same stream: same organization, source, target and target instance | That the earlier input was read, merged into the same turn or answered |
| Uncorrelated session activity | The same session sent a non-silent message to the same source, or its latest observation for the same instance is working, thinking, permission or question | That the activity concerns this input |
| No later evidence | None of the above | That the input was lost, ignored or not received |

Each row gives the class, the message count, then the median and maximum age in seconds since acceptance. An empty class has no row.

## Reading the result

- Transmission is host evidence only. No class is a receipt, and the report changes no delivery state.
- Clients may handle several inputs in one turn. The report cannot tell whether they did.
- Never resend because of a class. A message may already have had an effect in the terminal.
- Silent observations (local input, progress, imported history) are ignored because they may be older than their registration. A live final answer is dated when the server records it, which can follow the event.
- Activity keeps only the latest observation per session. An idle session may have worked earlier. Its time comes from the host clock, while transmission uses the server clock.
- A replaced or withdrawn binding leaves the population. Its messages are not reassigned to a new instance.

## Check

On a disposable database: `SOHUB_TEST_DSN=pgsql:... php tests/access/receipt-report.php`.
