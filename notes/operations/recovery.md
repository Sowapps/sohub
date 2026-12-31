# Replacement supervisor recovery checklist

Run everything from the repository root. Start at the [tracked checkpoint](../handover/README.md). Read only until the operator gives an explicit GO for a named plan. A missing private record is never a reason to guess. Verify what the clone can show and report the rest.

## 1. Rediscover evidence

1. Read `AGENTS.md`, `docs/development.md`, `scripts/dev/README.md`, `docs/links.md` and `docs/governance/README.md`.
2. On the development host read the host guide and the latest private handoff in `local/docs/suivi.md`. If either is absent, say so and continue with public evidence.
3. Read `docs/governance/planning.md`, `lessons.md`, `v1.md`, `releases.md` and `changes.md`.
4. Compare the conversation with any private `local/supervisor/active.json`. Stop on conflict.

## 2. Provision an approved isolated environment

```sh
git config --local core.hooksPath scripts/dev/hooks
composer install --no-plugins --no-scripts
SOHUB_TEST_DSN='pgsql:host=localhost;dbname=sohub_test' php tests/run.php
python3 -IB tests/planning.py
bash scripts/dev/test-docker.sh --check
bash scripts/dev/forge.sh check
```

On the development host, run `source local/runtime/env.sh` from the primary checkout first when it exists. The default PHP there can be older. `tests/agent.py` then times out waiting for a connection instead of naming the version. Browser checks need `PLAYWRIGHT_BROWSERS_PATH=/srv/forge/tools/ms-playwright`. An isolated clone also needs `vendor` and a link to `local/runtime`.

Requirements are PHP 8.5 with pdo_pgsql, Composer, a dedicated PostgreSQL 18 test database whose role can create a schema, Node 24, Chromium and Playwright for browser checks, and tmux for terminal checks. Keep database credentials outside the checkout.

## 3. Verify without touching data

| Area | Commands |
| --- | --- |
| Git | `git status`, `git log -5 --oneline`, `git config --local core.hooksPath` |
| Containers | `bash scripts/dev/check-docker.sh` (exit 2 usage, 3 configuration, 4 engine, 5 image) |
| Hosting | `bash scripts/dev/forge.sh status`, `health`, `plan`, `revision` |
| Quota | `bash scripts/dev/forge.sh quota` for both providers, `python3 -IB scripts/dev/usage.py` for a Codex turn |
| Logs | `bash scripts/dev/checks.sh status`, then `bash scripts/dev/checks.sh log RUN` |
| Delivery | `bash scripts/dev/forge.sh sessions`, `queue`, `receipts`, `python3 -IB scripts/dev/diagnose.py` |
| Phone links | `python3 -IB scripts/dev/supervisor.py status`, `python3 -IB scripts/dev/links.py list`, `python3 -IB scripts/dev/links.py status NAME`, `python3 -IB scripts/dev/agent.py status` |
| Sibling profile | `python3 -IB scripts/dev/profile.py check NAME PROJECT LABEL` |

On the shared host do not run `deploy`, `start`, `build`, `rollback`, `install`, `prepare`, `apply`, `upgrade` or any quota redemption without an approved plan.

## 4. Failure safeguards

- A stale, incomplete or unverified status is inconclusive. Recheck from the host process namespace and never retry on status alone.
- Never send terminal input, Escape or key tests to a live pane.
- A changed pane, client or transcript needs a fresh check and a new device approval. Never rebind or copy a credential.
- Quota is shared. A reading cannot be attributed to one project. Never redeem a reset or purchase credit without current explicit authorization. Never generate a new key for an uncertain attempt.
- An interrupted deployment blocks further delivery. Inspect `status`, then `rollback`, then confirm `revision`. Code rollback cannot reverse a migration.
- Use only the project launchers. Pass no arbitrary Docker arguments and run no global cleanup.
- A dirty or conflicting working tree is reported to the operator. Nothing is deleted or reset to resolve it.
- Browser or synthetic push results never prove delivery to a physical phone.

## 5. Not restorable from a public clone

- Everything under the ignored `local/` tree, including daily working notes, supervisor binding and approval record, Forge settings, release and deployment records, link profiles, ledgers, check records and assignments.
- Database, key and image volumes, push key and all credentials.
- Device pairings and approvals, which need a new gesture on the intended phone.
- Running tmux sessions, client conversations, transcripts and quota counters.
- Original approval evidence, private correspondence and raw measurements. Preserve each decision and its implications in the tracked registers.
