<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Live change signals (optional)

SoHub can tell an authorized web browser that something changed, so it fetches sooner than its next poll. The signal contains only a change indicator. The subscriber can infer the time of a change until the short grant expires. Every read still requires current access. If realtime is off or fails, ordinary polling continues unchanged.

## Flow

1. A trigger on `message` and `delivery` runs `NOTIFY sohub_change` with `{"o":organization_id,"p":contact_id}` after commit.
   Changed activity and recovery after a stale observation wake the original approving browser. An unchanged heartbeat stays silent.
2. `php scripts/realtime.php` listens, coalesces bursts, and publishes to the private topic `urn:sohub:live:{o}:{p}` (exact organization and source point). Payload data is `{"changed":true}`. It runs for one hour, then exits for the supervisor to restart; failed publishes are dropped.
3. `GET /app/live` (web authentication) returns `{url,token,topic,expires}` for the caller's own source point only, via `Realtime::subscription($caller)`; `null` means realtime is off or unavailable, so the route should answer without a grant. `expires` is unix seconds, and the response is `no-store`.
4. The browser subscribes with `GET {url}?match={topic}` and `Authorization: Bearer {token}`, never a token in the URL.

## Environment

| Variable | Used by | Meaning |
| --- | --- | --- |
| `SOHUB_MERCURE_URL` | relay | Internal hub endpoint for publishing (loopback or private network) |
| `SOHUB_MERCURE_PUBLIC_URL` | web, relay | Canonical public hub URL, e.g. `https://sohub.forge.sowapps.com/.well-known/mercure`. It is the token `aud` and must equal the hub resource identifier |
| `SOHUB_MERCURE_ISSUER` | web, relay | Token `iss`; defaults to the origin of the public URL |
| `MERCURE_PUBLISHER_JWT_KEY` | relay, hub | HS256 secret, at least 32 bytes |
| `MERCURE_SUBSCRIBER_JWT_KEY` | web, hub | HS256 secret, at least 32 bytes, different from the publisher key |

Hub settings (tested image `docker.io/dunglas/mercure@sha256:57e2b79ae7fab2b19c64646f4cce05100fdeb0e0b6a984c18c239352eab8d557`, new protocol):

- `MERCURE_TRUSTED_ISSUERS` = the issuer above.
- `MERCURE_EXTRA_DIRECTIVES` sets the resource identifier to the canonical public URL, so it matches the token audience.
- The hub stays private. The gateway subscribes and the relay publishes.

Keys come only from the environment; nothing is stored in the repository.

## Tokens

JWT, header `typ: at+jwt`, `alg: HS256`. Claims: `iss`, `sub`, `iat`, `exp`, `aud` (canonical URL), and `authorization_details`:

```json
[{"type":"https://mercure.rocks/authorization-detail","actions":["subscribe"],"topics":[{"match":"<topic>","match_type":"exact"}]}]
```

Subscriber tokens last 60 seconds, with `sub` set to the access context; the browser asks `/app/live` again before `expires`. Publisher tokens last 60 seconds, use `actions: ["publish"]`, and are scoped to one topic. Publishing is a `POST` with `topic`, `private=true`, and `data`.

## Gateway

Expose the hub only through the same-origin proxy `/.well-known/mercure` in `docker/nginx.conf`:

- Disable proxy buffering and caching, and allow long reads, so events stream.
- Use the private hub host and omit browser cookies and all unrelated request headers.
- Forward to the private internal hub. In Forge loopback, keep the public HTTPS name behind the Forge proxy.
