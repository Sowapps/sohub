<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Relay check

Use `python3 -IB scripts/dev/relay-check.py --batch first second` for several known profiles. The command checks each separately without sending a signal. Exit 0 requires all profiles ready for reload. Exit 1 means at least one refusal and exit 2 means invalid arguments. Check the per-profile reasons even when other profiles are healthy. With `--json`, batch output is an array in request order. The single-profile format is unchanged.

`last_renderer_event` is the latest recognized transition in the last 32 KiB of the private relay log. A null result means no evidence. A timeout, renderer or pipe failure is independent of chat. The relay retries checks on its own. A `ready` transition means only the renderer passed its check. Confirm a fresh image in the live viewer. The diagnostic never emits log text or changes reload eligibility.

`last_binding_event` reports the latest local [binding retry](links.md) in the same window. `last_supervisor_event` reports the controller's last recognized recovery or refusal. Each field can read `recovered`, `changed`, `unavailable` or null. A retry can recover while the other check still fails. A direct first-pass refusal need not emit a retry event. These observations cannot establish the cause of an interruption, current access, delivery of a reply or permission to reload.

`scripts/dev/relay-check.py` tells whether one [managed relay](links.md) is healthy, runs outdated code and can be reloaded. It changes nothing, sends no signal and never prompts.

```sh
python3 -IB scripts/dev/relay-check.py NAME
python3 -IB scripts/dev/relay-check.py NAME --json
```

Run it from the serving checkout, as the user who owns the relay. Exit status is 0 when a reload is ready, 1 when it is refused and 2 for a wrong command.

## Reading the result

- `health` is `healthy`, `degraded`, `stopped` or `unknown`. It reflects local observation only. The server side of the pairing is not queried.
- `relay.outdated` and `supervisor.outdated` compare file dates with process start times. A `null` value means unknown.
- `pairing.remaining_seconds` is the time left before the approved deadline. `pairing.recovery_frame` says whether a resume frame exists. It is informative and never opened.
- `ready_for_reload` is true only when `reasons` is empty. It does not mean that a reload is needed, or authorized. `links.py reload NAME` checks authority, repeats the diagnostic and pins the relay with a Linux process descriptor before replacement. Before signalling the pinned process, reload also checks the live owner, organization, exact contact and thread using the service's read-only `scripts/resume.php --check` mode. An older service that lacks this mode refuses the request. The controller and the agent keep running.

The answer is a snapshot. Run the reload right after it.

## Refusal reasons

| Code | Meaning |
|---|---|
| `profile_unreadable` | The profile is missing or invalid. Nothing else was checked. |
| `controller_unknown`, `not_registered` | The controller state cannot be read, or is not exactly registered. |
| `deadline_too_close` | Three minutes or less remain. |
| `profile_refused_for_recovery` | The supervisor would refuse this profile after a relay exit. |
| `client_unverified` | The pane, client process or transcript cannot be verified. |
| `binding_conflict_or_unknown` | Another link may hold the same pane or conversation. |
| `publisher_unavailable` | The ledger does not hold exactly one listening publisher socket. |
| `relay_not_unique_or_missing`, `relay_changed_during_check` | There is not one stable relay process. |
| `relay_code_unknown`, `supervisor_code_unknown` | Code age cannot be established. |
| `supervisor_unverified` | The parent of the relay is not the supervisor of this profile. |
| `supervisor_outdated` | A reload would not replace the older supervisor code. Assess it first. |
| `profile_written_after_supervisor_start` | The supervisor may hold a different profile and end the pairing. |
| `submission_recent`, `submissions_unknown` | A message may be in progress, or the ledger cannot be assessed. Retry a recent one later. |

`profile_written_after_supervisor_start` is deliberately cautious. Lease extensions and supervisor restarts can also rewrite the profile. For an older controller or a later write, the check accepts a matching live command, compatible lease times, matching public configuration and three distinct inherited handles shared with that controller (turn buffer, recovery pipe, lease pipe). A change in the pane or loss of one handle disqualifies this exception. This checks compatibility of the handover, not the contents of the pipes or a server session. The controller itself is not replaced.

## Privacy

The output holds the chosen profile name, fixed codes, booleans and durations. It never holds paths, identifiers, labels or message text. As a reload does, the check reads the profile, the end of the private status log and the last line of recent ledger entries. None of it is printed.

## Limits

Relay code means `scripts/link.php`, `src/Link` and `src/Protocol`. Supervisor code means `links.py` and `driver.py`. Dependencies, images and configuration elsewhere are not compared. A relay of the separate `forge-link.py` controller is not covered.

## Tests

`python3 -IB tests/test_relay_check.py` uses temporary fixtures and mocks, with no tmux, Docker or client.

The profile tests simulate a normal lease extension, changed target, missing inherited pipe and a refused live owner. The [filing checks](../tests/access/filing.php) independently confirm that the read-only owner check leaves the archived state unchanged. A missing or ambiguous identity requires separate diagnosis, never a new pairing by default.
