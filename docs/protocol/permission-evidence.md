<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Terminal permission evidence

## Read from the paired terminal client

After confirming the current route, call `sohub_status` again with `permission_for` set to the exact paired contact. This optional request returns a JSON object with a single `permission` field. The relay checks the client process and the live server binding. The local reader checks the socket, process, contact and route receipt again before returning data. An unavailable check returns no diagnostic.

The value is null if no reliable claim remains. Otherwise it gives the latest claim time in Unix milliseconds (`at_ms`), numeric choice, attempted key, signal result, observation and report status. Missing stages stay null. Report the timestamp and limits of evidence. A subsequent offer might look the same. Never infer persistence, execution or permission to repeat input.

The relay hashes the contact, client and native thread to select the same conversation after a reconnect. Only events from the original occurrence, lease and ticket contribute to a decision. A new transcript, a different client or an old journal without that binding does not qualify. No transcript path, digest, prompt, option text or identifier leaves the local journal in this result. This feature requires an updated local bridge and terminal relay. There is no terminal evidence on a standalone channel.

## Operator diagnostics

[Protocol](permission.md) · [Client exercises](../clients.md#permission-lifetime--30-december-2026)

For the paired host, look in its private ledger for `permission-<contact UUID>.jsonl`. A managed link uses the profile's `ledger` directory. Only the local host account should inspect this file. Keep it private with the rest of the profile. Never attach a ledger, log or raw terminal capture to a public report.

Read in file order. Timestamps are Unix milliseconds. Elapsed milliseconds refer to the first observation on this relay instance. Group by instance hash and occurrence. The driver UUID identifies one observation and the phone has a separate identifier. The ticket digest correlates the claim without retaining the original token. Neither can answer a prompt.

| Observation | Evidence and limits |
| --- | --- |
| `different_menu` | Two observations show a menu with different text or options. |
| `identical_menu` | A stable menu has the original appearance. Its identity remains uncertain. |
| `successor_menu` | A matching native tool result followed by a distinct call ID for the same tool explains the identical display. This also happens after refusals. |
| `offered` | Recognized locally. The phone may not have received it. |
| `claimed` | The relay obtained the exact choice once. No key is implied. |
| `key_attempt` | The terminal adapter selected the digit for its final checks. |
| `tmux_accepted` | The guarded send returned success for that key. The client can still be waiting. |
| `tmux_refused`, `not_sent` | A check prevented sending. Reinspect the current menu. |
| `tmux_unknown`, `unconfirmed` | Do not infer success or repeat a press. Compare the live terminal. |
| `editor_observed` | The native editor was observed after sending. It does not prove execution or a saved grant. |
| `reported`, `report_lost` | Receipt transport to the hub succeeded or is uncertain. This says nothing about display on a phone. |
| `same_observation` | A fresh read matched the prior screen. Only a separate `claimed` event proves a local claim. An identical next menu can look the same. No key is repeated. |
| `withdrawn` | The relay retired the local offer. It has no valid sample now. |
| `observation_lost` | A read failed. A transient frame failure on a verified target skips the poll without withdrawing or renewing the offer. An invalid target still requires withdrawal. Repeated consecutive gaps produce one event. |
| `withdrawal_acknowledged`, `withdrawal_lost`, `expired` | The hub replied with an empty decision, the result was uncertain, or the offer was outdated. None proves what the phone displays. |

For an identical MCP menu the adapter examines at most 64 KiB on each side of the press in the same live turn. Ignore unrelated metadata. A missing result, a different tool, adjacent parallel calls or an unsupported format cannot establish succession. All three menu observations leave the effect uncertain. A poll loss or a visible menu after the decision prompts a fresh local inspection and a new offer. Never reuse an earlier ticket or answer.

The journal also separates observation loss, changed or withdrawn menus, polling failures, expired prompts and invalid decisions. The writer replaces a private file with up to 128 recent events per contact. Discard history with the private ledger. This is bounded diagnostic evidence, not an archival record. A crash, unsafe destination or lost write can leave a gap. A failed poll can rotate the offer even if the screen looks the same. Repeated outages can therefore shorten the available history. A write failure reports a generic warning and cannot cause an extra press. Prompt text, arbitrary keys, file paths, arguments, credentials, exception details, terminal contents and raw tickets are excluded. Never reconstruct a missing event from a later one.

Run `php tests/permission.php` and `php tests/permission-trace.php` on a prepared checkout for the in-memory channel and private journal. Run `bash scripts/dev/checks.sh permission` on the committed branch for disposable Codex and Claude prompts. Compare observations with the local fixture's received calls, including a refusal and a different tool after an accepted request. Never test on a person's live approval dialog.
