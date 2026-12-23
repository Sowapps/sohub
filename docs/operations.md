# Operations

[Installation](install.md) · [Development and testing](development.md)

## Database updates

For a fresh, dedicated PostgreSQL database set `SOHUB_DSN` and run `php scripts/migrate.php`. For an update, stop writers first, take a verified backup and run the same command once. The command checks the installed migration history and applies pending scripts in one transaction. Requests never run migrations.

A failed transaction leaves the previous schema intact. A successful update has no automatic downgrade. Keep the previous application and matching database backup together. Test recovery in isolation before enabling clients or delivery. Production recovery policy is still pending.

## Delivery maintenance

On an initialized test installation, `php scripts/worker.php --once` runs one reconciliation pass. Without `--once` it schedules bounded passes every minute and exits after an hour for supervisor recycling. The Messenger transport stores delivery IDs only. A host must still have a current assignment and obtain a fresh dispatch before any external write.

## Isolated database recovery

Use a trusted maintenance host with the PostgreSQL 18 client and PHP sodium. Keep a random 32-byte binary key in an owner-only file outside the repository and backup storage. Set `SOHUB_BACKUP_KEY_FILE` to its absolute path. Use a dedicated database and a private archive directory.

```sh
PGDATABASE=sohub php scripts/backup.php create /backups/sohub.db.enc
php scripts/backup.php verify /backups/sohub.db.enc
PGHOST=/run/postgresql PGDATABASE=empty_test php scripts/backup.php restore /backups/sohub.db.enc
```

Verification authenticates the archive. Test restoration separately into an empty database on an isolated local server, with clients and workers stopped. Roles, privileges, external secrets and installation configuration are separate. The command never starts the service. The logical copy stays offline. The [controlled recovery drill](install.md#reopen-a-dedicated-postgresql-cluster) uses a physical backup and archived WAL.

For local supervision run `php scripts/health.php` with `SOHUB_DSN`. This read-only check reports migration consistency and aggregate delivery counts. Exit 1 indicates an unavailable schema or queue drift. Failed and uncertain deliveries need separate review. This check does not attest to identity, worker liveness or network readiness.

## Organization audit

The registry records completed operations and business refusals after resolving a caller. The application must supply a dedicated audit key per organization through `AuditKeys`. Fixtures use public test keys. No production key provider is bundled.

Audit records contain references, pseudonyms and outcomes. Verification checks the retained sequence and individual records in pages. The maintenance adapter can expire a verified prefix under an explicit retention period. No timer or default retention period is enabled. Replacement of the entire database by a valid earlier snapshot cannot be detected from the database alone. Authentication failures before context resolution and installation administration require separate logging.
