# External login

Choose one login provider in [Administration](administration.md#accounts-and-identity-providers)
or select the installed profile and set `settings.oauth.provider`. Local bearer keys
continue to work independently. Configure the [vault](storage.md) first.
Set the [public HTTPS origin](configuration.md#public-origin) in `DEFAULT_URI`
or use `settings.public_url` as shown below. An HTTPS origin in `DEFAULT_URI`
takes precedence. Register the callback on the selected origin.
Set secrets in the server environment and use whole `%env(NAME)%` references.

For OpenID Connect (OIDC) or OAuth, register Asterism as a confidential web
client with the identity provider. For the example below, register exactly
`https://gateway.example.org/login/callback`. Enable authorization code with
[PKCE S256](https://www.rfc-editor.org/rfc/rfc9700.html#section-2.1.1).
Asterism uses a separate client registration for each downstream application.

Browser login requires a single email address. Only verified addresses may
create or update an external account. For OIDC and OAuth return `email`
and the boolean `email_verified` in UserInfo. For LDAP configure the mail
and verification attributes in Settings. Without a trusted verification
signal, configure the [email flow](administration.md#verify-email-addresses).
The first verified match links the provider and immutable subject. A linked
address can only change through that identity. New accounts need an admin
to activate them. Provider group membership alone cannot activate a user.

## Group synchronization

Each successful external browser sign-in to an active account replaces
its previous provider groups. Asterism keeps only exact, case-sensitive
matches for group names already used in a `permit` or `deny` rule, assigned
by an administrator or listed on a static user in the installed profile.
An empty or missing list clears previous provider groups. Local assignments and the
account role stay unchanged.

Browser sessions, OAuth clients and personal API keys use the same combined
memberships. Group changes at the provider take effect at the next external
sign-in. Until then, API keys retain the previous access. A change to the stored
provider groups invalidates earlier browser sessions and OAuth grants.
Authorize clients again. Existing API keys continue to work with the new
groups. For immediate suspension, deactivate the account in Asterism.

## OpenID Connect

Use the issuer string published by your provider, including any trailing slash.
This example uses an application-specific issuer.

```yaml
settings:
  public_url: https://gateway.example.org
  oauth:
    claims_ttl: 60
    provider:
      type: oidc
      issuer: https://login.example.org/application/o/asterism/
      client_id: asterism
      client_secret: '%env(ASTERISM_IDP_SECRET)%'
      scopes: [openid, profile, groups]
      username: preferred_username
      groups: groups
      credentials: [weather_key]
```

Asterism uses [OpenID discovery](https://openid.net/specs/openid-connect-discovery-1_0.html#ProviderConfig)
and requires the discovery document and ID token to match the configured
issuer exactly. By default all endpoints must share the issuer's HTTPS
origin. If your provider uses another host, add only verified origins to
`trusted_origins` under `provider`, for example `[https://profile.example.org]`.
A trusted origin can receive secrets or supply verification keys.

The supported client profile uses signed RS256 ID tokens and RSA verification
keys with a unique `kid`. Publish a matching key ID on the token. Asterism reads
the current keys at login. It checks the signature, issue time, expiry, nonce,
issuer and audience. The client must be the sole audience. A supplied `azp`
must equal the client ID. Asterism verifies `at_hash` when present. It uses
`client_secret_basic` by default and supports advertised `client_secret_post`.

The default scopes are `openid`, `email` and `profile`. The administration
form accepts one additional group scope and a custom group claim name.
The YAML profile supports a complete scope list. Asterism always requests
`openid` and `email` for managed accounts.
Configure the provider to return your selected fields from its JSON UserInfo
endpoint. Choose scopes the provider supports. The [UserInfo subject](https://openid.net/specs/openid-connect-core-1_0.html#UserInfoResponse)
must match the ID token's `sub`. The email address comes from UserInfo. If
UserInfo omits `email_verified`, a verified ID token can supply that proof
for the exact same address. An explicit `false` in UserInfo wins.

At sign-in, Asterism uses the configured group field from UserInfo,
including an explicit empty list. Only if the field is absent does it
read the same field from the verified ID token. A malformed group list
fails sign-in. Profile renewal never reuses a previous ID token.

## OAuth without OpenID Connect

Replace the `provider` block with an explicit set of endpoints. The provider
must accept `client_secret_post` and return a bearer token. No scopes are
requested by default. Choose a provider that ties the identity endpoint
to the user who authorized this client.

```yaml
provider:
  type: oauth
  issuer: https://login.example.org
  authorization_endpoint: https://login.example.org/authorize
  token_endpoint: https://login.example.org/token
  userinfo_endpoint: https://accounts.example.org/me
  client_id: asterism
  client_secret: '%env(ASTERISM_IDP_SECRET)%'
  scopes: [profile, groups]
  subject: id
  username: name
  groups: roles
```

The identity endpoint must return a JSON object with a stable subject
(default `sub`). A string or integer ID is accepted. Never use an email
address or editable display name for ownership. Keep the issuer URL stable.
Asterism prefixes this issuer with `oauth:` internally.

Both HTTP adapters require HTTPS URLs without embedded credentials,
query strings or fragments. They refuse redirects, limit responses to 1 MiB
and allow six seconds per request.

## LDAP

Enable PHP's LDAP extension (`ext-ldap`) for every installation, including
the CLI and web server. Composer includes `symfony/ldap` with `--no-dev`.
To enable directory login, replace the `settings.oauth.provider` block
with the following configuration and adjust the directory details.

```yaml
provider:
  type: ldap
  issuer: office
  host: directory.example.org
  port: 636
  base_dn: ou=people,dc=example,dc=org
  bind_dn: uid=reader,dc=example,dc=org
  bind_password: '%env(ASTERISM_LDAP_PASSWORD)%'
  subject: entryUUID
  username: uid
  groups: memberOf
  credentials: [weatherKey]
```

Use a read-only account restricted to the required attributes. The adapter
uses LDAPS with [certificate verification](https://www.php.net/manual/en/function.ldap-set-option.php).
Install the directory's CA in the LDAP client's trust store. The certificate
must cover `host`. Port 636 is the default.

The directory must return exactly one entry for the escaped username.
Asterism rejects blank passwords and checks the supplied password by binding
to the returned DN. It never keeps this password. Renewal uses the read-only
account to search by the immutable, single-valued text ID. Configure the
search base and directory permissions so disabled users disappear from the
reader's search results. A failed interactive bind alone does not remove a
visible directory entry from an existing session.

The example shows the default subject, username and group attributes.
Group values are used verbatim, including complete membership DNs.
The issuer is a unique directory identifier, prefixed with `ldap:` internally.

## Claim mapping and expiry

For HTTP providers, `username` defaults to `preferred_username` and falls
back to the subject if absent. Groups default to an empty list when all
sources omit the field. Supply a list of strings and match your access
rules to the exact names returned by the provider. Field names refer to
top-level properties.

Allow only dedicated upstream credential names in `credentials`. Each
credential must be one nonempty string. A connection can select the
allowlisted name through its existing authentication settings.

```yaml
auth:
  type: bearer
  providers:
    - {type: claim, claim: weather_key}
```

Set `claims_ttl` to 10 through 300 seconds. The default is 60. Asterism
refreshes the profile on demand. Renewal can refresh upstream credentials
but does not [synchronize groups](#group-synchronization). Local sign-in and
personal API keys have no provider credentials. If the cached profile is
unreadable, Asterism asks the provider for fresh data. A changed subject,
expired login or failed lookup requires a new login. The provider's access
token stays separate from the gateway bearer token. Asterism keeps it in the encrypted
login record to renew UserInfo or perform token exchange. The login ends at
provider access token expiry when known, or after eight hours at the latest.

Run `php bin/console asterism:validate` to check the configuration locally.
Test the live callback, scope mappings and group removal with a test account
before granting access. The automated tests use simulated provider responses.
