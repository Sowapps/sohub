<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Resuming a Forge migration

The [development installation](install.md#isolated-development-installation) uses a private checkpoint for each full switch from v1.3.0-r7. The first upgrade from r6 changes nginx configuration. Use the authorized `bash scripts/dev/forge.sh start` path after checking the backup, pinned gateway image and release plan. Initial gateway replacement can briefly interrupt navigation. The [gateway checks](../scripts/dev/README.md#gateway-availability) precede application shutdown.

## After an interruption

1. Inspect `bash scripts/dev/forge.sh status` and `bash scripts/dev/forge.sh plan`. Preserve the exact committed checkout, runtime image, instance settings, gateway directory, volumes and private `local/forge/releases.json`. Its `current` entry remains the previous release until verification. A pending `migration` entry identifies the target and last completed stage. An old deployer cannot interpret this entry.
2. Confirm the previous command and its one-off setup container have exited. A surviving `sohub-migration` container holds its name until removal. Wait for it to finish. Investigate an unresolved operation before retrying. Keep the gateway running.
3. Under the existing deployment authority, run `bash scripts/dev/forge.sh start` again on that exact revision. A different target, unexpected service revision, runtime image, release mount, gateway mount, recorded database container or invalid history stops recovery. Preserve the affected state and investigate any mismatch. Never erase the journal, restore older code over a pending migration or force a downgrade.
4. Run `bash scripts/dev/forge.sh revision` and verify normal navigation, the manifest and the public Android association. The journal clears after the application, gateway and database checks pass. Earlier releases remain on disk. A successful full switch leaves no automatic rollback candidate.

## What survives

Before resuming, the deployer checks the identities of existing containers, including stopped ones. The original gateway may still be present at `prepared`. Later stages require the selected gateway mounts. A missing gateway can be started and a stopped candidate can be restarted in place. During an interrupted application replacement at `migrated`, the target can coexist with stopped originals. After `started`, every remaining application container must match the target.

| Last checkpoint | Next operation |
| --- | --- |
| `prepared` | Reconcile the gateway and check its actual read-only mounts and files. |
| `gateway` | Start the database and record its container identity. |
| `database` | Stop application processes and confirm they have stopped. |
| `stopped` | Check persistent keys through the [setup script](../docker/forge-keys.sh). Partial key sets require investigation. |
| `keys` | Run the [transactional migrator](../src/Infrastructure/Migrations.php). It locks and verifies installed history before applying pending scripts, including after a lost commit receipt. |
| `migrated` | Recheck schema and queue health on resume, then bring up the application and hub without replacing the gateway or database. |
| `started` | Check health again on resume, restore stopped services if necessary and verify the serving release. |

The deployer rechecks the gateway on every attempt. An empty `migration` file in the selected public mount keeps the SH update indication active during gateway fallback, even after the code-switch timer expires. The file carries no release data and changes no application response. Browser recovery still depends on the application manifest. A stopped gateway, proxy outage or unverified operation receipt needs separate investigation.

Run `python3 -IB tests/release.py` for [simulated interruptions and refusals](../tests/release.py) and `python3 -IB tests/maintenance.py` for [local nginx and browser checks](../tests/maintenance.py). Neither exercises a live Docker deployment.
