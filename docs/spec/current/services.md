# Services and distribution

[Current scope](README.md) · [Outstanding differences](../target/services.md)

## Voluntary adoption of shared practices

- Delivered: SV-004

In v1.3.0-r5 the owner can [recommend Sowapps guides](../../protocol/device-guides.md) to another personal device. Each receiving device chooses versions independently for ADP plan presentation, night commands, documentation and PHP. Declining an update preserves the selected edition. Withdrawal ends subsequent retrieval. Existing authorized device readers can read the adopted text. No installation, execution, permission transfer or approval follows.

The [operator request of 30 December 2026](../../specification-sources.md#shared-practices) led to the [device settings design](../../design/guides-r5.html#guides). See [policy and version checks](../../../tests/device-guides.php), [access refusals](../../../tests/access/guides.php) and [browser interruption](../../../tests/access/device-guides.cjs).

## Installation and recovery

The [installation guide](../../install.md) describes the PHP application, PostgreSQL and separate workers. [Explicit migrations](../../../scripts/migrate.php) check schema history and apply pending changes in a transaction. The database, configuration, protected keys and external state have separate recovery needs. The [operations guide](../../operations.md) describes backup, isolation and reopening. A successful migration has no automatic downgrade. Restoring a snapshot cannot be used to reinstate withdrawn access. See [backup checks](../../../tests/backup.php), [migration refusal](../../../tests/migrations.php) and [recovery checks](../../../tests/recovery.py).

## Development gateway fallback

- Delivered: SV-009

After the [30 December outage report](../../specification-sources.md#gateway-availability), v1.3.0-r5 adds a [Forge fallback](../../design/maintenance-r5.html#update) for browser navigation when nginx cannot reach SoHub. A current deployment signal distinguishes an update from a connection failure. The browser checks the application manifest before restoring the original address. The gateway keeps the Android association available and never retries a submission. See the [limits and checks](../../../scripts/dev/README.md#gateway-availability) and [isolated exercise](../../../tests/maintenance.py).

Before a Forge gateway replacement the deployer checks the candidate configuration and public files as the gateway user in a disposable, network-isolated [Compose service](../../../docker/compose.forge.yaml). A failed check preserves the serving gateway and its mounted files. The [recovery check](../../../scripts/dev/deploy.py) requires a successful application manifest with the expected identity and start URL.

## Scoped project inventory

[Assistant project declarations](../../assistant-projects.md) expose only
the projects published to a live consent for the exact organization and
person. Service state is a dated observation. A separate bounded grant
allows one disposable switch change and restoration. The [contract](../../../src/Protocol/ProjectContract.php)
accepts no host command or service write. The [isolated scenario](../../../tests/access/assistant-projects.php)
includes withdrawal during a write. No automatic discovery, live service
monitoring or administrative interface is included.

## Boundaries for connected services

The [application ports](../../architecture.md) separate business policies from callers and adapters. HTTP and MCP expose permitted operations. Work queued for delivery still needs a current host assignment and a fresh dispatch. The [worker](../../../scripts/worker.php) reconciles pending work. A queued identifier alone cannot authorize an external effect. Check [port substitution](../../../tests/ports.php), [queue tests](../../../tests/queue.php) and [dependency checks](../../../tests/architecture.py).

Organization isolation, direct service access, limited [attachments](reception.md), [declared actions](interactions.md) and [host operations](hosts.md) are available independently. Their presence does not establish a general public file service, module marketplace, external MCP aggregation or customer billing.

## Versions

Web, workstation and Android deliveries share a product version. Android also has an installation code. Product version and protocol selectors serve different purposes. A candidate can change without a stable publication. Compare the [release register](../../governance/releases.md), [version tests](../../../tests/versioning.php) and [manifest checks](../../../tests/version-manifest.py).
