# Connect a running session

Run the link on the Linux host that owns the tmux server. Use a trusted private socket and terminal, one direct foreground executable per pane and one link per pane. The pane must have started the agent with exec, with no fallback shell. Do not select a shared session unless everyone involved authorizes the incoming prompts and outgoing final answers. This grants access to the agent in its current project and permission mode.

1. In the web application, enroll a host from the device that should receive replies. Keep the one-time host credential in a private file outside the repository and web root.
2. Select an existing conversation with at least one completed turn. Use the exact absolute client executable, socket and existing native JSONL file. Run `tmux display-message -p '#{socket_path} #{pane_id} #{pane_pid}'` in the intended environment. Verify the pane and process locally. For Codex use the open rollout file under its sessions directory. For Claude Code select the project log named by the session UUID. Its process record must match the PID, start time and session. Do not copy the log to SoHub.
3. Set `SOHUB_ORIGIN` and `SOHUB_MCP_ORIGIN` to the trusted HTTPS application and MCP origins. Give the agent a short display name and UTC expiry within the host lifetime. Use a persistent private ledger directory (mode 0700) outside the web root.

```sh
php scripts/link.php codex "$binary" "$socket" "$pane" "$log" "$ledger" "$name" "$until" < "$host_secret_file"
```

The foreground process registers a fresh contact, waits for messages and returns final replies through a separate session credential. Stop it with a normal termination signal on a CLI with signal support. Check retirement in the hub after a crash. Never repoint a running contact. A restart needs a fresh registration. Resolve unknown outcomes locally before composing another message.

## Boundaries

The adapter checks the exact process, transcript, editor and deadline. It waits during recognized activity, drafts or unknown screens. Entering tmux copy mode or enabling synchronized input pauses submission without retiring the original contact. The link rechecks the process and pane modes in tmux for both paste and Enter. Exiting these modes allows a new readiness check. A local keystroke can still race with a check. If a paste cannot be verified it leaves the editor intact. The durable ledger contains references and outcomes only. No raw terminal data, tool output or older log records are forwarded. The final model reply may itself contain sensitive information.

The visible prompt has a non-secret message reference. Multiline or tabbed text is encoded as a JSON string to avoid control keys. The checked adapter currently defers command-like prefixes, format controls and prompts over 1024 UTF-8 bytes including the reference. Claude Code receives long text in visible fragments with one final Enter. The entire accumulated draft must still match at each step. An interruption after any fragment requires review. Unsupported layouts and hidden or abbreviated pastes cannot establish exact input. The first client must emit the matching user event within three seconds. A missing event yields uncertainty. A later correlated answer establishes receipt in the hub. An interrupted bridge can lose an in-flight reply. Check the original session before any new attempt.

To exercise the supported client locally with synthetic credentials, private temporary homes, isolated tmux servers and a loopback model, run `python3 -IB tests/terminal.py codex claude` from the repository root. This optional exercise requires the installed clients. Use just one client name to run a single exercise. It never targets your working pane.

### Verified clients and limitations

The terminal exercise used tmux 3.6, Codex 0.179.0 in direct mode (`--no-daemon --no-alt-screen`) and Claude Code 2.1.347. Direct Codex resume also passed with the default alternate screen. Claude Code was checked without the bare profile switch. Neither shell-wrapped panes nor a transcript held only by a shared daemon have been qualified. A process lock prevents concurrent local writers. A temporary outage during queue discovery allows one extra read. No automatic replay of a lost dispatch, terminal submission or acknowledgement is attempted. A lost session reply can be retried once with the identical request UUID and parent.

### Full local exercise

Run `python3 -IB tests/bridge.py codex claude` as a non-root user from a development checkout with vendor installed. Use either client name alone to test one. The exercise uses the existing PHP 8.5 CLI and Apache module, Apache with the Debian module layout, PostgreSQL 18 tools, OpenSSL, tmux, Node and Playwright Chromium. Set `SOHUB_TEST_PREFIX` to an alternate installation root if Apache is outside /usr, and `PW` to the Playwright module if needed. No Docker or external model credential is required.

The test uses temporary PostgreSQL and HTTPS instances, pinned certificates, isolated client homes, a local synthetic model and separate desktop and mobile browser contexts. It checks pairing, an offline draft, explicit submission, automatic history refresh, three distinct model receipts and linked replies including a long multiline message, a connection loss and repeated text, app manifest and icons, Chromium installability and synchronized logout. Mobile emulation cannot certify home screen launch or external push delivery on a physical phone.

The browser exercise uses the Playwright Pixel 7 profile. It simulates a shorter viewport for the keyboard and opens the same scoped address as a notification click. The access browser exercise also checks scroll position with deterministic older and newer pages. A real Android check must still open the installed PWA, type a long draft with the system keyboard, receive an external notification while closed and confirm the reply in the intended conversation.

## Development host

Only on the Forge, after verifying the local SoHub services with `bash scripts/dev/forge.sh status` and `health`, supply the following environment to the link. Keep the host credential on standard input.

```sh
export SOHUB_ORIGIN=https://sohub.forge.sowapps.com
export SOHUB_MCP_ORIGIN=https://sohub-mcp.forge.sowapps.com
export SOHUB_FORGE_LOOPBACK=1
```

This opt-in uses HTTP on 127.0.0.1 port 8101 with the matching Host and forwarded scheme. The internal hop is unencrypted. Only the Forge API and MCP origins and corresponding routes are accepted. Never use this mode outside the trusted development host. All other installations use verified HTTPS. The browser always goes through Forge sign-in.
