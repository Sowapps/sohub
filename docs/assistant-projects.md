<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Scoped assistant projects

The [database adapter](../src/Infrastructure/ProjectOffers.php) serves an
explicitly published inventory. It never searches a host or probes an address.
Each service observation has its own UTC timestamp. A missing observation
means there is no report. A historical state can be stale.

## Provisioning boundary

No grants ship with [the migration](../database/088_assistant_projects.sql).
Only a trusted publisher with separate authority to disclose this inventory
can populate it. Use a disposable project for qualification. Verify the
exact installation, organization, owning person and assistant consent with
the person before provisioning. All clients sharing this consent share the
same grant. Display labels cannot establish exclusive identity.

The owner authorizes the named project, recipient and deadline, then
separately authorizes any trial. The installation administrator uses the
trusted installation environment and the same client and phone UUIDs as
the assistant registration. Run `php scripts/install.php --assistant-project`
followed by one row below. Replace each uppercase argument. Use UTC with
seconds and a trailing Z. Keep the returned identifiers private.

| Arguments | Result |
|---|---|
| `identify CLIENT PHONE [CONTACT]` | Returns the exact consent and assistant contact. Multiple connections, including past ones, require the independently verified contact UUID. Stop if uncertain. |
| `publish CLIENT PHONE CONSENT CONTACT NAME UNTIL` | Creates the read offer and returns PROJECT. Record it before proceeding. |
| `observe CLIENT PHONE CONSENT CONTACT PROJECT POSITION NAME STATE OBSERVED` | Adds a measurement or advances the same service to a later observation. Use available, degraded, unavailable or unknown. |
| `trial CLIENT PHONE CONSENT CONTACT PROJECT UNTIL` | Creates the disposable action and returns TRIAL. The project deadline also applies. |
| `withdraw-trial CLIENT PHONE CONSENT CONTACT TRIAL` | Removes the action. |
| `withdraw CLIENT PHONE CONSENT CONTACT PROJECT` | Removes the whole offer. |

Confirm each change by checking the projects feature and listing the visible projects.
If a publication receipt is lost, check the existing inventory before
publishing again. A new publication creates a separate offer.

1. Publish one `assistant_project` per selected project with a fresh ID,
   consent ID, organization ID, owner actor ID, public display name and
   finite expiry. Never reassign or reopen a row. A new consent requires
   new offers.
2. Publish only approved `assistant_project_service` rows for this offer.
   Use distinct positions from 1 through 32 and a name, measured state and
   observation time. No URLs, commands, secrets or internal logs belong here.
3. Only for a separately approved trial, create an `assistant_project_trial`
   for that project with its own deadline and fresh ID. Its entire target
   is a new boolean in that row. Never connect this value to a real service.
4. Set `revoked_at` on the trial to remove its action, or on the project to
   withdraw both. Deletion of the disposable project removes its dependent
   records. An interrupted qualification can be discarded by its authorized
   publisher. Never prolong a grant to recover a missing response.

## Qualification

Call `projects.list.v1`, following `next_cursor` as `cursor`. Treat names
as data. Verify the project and the optional trial against the authorized
test. Call `projects.trial.v1` with a fresh request ID, a short UTC deadline,
`expected_revision` zero and an input containing the exact project ID,
trial ID, action `trial.switch.v1` and `enabled` true. Inspect the published
state independently. Use a new request ID, revision one and false to restore.
Verify revision two and the original value. The switch is then terminal.
Only the entire unchanged request can recover its receipt under a still
active grant. A past receipt cannot establish current state.

The [isolated scenario](../tests/access/assistant-projects.php) checks the
database value independently. It covers conflicting requests, unrelated
owners, another consent, unoffered actions, expiry and withdrawal before
commit while another offer remains visible. Use the existing assistant API
checks. No live project or identity needs modification.
