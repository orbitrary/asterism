# Configure Asterism

For the browser editor, API, CLI and settings precedence see
[Administration](administration.md). This guide describes the installed
YAML profile and tool declarations. Asterism uses database definitions
after the first edit, adoption or import for that profile. Later edits to
the profile's connections require another explicit adoption. Profile
settings, static keys and other unadopted sections continue to reload.
Environment settings override managed values and installed defaults.

Asterism reads `config/asterism.yaml` on each request. By default the registry is
empty. The status page at `/`, its assets and the health probes are public.
MCP, the OpenAPI document and tool endpoints require a local bearer key or
an OAuth access token. The [authentication guide](authentication.md)
covers external sign-in, client registration and personal credentials.
Use HTTPS and keep the Symfony development server on loopback.
See [operations](operations.md) for deployment checks and recovery.

## Create a local profile

For a browser account, issue a key at `/account`. To provision a separate
static API identity instead, copy the examples to the following paths. Git ignores
`config/asterism.local.yaml` and the local `config/asterism/` directory.
Keep existing local configuration if you already created it.

```sh
mkdir -p config/asterism
cp -n docs/examples/asterism.yaml config/asterism.local.yaml
cp -n docs/examples/weather.yaml config/asterism/weather.yaml
```

Generate a random key in a private shell. Keep the key in your client or a
password manager. The second command prints only its SHA-256 verifier.

```sh
key="$(php -r 'echo bin2hex(random_bytes(32));')"
printf '%s' "$key" | php -r 'echo hash("sha256", stream_get_contents(STDIN)), PHP_EOL;'
```

Add the following settings to the ignored `.env.local`. Replace the placeholder
with the 64 lowercase hexadecimal characters from the previous command.

```dotenv
ASTERISM_CONFIG=asterism.local.yaml
ASTERISM_ALEX_HASH=replace_with_verifier
```

