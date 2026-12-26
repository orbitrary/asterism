# Asterism design

Asterism is an MCP gateway published by Orbitrary.
This document defines the target behavior. The [implementation plan](implementation-plan.md)
tracks delivery. See the [configuration guide](configuration.md) for what works today.
The initial deployment is one Symfony application on one web server.
It uses SQLite by default, with PostgreSQL and MySQL available via PDO.
The [administration guide](administration.md) describes the browser, CLI
and API interfaces. A single host needs no mandatory worker or scheduler.

## Client contract

Asterism exposes Streamable HTTP at `/mcp`. MCP discovery returns five stable tools by default.
The upstream catalog can grow without increasing the number of registered tools.

| Tool | Inputs and result |
| --- | --- |
| `status` | Return gateway health, the caller's safe profile fields, last use and visible service availability. Show credential presence only. |
| `list` | List services by default. Accept `service` for tools or `search` across accessible services. Support `limit`, `offset` and `compact`, `summary` or `full` detail. |
| `help` | Return machine-readable instructions by default. Accept either `service` for a filtered OpenAPI document or `tool` for one input and output contract. |
| `call` | Accept a qualified `tool` and an `arguments` object. Authorize, validate and execute once. |
| `user` | Show the caller's profile, recent sanitized activity and credential status. Start credential entry or revoke a personal credential. |

Enable `ask(question)` and the [operator tool](configuration-authoring.md)
`config` separately. Operators can also publish selected custom tools at
the root. Publishing never bypasses authorization.

For example, a client searches for "issue", inspects `help` with
`{"tool":"gh_create_issue"}`, then sends the following arguments to `call`.

```json
{
  "tool": "gh_create_issue",
  "arguments": {"repository": "orbitrary/asterism", "title": "Document local setup"}
}
```

Authenticated OpenAPI clients fetch `/openapi.json`. Generate paths for the
gateway operations and callable tools from the same catalog used by MCP.
Offer `/openapi.json?mode=compact` for clients with operation limits. Include
only the gateway and the caller's explicitly published root tools. This view
requires no upstream discovery.
Keep personalized documents private and out of shared HTTP caches. Return held
tools as informational entries in list and help only. Recheck access on every
invocation, even if a client retained an older document.

## Configuration and catalog

Ansible or Semaphore renders Jinja templates before deployment. Asterism reads
plain YAML from `config/asterism.yaml` and referenced files under `config/`.
Keep runtime settings separate from Symfony container configuration.
The following example defines the target syntax.

```yaml
settings:
  policy: deny
  public_url: https://gateway.example.org
  oauth:
    redirect_hosts: [client.example.org]
    provider:
      type: oidc
      issuer: https://id.example.org/application/o/asterism/
      client_id: asterism
      client_secret: '%env(ASTERISM_IDP_SECRET)%'
      credentials: [git_token]
    exchange:
      endpoint: https://id.example.org/application/o/token/
      client_id: asterism
      client_secret: '%env(ASTERISM_IDP_SECRET)%'

users:
  - id: local-alex
    username: alex
    token_hash: '%env(ALEX_API_KEY_HASH)%'
    groups: [developers]

connections:
  - id: git
    name: Git service
    prefix: gh
    server: https://git.example.org/mcp
    type: mcp
    permit: [developers]
    deny: [guests]
    policy: hold
    auth:
      type: bearer
      providers:
        - {type: claim, claim: git_token}
        - {type: exchange, audience: git}
        - {type: personal}
    tools:
      - file: asterism/git-tools.yaml

help:
  - file: asterism/instructions.yaml
```

A tool file contains a `tools` list. Include files recursively, resolve paths
relative to the configuration root and reject cycles, path escapes, unknown
keys and duplicate names. Validate all references before activation. Resolve
only explicitly supported environment references. Keep secrets outside Git.

Each connection has a stable ID and a unique one to four character lowercase
alphanumeric prefix. Join prefix and tool name with an underscore. Index the
full name and retain the original upstream operation ID. Reject collisions
after normalization, including reserved gateway names. Root tools declare
their own prefix and use the same registry.

| Connection type | Source of operations |
| --- | --- |
| `mcp` | Paginated MCP tool discovery over Streamable HTTP |
| `openapi` | Swagger 2.0 or OpenAPI 3.0 and 3.1 operations from local JSON or YAML files or an HTTPS path under the configured API base |
| `http` | Explicit method, path, parameter mappings and schemas |
| `virtual` | Declarative sequences of qualified calls |
| `stdio` | Optional local MCP process with fixed operator-defined command and arguments |

