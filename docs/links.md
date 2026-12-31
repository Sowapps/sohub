<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Scoped development links

## Managed local profiles

For an existing, locally paired lead, set the private launcher selection described below. Run
`python3 -IB scripts/dev/links.py follow NAME` once per approved profile, then check the guard.
Each client keeps its own binding. A profile follows only its own project selection
in `local/supervisor/holder` with that exact client and thread. The host checks a private
snapshot of its scope and transcript identity, the common launcher's foreground client,
the explicit resume and its live conversation. A checkpoint takes precedence.
Without one, the guard may ask only for a continuation of an already authorized thread.
An unknown thread, changed source, missing local pairing policy or absent owner is refused.
An older peer grant never moves. An explicit `stop NAME` disables following.
Check both clients, a switched owner and a changed process with `python3 -IB tests/links.py`.
The sharing check also exercises the continuation-only host command with an isolated database.

On installations with local pairing enabled, a restarted relay keeps the latest
sharing mode, detail and catch-up depth of its own closed thread. First use
still starts in explicit mode. The pending continuation is single-use. The
server checks ownership, device, grants, name and thread again at registration.
A different thread or a missing grant gets no transcript access. The old
address stays closed. A completed on-demand check remains consumed until an
explicit refresh. Existing sessions are never changed by the migration.
Run `bash scripts/dev/checks.sh sharing` for spontaneous replies, withdrawal,
duplicate registration and unread counts after a restart.

The common launcher owns the user terminal. SoHub owns only the connector. From the project root, `forge agent where ADP` reports the session, socket, pane and foreground process. Keep a private 0600 `launcher.json` alongside a managed profile with `root` set to the absolute project directory and `code` to the approved agent code. The guard checks the expected project, owner, socket, process, transcript and original conversation before adopting a replacement. For a profile without a launcher it requires the original terminal server. Multiple matches, a live predecessor, another transcript or a Claude fork stop adoption. A deliberate stop clears the volatile recovery state. A technical restart keeps the original routing and never replays input. Only an explicit resume unarchives a thread. Test with `tests/links.py` and `tests/driver.py`.

Without a configured local source, registration uses the device approval flow below. A deployment owner can set `SOHUB_LOCAL_PAIRING_SOURCE` to the designated source contact in the private development environment. The local thread offer then requires a unique active owner context, membership and enrollment rights for the matching actor and organization. The ordinary registry enforces device and access limits. Existing threads require a valid previous pairing. Other sources, inactive accounts, conflicting threads and revoked grants are refused. Unset the variable and recreate the web service to return to manual enrollment. Review previously granted links separately. Remote connectors still require their own enrollment. Check `tests/offers.php` and the WSL guide in [remote.md](remote.md).

On a lost acknowledgement response the host can retry the identical proof once immediately, without dispatching or typing a second time. Repeated loss remains unconfirmed. See `tests/machine.php`.

`scripts/dev/links.py` manages several independent Codex or Claude Code sessions, each running in its own tmux pane. It is separate from `forge-link.py` and its `local/forge/link.conf`, and uses the same Compose service and environment. Each profile has its own configuration, ledger, private log and dedicated tmux controller. A pipe from `scripts/offer.php` to `scripts/link.php` carries the one-time host credential. Python never receives it.

