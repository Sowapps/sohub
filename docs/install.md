# Isolated development installation

## Upgrading to v1.3.0-r7

Back up the current installation. Use the [Forge upgrade and recovery procedure](forge-migration.md) to switch the gateway, apply [079](../database/079_launch_session.sql) after 078 and update the application. Check the release identity, private signal and active contacts. The first replacement of the gateway may briefly interrupt navigation. Resume an interrupted migration with the same revision and runtime after checking the journal and installed services. Do not downgrade during a pending migration. Keep the additive table when restoring compatible code after a verified switch.

Existing wrappers keep working without publishing an address. To offer a conversation, review the [registration and evidence requirements](protocol/launches.md#session-evidence-from-r7) on each participating host. Test a new session and loss of its permission. An unavailable address is never grounds to retry a start. The Android package follows the common revision with no native behavior change.

## Upgrading to v1.3.0-r6

Follow earlier upgrade steps as needed. Back up, apply [078](../database/078_capture_period.sql) and deploy the gateway configuration together with its public files. Validate the selected directory with the runtime user before replacing a gateway. Check anonymous association GET and HEAD and protected application paths before and after the switch. Observe recovery through the gateway and check fresh observations for active agents.

Upgrade the server before relays. Keep bindings and queues in place. Check the [capture contract](protocol/continuity.md) and [operation reports](protocol/operations.md). Older senders without a lot identifier keep individual reports. To roll back, retain the previous release and gateway files, restore the compatible relays and previous stack together, and leave the additive column in place. Check active bindings again before enabling sends. Never replay a decision with an uncertain receipt.

## Upgrading to v1.3.0-r5

Back up first. Follow earlier upgrade steps as needed. Apply [076](../database/076_device_guides.sql) and [077](../database/077_shared_text.sql) in order. Update the gateway mount and configuration together. Verify the public association and fallback page before stopping application processes. Confirm normal navigation, API responses and a fresh observation for each active binding after the switch. Gateway replacement can briefly interrupt the fallback itself.

Upgrade relays and refresh MCP clients before offering [night choices](protocol/plans.md#optional-night-decision) or action icons. A guide recommendation changes no rights. [Shared text](protocol/launches.md#reading-a-shared-text-file) remains disabled until a dedicated folder and explicit binding exist. Never grant a source checkout, a home directory or a secret store. The Android package follows the candidate version. No new native installation is required.

For rollback, stop new publishers first, retain the database and verify the earlier client's ability to read pending actions. Preserve outstanding decisions and never replay them. Roll back the gateway configuration together with its mount. Recheck the public association and keep any unresolved outcome visible.

## Upgrading to v1.3.0-r4

Follow the earlier upgrade steps as needed. Verify the backup before applying [074](../database/074_permission_observation.sql) and [075](../database/075_permission_alert.sql) in order. The first adds optional receipt evidence. The second keeps the binding between a permission alert and the current offer. Both changes are additive. Older activity without an offer marker retains advisory notification behavior.

Upgrade the server and worker together before the relays. Preserve the active binding and verify the same contact after a fresh poll. Refresh the session MCP at the next client start for [local evidence](protocol/permission-evidence.md). Using [all SoHub tools](../scripts/dev/README.md) remains an administrator decision. Existing permissions stay unchanged. A package version change alone requires no Android action.

If switching back, stop updated relays first. An older server may reject new observation fields and cannot check alerts by occurrence. Keep both columns, check migration compatibility and never restore a backup over newer data as a routine rollback. Treat any pending decision as uncertain until the live request is checked again.

## Upgrading to v1.3.0-r3

Verify a database backup, then apply outstanding migrations through [073](../database/073_reception.sql). The new table holds per-field overrides with unique scopes, using PostgreSQL 15 or newer. An empty table selects the factory behavior. Keep the table during a compatible rollback. Stop on a failed migration and review recovery separately before any restore.

Switch the server before terminal relays or [standalone channels](workstation.md). Wait for a fresh poll on the original binding. Refresh MCP inventories where needed and preview [reception](protocol/reception.md) with a small text and a larger code sample. Old readers do not negotiate these settings. Preferences are not access controls. Verify the actual reader before relying on them. The signed Android package advances the shared version only.

## Upgrading to v1.3.0-r2

Back up the database, verify the backup and apply outstanding migrations through [072](../database/072_text_receipts.sql) before switching servers. This adds two optional timestamps and a delivery signal. Earlier receipts stay unknown. Stop a failed upgrade before replacing clients. Use a schema-compatible server for recovery. An older installation rejects an unknown migration. Restoring a backup is a separate recovery decision.

Upgrade the server before terminal relays and the [workstation connector](workstation.md). Preserve the exact binding and any pending handoff. Verify a fresh observation, then test retrieval by the original outer ID. An older tool inventory may need a client reload to expose newer selectors. A successful health check cannot prove the recipient received a message. The APK uses the same signing identity and advances the installation version only. The new receipts come from the web application and server.

## Upgrading from v1.2.0

For v1.3.0-r1, take a verified backup and apply [migration 071](../database/071_batch_replies.sql) before switching the server. Existing dispatches retain the previous quotation behavior. Update relays to negotiate [grouped replies](protocol/batch.md#agreement-at-dispatch). The v1.2.0 migration check rejects schema 071. For recovery use a release that recognizes that schema.

Update the [workstation plugin](workstation.md) as well to recover a peer lookup after an access expiry. Check the version loaded by the current client. An active channel alone does not establish that its tools are current.

## New installation

Use PHP 8.5 with pdo_pgsql, Sodium, OpenSSL and Argon2id, Composer, PostgreSQL 18 and matching client utilities. Start with an empty database accessible only to the installation and a dedicated role. Keep secrets and the checkout outside the document root. Run the following in a fresh checkout. Supply PGUSER and PGPASSWORD through the host's secret configuration as needed.

```sh
composer install --no-dev --no-plugins --no-scripts --no-interaction
export SOHUB_DSN="pgsql:host=$PGHOST;dbname=$PGDATABASE"
export SOHUB_ORIGIN=https://hub.example.org
export SOHUB_ACCOUNT_ORIGIN=https://account.example.org
export SOHUB_MCP_ORIGIN=https://mcp.example.org
umask 077
export SOHUB_SIGNING_KEY_FILE="$PRIVATE/issuer.pem"
export SOHUB_AUDIT_KEY_FILE="$PRIVATE/audit.key"
export SOHUB_BACKUP_KEY_FILE="$PRIVATE/backup.key"
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out "$SOHUB_SIGNING_KEY_FILE"
openssl rand -out "$SOHUB_AUDIT_KEY_FILE" 32
openssl rand -out "$SOHUB_BACKUP_KEY_FILE" 32
php scripts/migrate.php
php scripts/health.php
php scripts/install.php
```

Set PRIVATE to a new private directory before running the commands. Only generate keys once. Retain them separately from database backups. The examples use local private files for development. Protected key storage and rotation must be reviewed before any wider use. Replace all three origins with distinct HTTPS sites. Configure Apache to route each site to the single front controller in `public/index.php`, with only `public/` exposed. Preserve Authorization, host and HTTPS. Disable directory listing, request body logging and query strings in access logs. Disable PHP error display. The application does not trust incoming forwarded headers. Keep the host's existing authentication separate.

The setup command reads organization, administrator name and email from three input lines. Open the private one-use link it prints, choose a password and sign in at the hub's `/app/`. Select the organization and register the first computer. Another device signs in independently and requests association using the one-time code. The computer reviews the request. Do not copy invitation links into logs or tickets. Repeating setup after activation must fail. Run migrations again before upgrades. A second run on an unchanged installation must apply nothing.

Use `php scripts/worker.php --once` to reconcile delivery references. A supervised worker without that argument performs periodic work. For optional notifications supply SOHUB_PUSH_PEM (path to a dedicated P-256 private key), SOHUB_PUSH_CONTACT (mailto address) and SOHUB_PUSH_KEY (base64 of an independent 32-byte endpoint encryption key). Keep the same settings on the hub and worker. Missing notification settings leave messaging available.

Register a trusted app using `php scripts/install.php --app NAME EXACT_HTTPS_CALLBACK` and grant access from the people page. For an assistant use `--assistant` with Claude, ChatGPT or Codex and its independently verified exact callback. No callback discovery is performed. See [identity](protocol/identity.md).

For a backup set PGHOST to the local socket directory and PGDATABASE to the source name. Run `php scripts/backup.php create /absolute/new-file` then `php scripts/backup.php verify /absolute/new-file`. To test restoration select a different, empty, isolated database with PGDATABASE and run `php scripts/backup.php restore /absolute/new-file`. Keep that copy disconnected from the web and worker. Earlier access and data can reappear. A successful integrity check alone does not permit reopening. Reconcile withdrawals and erasures before using a restored instance. The logical copy stays offline. Use the physical recovery procedure below for reopening.

To exercise the conversation from an associated phone with organization administrator rights, open access management on that phone and enroll a new host. Transfer the one-time API credential only to that host. Its locally selected sessions use the [host contract](protocol/access.md). Other browsers do not inherit their contacts. Enable the [host link](link.md) on an explicitly selected agent. An observer alone leaves messages waiting.

For a lost installation administrator password, run `php scripts/install.php --recover` on the private installation console. Supply the administrator email on standard input. The one-use link expires in ten minutes. A replacement invalidates the previous link. Completing recovery closes existing sign-ins and records the recovery without the link or password. This operation cannot reopen a disabled account.

## Reopen a dedicated PostgreSQL cluster

The supported recovery path uses a verified physical base backup, complete PostgreSQL write-ahead logs (WAL) and an independent, trusted latest checkpoint. A logical dump alone cannot establish freshness. Migration 021 adds an application gate. Logical exports omit the gate row. Never insert it in a copy to bypass a hold.

1. Before relying on recovery, arrange protected physical backups and continuous WAL archiving outside the cluster. Protect both as sensitive data, separately from application keys. Set permissible loss and recovery time with the operator. This procedure requires a complete cut through the last authorized change. It covers a dedicated installation, with no tenant merge.
2. Quiesce the application, agent links and workers. With the local PostgreSQL administrator environment (PGHOST as an absolute Unix socket directory and PGDATABASE as the installation database), run `php scripts/recovery.php mark`. Independently record the returned identifier and confirm successful archival through the named point. The source must stay fenced from further writes for this checkpoint to remain authoritative. If the latest cut is unknown or incomplete, keep the target offline.
3. On an isolated host, verify the physical copy with pg_verifybackup. Restore the archived WAL through the trusted PostgreSQL restore command with `recovery.signal`, no upstream connection, no TCP listeners, private socket, hot standby, `recovery_target_name = 'sohub-<identifier>'` and `recovery_target_action = 'pause'`. No network egress or consumers. Confirm the original writer is fenced. Never take the expected identifier from the restored database.
4. Point PGHOST at that private socket and run `php scripts/recovery.php resume <identifier>` using the independently confirmed value. It checks the paused target, schema and marker before resuming replay and releasing the application gate. Verify health, withdrawal and erasure outcomes in isolation. Investigate uncertain deliveries before restoring connectivity. On any failure keep the copy isolated and repeat from a clean copy.

This path preserves the actual committed state at the trusted point. It gives no authority to resurrect pre-withdrawal data after losing later WAL. It does not impose a new global credential expiry policy. Without a trusted final cut after an unplanned loss, reopening remains unsupported.

Run `python3 -IB tests/recovery.py` as a non-root user with local PostgreSQL 18 tools. The drill uses two private disposable clusters, no TCP and synthetic data.

## Forge development services

The project provides `docker/compose.forge.yaml` and `bash scripts/dev/forge.sh ACTION` for the persistent development installation. This is separate from disposable test containers. Use only the Forge account’s rootless Docker engine. The persistent Compose project is `sohub`. Port 8101 forwards to the unprivileged nginx gateway on port 8080. It forwards requests to Apache on the private service port 80. Neither Apache nor the database publishes a host port. Only the internal nginx location can read the application image volume after authorization. See [image delivery](link.md#image-delivery).

| Action | Effect |
| --- | --- |
| `check` | Validate the definition with placeholders. No Docker engine access or credential generation. |
| `prepare` | Build project-specific Web5 base and PHP 8.5 images from the Forge recipes and fetch PostgreSQL 18 and the pinned nginx and Mercure images. |
| `plan` | Identify a code, schema, runtime, stack or initial delivery. Report runtime availability. |
| `build` | Prepare a missing PHP runtime from committed build inputs. Leave running services alone. |
| `start` | Initialize or apply infrastructure, runtime and schema changes. Prepare keys and migrate with writers stopped on this path. |
| `deploy` | Replace only the web service, worker and relay with the selected committed code. Forbid builds, pulls, dependency restarts and schema changes. |
| `revision` | Verify each running image, release label, read-only mount, stored content, queue and private live delivery. |
| `check-rollback` | Run the previous compatible release's health check in a disposable container against the current database. |
| `rollback` | Switch back to the recorded compatible code and run the same checks. |
| `install` | One-time account setup on standard input as described above. Keep the resulting invitation private. |
| `status`, `health` | Inspect the project services and run the database and queue check. |
| `restart`, `stop` | Restart the three application processes with existing images, or stop all six services. Preserve data. |

Use the launcher for all changes. The runtime key includes the PHP base image ID, runtime Dockerfile stages, Composer inputs and server configuration. The first transition can reuse the previous combined image after checking its base layers and recorded revision. All application directories are then hidden by read-only bind mounts. The serving revision is the container label `com.sowapps.sohub.revision`. The old image label identifies the original build.

Releases in `local/forge/releases/` come from Git archives. Preserve the active and prior directories, the runtime tag and the private `releases.json` record. A code switch checks both snapshots in advance. It leaves the web running while replacing the worker and relay, verifies their revision and mounts, then replaces the web alone. The releases must support the same queued work and events during this brief overlap. Stop deadlines stay unchanged. Automatic recovery after a failed switch restores the web first, then the background services and verifies the whole application. If the switch or the recovery itself is interrupted, the private record retains the last known code and blocks further delivery. Inspect `status`, run `rollback` with the same stack configuration and confirm `revision`. Use separate backups for database and infrastructure changes. Code rollback cannot reverse a migration.

Review `local/forge/deployments.jsonl` after each switch. For code changes, `phases` reports elapsed seconds, services, recovery and success for each group. The whole switch includes verification. The local gateway is sampled throughout, including recovery. Compare `sampled_outage` with the five-second target separately from the total duration. It estimates HTTP downtime and does not measure message delivery. Run `python3 -IB tests/release.py` for the isolated ordering, failed switch and recovery checks.

Only run the engine operations under authorized development access. The project needs independent control of its own services. An infrastructure-managed launcher can enforce that scope. Never delegate privileged execution of a writable project script or arbitrary Compose files. Keep the connector on the agent host. No Docker socket, tmux socket, working sessions or home directory are mounted in the application.

The Forge start script adds two independent Mercure keys to the instance settings. Only the gateway exposes a subscription path. Use [the streaming probe](../scripts/dev/README.md) to check the private path through PostgreSQL and the hub. Ordinary refresh remains available independently.

Retain the private `local/forge/instance.env` (0600) together with the separate database, key and private image volumes. Protect all three before an update. Restore the image volume from the same checkpoint as the database. Database recovery alone cannot restore the image bytes. For optional push set `SOHUB_PUSH_PEM=/var/lib/sohub/push.pem` and the approved mailto contact in the private settings. Never commit credentials or post setup links.

The Forge origins are `sohub.forge.sowapps.com`, `sohub-account.forge.sowapps.com` and `sohub-mcp.forge.sowapps.com`. The proxy preserves the Host and forwards the HTTPS scheme. The browser uses the Forge sign-in on each address. The [host link](link.md) on the Forge has a separate loopback route for API and MCP. Check the browser and the local route independently.

For direct setup on an empty installation, use `php scripts/install.php --temporary` instead of issuing an invitation. Supply the same three fields on standard input. Protect standard output and deliver the generated password privately. It expires in 24 hours. The first sign-in requires a different password of at least 15 characters. An existing user can change their password from My account. For a regular user who has lost access, an installation administrator who administers all their organizations can issue a temporary password from People. Verify the recipient before resetting. The reset ends existing sessions immediately. Use console recovery for installation administrators.
