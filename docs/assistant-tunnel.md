# Private assistant on FORGE

[Private assistant checks](assistant.md) · [OpenAI routing](https://github.com/openai/tunnel-client/blob/master/docs/architecture.md#oauth-discovery-and-endpoint-routing-over-http) · [OpenAI configuration](https://github.com/openai/tunnel-client/blob/master/docs/configuration.md)

## Local verification

Run `python3 -IB tests/assistant-tunnel.py` from the checkout. The tests use
socket pairs and a simulated backend. They open no listening port. They
cover discovery, the three MCP methods, code exchange, refresh, revocation,
ambiguous requests, a saturated listener and a lost response.

## Setup for a separately authorized trial

1. Confirm the [installed checks](assistant.md) and browser access to the
   account site. Use a dedicated, pre-registered assistant client with a
   public UUID, the exact HTTPS callback path supplied by the workspace,
   no client secret, S256 PKCE and scope `mcp`. The bridge accepts a callback
   without user information, explicit port, query or fragment. SoHub checks
   registration, consent, client and audience. The bridge cannot establish
   that a supplied UUID belongs to an assistant.
2. On the same trusted host and network namespace as the private client and
   the FORGE backend, start the foreground bridge with those two public values.

   ```sh
   python3 -IB scripts/dev/assistant_tunnel.py --client-id "$CLIENT_ID" --redirect-uri "$REDIRECT_URI"
   ```

3. Use an isolated tunnel-client profile with `MCP_SERVER_URL=http://127.0.0.1:18101/mcp`,
   `MCP_OAUTH_DISCOVERY=auto` and `HARPOON_ALLOW_PLAINTEXT_HTTP=true`. The
   latter applies to all Harpoon targets. Use only this trusted loopback
   origin, no additional targets, proxies, TLS minimum overrides or injected
   headers. If transport policy requires TLS, stop here. Never publish either
   port. Other local processes can reach the listener. Keep tunnel credentials
   in an approved secret store. A workspace tunnel and plugin access require
   independent authorization.
4. Verify the actual routes before signing in. The unauthenticated GET on
   `/mcp` must challenge with the local protected resource metadata URL.
   Discovery names the local origin first so Harpoon can discover the issuer
   metadata and register `/token` and `/revoke`. Check that both machine
   endpoints use the tunnel shim. Browser authorization must still open
   `https://sohub-account.forge.sowapps.com/authorize`. The metadata issuer
   remains the account origin to match the browser response's `iss`. OpenAI
   documents an issuer mismatch diagnostic for this arrangement. Acceptance
   by the intended workspace remains unverified. Stop if it requires identical
   origins or sends machine calls to browser login.
5. Confirm the original resource `https://sohub-mcp.forge.sowapps.com/mcp`
   in authorization, code exchange and refresh even when the connector sees
   a rewritten URL. Verify one permitted call and a refusal after revocation.
   OAuth exchanges and tool traffic traverse OpenAI. Keep payloads, cookies,
   codes and tokens out of diagnostics. Stop the private client and then
   interrupt the bridge with Ctrl+C.

## Limits

On a tool POST the provider can append proxy metadata. The
[bridge](../scripts/dev/assistant_tunnel.py) checks for duplicates and discards
all such hints before selecting the fixed backend. Never infer identity,
permissions, host or protocol from them. Other routes still reject those hints.
The [boundary tests](../tests/assistant-tunnel.py) cover both cases.

The optional private snapshot retains one time and HTTP outcome per stage,
with a tool count or protocol error when available. Starting the bridge clears
that snapshot. A discovery challenge before login is expected. A token success
followed by a local 400 never reached the application. An upstream 401 needs
a grant check. An empty successful catalogue is distinct from a missing probe.
The current catalogue includes the read-only feature index and compatible
operations, including restricted ones. A provider with an old cache may
need one tool refresh after upgrading. A grant change needs no refresh.
Diagnostics also recognize the older five and seven tool lists during
migration. Never infer a grant, a wake or a reply from a tool count.
[Check the current rights](spec/current/access.md#feature-discovery)
before asking the owner to intervene.

Local discovery is a fixed projection for this public client. There is no
dynamic registration, browser route or general forwarding. The bridge
accepts eight concurrent connections, one request each, with ten seconds
of socket inactivity allowed on input and fifteen on the backend. Requests
need a fixed length for POST. MCP bodies are limited to 1 MiB and OAuth
bodies to 8 KiB in each direction. The bridge sets `X-SoHub-Assistant-Client`
from the configured UUID on every forwarded MCP request and refuses this
header on input. The backend must compare that identifier with the token's
client. Responses are buffered. Streaming and
chunked uploads are unsupported. The backend authorizes bearer tokens on
each MCP call. A 502 or a lost response can follow a completed operation.
Check the original result before any further attempt.
