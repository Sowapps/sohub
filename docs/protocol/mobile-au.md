<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Mobile receipts, actions and temporary images

## Receipt negotiation

The shared device inbox (`messages.inbox.v1`, `scope=all`) returns the newest authorized page in chronological order. A contact-specific poll keeps the original queue order. A client seeing `receipt_limit: 5` can add up to four `{delivery_id, expected_revision}` entries to `input.following` on `messages.receive.v1`. The usual head, expected revision and request ID remain mandatory. One presentation applies to the whole group. A missing limit means one delivery per request.

Receipt is atomic. Recheck each revision and grant in delivery ID order. A stale tail leaves the entire group unchanged. The phone prioritizes the last five pending envelopes of the open thread on that page, then reads authorized history. Inbox text cannot stand in for that read. Only an active view may mark the rendered rows opened in the background. On a conflict, retry exact visible openings individually under the same visibility guards. Refresh the authoritative unread count after the race. Never clear a badge from a refusal.

## Actions

An ordinary text message can carry the [action group](../agent.md#questions-plans-and-downloads) in `content.actions`. It remains searchable in interactions. Every layout uses the same destination checks and message identity. Only deliberate activation opens a new destination. A URL does not invoke a host operation. The server never fetches it. Keep message text readable if the client ignores the group. For external files, the destination controls the response headers. A mobile browser may require sign-in before downloading.

The terminal MCP adapter accepts a declared group of links for up to 24 hours, matching plans and named actions. A simple update or question keeps the five-minute limit. Expiry never extends approval. Late delivery can recover a download or show a closed decision without issuing another alert. The inbox and directory share a sender prefilter. A directory count cannot authorize a receipt.

## Reading code and Codex previews

The [message reader](../../web/messages.js) displays fenced code with the declared language and a **Copy** button above the lines. A missing or invalid language label displays **Code**. The button copies only the lines inside that block, preserving indentation. A successful copy updates the button and announces confirmation. If the clipboard refuses, the reader selects the code for manual copying. Wide code scrolls inside its block. Neither the header nor its feedback enters formatted copies or conversation excerpts.

Codex may include a presentation in ordinary text, delimited by U+E200, `genui`, U+E202, a JSON object and U+E201. The formatted reader shows a localized unavailable-preview notice. A `display_automation` object with an `Automation_` identifier receives a specific description. This identifies the type of preview only. It never schedules a job, confirms an automation, makes a request or creates an action. Labels, URLs and identifiers from the payload remain outside the notice.

Ordinary JSON, inline code and fenced examples remain literal. **Show plain text** and **Copy Markdown source** preserve the original message, including any delimiters. The [browser checks](../../tests/access/messages.cjs) cover these distinctions, clipboard refusal and the narrow layout.

## External links in messages

Use **Open in browser** beside an ordinary external link for one visit. **Open links in the browser** in personal settings applies this choice to subsequent taps. The browser stores only the switch for the signed-in person on this device. Both options require a deliberate tap or keyboard activation. A message on its own cannot trigger a request.

The web client passes the complete eligible HTTP or HTTPS destination to the Android adapter, including a simple section anchor. Same-host navigation, sign-in routes, recognized credential parameters, protected downloads and structured actions keep their normal handling. An accepted handoff confirms only the request. When the adapter is missing or refuses, SoHub requests a new tab without an opener or referrer. The browser and operating system decide what opens.

The [launcher](../../android/app/src/main/java/com/sowapps/sohub/LaunchRecovery.java) looks up the default or sole eligible browser using an unrelated HTTPS address, without making a network request. Only the trusted Android launch passes the package name in its fragment. The [web adapter](../../web/phone.js) keeps this hint in the tab and requires an active gesture to request an [Android intent](https://developer.chrome.com/docs/android/intents) with the original web destination as fallback. No speech process is required to open links.

The `links` browser exercise checks both gestures, separate users, refused destinations and fallback using a simulated adapter. [Dispatch checks](../../tests/browser-handoff.cjs) inspect the actual URI without launching another app. Check the external browser separately on an installed device, including a URL with a section anchor and return to the same conversation.

## Terminal images

The [cancellation](cancel.md) and image paths are independent. Six seconds of fresh unknown observations enable one hint on a live session. An authorized open view requests it. One transactional claim survives reconnects and competing views. The host response header uses `auto/UUID` for automatic requests and the original UUID for manual ones. A host must check the rendered frame is still unknown before sending an automatic image. The prefix never enters the upload URL. An older host that only recognizes UUIDs ignores automatic tickets.

Eight seconds of fresh recognized activity or a new instance restores eligibility. Copy mode, silence, brief changes and network loss cannot restore it. Manual capture remains available separately. The private automatic picture expires locally after ten minutes. A suspended application purges it on return, and the menu and viewer check expiry again before export. A deliberate download is outside this retention policy.

## Regression checks

Run the [release matrix](../../scripts/dev/README.md) with disposable test data. See the [acceptance table](../governance/releases.md#au--v120-r13-development-candidate--26-december). Keep the real phone trial separate from synthetic latency and browser download fixtures.
