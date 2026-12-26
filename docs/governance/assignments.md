# Isolated assignments

`scripts/dev/assignments.py` lists the isolated checkouts under `local/assignments` and prepares one for delegated Codex work. It deletes nothing, commits nothing and accepts no result. Claude assignments are still run with [the Claude helper](../../scripts/dev/README.md#isolated-claude-assignments).

## Status

Run `python3 -IB scripts/dev/assignments.py list` from the primary checkout. The JSON output carries a format `version`, currently 1.

| Field | Meaning |
| --- | --- |
| `name` | Assignment name |
| `client` | `claude`, `codex` or `unknown`. A record without a client comes from the Claude helper |
| `state` | Recorded state, with a `running` marker checked against the process. Unrecognized values show as `unknown` |
| `unfinished` | True for every state except `review`. `review` still needs inspection |
| `seconds` | Recorded duration, or null |
| `denied` | Recorded count of denied permissions, or null when unknown |
| `vendor_bytes` | Size of `work/vendor`, rebuildable with Composer. Null when it cannot be measured |

`skipped` counts symlinks and directories with an unexpected name. Symlinks are not followed. Briefs, reports, paths and other free text are never printed. The size is information only: removing a cache is a separate decision, after checking that no client uses the checkout.

## Prepare Codex work

Store the brief in `local/assignments/NAME.txt`, then run `python3 -IB scripts/dev/assignments.py prepare NAME` from the holder's native process. It requires an active plan with `agents` in its scope, checked by [the authority script](../../scripts/dev/authority.py).

The result is a clone of the committed HEAD in `local/assignments/NAME/work`, on branch `job/NAME`, without any remote. Uncommitted changes are not included. No client is started, and no credential, supervision record or user Git setting is copied.

The clone separates Git data. It is not a sandbox: a client started there under the same account can still reach other files. Restrict its writes to the clone with the client's own controls. Do not give it the supervision directory.

A prepared Codex record stays `prepared`: this tool does not observe the delegated client, so duration and denials remain unknown. Inspect the diff and run the tests before any manual integration. A `failed` preparation is kept for inspection. Choose a new name to retry.

## Checks

Run `python3 -IB tests/test_assignments.py`. It uses temporary directories and a local Git repository, without a client, account or network.
