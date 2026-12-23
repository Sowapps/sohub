# SoHub

SoHub connects people, devices and agent sessions through a shared [protocol](docs/protocol/README.md).

SoHub can register a host and its selected tmux sessions, queue text messages and correlate replies. The web client also manages devices, existing members, organization roles, installation locks and scoped personal tokens. See [access and lifetimes](docs/protocol/access.md).

The [account module](docs/protocol/identity.md) handles invitations, interactive sign-in, application access and registered assistant consent. See the [installation guide](docs/install.md). Service and personal credentials are verified by the bearer adapter. Checked input requires explicit host selection and a supported direct tmux client. A message accepted by the hub can remain pending until expiry. The [local link](docs/link.md) can return a final Codex or Claude Code reply through MCP. No physical phone round trip has been verified.

[Governance and planning](docs/governance/README.md) · [Lessons](docs/governance/lessons.md) · [V1 progress](docs/governance/v1.md) · [Tools](scripts/dev/README.md) · [Design decisions and mockups](docs/design/README.md)

## Development

Use PHP 8.5 with pdo_pgsql, Composer and a dedicated PostgreSQL 18 test database. Set PGUSER and PGPASSWORD through the environment if needed. The test role needs permission to create a schema. Tests use a fresh randomly named schema and remove it on exit.

```sh
git config --local core.hooksPath scripts/dev/hooks
composer install --no-plugins --no-scripts
SOHUB_TEST_DSN='pgsql:host=localhost;dbname=sohub_test' php tests/run.php
```

Append `--http` to run a separate TypeScript client with Node 24 against a short-lived PHP server on loopback. It checks both MCP revisions and retries an API write over MCP. With the same test database, run `php tests/access.php` for the management, service and personal credential checks. The optional mobile acceptance test requires an existing Playwright installation with Chromium. Set `PW` to its module directory and run `php tests/access.php --browser`. Both HTTP test clients use Node. Neither exposes a development server outside loopback. Run `php tests/access.php --mobile`, `php tests/access.php --mobile --browser`, `php tests/account.php --browser` and `node tests/access/worker.cjs` to cover phone setup, account login, the service worker and notification handling.

On a host with tmux, run `php tests/tmux.php` to check the read-only local adapter against a private test server. It never uses an existing session. A snapshot alone cannot authorize terminal input. See the [terminal feasibility results](docs/governance/plan.md#terminal-feasibility-results).

For the web adapter, mount the authenticated shell at `/app/`. The administration link opens `/app/access` for authorized users. The membership screen uses UUIDs. The account module shows names and manages invitations. The page uses the same operation registry and keeps drafts in memory for the open page. French and English translations are data in `web/locales/`.

Use the existing SoHub mockups as the reference for each screen. Compare the rendered result with the matching mockup before delivery. Ask the operator before changing the layout or interaction model. Keep the [visual system](docs/design/system.md) and responsive mockups current before implementation. The proposed palette comes from the original mockup. Installation branding remains open.

The development app checks the visible conversation or first directory page every five seconds while online. When granted inbox access, the client can also acknowledge incoming deliveries in the selected conversation. The real-time service is not connected yet.

Use the account module and browser adapter for interactive sessions. Use `BearerIdentity` for host, session and personal credentials on the corresponding API and MCP adapters. The test web provider and the private test router are for isolated fixtures only. Keep the project root, test files, local configuration and dependency directory outside any document root.

Code files carry the header `@author Florent HAZARD <f.hazard@sowapps.com>`. Keep commit messages free of attribution trailers. The optional supervisor launcher reads its conversation binding from the untracked `local/supervisor/thread` file.

## Docker tests

Run `bash scripts/dev/check-docker.sh` for a read-only preflight of the Forge account’s rootless Docker socket. It takes no arguments. It checks Compose, validates the test composition, reads the engine version and inspects the PHP and PostgreSQL base images without fetching them. The PHP image follows `SOHUB_PHP_IMAGE` if set. On the Forge, run `bash scripts/dev/forge.sh prepare` first and use `SOHUB_PHP_IMAGE=sowapps/sohub-web5-php:8.5` for the disposable test stack. See the [development commands](docs/install.md#forge-development-services). Exit 2 indicates incorrect usage, 3 a tooling or configuration failure, 4 an unavailable engine, and 5 an image check failure. This does not test the ability to build or run containers.

Run `scripts/dev/test-docker.sh --check` to validate the test composition without a Docker daemon. Run `scripts/dev/test-docker.sh` on a Docker host with the web5 PHP 8.5 base image and local PHP CLI. Set `SOHUB_PHP_IMAGE` to use an equivalent web5 image from another registry.

The launcher creates an isolated project, starts PostgreSQL on an internal network, runs the PHP suite and removes the project. It publishes no ports and mounts no host directories. The application stage excludes the fixtures. This is a development test composition. It does not configure a public installation.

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

Verification authenticates the archive. Test restoration separately into an empty database on an isolated local server, with clients and workers stopped. Roles, privileges, external secrets and installation configuration are separate. The command never starts the service. The logical copy stays offline. The [controlled recovery drill](docs/install.md#reopen-a-dedicated-postgresql-cluster) uses a physical backup and archived WAL.

For local supervision run `php scripts/health.php` with `SOHUB_DSN`. This read-only check reports migration consistency and aggregate delivery counts. Exit 1 indicates an unavailable schema or queue drift. Failed and uncertain deliveries need separate review. This check does not attest to identity, worker liveness or network readiness.

## Organization audit

The registry records completed operations and business refusals after resolving a caller. The application must supply a dedicated audit key per organization through `AuditKeys`. Fixtures use public test keys. No production key provider is bundled.

Audit records contain references, pseudonyms and outcomes. Verification checks the retained sequence and individual records in pages. The maintenance adapter can expire a verified prefix under an explicit retention period. No timer or default retention period is enabled. Replacement of the entire database by a valid earlier snapshot cannot be detected from the database alone. Authentication failures before context resolution and installation administration require separate logging.
