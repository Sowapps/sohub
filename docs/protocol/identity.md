# Identity interoperability

A separate HTTPS origin hosts the account pages. The hub and other registered applications use the [OpenID Connect code flow](https://openid.net/specs/openid-connect-core-1_0.html#CodeFlowAuth) with [S256 PKCE](https://www.rfc-editor.org/rfc/rfc7636.html), an exact callback, state and nonce. A one-minute code can be redeemed once. Only the issuer consumes app access tokens at UserInfo. The ID token names one client. Use the discovery document and its JWKS. The built-in application exchanges codes inside the same PHP installation. The public browser cannot select a server context. Existing independent application sessions live until their own expiry if sign-in becomes unavailable.

| Consumer | Accepted flow | Enforcement |
| --- | --- | --- |
| Registered app | Public client, code, openid, S256, RS256, refresh | App permission and current membership. Reject a changed callback, invalid grant or verifier. [Refresh reuse](https://www.rfc-editor.org/rfc/rfc9700.html#section-4.14) withdraws the grant. |
| Web | Secure HttpOnly cookies scoped to distinct hosts | A login and a recognized personal device or reviewed association. Browser view IDs cannot authenticate. |
| API and MCP | Previously issued service, host, direct session or personal bearer with exact audience. Only the [explicit session routes](actions.md) also accept the registered session's MCP identity over HTTP. | Reject an application access token and never expose human administration as a tool. |
| Registered assistant | Exact operator-configured callback, mcp scope and resource, S256 code, rotating refresh | Consent per organization from an active SoHub login. Directory registrations select device and contact listing individually. A [dedicated chat](../assistant.md) uses distinct text and optional peer grants. Withdrawal ends live sessions. |
| CIMD and dynamic client registration | Unavailable | No outbound metadata lookup and no implied access. |

The account design uses an independent module in the existing PHP project. The four approved pages were supplied separately. The [preview](../design/account.html#sign-in) preserves their layout. The application opens the account module directly. The host's own login is unrelated.

The issuer advertises [authorization response identification](https://www.rfc-editor.org/rfc/rfc9207).
Success and refusal both carry its exact HTTPS issuer and the original state.
The registered assistant sends its canonical resource on authorization, exchange and
renewal. A supplied scope must remain `mcp`. A refresh requires no browser cookie.
It preserves the original authority and deadline. It cannot keep the person's
login alive. A reused refresh token closes the grant. After a lost rotation
response obtain new consent instead of automatically submitting the old token again.
See the [private connection](../assistant.md) and [rotation tests](../../tests/account/assistant-refresh.php).

The private adapter sets `X-SoHub-Assistant-Client` to its registered client UUID
for MCP calls. This restricts an otherwise valid OAuth bearer to that client.
It is never a credential or a claim about a particular assistant.
