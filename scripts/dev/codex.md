# Codex client notes

On 26 December 2026, an optional session lookup requested additional authority and stopped the turn. Use the [fixed preflight](README.md#unattended-diagnostics) and current delivery evidence first. The installed policy reader reports a local prefix match, prompt, refusal or no match. It cannot certify the runtime, inspect every managed restriction or grant project scope. Do not retry an optional lookup interactively. Keep the foreground terminal available. See [the real permission exercise](../../docs/protocol/cancel.md).

Verified on Codex CLI 0.179.0 on 22 December 2026. Recheck the installed version, available tools and generated schema after upgrades. A missing command in the tool list or top-level CLI help is inconclusive.

## Shared allowance

1. Use `python3 -IB scripts/dev/usage.py` during the plan. It reports the bound session's token counters and observed shared allowance. Cached input is included in input. A reading can be stale.
2. Check the live account through `/usage` or the local app server. One reset can cover multiple sessions on the same account, workspace and allowance. Agree on a single operator or supervising session. A quota change cannot prove which session caused it.
3. A redemption requires explicit current authorization. Record the permitted number, threshold and owner privately. Never purchase credits or infer permission from this document. Keep resumable checkpoints. A running session can still stop before the next observation.
4. If the interface is unavailable, see [OpenAI's reset instructions](https://help.openai.com/en/articles/20001498-how-resets-work-in-codex). Manual fallback is `/usage` → `Redeem reset` or the usage settings. Avoid concurrent attempts.

## Local app server

Inspect the installed protocol with `codex app-server generate-json-schema --experimental --out <private-directory>`. Use a separate `codex app-server --listen stdio://` process under the authorized account. Initialize it with `initialize`, then send `initialized`. Do not send input to another terminal. Keep raw account responses, credit IDs and attempt IDs private. No account secrets need to be read from disk.

- Read `account/rateLimits/read`. Check the active limit, window, used percentage, available count and matching available credit type. Read access was verified. A read-only filesystem prevented startup inside the development sandbox. Use the approved execution path when necessary.
- Only if authorized and the threshold is reached, read again, persist one unique idempotency key before the call, and use `account/rateLimitResetCredit/consume` with that key and the intended credit ID. A local exclusive attempt record prevents a second supervisor run from repeating the action.
- Inspect `outcome` and recheck usage. `reset` and `alreadyRedeemed` indicate a completed reset. `nothingToReset` and `noCredit` do not. On an uncertain result, inspect history and counters before any further action. Never generate a new key to retry the same attempt.

## Terminal delivery

On 23 December 2026 the isolated 0.179.0 exercise passed with a direct foreground executable and an already opened rollout file. It also passed after `codex resume --no-daemon --sandbox read-only --no-alt-screen <id>` on a disposable thread. Direct resume also works with the default alternate screen. A disposable default daemon failed inside the sandbox and started successfully outside it. In this mode the interactive process did not hold the rollout file. A file in the correct home directory cannot establish which of several terminals owns it. Use direct mode for a new dedicated connection or an explicitly authorized resume. The link deliberately requires a verifiable process and transcript. Do not silently switch a working client, relaunch it or write to an unrelated shell. Recheck the [terminal and browser exercises](../../docs/link.md) after an upgrade.

## Session tools

The [launcher](adp.py) configures the session bridge and [scoped client defaults](../../docs/clients.md#managed-tool-access) at startup. Codex CLI 0.180.0 respects per-tool prompts with a server default. A command-line per-tool override would replace them. Use the [session procedure](../../docs/agent.md#session-tools) when rejoining an existing terminal. Verify both clients with [the local launch test](../../tests/mcp-launch.py).

The bridge needs the paired foreground client as its closest client ancestor. A Codex daemon hosting MCP servers is refused. Use the direct mode described above. Run `python3 -IB tests/test_mcp_client.py` for the offline checks. A new Codex conversation opened inside the same process is not detected by the bridge: keep the paired conversation selected.

### One-shot call and native checks

A session without the native tools uses `python3 -IB scripts/dev/sohub-mcp.py call FILE`, described in [the agent guide](../../docs/agent.md#one-shot-call-without-native-tools). The checks below are still to be run on the installed Codex and Claude versions. Offline tests replace the publisher and do not prove them. Record the version, date and result of each.

In the AP development rehearsal Codex 0.179.0 and Claude Code 2.1.358 each received one idle peer hint after a renewed session with an isolated model. The two clients encode task boundaries differently. The relay uses the Codex root turn and the Claude transcript chain. A Claude background notification can start another turn automatically. After a private hint, malformed transcript record or truncated import, a background completion lacking reliable authorship stays out of automatic mobile sharing. See [the filtering examples](../../tests/feed.php) and [agent guidance](../../docs/agent.md). No provider subscription or phone receipt was tested by these fixtures.

For a configured supervisor binding, the operator launches from an interactive terminal with `python3 -IB scripts/dev/adp.py codex` or `python3 -IB scripts/dev/adp.py claude` (see [the development helpers](README.md)). Codex needs direct mode, not the daemon. An already running pane keeps its configuration. Opening the standby client does not transfer authority.

| Check | Codex | Claude |
| --- | --- | --- |
| Native server listed | `/mcp` shows `sohub_session` | `/mcp` shows `sohub-session` |
| Native read | `sohub_status` names the paired contact | same |
| One-shot read | `call` with `sohub_status` run by the session's command tool, exit 0 | same, from the Bash tool |
| Routing and update | authorized `sohub_route`, then one `sohub_post` received once on the phone | same |
| Denial: input | the file at mode 0644 exits 2 | same |
| Denial: caller | the call from a nested `codex` or `claude` process is refused, exit 1 | same |
| Denial: permission | a declined command or sandbox refusal sends nothing and is not worked around | same |

For Codex, also confirm that the command tool runs under the foreground process and keeps `CODEX_THREAD_ID`, and note whether the sandbox needs an approval for `/proc` or the local socket. Use a disposable session for denial checks, never a live operator pane. Do not send test messages without authorization.

## Terminal guidance

On the isolated 0.179.0 client, Enter during work can display a pending message before the native log records it. Tab offers ordinary queueing. Never send Escape to force an interruption or clear a draft. The phone guidance fixture compares both native turn identifiers and checks the quoted reply. A rendered queue entry alone cannot authorize exporting the final answer. Check both direct tmux and Bash child layouts after a client upgrade.

## Unattended checks

A local approval prompt can suspend the supervisor without generating a chat message. Use a single scoped invocation for each supported exercise. Shell substitutions and compound commands can require separate approval even when individual programs are allowed. A signal exit such as 143 is insufficient to diagnose a missing permission. Check the test logs and process isolation before changing the execution context. Avoid interactive fallbacks during unattended work. Never interpret elapsed time or a terminal screenshot as approval.


## Follow-ups and delegation · 24 December 2026

See the [versioned compatibility record](../../docs/clients.md) for foreground Bash, direct children, visible queue boundaries and client-specific turn scheduling. A valid delegated child can keep a separate rollout open in the parent. Pin the root in both the adapter and the diagnostic. A malformed record still requires review. The local app server schema and terminal exercise cover different interfaces. Repeat both after upgrades.

For independent Claude review, verify subscription-only limits through [the development helper](README.md) on each assignment. A missing usage payload leaves capacity unknown. Use foreground execution on an ephemeral runner. A detached tmux server can disappear while a running marker remains. Verify completion and actual counters before counting the review.

### Terminal width and handover

For CLI 0.179.0 with tmux 3.6, see the [client findings](../../docs/clients.md). Run `bash scripts/dev/checks.sh terminal` for the final-column boundary and `bash scripts/dev/checks.sh codex` for supervised answers and queued image recovery. Use the paired routing check before an explicit MCP start. Never test a key sequence on a live operator pane.

For an approved mobile task, follow [the agent guide](../../docs/agent.md). A successful `start` can precede the final answer by many minutes. Preserve the request key across an uncertain response. When another phone message appears in the native queue, keep its pending checkpoint through a controller replacement. A running turn, queued item, started message and correlated answer are four different observations. Record each separately. See [the editor checks](../../docs/clients.md#24-december-2026--interrupted-editor-input).
