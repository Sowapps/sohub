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

The HTTP adapter requires an identity provider. The provider in tests is for isolated fixtures only. Keep the project root, test files, local configuration and dependency directory outside any document root.

Code files carry the header `@author Florent HAZARD <f.hazard@sowapps.com>`. Keep commit messages free of attribution trailers. The optional supervisor launcher reads its conversation binding from the untracked `local/supervisor/thread` file.