Use a new random key per account. Passwords are unsuitable for these verifiers.
For MCP on another host, set the [public origin](#public-origin).
Forward the Authorization header from the web server to PHP. Keep secrets
in the process environment or `.env.local`. Check that PHP receives the same
values through both the CLI and the web server.

```sh
php bin/console asterism:validate
php bin/console asterism:doctor
base=https://127.0.0.1:8000
curl --fail "$base/readyz"
curl --fail -H "Authorization: Bearer $key" "$base/openapi.json"
curl --fail -H "Authorization: Bearer $key" --json '{"search":"forecast"}' "$base/api/list"
```

Use the local server's actual URL and a trusted development certificate.
The example uses a reserved domain. Search and help work offline. To execute
`wt_forecast`, replace the server URL with your own compatible endpoint.
For MCP clients, set the URL to `/mcp` and configure the same bearer key.

## Public origin

Local API keys work on loopback without a public origin. OAuth and personal
credentials require a fixed HTTPS origin. Use a host and an optional port.
Omit any path, trailing slash, query string or fragment.

Set the origin in the server environment or `.env.local`.

```dotenv
DEFAULT_URI=https://gateway.example.org
```

If `DEFAULT_URI` is unset or empty, Asterism uses `settings.public_url` from
the gateway YAML. An explicit HTTPS origin in `DEFAULT_URI` takes precedence.
If you keep both settings, the YAML value must still pass schema validation.

In `dev`, the [Symfony CLI sets `DEFAULT_URI` automatically](https://github.com/symfony-cli/symfony-cli/issues/725).
Asterism treats `http://127.0.0.1:<port>` as unset only when
`SYMFONY_PROJECT_DEFAULT_ROUTE_URL` matches it exactly with a trailing slash.
This keeps the local status page and API keys usable over HTTP. OAuth and
personal credentials still require HTTPS. All other HTTP overrides fail
validation, including every HTTP override in `prod`.

Asterism uses the selected origin for public links, including OAuth callbacks
and credential forms. MCP accepts the selected host in addition to
`localhost` and loopback addresses. Symfony's CLI router uses `DEFAULT_URI`
and falls back to `http://localhost` independently of the gateway YAML.

## Declare services

Use [the schema](../resources/asterism.schema.json) for the accepted keys.
Set `ASTERISM_CONFIG` to a YAML path relative to `config/`. Each `file` entry in
`users`, `connections`, `tools` or `help` loads a file containing the same list key.
Includes use that same root even when nested. The loader rejects cycles, YAML
aliases and paths outside the root. Jinja rendering belongs in Ansible.

For one file per service, tool or alias, enable the
[fragment directory and optional `config` tool](configuration-authoring.md).
A separate operator grant permits inventory of hidden names and generation
of reviewed configuration files.

The [design example](concept.md#configuration-and-catalog) includes
[Git selectors](examples/git-tools.yaml) and [help text](examples/instructions.yaml).
Copy both files to `config/asterism/` to use those includes. The example uses
`ALEX_API_KEY_HASH` for the local verifier and `ASTERISM_IDP_SECRET` for the
[external login](authentication.md#set-up-the-gateway).

Run `php bin/phpunit --filter DocumentationExamplesTest` to check the example
profiles, local OpenAPI inputs and YAML snippets offline. The test checks
the Ansible playbook's YAML and preview defaults. Follow the
[Ansible guide](examples/ansible/README.md) to render and deploy the template.

For HTTP connections, declare a fixed HTTPS server and a list of operations
as in [weather.yaml](examples/weather.yaml). GET maps properties to query
parameters. POST sends a JSON object. Omit `inputSchema` for operations
that take no arguments. Responses must be JSON or empty. Redirects are disabled.
Operators can deliberately target internal services. Restrict write access
to configuration and control outbound traffic at the host.

To add a remote MCP service, append an entry like this under `connections`.
Omit `auth` for an anonymous upstream. A configured bearer token is a separate
service credential shared by all callers allowed to use that service.
To select a claim, token exchange or a personal credential, configure
[credential providers](authentication.md#choose-a-credential-per-connection).

```yaml
connections:
  - id: git
    type: mcp
    name: Git
    prefix: gh
    server: https://git.example.org/mcp
    auth:
      type: bearer
      credentials: '%env(GIT_SERVICE_TOKEN)%'
    permit: [developers]
    tools:
      - match: "list_*"
      - name: create_issue
        permit: [editors]
        state: hold
```

The unique service prefix has one to four lowercase letters or digits. Use
unprefixed names in configuration and qualified names like `gh_create_issue`
in client calls. Omit `tools` or use an empty list to admit all discoverable
operations to policy evaluation. With selectors, use disjoint names or globs.
An overlap blocks the listing. If a nonempty list of file references expands
to zero selectors, validation fails. This prevents an empty generated file
from admitting every operation. Discovery never writes configuration.

The global policy defaults to `deny`. A matching `deny` group vetoes every grant.
Each nonempty `permit` list must match. A matching grant precedes the fallback
policy. The nearest policy applies if no explicit group rule resolves access.
`policy: hidden` on a service or tool suppresses it. Use `state: hold` to keep
an otherwise permitted operation visible but blocked even after a group grant.
Use [`state: confirm`](confirmation.md) when the user can decide in the
browser. This restriction also survives matching group grants. The
`policy: confirm` fallback applies only in the absence of an explicit grant.

In the example, developers can see `list_*` operations. Only developers
who are also editors see `create_issue`, and the hold prevents execution.
Use `permit` and `deny` directly on an exact selector. To narrow access to
one name selected by a wildcard or an open connection, add a group rule
to the connection without introducing a second selector.

```yaml
connections:
  - id: git
    type: mcp
    prefix: git
    name: Git
    server: https://git.example.org/mcp
    tools:
      - match: list_*
        permit: [developers]
    discovery:
      groups:
        list_private_issues:
          permit: [reviewers]
          deny: [guests]
```

The connection and wildcard rules still apply. Group names can also match
[synchronized provider groups](identity.md#group-synchronization).

## Import an OpenAPI service

Use `type: openapi` for Swagger 2.0 and OpenAPI 3.0 or 3.1. Asterism reads
the version from the document. A local `specs: asterism/service.yml` or
a remote `specs: /swagger.yaml` works without a conversion step. In YAML,
quote the Swagger version as `swagger: "2.0"` so it stays a string. See
[Swagger inputs](openapi-inputs.md#swagger-20) for request formats.

Use the [tracker profile](examples/openapi.yaml) with the local key from
the first section. In a fresh checkout, use that profile in place of
`docs/examples/asterism.yaml`. For an existing profile, copy only the tracker
entry into `connections` and check its `permit` groups.

```sh
mkdir -p config/asterism
cp -n docs/examples/issues.yaml config/asterism/issues.yaml
cp -n docs/examples/openapi.yaml config/asterism.local.yaml
php bin/console asterism:validate
php bin/console asterism:discover tracker --user=local-alex --report --format=json --dry-run
```

The example imports [two operations](examples/issues.yaml) offline.
`tr_list_issues` is callable and `tr_create_issue` is on hold. The example
uses a reserved host. Set `server` to your own compatible API before calling it.

| Setting on an `openapi` connection | Source |
| --- | --- |
| `specs: asterism/issues.yaml` | File under `config/` with a `.yaml`, `.yml` or `.json` extension |
| `specs: /schema.json` | HTTPS GET to the configured API base plus `/schema.json` |
| No `specs` key | HTTPS GET to the configured API base plus `/openapi.json` |

With `server: https://tracker.example.org/v1`, the default URL ends in
`/v1/openapi.json`. Include the API base path in `server`. Asterism ignores
document servers, `host`, `schemes`, `basePath` and security schemes.
Only the configured connection supplies credentials for the download and
calls. URLs in `specs`, redirects, YAML aliases and external references are
disabled. Specification files and downloads are limited to 2 MiB.

Asterism uses `operationId` when present. Otherwise it joins the lowercase
method and path with runs of punctuation replaced by underscores.
For example, `GET /projects/{project}/issues` becomes `get_projects_project_issues`.
Asterism preserves names that start with an ASCII letter or digit and contain
at most 63 ASCII letters, digits, underscores, dots or hyphens. For longer
names or other characters, it uses up to 46 safe characters, an underscore
and 16 hexadecimal digits derived from the full name. Asterism then prepends
the service prefix. Use the names from `asterism:discover` as selectors.
Empty IDs, control characters and duplicate names still fail discovery for
the service. After an upgrade, review `--diff --dry-run` before refreshing
a catalog, especially when using automatic selection or wildcards.

### Map an operation to arguments

Both importers read operations from `paths`. They support
GET, POST, PUT, PATCH and DELETE. A scalar path argument must fill a whole
segment. Query parameters accept scalars and nonempty arrays of scalars
with repeated names or comma-separated values. A parameter
on an operation overrides one with the same name and location on its path.
Put a JSON request payload under `body` for methods other than GET.
The gateway rejects ambiguous names across locations. These are the MCP
arguments for the tracker example.

```text
call {"tool":"tr_list_issues","arguments":{"project":"asterism","state":"open"}}
call {"tool":"tr_create_issue","arguments":{"project":"asterism","notify":false,"body":{"title":"Review","labels":["docs"]}}}
```

The first call sends `GET /v1/projects/asterism/issues?state=open`. An HTTP
client can send `{"project":"asterism","state":"open"}` to
`POST /api/tools/tr_list_issues`. The second call requires an operator to
remove `state: hold` before execution. Only the value of `body` becomes the
upstream JSON payload.

### Input contracts and skipped operations

MCP, OpenAPI and declared HTTP tools share the same validation rules. Use
typed objects, arrays with `items`, strings, numbers, integers and booleans.
Supported constraints include required fields, boolean `additionalProperties`,
size and numeric bounds, `multipleOf` and scalar enums. Supported string
formats are `date`, `date-time`, `email`, `uri`, `uuid`, `ipv4` and `ipv6`.
Scalar defaults are descriptive. Only explicit bindings add configured
values to imported calls.
The [schema](../resources/asterism.schema.json) lists the accepted keywords.

See the [OpenAPI input guide](openapi-inputs.md) for query serialization,
compatible `allOf` combinations and the effective bounds of `int32` and
`int64`. The latter is limited to integers between −(2⁵³−1) and 2⁵³−1.

OpenAPI 3 inputs may reference local entries in `components.parameters`,
`components.requestBodies` and `components.schemas`. References must stand
alone. A tool with an unsupported input, such as a required header, a
multipart-only body, `pattern` or `oneOf`, stays out of the callable catalog.
Use `--report` to inspect skipped names and reasons. A malformed document,
an unsupported path item reference or an interrupted transfer prevents
publication of the entire new snapshot.

## Fix arguments on a discovered tool

Use `fixed` on a tool selected by `name` on an `mcp` or `openapi` connection.
The operator supplies these values on every call. List the remaining fields
that callers may supply in `expose`. Omit `expose` to accept only `{}`.
A selector without either key keeps the full upstream contract.

This example uses the [issue tracker definition](examples/issues.yaml).
Copy it to `config/asterism/issues.yaml` and add the connection to a profile
with a local user in the `developers` group.

```yaml
connections:
  - id: reviews
    name: Reviews
    prefix: rv
    type: openapi
    server: https://tracker.example.org/v1
    specs: asterism/issues.yaml
    permit: [developers]
    tools:
      - name: create_issue
        fixed:
          project: handbook
          body: {title: Weekly review}
        expose: [/body/labels]
```

A call to `rv_create_issue` with `{"body":{"labels":["docs"]}}` sends
`POST /v1/projects/handbook/issues` with
`{"title":"Weekly review","labels":["docs"]}`. With `{}`, Asterism still
creates the body and sends the title. A caller cannot set `project`,
`body.title`, the optional `notify` query parameter or future fields.
Even repeating the configured value fails with `invalid_arguments`.

- Start each exposed path with `/` and separate object keys with `/`.
  Dots are literal. Select scalar fields or a whole array of scalars.
  Exposing a whole object, indexing an array or using a wildcard selector
  with fixed arguments is unsupported.
- Use literal, non-secret YAML values. The default operator export includes
  the bindings so the file can be reused. Upstreams may echo inputs in
  responses. Use the credential settings for authentication.
- Cover every required field with a fixed value or an exposed input.
  Asterism rejects incompatible types, missing fields, overlapping paths and
  object size constraints that cannot be represented after binding. Use
  `asterism:validate` for local specs and `asterism:discover --report --dry-run`
  with a service and local user for remote contracts.
- Callers, workflows and the assistant see the restricted input schema.
  Asterism validates the caller's arguments first and the full request again
  after merging. The combined arguments must fit in 256 KiB. Changing a
  binding takes effect on the next request, including with a cached catalog.

## Give an operation several names

Use `alias_of` on an exact selector for MCP, Swagger or OpenAPI. Each alias
has its own name, description, rules and optional `fixed` and `expose` fields.
Both names in the selector are local to the service. In this example,
`rv_handbook` and `rv_website` call the same upstream operation. Neither
group gets a route to `rv_create_issue`.

```yaml
connections:
  - id: reviews
    name: Reviews
    prefix: rv
    type: openapi
    server: https://tracker.example.org/v1
    specs: asterism/issues.yaml
    tools:
      - name: handbook
        alias_of: create_issue
        description: Open a handbook review
        fixed: {project: handbook, body: {title: Weekly review}}
        expose: [/body/labels]
        permit: [editors]
      - name: website
        alias_of: create_issue
        description: Open a website review
        fixed: {project: website, body: {title: Weekly review}}
        permit: [designers]
```

Selecting the target separately by exact name or glob also publishes the
direct operation subject to its rules. These rules cap alias access. A held
target stays held and a denied or hidden target stays unavailable. Omit
the direct selector to offer only the aliases. An alias cannot target another
alias or a selector with its own `fixed` binding. The loader rejects duplicate
names. A collision with an actual upstream name blocks that listing.
CLI exports preserve alias names and targets. The candidates report skips
a source that already has an alias.

## Refresh and export

MCP and OpenAPI discovery runs **only** on an explicit admin or CLI request.
Use **Discover tools** on a connection, send `{"connection":"git"}` to
[`POST /api/admin/discover`](administration.md#admin-api-and-command-line)
or run the equivalent command.

```sh
printf '%s\n' '{"connection":"git"}' | php bin/console asterism:admin discover --file=-
```

Discovery publishes one catalog per connection. It collects the complete
listing available with [the service credential](authentication.md#choose-a-credential-per-connection)
or anonymous access, without filtering by a user's groups. Local OpenAPI
specifications stay offline. Asterism checks the current user's access on
every request. Group and permission changes need no new discovery. Hidden
tools cannot be called by name. For permitted calls, the upstream service
can still refuse the credential used for execution.

Search, service lookup, workflows, full OpenAPI documents and `ask` read
published catalogs. A missing catalog returns `discovery_required` for a
direct lookup. Aggregate results can report unavailable services. Declared
HTTP tools are available immediately.

Catalogs persist in the database across cache clears. Repeat discovery after
a target, specification or discovery credential change. Older profiles may
still contain `discovery.scope` (`personal` or `shared`) and `discovery.interval`.
Asterism ignores both settings. After upgrading, run discovery once for
each connection that previously used a personal listing.

A discovery response of HTTP 401 or 403 removes the matching listing.
Other failures leave the previous successful listing intact. A dry run never
publishes or invalidates a listing. A failed publication reports
`discovery_cache_failure`. A rejected tool call leaves the listing intact.
A 401 during execution can offer the [personal credential form](authentication.md#manage-a-personal-credential).

### Limit discovery across services

Set `settings.discovery_timeout` to an integer from 1 to 30 seconds. The
default is 10 seconds. This example gives the lookup four seconds.

```yaml
settings:
  discovery_timeout: 4
```

A timeout uses `discovery_timeout`. Search lists missing services under
`unavailable`, OpenAPI uses `x-unavailable` and `ask` marks its catalog as
partial. Retry discovery explicitly for unavailable services.

### Review a listing

```sh
php bin/console asterism:discover git --user=local-alex --report --dry-run
php bin/console asterism:discover git --user=local-alex --diff --dry-run
php bin/console asterism:discover git --user=local-alex --candidates
php bin/console asterism:discover git --user=local-alex --format=yaml
php bin/console asterism:discover --user=local-alex --format=json
```

The command requires a local user ID. `--user` filters the services and
output by that user's access rules. Discovery still uses the connection's
service credential or anonymous access. Publishing updates the same catalog
for all users. The default export for one service produces a reusable
`tools` list of visible, selected operations. Without a service, output
is a map keyed by service ID, including for numeric IDs and empty results.
Choose at most one report mode.

- `--report` shows qualified tools, access decisions and input schemas. The
  `unsupported` list pairs visible upstream names with a reason code.
- `--diff` compares with the cached catalog under the current access rules.
  It lists added, removed and changed upstream names. Changes include
  descriptions, schemas and execution mappings.
- `--candidates` lists upstream names outside all selectors. The user must
  be able to see the service and at least one selector must allow discovery.
  The command always reads the current source without replacing the cache.
  A candidate stays in the report across refreshes until a selector matches
  it or the upstream removes it. With no selectors, the report is empty.

Use `--dry-run` to preview an export, report or diff without replacing the
cached catalog. Remote services still receive a request.

For example, if the only selector is `list_*` and the upstream offers
`list_issues` and `create_issue`, the command reports one candidate.

```yaml
candidates:
  - name: create_issue
unsupported: []
```

Unsupported candidates have a name and a reason code in `unsupported`.
Review names individually before adding them to `tools`. A held, denied or
hidden tool already matches a selector and stays out of this report.

For Semaphore, capture the default single-service YAML output in a temporary
file. Check the exit status and review the selectors. Store the approved
file under `config/asterism/` and reference it with
`tools: [{file: asterism/approved.yaml}]` on the same connection. Run
`asterism:validate` before deployment. Validation checks local specifications
offline and warns about unsupported selected operations. An empty export
fails because an explicit `tools: []` on the service would enable every
discovered name allowed by policy. If a wildcard and an exact group rule
require different `permit` lists, the command refuses to combine them into
one selector. Use the [full definition export](administration.md#exchange-files-and-semaphore)
to preserve both requirements.

One manual publisher at a time can replace a listing. Readers use the
previous complete listing while a replacement for the same context runs.
The new listing becomes available after a successful commit.

## Combine tools

A [workflow](workflows.md) can call HTTP, OpenAPI, MCP and other workflow
tools in order. Use a virtual connection to keep the default MCP tool list
small. Add a workflow to the top-level `tools` list to publish it directly
to permitted users. Both forms use the same policy checks at every step.
See the [project report example](examples/workflows.yaml).

## Get tool suggestions

The optional [assistant](assistant.md) adds `ask` to MCP, default help and
OpenAPI when `settings.assistant.enabled` is true. Start with the
[example configuration](examples/assistant.yaml). Review the group mapping,
approved denial summaries, context file and provider before enabling it.
By default, each question includes the full catalog allowed by the
[disclosure rules](assistant.md#control-what-leaves-asterism). Set
`settings.assistant.max_candidates` to an integer from 1 to 100 for local
selection. Discovery and health checks never contact the model.

## Browser languages

The status page and browser forms use your saved language, then the browser's
preferred supported language, with English as the fallback. Use the language
menu on `/` or open `/?lang=de` to set the `ASTERISM_LANG` cookie for one year.
Only a selection on the status page writes this cookie. Private forms keep
their existing URL and method. The setting applies only to browser pages.

To add a language, copy both English YAML catalogues under `translations/`.
Use a two- or three-letter lowercase code with an optional uppercase region.

```sh
cp translations/messages.en.yaml translations/messages.fr.yaml
cp translations/forms.en.yaml translations/forms.fr.yaml
```

Translate the values, including the native name in `language.name`. Preserve keys,
placeholders and plural rules. Keep HTML in the Twig templates. Clear the
cache in the target environment to add the new language to the menu.

```sh
php bin/console lint:yaml translations
php bin/console cache:clear
php bin/phpunit tests/Transport/TranslationCatalogTest.php
```

## Release notifications

Opening `/` or selecting **Check again** runs the local readiness check.
With valid configuration, the first visit also checks for updates by
default. The gateway sends the project name, installed numeric version and
optional channel suffix in the `check` query parameter. No client credentials
or user data go to the feed. Subsequent visits reuse a successful result
for eight hours by default. **Check again** respects this interval.

To check sooner, click the version in the status page footer. Hover over
the version to see **Click to check for updates**. The browser submits
`check=updates` to `POST /` without JavaScript. The page shows
the update check time or a message if the check failed. The first click
bypasses the automatic interval. Clicks within 30 seconds share the result
across visitors for the same source, version and channel. The version
stays plain text on OAuth and credential pages. The status page also
uses plain text when checks are disabled or configuration is invalid.

To keep the page entirely local, disable both checks in your gateway YAML.

```yaml
settings:
  updates:
    enabled: false
```

| Setting under `settings.updates` | Default | Meaning |
| --- | --- | --- |
| `enabled` | `true` | Permit automatic and manual update checks on the public page |
| `interval` | `480` | Minutes between automatic checks, from 1 to 43,200 |
| `source` | `https://docs.aavion.dev/versions.json` | Fixed HTTPS URL of a [compatible service](operations.md#publish-a-release) without the `check` parameter |

Set `ASTERISM_UPDATE_URL` in the environment or `.env.local` to enforce an
HTTPS feed. Otherwise an admin can choose a feed in Settings. The installed
`settings.updates.source` and then the built-in feed supply defaults.

Only `ASTERISM_UPDATE_CHANNEL` selects the channel. The supplied `.env`
sets it to `dev`. Changing `APP_ENV` has no effect on update checks.
To follow stable releases, set the following value in the server
environment or in a preserved `.env.local`.

```dotenv
ASTERISM_UPDATE_CHANNEL=stable
```

Rebuild any compiled environment file when changing deployment settings.
Asterism never writes to the environment files.

Keep the version in `composer.json` numeric. Stable releases use that
version alone. For other channels, the check appends the channel name.
These examples use version `0.1.0`.

| `ASTERISM_UPDATE_CHANNEL` | `check` parameter | Release field |
| --- | --- | --- |
| `stable`, empty or unset | `Asterism__v0.1.0` | `latest.stable` |
| `dev` | `Asterism__v0.1.0-dev` | `latest.dev` |
| `beta` | `Asterism__v0.1.0-beta` | `latest.beta` |

The notice appears only for a newer numeric version. The release service
combines the approved changes since the installed build into one
expandable changelog. **Download** opens the maintainer's optional
HTTPS page. Asterism never installs updates.

Both checks share a cache and a refresh lock for each source, version and
channel. The server revalidates the result using its ETag when available.
It allows two seconds and 2 MiB per response and follows no redirects.
A failed check preserves the last usable result. Automatic checks can
retry after five minutes or the configured interval, whichever is shorter.
Concurrent visitors can use the previous result during a refresh.

## Endpoints and limits

The public page shows the time of the local readiness check in UTC.
It stays available when local configuration is invalid and shows no
user or service data. Release checks never change readiness.
Use `/readyz` for automated monitoring. It returns HTTP 503 on failure.

| Endpoint | Behavior |
| --- | --- |
| `GET /` | Public HTML introduction, local readiness and optional release notice |
| `POST /` | Manual update check from the status page footer when enabled and configuration is valid |
| `GET /healthz` | Process liveness |
| `GET /readyz` | Local configuration and environment validation |
| `POST /mcp` | Streamable HTTP with SDK-managed protocol handling |
| `GET /openapi.json` | Full OpenAPI 3.0.3 document for this caller |
| `GET /openapi.json?mode=compact` | Gateway actions and permitted root tools only |
| `POST /api/{operation}` | A default gateway tool, optional `ask` or authorized `config`, with a JSON object |
| `POST /api/tools/{qualifiedName}` | Direct call with the operation's JSON arguments |
| `GET` and `POST /confirm` | [User approval or refusal](confirmation.md) on the configured HTTPS origin |
| `GET` and `POST /credentials` | [Personal credential form](authentication.md#manage-a-personal-credential) on the configured HTTPS origin |
| `/.well-known/*` and `/oauth/*` | [Metadata, client registration, consent and grants](oauth-engine.md) when OAuth is enabled |

For clients with an operation limit, import `/openapi.json?mode=compact`.
This view mirrors MCP discovery, including `ask` when enabled, without
contacting upstream services. Use `/api/list`, `/api/help` and `/api/call`
to find, inspect and call other tools. The full view remains available at
`/openapi.json` or `/openapi.json?mode=full`. Both views require a bearer
token and use the caller's current permissions. Other modes return HTTP 400.

Use `{}` for operations without inputs. The gateway limits requests to 256 KiB
and 120 attempts per minute per client IP. HTTP responses and individual MCP
messages from upstreams are limited to 1 MiB. Activity history keeps the last
20 events in a per-user cache with a one-hour idle timeout. `status` reports
the last observed call per service without making health probes. Configure
the Symfony logger to retain info-level events if you need an audit trail.
Use the [request ID](operations.md#trace-a-request) to match log entries
and workflow steps with an HTTP response.
