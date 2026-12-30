# SoHub

[Documentation by task](docs/README.md)

SoHub lets you send a message from a phone to a running agent on a connected computer and read its reply in the same conversation. The web client, API and MCP share a versioned protocol. A host operator selects which existing tmux sessions can receive messages.

**[v1.0.0](docs/governance/v1.0.0.md)** · The first stable release supports direct conversations with verified Codex and Claude Code sessions. The browser works on desktop and phone and can be installed as a PWA. [Read about delivery choices and synchronization](docs/protocol/continuity.md#delivery-preferences) and check the [tested client versions](docs/clients.md) before connecting a session.

**[v1.2.0](docs/governance/releases.md#v120)** includes the v1.1 work, ordered retries, [Android](docs/android.md), [forms](docs/protocol/forms.md) and [terminal permission decisions](docs/protocol/permission.md) for supported sessions. Check the [client differences](docs/clients.md) and upgrade instructions before updating.

The **[v1.3.0-r4 candidate](docs/governance/releases.md#v130-r4--verifiable-permissions)** adds [permission evidence](docs/protocol/permission-evidence.md) and checks each new request separately, including identical menus. It retains [configurable reception](docs/protocol/reception.md). Read the [upgrade notes](docs/install.md#upgrading-to-v130-r4) before switching the server.

## Using SoHub

| Goal | Guide |
| --- | --- |
| Set up an instance and sign in | [Installation](docs/install.md) · [Accounts](docs/protocol/identity.md) |
| Connect a running agent | [Host link and supported clients](docs/link.md) · [Multiple sessions](docs/links.md) |
| Check features and quota availability | [Connection comparison](docs/connections.md) |
| Manage access and data | [Permissions](docs/protocol/access.md) · [Personal data](docs/protocol/personal-data.md) |
| Maintain a deployment | [Database updates, health and recovery](docs/operations.md) |

## Working on SoHub

| Area | Reference |
| --- | --- |
| Integration | [Protocol](docs/protocol/README.md) · [Exchanges](docs/protocol/exchanges.md) · [Conversations](docs/protocol/conversations.md) |
| Product design | [Screen references](docs/design/README.md) · [Visual system](docs/design/system.md) |
| Development | [Setup and tests](docs/development.md) · [Project scripts](scripts/dev/README.md) |
| Project decisions | [Governance](docs/governance/README.md) · [Lessons](docs/governance/lessons.md) |
| Delivery | [Release scope](docs/governance/releases.md) · [V1 progress](docs/governance/v1.md) · [Approved V2 scope](docs/governance/v2.md) · [Acceptance history](docs/governance/plan.md) |
