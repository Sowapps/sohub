<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Starting an agent or task on another device

## Starting one declared agent in r37

The [mobile action](../design/launch-r37.html#launch) in Messages lists only approved agent destinations. Select a named host or the first available member of an approved group. The preview can change until the request is accepted. Keep the receipt and use its run ID to check progress after a disconnection. The receipt pins the original host, agent label and folder. A higher-priority member returning online cannot take over a start.

The existing launch operations accept a separate `agent.start.v1` profile. The offer includes `contract`, `agent` and an opaque revision. Submit the usual write envelope containing only `offer_id`, `revision` and `kind` set to `agent` in its input. The original expiry also limits the time available to begin execution. No argument, path, prompt, inspection option, network or all-member scope is accepted. A start cannot take inspection responses or be retried through `launches.respond.v1`.

**One accepted start consumes one profile revision across all contexts and hosts.** The [database constraint](../../database/069_agent_launch.sql) protects against different request IDs as well as concurrent submissions. If the receipt is lost, retrieve it with the original unchanged envelope in the same context. The same receipt can be read after consumption. Review the original run on the chosen host after any uncertain outcome. A fresh request ID, a changed host definition and a heartbeat cannot rearm the revision.

### Session evidence from r7

The start receipt records acceptance. A completed run records the wrapper's successful exit. Only a **fresh detail read** with `run_id` can additionally return `items[0].ready_contact` (contact UUID). Its absence gives no permission to launch again. Neither history nor the replayable write receipt carries this live address.

1. Apply [079](../../database/079_launch_session.sql) after 078. Existing profiles remain launch-only unless their installation opts in. Use the actual registered device UUID as `host_id`, the registered agent name as `agent_name` and the activity project as `folder`. Rotate the definition and revision after reviewing any installation change.
2. The fixed, reviewed wrapper verifies the new registration initiated by this invocation. Before returning success it can write one ASCII line to descriptor 4, consisting of the contact UUID, one space, instance UUID and LF. Close that descriptor in descendants. Never write a credential. Standard output is ignored. A malformed record has the same effect as silence. Other [launchers](../../src/Application/AgentLauncher.php) can return a [LaunchedSession](../../src/Application/LaunchedSession.php) directly.
3. The host worker records at most one address for the run, registered since its exclusive claim. The installed wrapper is trusted to associate that exact process with its registration. An observation alone never creates this association. Check [the database adapter](../../src/Infrastructure/RunJournal.php) for the device and instance match.
4. The original, direct phone or web context needs the current launch grant, contacts, history and send rights. The profile revision, online target, current session authorization and a matching observation less than 15 seconds old must agree. Idle, thinking and working are positive states. Recheck before opening. Never substitute a similar display name, different context or successor. Credentials and normal message checks remain independent.

See [the integration cases](../../tests/access/launch-session.php). Physical host provisioning and the correctness of a third-party wrapper require separate installation checks.

### Installation and evidence

1. Apply migration 069 in a reviewed installation. Existing grants and inspection profiles retain their behavior. A trusted administrator provisions a separate `launch_profile` with the agent contract, a nonempty display name in `agent_name`, the owner, expiry and scope `target` or `group`. Configure ordered `launch_target` entries with distinct host identities, local definitions and current liveness. Grant `launch_access.agent_start` explicitly on this profile to each permitted context, alongside the normal launch operation permissions. No such grant is installed by default.
2. The host owner reviews the fixed project entry point `scripts/dev/sohub-start.sh`, its dependencies, the agent and its default conversation. This is a noninteractive entry point, separate from a supervisor's interactive launcher. A wrapper still running after ten seconds is stopped and the result remains uncertain. The wrapper must verify a stopped agent and local concurrency rules, start only that agent and return promptly with zero only after confirmation. It runs from the selected project root without arguments, inherited input, database settings or output forwarding. Only HOME and a fixed system PATH are supplied. Resolve project resources from the working directory. The adapter runs a verified copy of the script through a private file descriptor. Project directories and the executable must belong to the unprivileged worker and disallow writes by other accounts. Do not use symlinks or a multiply linked wrapper.
3. Configure the [bounded host worker](../../scripts/launch-agent.php) locally with the existing database connection and `SOHUB_AGENT_PROFILE`, `SOHUB_AGENT_HOST`, `SOHUB_AGENT_DEFINITION`, `SOHUB_AGENT_ROOT` and the approved lowercase SHA-256 digest in `SOHUB_AGENT_SHA256`. These settings stay on the trusted installation. One `php scripts/launch-agent.php` pass handles pending starts for that exact assignment. It cannot consume inspection work. The inspection worker likewise refuses agent starts.
4. The [worker](../../src/Application/AgentLaunchWorker.php) commits its exclusive claim before invoking the [launcher port](../../src/Application/AgentLauncher.php). It rechecks current authority, the deadline and binding after the claim. A stale or withdrawn assignment before execution stops the run. A local refusal before invocation records failure. A zero exit confirms the wrapper's return only. Actual agent readiness and a linked conversation require their own observation. A nonzero exit is uncertain. An abandoned claim ages into `unknown` after a minute. Neither outcome allows a second invocation. Reconcile on the original host before an administrator explicitly increments the profile revision. Rotate the local definition on any change to the installed agent or launcher.

Run `php tests/agent-launcher.php` as a non-root Linux owner for the isolated wrapper checks. Run `node tests/access/agent-start.cjs` with Playwright for the mobile path. Run `php tests/access.php --launches` with the test database for [two separate host processes](../../tests/access/agent-start.php), substitute launchers, receipt loss, stale definitions, withdrawal and expiry. These tests use disposable fixtures. They do not start an actual agent, provision a remote host or change another project's launcher.

## Reading a shared text file

The [conversation reader](../design/viewer-r5.html#message) can open a relative Markdown link such as `[Guide](./docs/guide.md)` from a current message. The recipient chooses the named file. No request runs merely because a message appeared. The sheet shows inert text and **Back to message** returns to the original row even after a redraw. Source view, inline code, fenced examples, passive previews and the inspection list never request a document. External web links retain their usual handling.

### Installation

1. Apply [077](../../database/077_shared_text.sql) after the earlier migrations. It creates an empty grant table. Keep the table during a compatible rollback. Stop on a failed migration. Disable the viewer independently by removing `SOHUB_SHARED_TEXT_FOLDER` from the web process and restarting that process.
2. The trusted administrator chooses one local `inspect.files.v1` profile of scope `target`. The hub and inspection host must share this installation. Supply the web process with the exact `SOHUB_INSPECTION_PROFILE`, `SOHUB_INSPECTION_HOST`, `SOHUB_INSPECTION_DEFINITION` and absolute `SOHUB_INSPECTION_ROOT` of that installation. Additionally set `SOHUB_SHARED_TEXT_FOLDER` to an absolute, canonical directory equal to or below that root, for example `/srv/published/handbook` below `/srv/published`. A message always resolves from the explicitly chosen directory. A working directory, project name, sender name or outbound host does not supply a default.
3. Use a dedicated tree of publishable documents on a local filesystem. Make it read-only to the hub. Only trusted publishers may modify it. Keep credentials, private records, user uploads and source checkouts outside this tree. Publish changes by replacing files atomically. Use directories without symlinks, hidden components or group or world write access. Keep the files on the same filesystem and avoid other mounts below the published folder. Rotate the target definition and profile revision when the installation or approved root changes.
4. The intended direct web or phone context needs current `contacts.list.v1`, `messages.list.v1`, `launches.list.v1`, the permitted contact and a matching `launch_access` row. None of these grants text access alone. After reviewing the owner, organization and exact contact, provision one separate mapping for that context and contact. For example, with bound administrator parameters, insert the current revision and definition from the reviewed target.

```sql
INSERT INTO shared_text_grant (context_id, contact_id, profile_id, host_id, definition, profile_revision)
SELECT :context, :contact, p.id, t.host_id, t.definition, p.revision
FROM launch_profile p JOIN launch_target t ON t.profile_id = p.id
WHERE p.id = :profile AND t.host_id = :host AND t.definition = :definition
  AND p.revision = :revision AND p.contract = 'inspect.files.v1' AND p.scope = 'target';
```

Verify one row was inserted. Keep the profile unexpired and renew host liveness through the existing installation. Removing the mapping cuts off future reads. Removing the contact, launch grant or target also deletes that mapping. A new grant needs a new explicit mapping. A renewed contact never inherits it.

### Reading and withdrawal

The browser sends a same-origin `POST /app/shared-text` with its exact `X-SoHub-View` and a JSON object containing only `contact`, `message` and `link`. The two identifiers are UUIDs. The link is the original relative path. The path is never a request URL. The [application](../../src/Application/SharedText.php) verifies a live [binding](../../src/Infrastructure/SharedTextGrants.php), the exact link in that authorized message and the same grant after reading. A replacement during the read invalidates the response. Successful responses carry one JSON `text` value with no-store caching. There is no edit, listing, execution, download or remote launch operation on this route.

Allow one optional leading `./`, up to 12 components and 512 bytes after that prefix. Names may use letters, digits, hyphens, underscores and interior periods. Only visible regular UTF-8 `.txt` and `.md` files up to 65,536 bytes are eligible. Absolute paths, dot components, encoded names, query strings, fragments, symlinks, hard links and special files fail closed. The [local reader](../../src/Infrastructure/LocalTextReader.php) compares the path and opened file identity before and after the bounded read. Common secret names, credential assignments and key material are refused as a precaution. No content detector can recognize every secret. The dedicated publication boundary is essential.

Missing, changed, inaccessible and unsafe files produce the same neutral message. Navigation, hiding the page and loss of connectivity discard the open sheet. Withdrawal cannot retract bytes already read. Reopening always makes a new authorized request. Verify the [filesystem checks](../../tests/shared-text.php) with `php tests/shared-text.php`, the [grant and substitute-reader checks](../../tests/access/shared-text.php) with `php tests/access.php --launches` on a disposable database, and [mobile interactions](../../tests/access/shared-text.cjs) with `node tests/access/shared-text.cjs` and Playwright installed. A controlled browser test cannot establish which folder a real host has mounted.

## Exploring names in a declared folder

In Messages, open the location filters, choose a declared [folder inspection](../design/explore-r37.html#explorer) and file type, and start the inspection. Follow the receipt and answer the count question. A completed listing supports search by name across its pages. Clearing the search restores the original first page. A successful empty listing, a search with no match, an inaccessible run and a failed host inspection have separate messages. No file can be opened from this list.

Use the optional `name` parameter only with `run_id` on `launches.list.v1`. Supply 1 to 120 characters. Matching is literal and case-insensitive, excludes the optional count line and precedes pagination. Reset the cursor on a query change. This reads the stored result under the viewer's current grants. It never schedules a second host operation. The host still examines only immediate regular documents or images, skips symbolic links and limits output to 1,000 names.

The [additive migration](../../database/068_folder_names.sql) keeps hidden names off for all existing grants and runs. An administrator may separately enable `launch_access.hidden_names` on the exact authorized context and profile. The offer then advertises `hidden_names: true`. The client must explicitly request that option on `launches.request.v1`. Omitting it retains visible names only. A receipt records the choice, including on retry. A context without that grant cannot read the restricted run, even if another context of the same owner started it. Withdrawal blocks further reads and receipt recovery. The worker checks the initiating grant before and after the host read.

The trusted host must independently opt in for that installation. For the local worker set `SOHUB_INSPECTION_HIDDEN_NAMES=1` only for an authorized root. For an outbound host, the installed adapter must support the optional hidden reader and its local policy must allow it. Upgrade both ends before granting access. The ordinary four-field request remains unchanged. A hidden request adds a fifth field with the literal boolean true. An unsupported or denied read returns no names. A broken exchange remains uncertain. Never change the root, install a grant or run another inspection on the strength of a file name.

Run `php tests/explore-names.php` for isolated folder and TLS checks, `node tests/access/folder-runs.cjs` with Playwright for browser interactions, and `php tests/access.php --launches` against the test database for grants, search, withdrawal and receipt checks.

## Selecting one inspection host in the r33 candidate

| Mobile operation | MCP tool | Purpose |
| --- | --- | --- |
| GET `/app/v1/launches.list.v1` | `sohub_1_launches_list_v1` | Discover offers or follow a run by `run_id` |
| POST `/app/v1/launches.request.v1` | `sohub_1_launches_request_v1` | Submit `offer_id`, `revision` and `kind` in the write envelope |
| POST `/app/v1/launches.respond.v1` | `sohub_1_launches_respond_v1` | Submit `run_id`, `expected_revision` and `action` in the write envelope |

Use an available `target` offer to require a named host. For an available `group` or `network` offer, `server` previews the first online member in priority order, with the host ID breaking ties. Membership and installed definitions are part of the revision. Heartbeats can change the preview before acceptance. A separate `all` offer explicitly requests every member.

The receipt identifies the selected host for each run. After a lost response, repeat the complete envelope in the same context, including the original expiry. A returning higher-priority member cannot take over that run. Withdrawal of the profile grant blocks receipt recovery and prevents pending reads. A lost host result leaves an uncertain claim, with no automatic second attempt.

The [selection exercise](../../tests/access/inspection-selection.php) uses the mobile web handler and MCP tools with two independently bound TLS host processes, separate fixture roots and no database driver on either host. The [mobile browser check](../../tests/access/launch-live.cjs) drops a committed HTTP response before the page receives it. Run `php tests/access.php --launches` with the test database and `PW` configured. These loopback checks leave physical remote provisioning and handset acceptance open.

## Outbound folder inspection in the r32 candidate

The [gateway adapter](../../src/Infrastructure/OutboundInspection.php) substitutes for the local reader on one claimed read. The gateway retains the journal and the authority checks. The host initiates a dedicated mutually authenticated TLS stream, holds its own root and has no database role. On both ends the installer must bind the authenticated peer to exactly one local profile, host and definition. An ID received over the stream cannot establish that binding.

1. The host advertises the installed contract and three IDs. When the claim commits, the gateway matches that tuple and sends one correlated request containing the same binding, a random exchange ID, the allowed kind and the count flag.
2. The host compares its local binding before reading. The response echoes the exchange ID and returns sorted file names with the optional count, or null on confirmed failure. Each frame has a four-byte network-order length and at most 1,100,000 bytes of UTF-8 JSON. Both peers bound I/O and close after one exchange.
3. Before publication the worker checks authorization again. A mismatch, malformed response or lost connection leaves the claim in place. The normal uncertainty deadline applies. No duplicate read or automatic retry.

Run `bash scripts/dev/checks.sh offers` for the [isolated TLS exercise](../../tests/access/inspection-outbound.php) on one machine. It uses a separate PHP process without PDO. No listener is deployed. A real second machine and its certificate provisioning remain separate acceptance.

## Local inspection introduced in the r31 candidate

`launches.list.v1`, `launches.request.v1` and `launches.respond.v1` share a [closed contract](../../src/Protocol/LaunchContract.php) through the registry, web and MCP. They are separate from session tools. A grant requires explicit allowed operations and a matching profile grant for that context. Each profile belongs to one organization and actor. The same owner can be granted separate contexts to follow work across devices. The service grants no access at install time.

The installed contract `inspect.files.v1` accepts a file type (documents or images), lists at most 1,000 visible immediate regular files, skips symbolic links and asks whether to add a count. Keep the root and definition on the trusted inspection host. No command, remote folder path, free-form participant or executable input is accepted.

1. An installer provisions the profile, ordered members and grants in the [launch tables](../../database/063_folder_runs.sql). Each profile represents one target, a group, an authorized network subset or an explicitly declared all-member action. Change the profile revision on edits and rotate the definition on any change to the installed root. Renew liveness separately. Poll only on trusted, explicitly configured hosts with access to the same database. No public remote worker transport is provided here.
2. Select an available offer and return its exact ID and revision with the kind in a write envelope, expiring within five minutes. Reuse the complete envelope after a lost receipt. The request returns one recorded item per selected host. An unavailable broadcast member has its own confirmed pre-start failure. A single-target selection never expands on failure.
3. [One bounded worker pass](../../scripts/inspect-folder.php) reads local SOHUB_INSPECTION_PROFILE, SOHUB_INSPECTION_HOST, SOHUB_INSPECTION_DEFINITION and SOHUB_INSPECTION_ROOT plus database configuration. Each call checks current authority. A committed claim precedes the read. A lost result becomes unknown after a minute. Only a confirmed failure can be retried on the same host by a fresh decision. Withdrawal or expiry before the read retires pending work without execution. A second host poll cannot acknowledge a stop while another read is in flight. The claiming worker checks authority again before publishing data. A late outcome after uncertainty is discarded.
4. Read by run ID and page the output using the returned cursor. Respond with the current run revision and yes, no, stop or retry. A stop request needs host confirmation. Query history by folder, author, state and UTC day. The test exercises independent processes on one development host with separate roots and PostgreSQL, plus a substitute reader.

## Wider design

The following describes the broader target. A person, an application or another agent can ask an authorized device to start a declared task or agent. The requester chooses who can follow it and how they can participate, within existing grants. The requester gets a tracking reference immediately. A closing phone tab or an MCP timeout does not determine the lifetime of the work.

## What exists today

| Existing facility | Reusable behavior | Limit to preserve |
| --- | --- | --- |
| [Folder agent](../links.md#folder-agents) | Device chooses a reviewed launcher. Recheck a fresh stopped observation before use. | One guard replaces its own snapshot, up to 32 entries. An authorized administrator requests one opaque observation from the original source. No remote inventory, launch arguments or access creation. |
| [Session action](actions.md) | Validated inputs, receipt, task, question, result and cancellation request. | The original human owner selects a single **running** session. The execution schema requires its contact ID. Its claim protects a task in that session. |
| [Protocol](README.md#identities-and-targets) | Authenticated actor, organization, one destination, versioned contract, request identity, deadline and revision. | The registry must first advertise the operation. Neither a chat message nor permission to send one authorizes a launch. |

A distributed request changes the executor and the scope of the effect. Do not overload `actions.execute.v1`, the folder observation or a peer notice. A new operation can use the existing envelope without changing its major. Only the subset above has an implemented operation.

## Proposed selection

The folder or service declares a launchable profile, typed inputs, execution modes, lifetimes, compatible connections, allowed participants and interruption policy. A host owns its own versioned inventory. The same display name, path or provider on another host does not identify a compatible profile. Match a common declared contract and version. Pin each candidate's local definition and revision separately.

| Requester's choice | One logical destination | Observable outcome |
| --- | --- | --- |
| This target | The authorized contact that offers the profile | Only that target can start. Report an offline or incompatible target immediately. |
| One member of a group | A named group at a reviewed revision | Offer to one eligible member at a time under the declared selection policy. |
| One member of the network | The implicit group for the active organization, restricted to authorized offers | Same selection, without enumerating other organizations, unrelated folders or hidden devices. |

The choice of scope does not control fan-out. These launches require a declaration for **one** executor. A different action can declare delivery to every group member. Never turn a failed selection into a broadcast. A message to a group keeps its own delivery rules.

### Example from an application

A build service requests one background inspection from the eligible machines in a group. It supplies the existing reviewer's participation reference. The phone receives a link to the new run through the reviewer's already authorized points. It shows the initiator, selected machine when known, progress, pending questions and the outcome. The reviewer can inspect a question. Only a participant with writing and answering rights can answer it. The app can reconnect using the receipt. Neither side gets access to the other's prior conversations.

Illustrative logical request. Field names and policies are proposals. All references are fictitious.

```json
{
  "protocol": 1,
  "operation": "launches.request",
  "version": 1,
  "request_id": "018ff9a1-e2a0-70ec-a8b5-75a0b0048051",
  "expires_at": "2030-01-01T10:05:00Z",
  "expected_revision": 8,
  "input": {
    "target": {"group_id": "018ff9a1-e2a0-70ec-a8b5-75a0b0048052"},
    "offer_id": "018ff9a1-e2a0-70ec-a8b5-75a0b0048053",
    "mode": "background",
    "lifetime": "once",
    "connection": "mcp",
    "parameters": {"report": "summary"},
    "participants": [
      {"grant_id": "018ff9a1-e2a0-70ec-a8b5-75a0b0048054", "access": "read", "direction": "from_run"}
    ]
  }
}
```

The proposed offer binds the action, its schema, target, membership and candidate revisions to the authorized preview. The expected revision checks that selection as a unit. A direct target uses `contact_point_id` instead of `group_id`. Network scope uses the authorized organization's group ID. The server derives the requester and validates the whole selection before accepting it. It returns a stable tracking ID, revision, effective deadline and state. A receipt means recorded, not started. Do not submit a new request to poll for the outcome.

## Who can do what

- Preserve the authenticated actor, client, organization, represented person and originating binding where applicable. A direct agent acts as itself. A program acting on behalf of someone keeps its own attribution. Current read tokens and peer grants do not confer launch rights.
- Each participant needs a valid, scoped basis for participation. The requester may narrow existing rights. A request cannot create a grant or assign the requester someone else's rights. If a requested participant cannot be included, reject the selection before starting. Never silently omit a required reviewer.
- The requester can choose read-only or writable participation. A preview must show the effective direction even if the requester accepts the offered one. The proposed explicit pairs are read from the run, write to the run, or write in both directions. Reject contradictory pairs. Scope send-only participation to its own receipts, without exposing other output. Terminal frames, direct keyboard control, answering an interaction, stopping, restarting and administering access are separately authorized.
- On withdrawal, cut that participant's future access, including subscriptions and results. Losing the authority to run follows the declared interruption policy. If the task cannot safely stop, report it and keep reconciling without disclosing output to a revoked principal.

## Work, connection and lifetime

Foreground means a joinable terminal when the host and caller support it. A background task exposes bounded progress and results. Foreground access needs the declared terminal facility and rights. A message channel alone cannot provide it. The requester chooses an offered binding, such as MCP, a host-managed tmux adapter or another compatible adapter. Never switch modes or transports to obtain more rights. Detaching a viewer leaves work in its current state.

| Requested lifetime | Proposed completion boundary | Reconnection |
| --- | --- | --- |
| One-off | Finish at the task outcome or confirmed stop. | Show the recorded result. Do not restart. |
| Retained | Continue after the first task until a declared end or authorized stop. | Rejoin only the verified current run. |
| Permanent | Retain a revocable desired service state. | A policy-authorized replacement has a new run and session identity. An unresolved former effect precludes automatic replacement. |

Decide the retained lifetime limit, permanent restart rules and offer selection policy before implementation. Admission expiry, offer timeout, participant expiry, run duration and data retention are independent. “Permanent” makes neither a grant nor a session permanent.

## Ports to evaluate

Keep policy in the application. Resolve a versioned offer through a directory port, reserve one executor through a durable claim store and expose only a bounded task and participant projection. The claim store must arbitrate across hosts. A separate lock per contact cannot do this. One host refreshing its own snapshot must never erase another host's offers.

The host adapter verifies the local declaration, requests a start from the host's approved launcher and observes a run. A separate connection adapter provides offered capabilities for that run. Substitute a channel-only connection for a terminal in the same use case. Background status still works. A requested terminal is refused before launch. Neither adapter decides who can participate.

## One executor and one history

1. Show an authorized preview. Reject incompatible contracts, unexpected fields, no eligible candidate or a changed preview. Freeze eligible candidates at acceptance. A later addition cannot inherit this intent. Recheck rights, host identity, deadlines and local policy at claim and immediately before execution.
2. Serialize selection against the **request** across hosts. Advancing the offer and claiming it compete on the same revision. A new offer invalidates the previous offer before another host can claim. A stale or concurrent claim loses. Before any claim, an unavailable member may give way to another eligible member in the frozen set. A direct target has no substitute.
3. Only a fresh claim can authorize the host to proceed. Record an attempt durably before invoking its approved local launcher. Apply local folder ownership, isolation and concurrency constraints. Do not accept a path, shell input or terminal identity as a launch instruction.
4. An uncertain claim or start requires reconciliation. Never send the work to another host on a lost receipt. Correlate observations with the request, winning host, run identity and revision. Ignore duplicates, re-read after gaps and leave an uncertain effect visible until resolved.
5. An authorized person can find the run from the initial receipt, the linked conversation or the task view. Preserve history across client reconnects. Record separate states for waiting, running, awaiting input, stop requested, stopped, failed, finished and unknown. A stop request cannot stand for a confirmed stop.

[Scenario checks and remaining evidence](launch-cases.md) · [Architecture](../architecture.md)
