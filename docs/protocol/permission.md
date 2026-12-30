<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# One decision on a live terminal permission

The authenticated owner of the [paired terminal](cancel.md) can choose an option currently offered by the native client. The host must recognize the complete prompt, preserve the displayed scope of every option and verify the same terminal immediately before input. Only the native client interprets a choice or persists a rule. The server cannot invent a duration, grant, key or default. An activity alert, a chat message, a plan GO and automatic cancellation give no authority to choose.

This exchange trusts the host adapter, server and authenticated browser. It provides no independent proof of a physical gesture or separate [high-trust signature](../remote-approval.md). The host supplies sensitive text. The operator should consider the exact command, tool and rule shown before choosing.

## Browser

The browser uses the current login and matching X-SoHub-View. Only a direct owner with the original phone source, organization, actor and live contact, send, history and configuration rights qualifies. Writes also require the same origin. Responses are private and non-cacheable. Requests reject query strings, duplicate or extra fields and non-JSON writes.

| Request | Result |
| --- | --- |
| GET /app/terminal-permission/{contact} | 200 with {"prompt":null} or {"prompt":{"id":"…","text":"…","choices":[{"id":1,"label":"…"},{"id":3,"label":"…"}]}} |
| POST /app/terminal-permission/{contact} with {"prompt":"…","choice":3} | 202 with {"ticket":"…","state":"pending"} for one offered integer |
| GET /app/terminal-permission/result/{ticket} | 200 with {"state":"pending"}, answered, failed or unknown, only for the requesting view |

Use the opaque UUID from the current browser response. A stale UUID, another view’s ticket, absent option, double submission or lost binding returns 404. Lost authentication or view ownership can return 403. Malformed input returns 400. A failed submission or a lost receipt never authorizes a retry. Refresh the displayed request before any new human decision.

Visibility loss, a stale activity sample and a failed read suspend the view. A later successful read may enable input for the same contact, visit, UUID, command and ordered options. A new UUID starts a new decision with nothing selected. An interrupted preflight never resumes a write. After a POST only a ticket lookup can establish delivery. A client receipt does not establish command execution.

## Host

The paired host uses its bearer credential. A regular [control poll](cancel.md) establishes the current contact, instance, client and process link. A missed ten-second heartbeat or a change to any of them invalidates all earlier phone decisions, including after a switch back to the original link.

| Request | Result |
| --- | --- |
| POST /api/v1/terminal-permission/{contact} with {"link":"…","prompt":{"id":"…","text":"…","choices":[{"id":1,"label":"…"},{"id":3,"label":"…"}]}} | 200 with {"decision":null} or {"decision":{"ticket":"…","prompt":"…","choice":3}} |
| Same route with {"link":"…","prompt":null} when the prompt disappears | Clears the live occurrence. A completed ticket remains readable for its short lifetime. |
| POST /api/v1/terminal-permission/result/{ticket} with {"link":"…","state":"answered"} | 200 with {"ok":true} once. The only other accepted states are failed and unknown. |

After tmux accepts the input, a host reporting `unknown` may include an `observation` string. The only accepted values are `different` for another menu, `identical` for unchanged text and options without proof of a new occurrence, and `successor` when client evidence confirms a new occurrence with the same text and options. None confirms the outcome of the selection. Omit the field when evidence is unavailable. Explicit null, extra fields and observations on other states are invalid.

The requesting view then receives, for example, `{"state":"unknown","observation":"identical"}`. State-only reports and missing receipts keep the original state-only response. The observation follows the ticket's access checks and expiry. It carries no terminal content or keystrokes.

The driver assigns a fresh lowercase UUID per occurrence and announces it only while visible. A returned decision identifies the driver UUID. The browser has a separate random UUID. Text is limited to 8192 UTF-8 bytes with LF allowed. Each label is at most 512 bytes. A native line wrap in a label uses LF followed by four spaces, so a wrap within a path cannot become an invented space. Both require visible text without other control or format characters. Supply two to nine options with distinct integer IDs from 1 to 9, in display order. Omit the entire prompt if its scope or choices cannot be represented faithfully. An MCP summary may shorten the tool arguments. Preserve the client’s truncation marks and require the complete server, tool and permission scope.

An unclaimed observation expires after ten seconds without renewal. A selection expires within eight seconds and no later than its observation. A renewed observation after expiry has a new phone UUID and requires another human decision. HTTP 409 retires an unclaimed occurrence after changed content or lost authority. Re-observe the terminal before assigning a new driver UUID. A claimed choice never returns a second time. Recheck the local identity, freshness and complete prompt before acting. A receipt is due within five seconds of claim. Report answered only for verified native acceptance, failed for a known refusal before input and unknown for an uncertain effect. A missing receipt after claim becomes unknown. Neither answered nor a vanished prompt proves that a command completed or a lasting rule took effect.

## Storage and verification

When a frame read fails on a still-current live target the relay skips that poll. It cannot renew, claim or press from a cached frame. The existing server lease continues to run. The next complete sample has to pass identity, turn and fingerprint checks. A confirmed absence or a lost binding withdraws the menu. A post-claim read failure never retries a choice.

The [delayed-read fixture](../../tests/permission-load.php) renders a frame while the same loop encounters repeated incomplete observations. It verifies immediate recovery on a matching sample and refusal on a replacement. The [mobile scenario](../../tests/bridge.cjs) measures frame display and refusal latency separately with a queued message and real isolated clients. These samples exclude public network and device scheduling delays.

The [local permission journal](permission-evidence.md) keeps transport evidence in the host's private ledger. It contains neither prompts nor credential material and does not authorize answers.

Apply migrations through 075 before starting the updated server and worker, then update the host relay. The new server writes the observation column even on a state-only receipt. The worker clears expired text and choices on its five-second cleanup cycle. The server clears them immediately on claim, withdrawal or replacement. The unlogged table retains opaque ticket metadata for up to sixty seconds after deadline plus cleanup delay. The live control also remembers its last claimed driver UUID to prevent re-offering an uncertain choice after ticket cleanup. The project backup omits both tables’ data. The permission exchange adds no message, audit payload, notification body or application log containing the prompt.

Run php tests/access.php --window on a disposable migrated database. The [permission cases](../../tests/access/permission.php) exercise replacement of the injected port, ownership, a non-contiguous choice, invalid payloads, stale requests, one claim, withdrawal, denial after resynchronization, receipt loss and disposal. Native-client recognition and rule persistence need separate driver tests.
