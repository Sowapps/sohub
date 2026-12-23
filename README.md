# SoHub

SoHub lets you send a message from a phone to a running agent on a connected computer and read its reply in the same conversation. The web client, API and MCP share a versioned protocol. A host operator selects which existing tmux sessions can receive messages.

**Development status.** The current build supports direct Codex and Claude Code sessions with a verifiable transcript. A message can stay pending while the agent is busy or has a draft. The integration tests use real terminal clients, a local model fixture and Android browser emulation. New activity, notification and question flows still require physical phone acceptance.

## Using SoHub

| Goal | Guide |
| --- | --- |
| Set up an instance and sign in | [Installation](docs/install.md) · [Accounts](docs/protocol/identity.md) |
| Connect a running agent | [Host link and supported clients](docs/link.md) · [Multiple sessions](docs/links.md) |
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
