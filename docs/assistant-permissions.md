# Local SoHub session permissions

The [administrator installer](../scripts/dev/mcp-install.py) is an optional
alternative to the manual merge in the [complete profile](../scripts/dev/README.md#complete-session-tool-profile).
The usual launcher keeps its smaller set. This selection includes file transfers,
peer messages and task claims for the exact reviewed inventory. It grants no
shell access, other server permission, future tool name or project approval.

Use the target account and its dedicated trusted profile. Stop editors and
the client before writing. Run from the permanent installation. Check the
client version and server identity separately. Claude requires the trusted
launcher to bind `sohub-session`. Never reuse this permission profile with
untrusted projects or another bridge of that name.

1. Preview with `python3 -IB scripts/dev/mcp-install.py install codex` or
   substitute `claude`. Check the path and exact additions. Codex uses
   `CODEX_HOME/config.toml`, defaulting to `~/.codex/config.toml`, and appends
   the pinned transport and tool settings. Partial server blocks require
   manual review. Claude adds named allow entries to
   `CLAUDE_CONFIG_DIR/settings.json`, normally `~/.claude/settings.json`.
   JSON formatting can change. Known restrictions stop installation.
2. With explicit authority repeat the same command with the displayed
   `--confirm` argument. Keep the hidden sibling backup private. It contains
   the original settings. Run the linked storage and live checks after restart.
3. Preview rollback with `python3 -IB scripts/dev/mcp-install.py restore codex`
   or the Claude equivalent. Confirm that specific preview to restore the
   original bytes and mode, or remove a file created by the installer.
   Verify again after restart.

If interrupted, preserve both files and preview restoration. Unexpected edits
require manual reconciliation. The directory lock coordinates installers only.
Keep other writers stopped. No local file comparison proves the effective
runtime policy. [Isolated tests](../tests/mcp-install.py) use disposable profiles.
