# Connecting an OAuth client

Create and activate a [browser account](administration.md#accounts-and-identity-providers).
Use either local sign-in or [external login](identity.md).
Set the [public HTTPS origin](configuration.md#public-origin) in `DEFAULT_URI`
or `settings.public_url`, for example `https://gateway.example.org`.
Use lowercase host names and omit the default port.
OAuth endpoints return 404 on other origins or when the public origin is missing. If a reverse proxy terminates TLS, configure Symfony to trust only
that proxy. Exclude authorization headers, browser cookies, form bodies and
OAuth query strings from access logs and traces.

Asterism is the authorization server for its clients. Sign in to Asterism before reviewing consent. Each client receives an opaque Asterism token.
The same protected resource covers MCP, HTTP calls and the personalized
OpenAPI document.

## Discovery

| Request | Purpose |
| --- | --- |
| `GET /.well-known/oauth-protected-resource/mcp` | Read the resource URI and authorization server. The root path without `/mcp` returns the same metadata. |
| `GET /.well-known/oauth-authorization-server` | Read the issuer, endpoints, grants and supported challenge method. |
| `POST /oauth/register` | Register a public client using JSON. |
| `GET /oauth/authorize` | Start browser consent and sign-in. |
| `POST /oauth/token` | Exchange a code or rotate a refresh token. |
| `POST /oauth/revoke` | Revoke the grant using its current access or refresh token. |

## Client registration

[Dynamic client registration](https://www.rfc-editor.org/rfc/rfc7591.html)
is open to callers of the registration endpoint. Restrict callbacks with
`settings.oauth.redirect_hosts`, for example `[client.example.org, 127.0.0.1]`.
The list compares whole host names without a port. Omitting it or setting
`[]` permits any otherwise valid callback host. Display names are supplied
by clients. Check the callback on the consent screen before approving it.

Send `application/json` to `/oauth/register`. For example, a desktop client
could register the following metadata.

```json
{
  "client_name": "Example desktop client",
  "redirect_uris": ["http://127.0.0.1:8123/callback"],
  "token_endpoint_auth_method": "none",
  "grant_types": ["authorization_code", "refresh_token"],
  "response_types": ["code"],
  "scope": "mcp"
}
```

Specify `token_endpoint_auth_method` as `none`. Use one to eight distinct
callbacks of up to 2,048 bytes each. Use HTTPS except for literal loopback
hosts `127.0.0.1` or `[::1]`, where HTTP is allowed. Callbacks cannot contain
credentials, fragments, duplicate query keys or reserved response parameters
such as `code`, `state` or `iss`. The client must reuse the exact registered
string, including port, path and query.

A successful registration returns HTTP 201 and a generated `client_id`.
There is no client secret. Registrations expire 30 days after creation.
Each successful code exchange or refresh with a valid user session restarts
that period. Register again after expiry. Registration uses the gateway
rate limit. On public installations, monitor disk usage and consider a
stricter limit at the reverse proxy for this endpoint.

## Authorization and rotation

The consent screen requires the signed-in user to approve the client's
callback. The account page lists the user's authorized clients. Revoking a
client there ends its active logins and prevents further token use.

1. Open `/oauth/authorize` with `response_type=code`, `client_id`, `redirect_uri`,
   a new unpredictable `state`, `code_challenge_method=S256` and the
   [PKCE challenge](https://www.rfc-editor.org/rfc/rfc7636.html#section-4).
   Include `resource` from the protected-resource metadata. The only scope
   is `mcp`, which also applies if omitted. Existing group rules still
   govern every operation.
2. Check both `state` and `iss` on the callback. A denial returns
   `error=access_denied`. On approval, exchange the code within two minutes.
3. Post `grant_type=authorization_code`, `client_id`, `resource`, `redirect_uri`,
   `code` and `code_verifier` to `/oauth/token`. Send tokens to Asterism only
   using the `Authorization: Bearer` header for protected API requests.
4. To refresh, post `grant_type=refresh_token`, `client_id`, `resource` and
   the current `refresh_token`. Save the new pair together. The old access
   and refresh tokens stop working. Serialize refresh requests per grant.
   [Reusing a rotated refresh token](https://www.rfc-editor.org/rfc/rfc9700.html#section-4.14.2)
   or replaying a redeemed code revokes the active pair. Start a new browser
   flow if the result of an exchange was lost.
5. To disconnect, post `client_id` and `token` to `/oauth/revoke`.
   [Revocation](https://www.rfc-editor.org/rfc/rfc7009.html#section-2.2)
   returns an empty HTTP 200 response even for an unknown token.
   Revoking an active pair discards the associated login, including the
   provider token and browser proof for personal credential changes.

Token and revocation requests use `application/x-www-form-urlencoded`.
Keep these parameters out of the request URL. Asterism accepts up to 32
query or form fields, each name once, and limits registration, query and
form data to 32 KiB. Include the same [MCP resource](https://modelcontextprotocol.io/specification/latest/basic/authorization)
on authorization and both kinds of token request.

Access tokens last five minutes. Each refresh token lasts up to eight hours.
The login session ends after at most eight hours from sign-in and can expire
earlier at the identity provider. Rotation cannot extend the login session.

## Storage and failure behavior

[League OAuth2 Server](https://oauth2.thephpleague.com/authorization-server/auth-code-grant/)
handles authorization codes, PKCE and refresh grants. A per-grant Defuse key
protects League's codes and refresh tokens. Asterism encrypts this key inside the
vault. Rotating the vault keys preserves unexpired grants.

The vault stores token digests and an opaque login reference. The active pair
lives in one grant record. Token lookups must match that record. A local lock
serializes exchanges and revocations. The server writes lookup entries first
and replaces the grant record last. A partial write cannot activate a new
pair. Expired lookup entries are collected during normal requests.