By default, start the client yourself and describe it in a profile. An optional [folder declaration](#folder-agents) lets its owner request the project's common launcher from Messages. The relay controller still reads only process and terminal metadata. `scripts/link.php` enforces the exact executable process, the pinned transcript and editor safety.

## Folder agents

The development guard can advertise up to 32 agents on its own host. It needs the existing private enrollment directory, a deployed `scripts/agents.php` and the [managed links guard](#managed-local-profiles) running the updated code. A project folder is a direct sibling of this checkout. Only a project whose owner has approved its wrapper for unattended launch is eligible. Review that wrapper, its dependencies, the default conversation and its use of `forge agent start CODE -- …` without any arguments from Messages. Pin the reviewed wrapper with `sha256sum scripts/dev/adp.sh` in the relevant project. A change requires another review.

Place an array in private `local/forge/agents.json` with mode 0600. The links directory and its parent use 0700. Use the existing actor, organization and owner device source contact IDs. Keep this file and those identifiers off the public repository.

```json
[{
  "root": "studio",
  "code": "ADP",
  "sha256": "REVIEWED_WRAPPER_DIGEST",
  "server": "Workshop",
  "project": "Studio",
  "label": "Studio Codex",
  "actor": "ACCOUNT_UUID",
  "org": "ORGANIZATION_UUID",
  "source": "OWNER_SOURCE_UUID",
  "profile": "studio"
}]
```

`root` uses the same short slug syntax as a [profile](#profile). The code uses up to 20 uppercase letters, digits, underscores or hyphens. The sole entry point is `scripts/dev/<lowercase code>.sh` in that project. The guard checks ownership, permissions and the digest again before executing the wrapper with Bash, no arguments and no terminal. It accepts no commands, arguments or paths from the phone. Keep server and folder labels unique per project and use one name per agent in the folder.

Omit `profile` for terminal-only access. To follow an existing chat, supply the matching managed profile name and its `launcher.json`. Its actor, organization, labels, project and code must agree. The usual guard continues recovery on its regular pass. Only the exact active endpoint, thread, owner source, current grants and a recent activity observation enable **Open**. A launch never grants access, creates an enrollment or changes filing. A deliberate stop still needs the ordinary link procedure.

In Messages, expand Server and folder, select both values and choose **Start** for a stopped agent. A second press on the same observation cannot create another request. The guard checks identity again and consumes the request before invoking the wrapper. A changed declaration, a stale observation, another source or a lost grant blocks the launch. A running terminal never accepts a launch request. Wait for its verified connection, then choose **Open**. If the link is missing, verify the existing profile and its authorization on the host. **Check** only refreshes status.

An unreadable profile disables its own entry. An invalid or ambiguous declaration file still blocks processing. If the guard stops reporting for a minute, Messages marks the server unreachable. Only the owner's previous labels remain visible. Expired buttons and pending requests cannot launch an agent after recovery. After a lost receipt inspect the latest status before deciding again. A failed start requires a new stopped observation before retrying. To withdraw all entries, publish an empty array and check that the options disappear.

Run `bash scripts/dev/checks.sh offers` for the HTTP and isolated wrapper exercises. Run the browser check with `SOHUB_BROWSER_ONLY=locations` for filtering, duplicate presses, expired observations, [read-only states](design/agents-status-r28.html) and chat selection. These checks use a substitute launcher and never prove a real cross-project launch.

### Foreground and background exercises

The same directory can host two isolated [process controllers](../tests/folder-hosts.py). Each test declaration pins one mode and a reviewed wrapper. The guard accepts a controller only for its private declaration digest. The installed guard has no such controllers. A missing controller makes the entry unavailable and cannot invoke the ordinary wrapper. Keep the existing declarations above for managed links.

When `GET /app/agents` includes `actions` on a row, use only those choices. An empty list offers no control. The original start and open behavior remains available on rows without this field. Send the observation ID, one space and one action as plain text to `POST /app/agents`. Use the same authenticated owner, view and origin as for the original start. Each action also requires session configuration rights.

| Action | Required observation | Result |
| --- | --- | --- |
| `join` | Running foreground process, history permission and a recent authorized contact matching the exact instance and thread | HTTP 200 returns the contact for the existing viewer. Terminal access remains independently checked. |
| `background` | Stopped background entry without a previous run | HTTP 204 accepts one start. |
| `stop` | Running background process | HTTP 204 accepts a stop for this run alone. |
| `restart` | Confirmed exit of the previous background run | HTTP 204 accepts one replacement with a new run identity. |

Read status again to confirm each effect. The guard consumes at most one pending request per pass and verifies the caller again. A repeated press or lost response cannot repeat the effect. A changed declaration, instance, observation or permission cancels the pending action. The host checks the same run again at execution. A reported outage disables only that host on the first observation. Loss of the entire guard still uses the one-minute lease. Recovery requires a fresh observation and request.

The [HTTP exercise](../tests/access/folder-lifecycle.php) runs with the isolated database in `bash scripts/dev/checks.sh offers`. It includes the CLI exchange and two child processes in separate local directories. The [substitution test](../tests/folder-agents.py) also changes a run during a claim. This covers one guard, a simulated pair of hosts and an authorized conversation. Distributed selection, physical remote hosts and live terminal input remain outside this exercise.

## Profile

Create `local/forge/links/NAME/config.json`. `NAME` is 1 to 32 lowercase letters, digits or hyphens. It must not start or end with a hyphen. All of the following are required:

- `local/forge`, `local/forge/links` and `NAME` must be real directories (no symlinks) owned by you, with no group or other access (use 0700).
- `config.json` must be a regular file, not a symlink, owned by you, with mode exactly 0600.

```json
{
  "client": "codex",
  "binary": "/absolute/resolved/path/to/codex",
  "bash_child": false,
  "socket": "/absolute/path/to/tmux/socket",
  "pane": "%3",
  "log": "/absolute/path/to/rollout-...-THREAD_UUID.jsonl",
  "actor": "ACCOUNT_UUID",
  "org": "ORGANIZATION_UUID",
  "label": "Session name",
  "until": 1893456000,
  "server": "Server label",
  "project": "Project label"
}
```

Unknown or mistyped fields are refused. The checks are:

- `client` is `codex` or `claude`.
- `binary` is absolute, fully resolved, executable and not group or world writable. Its name is the client name. Claude may use a `MAJOR.MINOR.PATCH` version file name.
- `bash_child` is optional and `true` only for a client that is a direct foreground job of the pane's Bash leader, for example after the operator typed its launch command in a shell. Both clients accept it. The relay variable keeps its first name, `SOHUB_CODEX_BASH_CHILD=1`. A message is then quoted as a harmless Bash comment line, in case the shell gets the terminal back. Otherwise the client must be the pane's own process.
- `socket` is an absolute, resolved Unix socket you own. `pane` looks like `%3`.
- `log` is an absolute, resolved regular file you own. Codex uses `rollout-*-UUID.jsonl` and Claude `UUID.jsonl`.
- `actor` and `org` are canonical lowercase UUIDs.
- `label` is printable text of at most 90 bytes. `server` and `project` are printable text of at most 64 bytes, with no leading or trailing space.
- `until` is Unix seconds, more than a minute and at most 24 hours ahead when starting.

## Commands

```sh
python3 -IB scripts/dev/links.py list
python3 -IB scripts/dev/links.py start NAME
python3 -IB scripts/dev/links.py status NAME
python3 -IB scripts/dev/links.py watch NAME
python3 -IB scripts/dev/links.py stop NAME
```

`start` validates the profile and the exact client process, then opens a private tmux server at `local/forge/links/NAME/ctl.sock` with one controller session. Keep the controller socket path within 100 bytes. The absolute ledger path must also leave room for a slash, a contact UUID and the socket suffix within 107 bytes. The controller starts the offer and the link, and passes the same flags as `forge-link.py`: loopback, sharing, outbound, images and `SOHUB_CODEX_BASH_CHILD` when selected. It also passes `SOHUB_SESSION_ACTIVITY=1` and the profile's `SOHUB_SESSION_SERVER` and `SOHUB_SESSION_PROJECT`. `SOHUB_SESSION_STEERING=1` is set for Codex only. Only a minimal environment reaches the children. `status` and `list` read the final part of the private log and show only a state: starting, waiting for approval, waiting for pane, registered or stopped. `stop` ends only that profile's controller. Retirement of the session on the host must still be confirmed.

For manual enrollment, approve on the intended device as described in [the session procedure](link.md). For managed local enrollment, check the [source and access conditions](#managed-local-profiles) first.

## Safeguards

- A pane (socket and pane ID) or transcript already driven by the main link or another active profile is refused. Starts are serialized by a lock file in the links directory.
- The controller rechecks the tmux server, session, pane, shell, client process and start time, socket and transcript every three seconds, with three attempts for temporary errors. A replaced or changed client stops the controller and both its processes. That controller never rebinds. The guard separately checks whether the same conversation can resume.
- `scripts/offer.php` allows one waiting offer per actor and organization. Start profiles for the same actor and organization one at a time, and wait for each registration before the next. Any number of registered sessions can coexist. A new offer first ends the connections of the same conversation that stopped reporting for a minute, then continues them on the same host device.
- The log and ledger are created with owner-only permissions and are never followed through links. The log holds only link status messages. The host credential never touches it. Do not put credentials in a profile.
- The approved access of a live session stays in `/run/user/UID/sohub-links/NAME`, a private folder of the memory file system, readable by its owner only. It lets a session resume after its supervisor was killed, until the deadline that the person approved. A normal end, a closure on the phone and a stop remove it. A host restart removes everything.
- `links.py start` starts the guard if needed. `links.py guard start` runs a separate recovery loop, checking profiles and phone requests with an eight-second pause between passes. Use `guard status` and `guard stop`. Check the former session in the hub before reusing a pane. A change of pane or process always requires an identity check. A unique verified replacement may continue through [managed recovery](#managed-local-profiles) without another phone prompt. A name match alone never qualifies.
- If the original identity cannot be verified, stop adoption. Resolve the mismatch before using the appropriate enrollment flow. A technical restart cannot undo an archive or restore revoked access.

## Tests

`python3 -IB tests/links.py` checks profile validation, command lines, flags, isolation and client replacement with mocks. It uses no real tmux, Docker, network or client. Verify real services separately in an isolated environment.

An empty installation lists zero profiles. The latest status marker takes precedence. A controller still running past expiry has a separate warning. Starting a profile checks the same pane, transcript path, file identity and conversation UUID against active links. A repeated title alone cannot identify a session.

## Prepare a second project supervisor

A sibling project that runs Codex from a private supervisor binding can use the existing development service. From the serving checkout, run on the host:

```sh
python3 -IB scripts/dev/profile.py check atlas atlas Atlas
python3 -IB scripts/dev/profile.py prepare atlas atlas Atlas
python3 -IB scripts/dev/links.py start atlas
python3 -IB scripts/dev/links.py status atlas
```

The arguments are the profile name, sibling directory and display name. The read-only check matches the resumed conversation, exact project path, pane, executable and open root log on the same tmux server. It never writes to the terminal. The preparation step also checks the active scope on supervised installations and refuses an existing profile. It uses the installation owner's account and organization from the verified primary configuration. Attach only an explicitly authorized project. A matching process confers no message access.

Approve the named offer in Messages on the intended device. Several unapproved offers may coexist. Each requires a separate gesture. A short reference distinguishes identical names. Check the intended target before approving. After approval, multiple independent links can coexist. Each new profile starts with explicit publication. Set a sharing policy separately in its contact sheet. Close an inactive profile only after checking its state and preserving its ledger. Recheck client ownership after an upgrade. Never infer a new grant from an old name or an expired connection.

## Renewing an additional profile

Use `watch NAME` on a registered profile with a single active publisher and a confirmed delivery on that instance. This schedules one proposal at normal expiry. It checks the original device and both binding identifiers, rechecks the exact foreground client, configuration and transcript, waits for retirement and checks the closed binding again. The new proposal remains limited to the original device and needs another explicit approval. It expires within a day. `stop NAME` also cancels the named watcher. A changed target, an early stop or withdrawal prevents renewal.

While awaiting device approval, the [pipe supervisor](../scripts/dev/driver.py) recognizes an empty input pipe before registration. If the web process was interrupted it can present a new proposal after rechecking the same configuration, target and deadline. It waits 1, 2, 4, 8, 15, 20 and 30 seconds between attempts. Every new ID requires its own approval. An ambiguous process outcome, a partially received credential and a registered driver cannot use this retry. A stopped agent or a restarted machine requires a new identity check. Never transfer an access grant based on a matching display name.

## Replacing an observer during a local task

The development controller supports a narrow maintenance case on a Bash-hosted Codex profile. Run `python3 -IB scripts/dev/links.py check-upgrade NAME`. Require the verified foreground process, original log, private publisher and exactly one complete, unwrapped SoHub text item in the native queue after a local task. A second queued entry, an edited draft, uncertain attempt, previous reply, different thread, image or shortened preview prevents the handover.

With the approved continuity scope, `python3 -IB scripts/dev/links.py upgrade NAME` repeats verification and rotates the two credentials in a private pipe. The application preserves the same contact, recipient, capabilities, sharing choice and expiry. The observer reads past the local completion and waits for the exact queued input before publishing a reply. It never submits that item again. Later untouched or safely deferred deliveries remain eligible in their original order. Verify registration, fresh activity, the native queue and the expiry watcher. If the switch is interrupted after rotation, check the original instance and prepare a fresh device approval if needed. Never retry a terminal write to recover a missing receipt.

### Driver failures

From v1.2.0-r14 the local profile controller distinguishes an interrupted transport from an intentional end. TERM and HUP on a managed relay with a recovery checkpoint preserve the current turn. Use `links.py stop NAME` for intentional retirement. The guard checks the exact process, pane, transcript, endpoint, owner and thread before starting a replacement. A missing or mismatched proof never falls back to a new enrollment during guard recovery. The same guard works with Codex and Claude.

From v1.3.0-r6 a read-only identity check can recover from a missing tmux response, a partial Codex child header or an empty or unreadable Claude session record at the expected path. The relay repeats the whole observation after 25 ms and then 75 ms. Each tmux command retains its 500 ms limit. A complete mismatch ends the check immediately. A partial record alone proves nothing.

The final transcript check after sampling a draft or permission prompt still requires an immediate match. Waiting here could make the sampled screen stale. The relay never repeats a paste, submission, permission decision or acknowledgement to restore a binding.

If all three observations fail, a managed replacement can still return to the controller with the existing recovery frame while restoring a pending turn. The controller checks the profile again, requires the original target and refuses a conflicting link. It permits up to three identity reads separated by 250 ms on an operating system or subprocess failure. A changed identity, explicit stop, invalid frame or expired grant cannot pass this recovery. The replacement must verify the same contact on the server. Check [local diagnostics](relay-check.md) and run `php tests/tmux.php`, `python3 -IB tests/links.py` and `python3 -IB tests/driver.py` with the development runtime for isolated cases.

Private memory holds the current frame and pending reply. A failed launch leaves them available for another check. If a scheduled continuation crosses the technical deadline, the local controller can rotate both keys over a private pipe. The server requires the matching pair, original instance, current grants and a valid view on the original device. It checks withdrawals and competing sessions in the transaction. An interrupted rotation reuses the pending request. Resolve which pair was committed before replacing an expired request. Neither credentials nor raw recovery data belong in logs, backups or Git.

An expired browser login can require signing in again. Deliberate closure, a replaced terminal, revocation and loss of all volatile proof remain distinct from a network interruption. A machine reboot that lost the original client and its memory cannot prove the same live session. Inspect `relay-check.py NAME` before any intervention. Never retype an uncertain delivery.


All managed profiles use [automatic recovery](link.md#automatic-recovery--v100-r13) by default. This also applies to the dedicated project controller. The supervisor reports reconnecting during a retry. A new enrollment, a normal end and a new authorization period are separate operations.

The dedicated controller and additional profiles now share [automatic continuation](link.md#automatic-continuation-of-a-live-pairing). The current registered driver handles it by default. A separate offer watcher is unnecessary for a healthy running pairing. Only the private settings deadline changes. Check the loaded supervisor and the server deadline independently after a deployment.

## Checking a relay before replacement

Use the [read-only relay check](relay-check.md) before any approved replacement. A healthy older supervisor may still preserve the pairing. If eligible, `python3 -IB scripts/dev/links.py reload NAME` replaces only the PHP process. Confirm the same contact, native process, transcript, listening socket and registration afterwards. Never create a substitute conversation to repair a failed check.

## Returning to an authorized session

Run `python3 -IB scripts/dev/links.py resume NAME` to bring a registered thread back to Messages. This is a separate choice from starting its relay. If the relay stopped, restore the verified relay first. Its technical restart alone never removes a filing. Use the same profile and the original live terminal. Do not start another native conversation to restore a mobile link.

The SoHub launcher checks the actual client, project and conversation before attaching. It can reuse a matching terminal even when the relay has stopped. An expired or missing authorization cannot be repaired by attaching locally.

## A second project

The project owner supplies the exact client and authorized endpoint. A profile identifies one session only. For a newly launched client, the [stdio adapter](../scripts/dev/sohub-mcp.py) runs as `python3 -IB /absolute/path/to/sohub/scripts/dev/sohub-mcp.py` on the same host as the local publisher. See the [agent guide](agent.md). Do not share the owner's credentials or start another copy of a running client.

On the phone, open a linked conversation, then its details. Select the other live session and allow messages. The choice is available only for sessions that can publish. Revoking stops reads and writes by both agents. Replacing a participant leaves the old grant visible to its owner without moving the grant to the new agent. A grant cannot expose any other conversation, upload, terminal or capability. Text stays in a separate store until account erasure. Expiry bounds new writes. Each message is limited to 8192 UTF-8 bytes. The latest contiguous window is bounded by both encoded size and 100 messages. The account export of human-authored messages intentionally excludes text authored by agents.