Normalize each operation into its name, source, description, schemas, annotations,
policy and execution mapping. Preserve schema constraints or report an unsupported
operation. Treat upstream descriptions as untrusted data. Only operators choose
destinations, authentication headers and executable commands.

## Access decisions

Evaluate service and tool rules for the current caller. Missing policies inherit
from the nearest parent. The global default is `deny`. These rules apply to
manual tools, discoveries, root tools and every workflow step.

1. An explicit `hidden` restriction on either level suppresses ordinary discovery
   and assistant disclosure. Only the separate operator inventory may show it.
2. A matching group in any `deny` list vetoes access. Each nonempty `permit`
   list requires at least one match. A failed requirement denies access.
3. A matching explicit grant allows access subject to those restrictions.
   With no grant, apply the nearest fallback policy. A child fallback cannot
   override a failed group check.
4. An explicit `state: hold` on a service or tool caps otherwise permitted
   access at hold. Use `state: confirm` to require a browser decision on
   otherwise callable operations. Hold takes priority. A fallback of `hold`
   or `confirm` only applies when no grant resolves access.

| Result | List and help | Assistant | Execute |
| --- | --- | --- | --- |
| `permit` | Visible | Full contract | Yes |
| `confirm` | Visible with reason | Contract and reason | With a user approval |
| `hold` | Visible with reason | Contract and reason | No |
| `deny` | Omitted | Approved summary and refusal reason | No |
| `hidden` | Omitted | Omitted | No |

For example, in the sample configuration, a developer passes the service
grant even for a newly discovered tool. A guest who is also a developer is
denied. To require review of every new operation, use an explicit tool
allowlist or apply `state: hold` to new entries until approved.

## User confirmation

Bind [browser decisions](confirmation.md) to the issuer and subject of the
authenticated user. The same user can retry from another client or after
a token refresh. A one-time answer covers one effective call. The user
may remember either answer for all confirmation requests on the selected
tool or connection for a chosen number of minutes. Recheck authorization
and the current decision before execution. Consume one-time answers under
the vault lock. A browser visit never executes an operation.

Require the managed owner's password or single sign-on. The browser
session holds the account ID and revision with a sliding idle deadline.
Rotation invalidates proof and stored answers. The agent receives the link,
ID and instructions. Only the authenticated owner sees the pending details.

## Administration

Generate a missing installation secret at boot. Reserve the first admin
identity on its first secret login. Require an immediate password change
after that login or a later secret recovery. Start all other accounts as
inactive. Require proof of the current email before any automatic external
link or update. Keep local email changes separate from external identity.

Share one set of management actions between the admin pages, scoped bearer
API and CLI. Environment overrides lock individual fields. Persist validated
connections, tools and workflows together. Reject stale or invalid edits
before replacing a complete revision. Share YAML or JSON with deployment
tools through an optional scoped directory. Keep personal claims and secrets
out of that exchange. Log operational outcomes separately from optional
short-lived encrypted assistant transcripts.

## Operator drafts

Make the `config` tool opt-in with a separate, explicit group grant and a
deny veto. Inventory may include hidden services, denied tools and unselected
operations. Inspect remote catalogs only for an existing service under the
caller's configured credential plan. Exclude credentials and fixed values.
Keep the inventory outside normal publication, execution and assistant input.

Generate YAML from structured inputs. Check drafts against the installed
schema and compile workflows and selectors in memory. Never resolve a
proposed URL, file or environment variable. Return the draft to the operator.
Only the operator can deploy a profile or place reviewed files in the
enabled fragment directory. Treat every active file as operator-controlled.

## Discovery and refresh

Collect all upstream definitions during manual discovery. When tools are
omitted or empty, select all supported operations. A nonempty list selects
explicit names, file entries or glob matches such as `get_*`. Apply all matching group
restrictions and reject ambiguous overrides. Discovery never changes YAML.
Detect Swagger 2.0 and OpenAPI 3.0 or 3.1 from the document. Read each
format directly into the same argument schema and HTTP mapping. Use the
operation ID or derive a name from the method and path. Normalize long or
non-portable names with a stable suffix. Reject collisions before publication.
Resolve references within the same document. Bind path and query parameters
by name and reserve `body` for JSON payloads.
Represent supported [OpenAPI inputs](openapi-inputs.md) with the same
effective constraints in MCP, direct HTTP and generated documents.
Use only the configured API base for discovery and execution. Keep unsupported
operations out of the callable catalog. Report their names and safe reason
codes to operators subject to the same visibility rules as supported tools.

