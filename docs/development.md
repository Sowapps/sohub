# Development

For code touching a reference, a receipt or a transfer, include the [recovery matrix](governance/acceptance.md#recovering-an-original-delivery) in the branch review. Keep transport evidence separate from native work. See [recovery by design](architecture.md#recovery-by-design).

[Client versions, launch modes, limits and reproduction](clients.md)

Use PHP 8.5 with pdo_pgsql, Composer and a dedicated PostgreSQL 18 test database. Set PGUSER and PGPASSWORD through the environment if needed. The test role needs permission to create a schema. Tests use a fresh randomly named schema and remove it on exit.

```sh
git config --local core.hooksPath scripts/dev/hooks
composer install --no-plugins --no-scripts
SOHUB_TEST_DSN='pgsql:host=localhost;dbname=sohub_test' php tests/run.php
```

Append `--http` to run a separate TypeScript client with Node 24 against a short-lived PHP server on loopback. It checks both MCP revisions and retries an API write over MCP. With the same test database, run `php tests/access.php` for the management, service and personal credential checks. The optional mobile acceptance test requires an existing Playwright installation with Chromium. Set `PW` to its module directory and run `php tests/access.php --browser`. Both HTTP test clients use Node. Neither exposes a development server outside loopback. Run `php tests/access.php --mobile`, `php tests/access.php --mobile --browser`, `php tests/account.php --browser` and `node tests/access/worker.cjs` to cover phone setup, account login, the service worker and notification handling.

On a host with tmux, run `php tests/tmux.php` to check the read-only local adapter against a private test server. It never uses an existing session. A snapshot alone cannot authorize terminal input. See the [terminal feasibility results](governance/plan.md#terminal-feasibility-results).

For the web adapter, mount the authenticated shell at `/app/`. The administration link opens `/app/access` for authorized users. The membership screen uses UUIDs. The account module shows names and manages invitations. The page uses the same operation registry and supports [same-login draft recovery](protocol/continuity.md#background-updates-and-unsent-drafts) on compatible browsers. French and English translations are data in `web/locales/`.

Use the existing SoHub mockups as the reference for each screen. Compare the rendered result with the matching mockup before delivery. Ask the operator before changing the layout or interaction model. Keep the [visual system](design/system.md) and responsive mockups current before implementation. The proposed palette comes from the original mockup. Installation branding remains open.

The development app checks the visible conversation or first directory page every five seconds while online. When granted inbox access, the client can also acknowledge incoming deliveries in the selected conversation. The real-time service is not connected yet.

Use the account module and browser adapter for interactive sessions. Use `BearerIdentity` for host, session and personal credentials on the corresponding API and MCP adapters. The test web provider and the private test router are for isolated fixtures only. Keep the project root, test files, local configuration and dependency directory outside any document root.

Code files carry the header `@author Florent HAZARD <f.hazard@sowapps.com>`. Keep commit messages free of attribution trailers. The [optional supervisor launcher](../scripts/dev/README.md#supervisor-handover) selects the current holder and keeps client bindings private.

## Docker tests

The Compose definitions live in `docker/compose.test.yaml` and `docker/compose.forge.yaml` next to the Dockerfile and container configuration. The build context is the repository root, where `.dockerignore` keeps private files out. Use the launchers in `scripts/dev/` from the repository root.

Run `bash scripts/dev/check-docker.sh` for a read-only preflight of the Forge account’s rootless Docker socket. It takes no arguments. It checks Compose, validates the test composition, reads the engine version and inspects the PHP and PostgreSQL base images without fetching them. The PHP image follows `SOHUB_PHP_IMAGE` if set. On the Forge, run `bash scripts/dev/forge.sh prepare` first and use `SOHUB_PHP_IMAGE=sowapps/sohub-web5-php:8.5` for the disposable test stack. See the [development commands](install.md#forge-development-services). Exit 2 indicates incorrect usage, 3 a tooling or configuration failure, 4 an unavailable engine, and 5 an image check failure. This does not test the ability to build or run containers.

Run `scripts/dev/test-docker.sh --check` to validate the test composition without a Docker daemon. Run `scripts/dev/test-docker.sh` on a Docker host with the web5 PHP 8.5 base image and local PHP CLI. Set `SOHUB_PHP_IMAGE` to use an equivalent web5 image from another registry.

The launcher creates an isolated project, starts PostgreSQL on an internal network, runs the PHP suite and removes the project. It publishes no ports and mounts no host directories. The application stage excludes the fixtures. This is a development test composition. It does not configure a public installation.
