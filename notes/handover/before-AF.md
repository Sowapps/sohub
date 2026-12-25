# Return point · before the AF handover

Use this page when the operator asks to go back to the state before the handover, or asks what existed then. Two annotated tags mark the boundary.

| Tag | Commit | Meaning |
| --- | --- | --- |
| `v1.1.0-r1` | `e24879719a31f64a8eeace69ba1b56cd9987b662` | Application candidate delivered by AE. Last revision under the previous supervisor. |
| `handover-AF` | `c9a193cc60e82d50ace97b1b5f0671d90d2988a8` | End of the handover. Same application, new supervision tools and notes. |

`v1.1.0-r1` is a candidate label. The stable release remains `v1.0.0`.

## What existed before

- The complete V1 conversation and the 17 additions of [v1.1.0-r1](../../docs/governance/v1.1.md), with migration 037 as the last schema change.
- Supervision by Codex alone. No tracked `notes/`, no `CLAUDE.md`, no holder or transfer controls.
- Still open at that point: [retained feedback and reliability work](../backlog/after-AE.md), physical Android and external provider checks, three indeterminate deliveries that must never be replayed.

## What the handover changed

Seven commits and 23 files, limited to documentation, supervision scripts and their tests. No change under `src`, `web`, `public`, `database` or `docker`. The [AF checkpoint](AF.md) describes the outcome.

## Procedures

The operator chooses which of these is wanted. "Go back" can mean the code, the running service or the supervisor. Ask when it is unclear. Looking needs no approval. Every restoration needs an approved plan. These steps were reviewed against the tools and **have not been rehearsed**.

**Look at the earlier state.** Nothing is modified.

```sh
git diff --stat v1.1.0-r1 handover-AF
git show v1.1.0-r1:AGENTS.md
git log --oneline v1.1.0-r1..main
```

For a full copy, clone the repository into a new directory and check out the tag there. Never switch the primary checkout, which holds unrelated local work.

**Restore the application code.** In an isolated clone of current main, restore the application paths from the tag, run the full acceptance, then publish a new commit. History is never rewritten.

```sh
git restore --source=v1.1.0-r1 --staged --worktree -- src web public docker
git diff --cached --stat
```

Compare `scripts`, `tests`, `composer.json` and `composer.lock` separately. The application uses some scripts, and others belong to supervision. Keep every migration already applied. If migrations were added after 037, the earlier code may be incompatible with the current database. Stop and present the options.

**Restore the development service.** While `forge.sh revision` reports `e248797`, there is nothing to do. `forge.sh rollback` returns to the previous compatible release recorded on the host, which is not necessarily this one. It refuses when none exists, as after AE. For any later release, publish the restored code as above and use the normal delivery. A migration cannot be reversed by a code change.

**Give supervision back to Codex.** Use the [reverse transfer](../../scripts/dev/README.md#supervisor-handover) with its own approved plan and checkpoint. Do not delete the handover tools to simulate it. Restoring the files of `v1.1.0-r1` does not change the holder.

## What Git cannot restore

- The database, keys and image volumes. No database backup is recorded for this boundary. Data created since then stays when only the code is restored.
- Phone pairings, running sessions, client conversations and quota counters.
- The private daily log, approvals and the operator's four unpublished working files. The private log records where their copies are kept.
