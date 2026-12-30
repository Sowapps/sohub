# Lessons from delivery

## Mobile and agent access · 31 December 2026

| Study | Evidence and impact | Priority and next check |
| --- | --- | --- |
| Performance and terminal | The isolated activity fixture handled six sends after 159 of 180 admissions in 285 ms including a lost acknowledgement. An initial recovery run failed because the new test paused its own listener to inspect the receipt. After explicitly resuming that listener, the [terminal fixture](../../tests/terminal-incoming.py) passed interrupted four-page reads for Codex and Claude in the pictures suite. Neither run establishes field uptime. | High. Keep request, terminal capture and rendering times separate. Measure tail latency during a release before changing timeouts. |
| Availability | The previous schema switch sampled almost 48 s without an application response. [Gateway checks](../../tests/maintenance.py) exercise fallback navigation independently of the app. A gateway replacement or upstream proxy outage can still interrupt it. | High. Check the first deployment from outside the application. Study a persistent gateway and additive migrations with overlapping workers. Require a single owner of each queue before considering a parallel switch. |
| Defensive security | [Shared text](../protocol/launches.md#reading-a-shared-text-file) relies on a dedicated folder, a current grant and an existing link. A pattern in text cannot establish that a document is safe to share. | High before enabling a folder. Review its whole contents and isolation. Exercise revocation during reads and keep unlisted roots inaccessible. |
| Optimization | Two 30 s samples of a busy development session showed many write calls with zero attributed storage bytes for several processes. Storage pressure also rose while the lead client's attributed writes fell. Short-lived processes and containers were outside this sample. | High on a shared host. Reuse an isolated database cluster across independent databases, keep transient reports in memory, retain the final evidence once, serialize heavy jobs and measure again. Never buffer decisions, receipts or recovery checkpoints to save writes. |
| Refactoring | The [peer reader](../../web/peers.js) and [action picker](../../web/actions.js) both handle stale responses. One inspects private history and clears access on refusal. The other rechecks a cached choice before a write. | Medium. Compare the lifetime and cancellation logic under a delayed reply, then extract only common scheduling. Keep authorization policies separate. |
| Interaction consistency | [Drawers](../../tests/access/session-sheet.cjs), [attachment previews](../../tests/access/attachments.cjs), [reactions](../../tests/access/reactions.cjs) and [grant spacing](../../tests/access/peers.cjs) have independent checks. A keyboard focus assertion failed during combined execution. | High. Exercise the keyboard sequence on the assembled version. Check the selected file against the page behind it and the loading affordance on a real phone after a cold launch. |

A synthetic latency measurement includes the fixture conditions. It is not a production threshold. Compare equivalent fixtures before drawing conclusions about an optimization.

Keep lessons close to the rule or tool they improve. Record the observation, the mistake and how to detect recurrence. Amend the existing entry when later evidence changes it. Store raw transcripts and private measurements separately.

## Promises and test suites · 28 December 2026

A previous candidate passed thirteen suites while a descriptive card stood in for a selectable choice and a PDF name stood in for opening it. The estimate added work that ran concurrently. Keep the original report and an additive correction. Compare promised behavior with an observable action on the release revision. A second reader should try a near miss. [Evidence checks](../../tests/evidence.py) reject missing, stale and altered records. They cannot establish that the written observation is true. Record actual overlaps and use the longest dependent path plus serial verification to forecast elapsed time. Report cumulative effort separately.

## Estimating to fit an autonomy window · 22 December 2026

Two withdrawn proposals both claimed 120–180 minutes. The first planned three new outcomes on a 60-item baseline. The revision planned twelve. The number of headings stayed the same while the work inside them expanded. No measured improvement supported the unchanged estimate.

The mistake was choosing a duration and fitting the work to it. An implementation percentage measures coverage. Dividing the time by the number of criteria would also be misleading because the criteria differ in effort.

**Correction.** Estimate each lot and its acceptance work before adding the times. Compare both revisions on the same baseline. An unchanged duration after scope growth triggers a review. The [planning tool](../../scripts/dev/README.md) reproduces this check. A shorter estimate is defensible when a tested reusable component removes work or when actual parallel execution shortens the critical path.

## Confusing implementation and acceptance · 22 December 2026

Zero complete journeys coexisted with 33 behaviors present in source. A separate chat percentage also obscured the missing handoff to a real client.

**Correction.** Use [one V1 register](v1.md) for implementation and describe the actual journey tested. An isolated driver can prove routing. Only a physical round trip proves that the operator can converse with a live session from the phone.

## Assuming an empty terminal · 22 December 2026

Two different clients displayed the same frame immediately before and after local input. A second producer appended to the draft. A native queue preserved the draft but processed the message with the draft present.

**Correction, updated 23 December 2026.** The supervisor proposed atomic input. The operator initially chose it, then approved observed readiness with a residual race. Preserve the [counterexample](../../tests/tmux.php) and [client evidence](plan.md#terminal-feasibility-results). Describe the failure in everyday language and offer a practical alternative. Distinguish the origin of a proposal from who accepted it.

## Forecasting from measured work · 22 December 2026

The approved host and access plan was estimated at 230–390 minutes. Most implementation lots took two to five minutes each. The identity projection, registry, queue, browser fixture and database constraints were already available. The estimate charged several lots as if those components needed to be built again. The terminal experiments also had an existing negative result. Reproducing the safety limit took much less time than designing a new client integration would.

**Correction.** Identify the reusable path and the actual new behavior before estimating each lot. Use analogous measured intervals for repeated tasks. Price an unknown client capability separately, with an explicit stopping test and no assumed delivery credit. Preserve both the original and revised estimates. Do not fill an autonomy window with artificial delays.

## Test state after a withdrawal · 22 December 2026

The integration suite reused a simulated service after suspending and restoring its membership. That hid a dependency between unrelated tests. When withdrawal became permanent, a later poll correctly failed.

**Correction.** Assert denial after restoration, then isolate or explicitly reset only the disposable fixture. Repeat integration from the committed tree. A development checkout can contain unrelated changes and is insufficient release evidence.

**22 December 2026 · Ask in product terms.** A question about the scope of consent was unclear when phrased as a design record number and a token rule. State who acts, what they may do and where access stops. Keep source identifiers in private records. Obtain decisions on one unresolved behavior at a time.

## Test the first installation and the upgrade separately

A fixture with a pre-existing server hid a missing first-host enrollment path. A single organization hid implicit selection of the first option. Start with an empty database, use the public front controller and add a second organization before testing access isolation. Repeat on the previous populated schema. Exercise browser redirects with HTTPS and a trusted test certificate. Keep synthetic delivery boundaries explicit.

## Prove the actual client route

**Observation.** A passing editor test did not cover TLS, account access, browser refresh or the model reply. The integrated run also exposed contention on a constrained development server. A daemon can own a transcript that the visible client cannot prove belongs to its pane.

**Practice.** Run the [end-to-end browser exercise](../link.md#full-local-exercise) from a clean archive on normal database settings. Check the exact native log, replay behavior and neighboring pane. Report the client launch mode, synthetic model and device type separately. Keep the integrated exercise available for the next client upgrade. Estimate follow-up work from these repeatable runs and distinguish remaining device access from elapsed development time.

## Distinguish the execution environment from service permissions

Report exactly which command ran, its environment and its result. A successful Compose validation proves syntax only. A host-side Docker preflight can identify a denied prerequisite. An interrupted launch is not a host-side start attempt. Verify the running service, proxy route and authenticated request separately. The operator requires the project lead to control the development services without intervention for routine operations.

## Verify content through the entire turn

A paste marker hides the draft and cannot authorize Enter. Test long input with the actual client, then interrupt it after the first visible fragment. A delivery placeholder can appear before the phone receives the text. Check the original text, reply, parent and model receipt count after reconnecting, including two identical prompts with different identifiers.

## Estimate a cold installation separately

The first rootless development build spent about 35 minutes preparing Web5 and PostgreSQL. The application image then spent nearly nine minutes installing the database driver and removing runtime packages, plus 94 seconds setting file permissions. Check for cached layers before estimating. The disposable build reused the package layer. A restart used the existing image. Keep the Compose definitions under docker and check both the resolved build context and the database initialization mount after a move.

## Scope host diagnostics separately

The operator interrupted a one-off service-manager permission request during development. Put repeated checks in a versioned, read-only project diagnostic. Inspect only the selected deployment, conversation identity and link. Exclude terminal contents, secrets and unrelated services. Separate status checks from start and stop operations. Prefer the narrowest existing executable path. A restricted process view does not prove that the selected host process is absent.

## Test background delivery with real browser state

A worker unit test can verify event routing while missing browser permission and cookie behavior. Exercise notifications in a temporary regular Chromium profile. Distinguish closing all application pages from ending the browser session. Keep session expiry and revocation effective. Check the browser acknowledgement independently of rendered history, and distinguish a simulated provider from an actual phone alert.

## Keep observation separate from permission to write

A temporary tmux reading mode pauses input. It does not replace the foreground job. Preserve the pinned identity while waiting, reject a replacement and recheck the original transcript before registration. Limit retries to queue reads and the exact same correlated reply. Verify the number of terminal receipts under repeated upstream failures.

## 23 December 2026 · Preserve reading position across phone layout changes

A long reply in the reduced viewport passed on its own. Growing it to 390 by 840 left the latest line 60 pixels below the visible history. The browser could clamp the scroll position before the resize observer handled the changed dimensions. Ignore that intermediate scroll event. Exercise both bottom-following and a reader who deliberately moved up, in sequence, with the real composer and navigation.

A native input queue entry can precede the transcript event. Separate acceptance by the client, correlation with the native turn and confirmation by a receiving browser. Use isolated terminal clients for interrupted requests. Scope a launcher option to the client under test. The Codex Bash mode correctly refused a direct Claude process.

## 23 December 2026 · Verify the running link and the sleeping receiver

The web deployment contained image and guidance controls while the live link still advertised its original text capabilities. Confirm the selected instance and the capabilities of the running process after an upgrade. Check an existing conversation as well as a fresh registration. Never discard the original conversation or replay a turn to refresh controls.

A sleeping phone missed the delivery deadline. Its history combined a pending placeholder with an expired label even when the agent had answered. Exercise recovery after queue maintenance with current access and a withdrawn sender. Keep the text receipt independent of alert and execution deadlines.

An unchanged background page replaced message objects while old menu handlers retained their previous identities. Test actions after polling and after a failed send. On touch screens Chromium can skip the synthetic click immediately following a swipe. Exercise the cancellation gesture without artificial pauses, including with attachments in the draft.

## 23 December 2026 · Unattended acceptance

A compound shell launch for an isolated client test triggered a local approval and suspended the supervisor. A stopped test process alone does not establish a permissions problem. Check its exit status and logs first. Use the [standalone test command](../../scripts/dev/README.md) with an exact client argument, an isolated process group and a clean committed archive. Check the execution path before an unattended run. Respect the approval boundary. Keep independent checks moving if one fixture is unavailable. Never ask a phone to approve a terminal prompt by sending keystrokes.

Submitting a screenshot locally while a mobile request was running also exposed a correlation failure. Exercise overlapping user input separately from an interrupted connection. Preserve the link after a verified local intervention and suppress an ambiguous reply. Never retry the original request.

## Background work and mobile status · 23 December 2026

A compound retry held the supervisor at a local approval while the operator was away. Exercise the exact scoped development command before unattended work. Use an isolated test directory with a deadline, retain the result, and check whether an interrupted session is still running before repeating anything. A controller can report a local intervention to an opted-in device independently of the waiting client. It cannot grant the permission.

Check both supported Codex editor styles and the Claude cursor. Test a real permission screen and a lookalike. An unknown observation is preferable to a false ready indication. Keep input authorization independent. During live refresh keep a focused form attached to the document. Recreating it and restoring focus later can still dismiss a phone keyboard.

During resume, the Codex placeholder can appear before the old transcript is attached. The terminal fixture waits for its own previous turn to be visible before testing readiness. A driver that cannot verify its transcript must still stop.

## Separate delivery phases · 24 December 2026

A picture accompanied a delayed message. Time spent waiting after server acceptance was initially easy to confuse with upload time. A text-only exchange also waited. Keep the tap, preparation, server creation, first attempt, terminal evidence, model answer and browser receipt distinct. Measure only phases observed by that component. A timestamp for a single recent state cannot explain a previous delay.

The phone and terminal have independent queues. Test both while deliberately holding the first transfer or answer. Require the exact remaining order after a native turn changes. Simulate a missing response on each side of the commit and a competing settings revision. Keep a draft separate from a refresh result. A foreground process can have several direct child transcripts. Revalidate the original root while delegating and never fall back to another log.

## Estimate the critical path · 24 December 2026

For overlapping client, server and browser work, time concurrent branches together. Add integration, visual review and the final critical test path once. Count only expected repeated runs, including the cost of a failed fixture when previous records justify it. Compare each forecast to the closest delivered plan using the same launch mode and toolchain. A shared account window and an operator's time away are independent of engineering time.

The mobile and terminal suites can both pass while their combination exhausts a shared request budget. Hold the model in an integrated test until the browser has observed each transmission. Keep the same request limit and verify both a rejected acknowledgement and a lost response. An interrupted group of tests requires checking each exit status and running any incomplete fixture independently.

## Interrupt the real path · 24 December 2026

A browser fixture may map a private hostname inside Chromium alone. A separate Node request can fail at name resolution. Interrupt the browser response after confirming that the actual gateway stored the upload. Reopen the gallery through its visible action after a reload. Assigning a file directly to a hidden field can rely on a change listener left behind by a previous selection.

Navigation can start before deferred application scripts finish. Install lifecycle handlers after application state exists. Exercise a partial load, a second tab taking over, an unreadable saved record, full storage, expiry, withdrawal and a reply already committed before the page closed. Record a script stack on fixture error. A success line before process termination is insufficient evidence.

## Focused mobile layouts · 24 December 2026

A five-pixel outline and offset filled a five-pixel gap even though the element boxes never overlapped. Compare painted boundaries as well as box sizes. Check both edges of each row, keyboard clearance and the collapsed state at the reported viewport. Use the same icon as the application in the preview. In an isolated checkout, resolve autoloaded sources inside that checkout before measuring the served styles.

## A correction request during review · 24 December 2026

A layout report led to an unplanned deployment that interrupted a live connector. Technical access and an earlier approval were mistaken for authority to start a new plan. Require the current plan check before editing and an accepted revision before deployment. Test the connector across service replacement, including an active turn.

## Repeated commands · 24 December 2026

Repeated inline setup and manual log inspection obscured which checks completed. Use the [check runner](../../scripts/dev/README.md#repeatable-checks). Keep the final status writer in the exercise process group. A launcher termination alone provides no result. Check the revision and the final record before rerunning a job.

### A connection can succeed while the phone still looks disconnected

Measure host approval to first registration separately from user gesture to usable chat. The former omits the browser, gateway and any wait before approval. Capture both an authorized positive case and a stale or unrelated contact with the same label. Recover a lost approval by reading its exact receipt, including after reload. A browser tab announcing a different view only requests a new authenticated check. A denial must clear the private view. Never treat a slow response as proof that the session ended. See [renewal checks](../../tests/access/thread.cjs) and [maintenance commands](../../scripts/dev/README.md).

## A working deployment can still waste time

A code-only delivery rebuilt an image and stopped unrelated infrastructure. The previous checks established revision integrity but never asked which inputs had actually changed. Compare the runtime inputs, schema and application separately. Trace the serving code, process identities, time without a usable gateway and retained session. The regression exercise must catch a needless build and replacement of unaffected services. Use the same approach when reviewing repeated setup or manual diagnostics.

## Fragmented approvals · 24 December 2026

Multiple brief proposals made the operator coordinate work that could have continued unattended. Group ready tasks across subjects and check the whole plan before asking for approval. Identify the specific dependency behind any pause. Preserve the [decision and verification](changes.md).

## 24 December 2026 · Independent connections

On approval, record the exact request and the most recent navigation intent separately. A response to an earlier gesture may arrive last. Verify both same-name targets, a lost response and the selected chat. Also visit administration before registration finishes. A previously approved request in tab storage once redirected this page during notification setup. The [concurrent browser exercise](../../tests/access/parallel.cjs) and the [gateway exercise](../../tests/bridge.cjs) cover these different cases.

A lost offer pipe before receiving a credential can require another approval. A lost registration result after receipt needs reconciliation. Check both outcomes before changing the [supervisor](../../scripts/dev/driver.py). Verify live agents independently of a container replacement and record which long-running processes still use older code.

One negative receipt lookup can race a delayed approval. Allow reconciliation before offering a manual retry. Check the first negative read followed by a confirmed link, in both completion orders. Assert that both exact receipts were observed. On the administration page, an accepted action in the current visit should return to Messages once all simultaneous submissions settle. A stored approval from an earlier visit should never trigger that redirect.

Record pending reads at suspension. At wake another listener may already have started the first valid refresh. Counting that refresh as pre-suspension traffic caused a recent authorized activity observation to stay unknown. Test both a delayed read across suspension and a fresh read of the same recent server observation.

## 24 December · Distinguish a queued request from a received reply

An agent can work on a private task while multiple phone messages are already inside the terminal. The phone should not infer processing from the session state. The original delivery can also advance before the reply has reached the browser. Check both directions separately. Use the [activity exercise](../../tests/access/activity.php), the [acknowledgement boundary](../../tests/access/replies.php) and the [held client turn](../../tests/bridge.cjs). Capture the actual local clock at the start of each execution, even when the previous message has been waiting in a queue.

## A visible action can still violate its requirement

The mobile test checked the right edge of Send. A round 44 px button passed while almost all of the row was empty. Compare both edges against the editor and test a long draft with a quotation and four images at the smallest supported height. Check hit testing as well as coordinates. Exercise delayed recovery twice, with and without immediate input, and verify another contact cannot see the previous draft. Test an unread update while a directory row retains keyboard focus.

## A stopped connector and a live conversation · 24 December 2026

A driver stopped after a terminal submission lacked confirmation. The agent kept working, but its contact became read-only. Another driver stopped after local submission and before the server could confirm the receipt. The previous enrollment retry handled neither case. Treat the driver, server binding, mobile access, native input and reply as separate observations. Resume only the same authorized target after a connector failure. A new approval is inappropriate for a transient driver crash. Test both a real child interruption and a replaced client. Report uncertain delivery separately and never replay by assumption.

## Exercise an interrupted answer and the next send

A new registration line can conceal a lost response. Break the driver after transmission, then again with queued images, and verify one receipt and one reply per original message. A terminal may wrap a completed paste to an empty cursor line. Reproduce the exact width plus a near miss before changing recognition. Leave unverified text and existing drafts untouched. An expired delivery never grants permission to press Enter. See [client findings](../clients.md).

Keep concurrent browser tests open through successful dispatch. Also close the owner during an upload. Each window must retain its own draft in both cases. Test a saved local draft before the first archived response, because an empty draft hides accidental deletion during navigation.

## 24 December 2026 · Recovery across layers

A clear editor can still leave the next input blocked at the hub. Always follow the original attempt to its terminal state and prove eligibility of the next message. Exercise both supported terminals and concurrent typing. Validate a controller transition against real pending counts before rotating a live link. Distinguish the lifetime of the controller from the service and the authenticated browser. Track pre-sleep reads separately from post-resume reads.

A link count cannot prove report readability. Inspect screenshots at the narrowest approved width using realistic headings, long words and mixed Markdown. Check the first column width, cell alignment, touch targets, source copy and the return to formatted mode. Update the workshop first when layout changes.

Run reconciliation between a simulated loss and its acknowledgement. Observing an elapsed window must preserve the executor revision until evidence arrives. Separate transport failure, admission throttling and an otherwise unconfirmed local publication in diagnostics. Never infer that a missing confirmation permits a new request.

For a new server-side command, inspect the release allowlist before running the final matrix. Exercise both the staged release containing the command and the previous revision without it. A passing source-tree test cannot prove a command exists on a mounted application path.

Interrupt the first history read before testing offline composition. A late-read guard can prevent initialization until the network returns. Allow text in a separate local writer and keep submission disabled until the current recipient has been verified. Exercise the transition with a failed first read instead of relying on page loading speed.

## 24 December · Delivery and client identity

A correct running revision can still advertise the previous web version. Verify the approved version against the committed web constant as well as the header against the page. A changed header must not interrupt typing. Exercise entry, keyboard collapse, a quote jump and focus after background refresh together. Measure both bubble edges separately from the composer and compare the resting and focused sizes after an explicit blur.

## 24 December · Two drafts on the same phone

An empty earlier editor cannot show that a new offline writer hides saved input. Save a quotation with images, fail the first read, write another message, reload, open an independent window and duplicate the original tab. Send only the new text. Reopen the original conversation and check the exact previous text, image count and quotation. Retain the old editor reservation during the newer draft. Never trust a copied session hint as a lock.

Measure input acceptance, native queue entry and turn start independently. A visible reply provides no timing for earlier stages. Expiry of the initiating viewer can prevent a new progress post while the running agent is still allowed to reply to a transmitted message. Verify both operations before diagnosing a disconnected agent.

### 25 December 2026 · Loss of private state

The former publication hook treated a missing supervisor directory as a contributor checkout. A deleted private record could therefore remove the check precisely when authority was unknown. Keep managed checkout configuration in local Git configuration and validate the primary record before supervised work. Test with the private state removed in a disposable copy. Native sessions, credentials, approvals and device receipts are not recoverable from a public checkpoint. Preserve them independently. A read-only assignment cannot establish interactive readiness.

## Check the screen the operator really uses · 25 December 2026

The relay was accepted with a classic, focused Claude terminal. The operator's terminal showed a session name in the editor rule, and lost its drawn cursor as soon as the operator moved to the phone. Messages stayed waiting with no attempt and no visible reason. Exercise the named, full-screen and unfocused layout, and show why a message waits.

A shortened command output once hid a failed exit status. Read the recorded end line of each suite before claiming a result. The shared browser path and the development runtime must both be loaded outside the original client.

## Reproduce before closing as intermittent · 25 December 2026

A single sign-out failed twice with a 503 and stayed open as intermittent. One read holding the session row for longer than the one-second lock wait reproduces it every time. When a failure appears under load, hold the suspected lock deliberately in a second process before calling it random.

An inherited note called four modified files the operator's. Check the date and the first mention before repeating who owns something.

## A suggestion is not a draft

At rest Claude Code can show a proposed next message in dim text inside its empty editor. The relay read it as the operator's draft and held every phone message until someone typed in the terminal. The isolated client had suggestions disabled, so no exercise showed it, and an earlier suspicion had been dropped without a recording. Record the real screen at rest, with its colors, before discarding a hypothesis. The full-screen [terminal exercise](../../tests/terminal.py) now runs with suggestions, and the [editor cases](../../tests/editor.php) keep real drafts protected.

## A message pushed to the client loses its author

Typing in the terminal looked fragile, so two documented routes of Claude Code 2.1.358 were compared: an MCP channel and the messages between sessions. Both present the text as external content rather than the user's words, so a GO sent from the phone would no longer be one. The channel is a preview, needs a development flag, and gives no receipt. The terminal keeps the person's authority and the client's own record proves receipt. Reconsider if a supported route carries the user's identity and a receipt. No isolated trial was run, since the loss of authority was enough to decide.

## A capability needs both sides

Guidance was enabled on the server for a session whose relay had started without that option. The relay refused every guided message, silently and for ever. Check the running relay before enabling a capability, and let the side that receives a valid mark honour it. A refusal that repeats must end in a visible reason.

## An arrow function copies its captured references

A retry wrapped the main transaction in an arrow function, which copied the caller variable instead of keeping its reference. Refusals were no longer recorded in the audit journal. The audit exercise found it before delivery. The retry now belongs to the database transaction itself, so no caller has to wrap it.

## Parallel exercises can create their own failure

Several real-terminal runs started beside the full matrix raised the load to twelve, and short database locks expired in two suites. The failures were real product weaknesses, since the app never asked again, but the runs could not be compared. Run one matrix at a time and nothing heavy beside it. Correct the weakness, then repeat the matrix alone.

## A running supervisor keeps its old rules

The link of this project was reloaded after a new profile had been added for another one. Its supervisor, started before that change, could not read the new profile and stopped without a word, so the phone needed a new approval. A neighbour can no longer end a link that recovers, and every stop writes its reason. Before a reload, compare the start time of the supervisor with its own code, not only that of the relay.

## A part of a message is verified by its cursor

tmux drops the spaces at the end of a row. A message pasted in parts of 160 characters stopped halfway when a part ended with a space and the client drew no cursor of its own. The rest then blocked the conversation as an unsent text. Parts never end with a space now, the cursor position proves the trailing ones, and an incomplete paste is withdrawn as long as its exact text is alone in the editor.

## A relay that dies leaves its session open

A stopped supervisor could not close its session. The next approval of the same conversation then opened a second one with the same name and an empty history. The operator no longer knew where to write, and two messages went to the session that nobody served. A new offer now ends the silent connections of its own conversation and continues them. After any link that ends by itself, check the session list as the phone shows it, not only the state of the new link.

## A reply is not delivered until the phone shows it

Four replies to phone messages and five later reports of the same day never reached the phone, including a correction of a wrong instruction, which the operator then followed. The log only said that the link had reconnected. Tests used one tool at a time, while the agent often runs several together. Replay a real conversation through the readers after any change of client or of reading rule. After a delivery, compare the last reply written at the computer with the last one received by the phone. Text written between two tools can be recorded by the client as private reasoning, so the important part belongs in the final reply.

## A gesture that already existed was invisible

Copying a message worked, but nothing said so, and the operator reported that it was impossible. A margin existed at the top of a sheet and left with its content, although the register said it was delivered. Check a finished item as the person sees it, after one scroll and one touch, not only that the function runs.

## A tested part that never left the workshop

The reopening of a closed session passed every exercise, and its script was not in the list of delivered files. The operator had already been told that it worked. After a delivery, run each new command once against the service itself. A host command that calls the service is now compared with the content of the release.