An exact selector can [fix argument values](configuration.md#fix-arguments-on-a-discovered-tool)
and expose individual fields. Derive a closed public input schema from the
current upstream contract. Use it for MCP, OpenAPI, workflows, reports and
assistant context. Keep the complete upstream schema and fixed values out
of the published contract. Check public arguments before merging and
validate the merged request before execution. Apply these rules after
reading the raw catalog so a configuration change also affects cache hits.

An exact `alias_of` selector can give one upstream operation several local
names. Apply the service rules, the matching target rule when present and
the alias rule on every call. Keep the upstream name for execution. A
standalone alias does not publish the source operation. Reject alias chains,
collisions and attempts to bypass an existing argument binding.

Only explicit CLI and administrator actions run discovery. A configured
legacy interval has no effect. File monitoring can apply validated definitions
but cannot contact an upstream for discovery.

Operators can review unselected names through `asterism:discover --candidates`
when the service and its discovery rules allow inspection. Keep this review
separate from the published catalog. Never expose candidates to MCP, OpenAPI
or `ask` until a selector matches and the caller's policy allows visibility.

Publish one catalog per connection. Remote discovery uses only the configured
service credential or anonymous access. Local specifications need no login.
Reapply selectors, group rules and personal restrictions to the catalog on
every request. Resolve execution credentials only for an authorized call.
The upstream decides whether that credential can perform the operation.

- Serialize manual publication for each catalog. Until success, readers can
  use a matching snapshot. A cold read reports `discovery_required`.
- Check selector conflicts before publishing a complete snapshot atomically.
  Never reuse stale authorization or replay a failed mutation.
- Keep healthy listings and local entries available. Report missing services
  alongside other discovery failures.

Read configuration changes on the next request. Fingerprint normalized
sections and their transitive file dependencies. Keep a single discovery
snapshot per service. Verify the target, discovery credential and
specification revision on every read. Only
replace the stored version after a successful refresh. Keep a consistent
configuration snapshot for one request. Reject invalid changes in the
affected scope and fail closed if policy or identity configuration cannot
be validated.

| Change | Recompute |
| --- | --- |
| Service endpoint or discovery identity | That service's catalog and dependent views |
| Local specification contents | Require manual discovery of the new specification |
| Tool file or workflow mapping | Referencing definitions and derived contracts |
| Group rule or local account | Affected access decisions and personalized views |
| Help file or assistant context | Corresponding text or prompt only |

No container rebuild or global cache clear is required for gateway YAML.

## Identity and credentials

Use a fixed [public HTTPS origin](configuration.md#public-origin) for OAuth
and personal credentials. An explicit HTTPS `DEFAULT_URI` overrides
`settings.public_url`. In `dev`, ignore the Symfony CLI's automatic HTTP
loopback address. Generate public links and select the allowed MCP
host from the same origin. Local API keys on loopback need no origin.

Asterism serves as the OAuth authorization server for clients and protects its
own resource endpoint. Support authorization code with PKCE, dynamic client
registration (DCR), discovery metadata, explicit consent per client, exact
redirect URI checks, expiration, revocation and rotating refresh tokens.
Bind opaque access tokens to the client, principal, scopes and gateway resource.
Use maintained protocol libraries. Follow the [MCP authorization specification](https://modelcontextprotocol.io/specification/latest/basic/authorization)
and [security guidance](https://modelcontextprotocol.io/specification/latest/basic/security_best_practices).

Offer local sign-in and optional external OIDC such as Authentik. An OAuth-only
provider requires a configured identity endpoint and stable subject mapping.
LDAP over TLS is an alternative login source. Configured API keys provide
direct bearer access. Namespace identities by issuer and subject or by local
provider and immutable ID. Never key ownership by display name.

At each verified external browser sign-in, replace synchronized memberships
with exact matches for [known groups](identity.md#group-synchronization).
Keep manual groups and roles separate. Browser, API and MCP requests use the
same stored memberships. Refresh short-lived provider proofs and credentials
independently. A cached catalog never grants access.

Resolve credentials in configured order per service. The
[example configuration](examples/oidc.yaml) uses
a dedicated claim or LDAP attribute, [token exchange](https://www.rfc-editor.org/rfc/rfc8693.html)
for the target service, then personal credentials. Operators can select
separately issued upstream access tokens or explicitly scoped service accounts.
Only advance on missing credentials or an unsupported mechanism. Stop on
access denial. Never forward a gateway bearer token or share IdP signing keys.

Support bearer, token, basic login, custom header and anonymous connections.
On an upstream HTTP 401, offer a personal credential action only if the
connection enables it. Keep the provider order and never replay the call.
The browser accepts a literal `user:pass` for HTTP Basic.
If personal credentials are needed, `user` starts a short-lived, single-use
code bound to the authenticated owner and service. The HTTPS form requires
both this code and independent proof of identity. Keep secrets out of
chat, URLs, logs, traces and tool responses. Support replacement and deletion.
The public status page at `/` shows the same local readiness check as
`/readyz` and the time of the check. It requires no sign-in and exposes no
service, configuration or identity details. Browser management routes require a live account and the relevant role. Every browser page
shows the project name and version in its footer. MCP and OpenAPI use the
same version from `composer.json`.

Only the public HTML status page checks for updates. With valid configuration
and checks enabled, page visits refresh the result when the interval expires.
The default interval is eight hours. Clicking the footer version requests
an immediate check. Repeated clicks share the result for 30 seconds.

The server sends the project name and installed numeric version.
Only `ASTERISM_UPDATE_CHANNEL` selects the channel. A missing or empty
value selects `stable`. All other channels add a suffix to the version.
The release service selects the latest approved build and combines the
changes. Asterism shows the notes and optional download link only for a
newer build on that channel.
Cache results by source, version and channel. Keep the last valid result
on failure. Local probes and the `status` tool run independently.

## Workflows and assistant

Root tools and virtual services use the same execution path. A workflow declares
ordered steps with unique IDs, qualified tool names, typed input references
such as `{input.username}` and prior results such as `{account.result.id}`.
Allow bounded conditions without arbitrary code. Reject cycles and limit depth,
steps, duration and response size. Stop on failure by default and report completed
step IDs without implying rollback. Check permissions before each side effect.

Use `type: virtual` for workflows behind `call`. Publish explicitly declared
top-level `tools` to permitted callers through MCP discovery. Group them by
prefix in synthetic services. Keep step arguments and execution mappings
private. Use a whole-value reference for typed substitution and a strict
equality condition for each optional step. Nested calls share a deadline,
step count and intermediate result budget. A failure returns a progress
report with automatic retries disabled. The [workflow guide](workflows.md)
defines the syntax, response shapes and limits.

`ask` calls one configured model endpoint, for example through LiteLLM or
OpenWebUI. Include the question, approved group claims, optional text or
Markdown context and policy-filtered contracts. Include approved denial
summaries so the assistant can distinguish missing access from a missing
tool. Send all eligible contracts in a stable order before the question.
Reject a full catalog that exceeds the request budget. Operators can opt
into local selection to limit the number of contracts.
Allowlist fields sent to the model. Never send secrets. The assistant can
recommend tools and explain access, but cannot invoke tools or change policy.
Validate structured recommendations against the exact names sent to the
model. Return the model's prose as untrusted advice and derive every access
status locally. An optional inline function collects the answer and names
in one response. It has no execution handler. The [assistant guide](assistant.md)
describes the configuration and response format.

## Operations and storage

Keep encrypted personal credentials in the SQL vault, scoped by principal
and service. Keep encryption keys outside the database. Use authenticated
encryption, restrictive file permissions, locks and atomic writes. Persist
OAuth registrations, grants and token verifiers separately from disposable
cache data. Retain only required identifiers and expiry metadata. Protect
recoverable upstream secrets at rest. Back up persistent data and keys separately.

Generate one request ID per incoming HTTP request. Return it in
`X-Request-ID` and reuse it across workflow steps and upstream tool requests.
Use Symfony logging for sanitized audit events with request ID, pseudonymous
principal ID, operation, outcome and duration. Keep last use and recent activity
in a bounded per-user cache. Expose minimal liveness at `/healthz` and local
readiness at `/readyz`. An unavailable upstream only degrades that service.

Use `asterism:doctor` to check configuration, cache writes, lock exclusion
and database-backed vault storage under the application account. Only probe remote
services, providers or catalogs on explicit request. Provide a stable JSON
report for automation. See the [operations guide](operations.md) for
deployment and recovery steps.

Multiple instances would also require shared cache, locks, key material and consistent configuration.
Keep these dependencies optional for single-server installations.
