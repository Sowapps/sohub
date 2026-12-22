# SoHub

SoHub connects people, devices and agent sessions through a shared [protocol](docs/protocol/README.md).

This development slice implements device and contact listing, direct text acceptance, message lookup and linked replies. An accepted message is stored. It has not yet been submitted to a terminal. The test suite simulates a handoff and uses synthetic authenticated contexts. No login, public endpoint or live delivery is enabled.

## Development

Use PHP 8.5 with pdo_pgsql, Composer and a dedicated PostgreSQL 18 test database. Set PGUSER and PGPASSWORD through the environment if needed. The test role needs permission to create a schema. Tests use a fresh randomly named schema and remove it on exit.

```sh
git config --local core.hooksPath scripts/dev/hooks
composer install --no-plugins --no-scripts
SOHUB_TEST_DSN='pgsql:host=localhost;dbname=sohub_test' php tests/run.php
```

Append `--http` to run a separate TypeScript client with Node 24 against a short-lived PHP server on loopback. It checks both MCP revisions and retries an API write over MCP. Node is only used by the independent client.

On a host with tmux, run `php tests/tmux.php` to check the read-only local adapter against a private test server. It never uses an existing session. A snapshot alone cannot authorize terminal input.

For the web adapter, mount the authenticated shell at `/app/`. The page uses the same operation registry and keeps drafts in memory for the open page. French and English translations are data in `web/locales/`.

The HTTP adapter requires an identity provider. The provider in tests is for isolated fixtures only. Keep the project root, test files, local configuration and dependency directory outside any document root.

Code files carry the header `@author Florent HAZARD <f.hazard@sowapps.com>`. Keep commit messages free of attribution trailers. The optional supervisor launcher reads its conversation binding from the untracked `local/supervisor/thread` file.

## Docker tests

Run `scripts/dev/test-docker.sh --check` to validate the test composition without a Docker daemon. Run `scripts/dev/test-docker.sh` on a Docker host with the web5 PHP 8.5 base image and local PHP CLI. Set `SOHUB_PHP_IMAGE` to use an equivalent web5 image from another registry.

The launcher creates an isolated project, starts PostgreSQL on an internal network, runs the PHP suite and removes the project. It publishes no ports and mounts no host directories. The application stage excludes the fixtures. This is a development test composition. It does not configure a public installation.

## Database updates

For a fresh, dedicated PostgreSQL database set `SOHUB_DSN` and run `php scripts/migrate.php`. For an update, stop writers first, take a verified backup and run the same command once. The command checks the installed migration history and applies pending scripts in one transaction. Requests never run migrations.

A failed transaction leaves the previous schema intact. A successful update has no automatic downgrade. Keep the previous application and matching database backup together. Test recovery in isolation before enabling clients or delivery. Production recovery policy is still pending.

## Delivery maintenance

On an initialized test installation, `php scripts/worker.php --once` runs one reconciliation pass. Without `--once` it schedules bounded passes every minute and exits after an hour for supervisor recycling. The Messenger transport stores delivery IDs only. A host must still have a current assignment and obtain a fresh dispatch before any external write.
