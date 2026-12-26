# Authentication and upstream credentials

Clients authenticate to Asterism with a [local API key](configuration.md#create-a-local-profile)
or an [OAuth access token](oauth-engine.md). Both grant access to the same MCP
and HTTP operations. Each connection selects its own upstream credential.
A client never needs to know a shared service token.

## Set up the gateway

Follow [first sign-in](administration.md#first-sign-in) on a fresh
installation. Issue personal bearer keys in the account area. Standalone
static keys in an installed profile remain separate identities. Use HTTPS
and a persistent [encrypted vault](storage.md) on a single application host.

1. Set the [public HTTPS origin](configuration.md#public-origin) in
   `DEFAULT_URI` or use the YAML fallback `settings.public_url`.
   Serve only `public/` from the web server. Pass the Authorization header
   to PHP and restrict trusted proxy headers to your reverse proxy.
2. Protect the [installation keys](storage.md#configure) and database from
   access by other accounts. Disable debug mode in production.
3. Choose local sign-in or one [OIDC, OAuth or LDAP provider](identity.md).
   External sign-in requires proof of the email address. New accounts
   require administrator activation. Add the right groups before testing.
4. Configure each connection and run `php bin/console asterism:validate`.
   This checks local files and environment references. It makes no network
   requests. Run `php bin/console asterism:vault:rotate` with the initial key
   to check vault access before accepting traffic.
5. For OAuth, read the [client registration and consent guide](oauth-engine.md).
   Check the callback hosts before enabling public registration.
   Exclude OAuth query strings, cookies, headers and request bodies from
   server, proxy and monitoring logs.

To install an OIDC profile with token exchange, start with [oidc.yaml](examples/oidc.yaml). Copy the
two files into the ignored configuration paths and set
`ASTERISM_CONFIG=asterism.local.yaml` in the environment.

```sh
mkdir -p config/asterism
cp -n docs/examples/oidc.yaml config/asterism.local.yaml
cp -n docs/examples/weather.yaml config/asterism/weather.yaml
```

Replace the example origins, issuer, client ID, scopes, group names and
allowed callback hosts. Supply `ASTERISM_IDP_SECRET` privately. Register
`/login/callback` on the gateway origin with the identity provider.
The example uses a dedicated `weather_key` field. Remove the exchange
settings and provider entry if your identity provider lacks token exchange.
The weather endpoint is a placeholder.

## Choose a credential per connection

Omit `auth` for anonymous requests. A static service account can use
`auth: {type: bearer, credentials: '%env(WEATHER_TOKEN)%'}`. Without a
provider list, this account handles both discovery and tool calls.

For MCP and OpenAPI, [manual discovery](configuration.md#refresh-and-export)
uses only `auth.credentials`. Without it, remote discovery is anonymous.
Local specifications stay offline. Choose an account that can list every
operation you intend to offer. Asterism filters the resulting catalog by
local access rules before showing tools to each user.

For example, this connection uses a service token for discovery and
requires each caller to supply a personal credential for execution.
The discovery token can never serve as a fallback for a tool call.

```yaml
settings:
  public_url: https://gateway.example.org
connections:
  - id: git
    type: mcp
    prefix: git
    name: Git
    server: https://git.example.org/mcp
    permit: [developers]
    auth:
      type: bearer
      credentials: '%env(GIT_SERVICE_TOKEN)%'
      providers:
        - {type: personal}
```

To choose between credentials for tool calls, list providers in priority
order under the connection.

```yaml
auth:
  type: bearer
  providers:
    - {type: claim, claim: weather_key}
    - {type: exchange, audience: weather}
    - {type: personal}
```

| Provider | Source |
| --- | --- |
| `claim` | A dedicated string from UserInfo or LDAP, allowlisted in `settings.oauth.provider.credentials`. Keep identity and group fields separate. |
| `exchange` | A new access token for the configured audience. Requires an external OAuth or OIDC login and `settings.oauth.exchange`. |
| `personal` | A credential saved by the current owner for this connection. |
| `service` | An operator-supplied `auth.credentials` environment reference. All authorized callers can use this account when selected. |

Each provider can occur once. If you declare a list, add `service` explicitly
to allow calls with the shared account. The upstream service decides what
the selected credential can do. A visible tool can still fail at execution.

An absent value advances to the next provider. A malformed value stops the
request. [Token exchange](https://www.rfc-editor.org/rfc/rfc8693.html)
posts the identity provider's access token, audience and client credentials
to the fixed HTTPS endpoint. The exchange client uses `client_secret_post`.
Asterism requires a bearer access token distinct from the subject token.
Only HTTP 400 with `unsupported_grant_type` permits the next provider after
an exchange attempt. A refusal, timeout or malformed response ends the call.
An upstream 401 or 403 never triggers a retry with another account.
To let users override a rejected shared login, put `personal` first.

```yaml
auth:
  type: basic
  credentials: '%env(SERVICE_LOGIN)%'
  providers:
    - {type: personal}
    - {type: service}
```

With this order, the shared login applies only while a personal login
is absent. A saved credential cannot override a claim, token exchange
or service account that already supplied a value earlier in the list.

| `auth.type` | Header sent upstream |
| --- | --- |
| `bearer` | `Authorization: Bearer <value>` |
| `token` | `Authorization: Token <value>` |
| `basic` | HTTP Basic. Enter `user:pass` in the browser. See [Basic authentication](#basic-authentication) for configured values. |
| `custom` | The raw value under a fixed `auth.header`, for example `X-Api-Key`. Forwarding and method override headers are rejected. |

### Basic authentication

In the browser's **Credential for the upstream service** field, type
`user:pass` exactly as supplied by the service. Asterism sets the header.
Omit the `Basic` prefix and any Base64 encoding. Both parts must be
nonempty. The [first colon](https://www.rfc-editor.org/rfc/rfc7617.html#section-2)
separates the username and password. Further colons belong to the password.
The browser accepts literal `%` and `+` characters.

For configured credentials, including environment values, claims and LDAP
attributes, URI-encode each part separately and join them with a colon.
The following examples represent the same fictional login.

| Source | Value |
| --- | --- |
| Browser form | `alex@example.org:p%40ss:+word` |
| Configured value | `alex%40example.org:p%2540ss%3A%2Bword` |

## Manage a personal credential

Call the MCP `user` tool or post the same JSON object to `/api/user`.
A missing credential during execution returns `credentials_required`. If a
tool call returns HTTP 401 on a service with personal storage enabled,
Asterism reports `credentials_rejected` and suggests `user` with
`action: credential_start` and the affected service ID. Direct HTTP clients
receive 403. The client's Asterism sign-in remains valid. An upstream 403
or a service without personal storage offers no setup action.

Show the user the option to add or replace the credential. Only start
setup when requested. A failed operation creates no code and changes
no saved value. For example, send the following arguments to `user`.

```json
{"action":"credential_start","service":"weather"}
```

Open the returned HTTPS URL in the browser used to sign in. Enter the
service ID, the one-time code and the upstream credential. Alternatively,
enter your Asterism API key in the form. An explicit key takes precedence
over the browser session. Keep all secrets out of chat and URLs.
The code alone cannot authorize a change. It expires in five minutes.
Starting again invalidates the previous code. Saving replaces the old value.
The response field `credential_format` specifies `user:pass` for Basic
authentication or `value` for a raw token or custom header value.

Listing tools requires no personal credential. A failed workflow can
include `credential_action` on the affected step's error. Check completed
steps before any further action. Never repeat a workflow automatically.

| Action | Result |
| --- | --- |
| `profile` or `{}` | Your profile and recent activity. |
| `credentials` | Visible services that support personal credentials and a `stored` flag. |
| `credential_delete` with `service` | Delete your stored value and any outstanding code for that service. |

If the vault cannot read, start or delete a personal credential, the
`user` tool returns `credentials_unavailable`. The HTTP API returns 503.
Check storage access with [`asterism:doctor`](operations.md#read-diagnostics-in-automation).

A tool on hold cannot run. Owners can still manage credentials for visible
services. Inaccessible services stay out of the list. Ownership follows the
issuer and immutable subject, or the local user ID. Never reuse IDs for
different people. Changing the service ID, server URL, authentication type
or header detaches existing values. Delete old credentials before changing
these fields. Revoke the actual token at the upstream if necessary.
