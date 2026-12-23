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

The adapter checks the exact process, transcript, editor and deadline. It waits during recognized activity, drafts or unknown screens. A local keystroke can still race with a check. If a paste cannot be verified it leaves the editor intact. The durable ledger contains references and outcomes only. No raw terminal data, tool output or older log records are forwarded. The final model reply may itself contain sensitive information.

The visible prompt has a non-secret message reference. Multiline or tabbed text is encoded as a JSON string to avoid control keys. The checked adapter currently defers command-like prefixes, format controls and prompts over 1024 UTF-8 bytes including the reference. Unsupported layouts and hidden or abbreviated pastes cannot establish exact input. The first client must emit the matching user event within three seconds. A missing event yields uncertainty. A later correlated answer establishes receipt in the hub. An interrupted bridge can lose an in-flight reply. Check the original session before any new attempt.

To exercise the supported client locally with synthetic credentials, private temporary homes, isolated tmux servers and a loopback model, run `python3 -IB tests/terminal.py codex claude` from the repository root. This optional exercise requires the installed clients. Use just one client name to run a single exercise. It never targets your working pane.
