<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/header-dark.svg">
  <img src="docs/images/header-light.svg" alt="Asterism. Self-hosted MCP gateway." width="1200">
</picture>

# Asterism MCP gateway

Asterism is a file-based MCP gateway by Orbitrary. Connect an assistant to
multiple services through one endpoint. Asterism checks the caller's
permissions on each request, including every step in a workflow.

[Configuration](docs/configuration.md) · [Authentication](docs/authentication.md) · [Workflows](docs/workflows.md) · [Assistant](docs/assistant.md) · [Operations](docs/operations.md) · [Design](docs/concept.md) · [Implementation plan](docs/implementation-plan.md) · [Security](SECURITY.md)

> [!NOTE]
> Development preview. Connect MCP servers, import Swagger 2.0 or OpenAPI
> 3.0 and 3.1 operations from JSON or YAML, or declare HTTP calls in YAML.
> Clients can use Streamable HTTP or an authenticated OpenAPI document.
> Sign in with a local API key or use OAuth with an external identity
> provider or LDAP.
> The default installation accepts no credentials.

## Find a tool without loading the entire catalog

Asterism keeps MCP discovery small. Adding an upstream with a thousand operations
still gives the client five tools. Clients can fetch individual contracts through `help`. You
can also publish selected workflows as named MCP tools.

OpenAPI clients can import `/openapi.json?mode=compact` for the same small
set of operations. The [full document](docs/configuration.md#endpoints-and-limits)
at `/openapi.json` also lists the caller's permitted upstream tools.

| Tool | What the client can do |
| --- | --- |
| `status` | Check identity, visible services and the last observed call outcome |
| `list` | Browse services or search their tools |
| `help` | Read instructions, inspect a tool or request a service specification |
| `call` | Run an operation with validated arguments |
| `user` | Review activity and manage personal credentials for each service |
| `ask` (optional) | Ask a configured model which tools fit a task and see their access status |
| [`config`](docs/configuration-authoring.md) (operator opt-in) | Inspect the full inventory and generate YAML files for human review |

The [example weather configuration](docs/examples/asterism.yaml) defines a
forecast under the prefix `wt`. It uses a placeholder host. With a matching
service configured, a client can send these arguments to the MCP tools.

```text
list  {"search":"forecast"}
help  {"tool":"wt_forecast"}
call  {"tool":"wt_forecast","arguments":{"city":"Berlin"}}
```

If a service rejects a login, Asterism can suggest the `user` tool to
[add or replace a credential](docs/authentication.md#manage-a-personal-credential).
Enter secrets only in the HTTPS form. For Basic authentication, enter
`user:pass`.

## How it fits together

```mermaid
flowchart LR
    MCP[MCP client] -->|/mcp| Gateway[Asterism]
    API[OpenAPI client] -->|/openapi.json| Gateway
    YAML[YAML configuration] --> Gateway
    Gateway --> Tools[MCP servers]
    Gateway --> HTTP[HTTP APIs]
```

- **Configure with files.** Use YAML directly or render it with Ansible.
  [Inspect imported operations](docs/configuration.md#import-an-openapi-service)
  and [review new tools with Ansible](docs/examples/ansible/README.md)
  before publishing an allowlist in Semaphore.
- **Limit tool inputs.** [Set fixed arguments](docs/configuration.md#fix-arguments-on-a-discovered-tool)
  such as a project ID and choose which fields callers can supply.
  [Publish aliases](docs/configuration.md#give-an-operation-several-names)
  for different tasks with separate inputs and group rules.
- **Draft changes with an agent.** [Enable `config`](docs/configuration-authoring.md)
  for a trusted group. The agent can inspect hidden names and return a
  complete profile or individual files. The operator reviews and installs them.
- **Combine operations.** [Build a workflow](docs/workflows.md) that reads
  from multiple services and conditionally saves a result. Each step runs
  with the caller's permissions.
- **Control access.** Apply group rules to services and tools. Both transports
  check the same permissions on every call. Add [user confirmation](docs/confirmation.md)
  to let the owner approve or deny specific calls in a browser. The owner
  can remember either answer for one tool or an entire connection.
- **Connect accounts.** [Register OAuth clients](docs/oauth-engine.md)
  and delegate sign-in to [OIDC, OAuth or LDAP](docs/identity.md).
  Store personal tokens in the [encrypted file vault](docs/storage.md).
- **Get tool suggestions.** [Enable the assistant](docs/assistant.md) to
  share the caller's full eligible catalog, mapped group labels and optional
  context with a model. You can limit the catalog to local search results.
  The assistant can explain missing permissions without executing a tool.
- **Run on one server.** Refresh catalogs on demand with Symfony Cache and
  Lock. No database, worker or cron job is required.

## Try it locally

Use PHP 8.4.1 or later, Composer 2 with plugin API 2.2 or later and the
Symfony CLI. Enable LDAP, OpenSSL and Sodium in the CLI and web server
PHP runtimes.
[LDAP sign-in](docs/identity.md#ldap) stays disabled until you configure it.

```sh
composer install
php bin/console asterism:validate
php bin/console asterism:doctor
php bin/phpunit
symfony serve -d
```

For a packaged release, follow the [Apache and Nginx guide](docs/web-server.md).
Developers can run [quality checks](docs/quality.md) and
[build a production archive](docs/operations.md#build-a-production-archive).

The [operations guide](docs/operations.md) covers installation, backup and
recovery. The default checks stay offline. Use
[`asterism:doctor --format=json`](docs/operations.md#read-diagnostics-in-automation)
for deployment checks. Match [request IDs](docs/operations.md#trace-a-request)
across workflow steps and upstream calls. You can also
[probe a configured service or login provider](docs/operations.md#probe-a-configured-service-or-login-provider). The footer, MCP and OpenAPI use the same
[project version](docs/operations.md#project-version).

Open the URL printed by the CLI for the public status page. The first
visit checks for updates. By default, later visits reuse a successful
result for eight hours. Click the version in the footer to check sooner.
Checks send the project name, installed version and optional channel
suffix to the configured release service. You can [change the interval or channel, or
disable checks](docs/configuration.md#release-notifications).
Use the local `/healthz` and `/readyz` probes for monitoring. Follow the
[configuration guide](docs/configuration.md) to create a local API key, add
a service and inspect the resulting OpenAPI document.

For external login, start with the [OIDC example](docs/examples/oidc.yaml).
The automated checks use simulated identity providers and model responses.
Live Authentik testing is pending. See the
[integration checklist](docs/acceptance.md) and [review notes](docs/review.md)
for the remaining checks. Report vulnerabilities privately as described
in the [security policy](SECURITY.md).

## Browser language

Use the language menu on the status page to switch between English and German.
The choice applies to sign-in, consent, confirmation and personal credentials.
[Add another language](docs/configuration.md#browser-languages) by translating the YAML catalogues.

## Project assets and license

The [identity directory](identity/) contains the Asterism logos, illustrations
and light and dark panoramas. The [browser assets](public/assets/) include
the horizontal logo, local fonts and artwork used by the gateway.

See [LICENSE](LICENSE) for the MIT license and the font licenses.
