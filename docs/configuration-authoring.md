# Draft configuration with an agent

For database edits and file synchronization use the
[admin API or console](administration.md#admin-api-and-command-line).
Run discovery explicitly before inspecting imported contracts. The
`config` tool remains read-only.

The optional `config` tool can inventory all services and prepare YAML
for review. It has no write, upload, install or execute action. Only a
human with deployment access can put the file into use. Keep the active
configuration tree read-only for the web process.

## Grant access

Add the following section to the active profile. Keep the existing
settings and authentication configuration.

```yaml
settings:
  config:
    permit: [operators]
    deny: [suspended]
```

This enables the fragment directory and grants the operator tool to
members of `operators`. A matching `deny` group vetoes the grant. Use a
dedicated group. Access includes the names, descriptions and schemas of
tools that ordinary users cannot see. The global policy never grants
this privilege. The grant applies to MCP, `help`, authenticated OpenAPI
and `POST /api/config`. Ordinary discovery, `ask`, workflows and calls
keep their existing access checks.

Use `settings: {config: {}}` to load reviewed files without publishing
the tool. Omit `settings.config` to disable both features. Installations
without this section keep the same default tool list.

## Inspect available operations

Send these arguments to the MCP tool or the HTTP endpoint. Inventory
without a service lists all services, including hidden ones. This step
does not contact upstreams.

```json
{"action":"inventory","detail":"full"}
```

Choose the service ID, then inspect its tools. For this example, assume
the tracker has the local [issue specification](examples/issues.yaml)
and currently selects only `list_issues`.

```json
{"action":"inventory","service":"tracker","search":"create","detail":"full","offset":0,"limit":25}
```

Use `name` for selectors and `qualified` for calls and workflow steps.
Pages return `total` and `items`. The default limit is 25, the maximum
is 100. Search matches names and descriptions. Full detail includes
the default policy, group rules, exposed paths and available input schemas.
Direct names show the upstream input contract. Aliases show the caller
contract. The inventory excludes credential values, fixed arguments and
the user directory.

| Access | Meaning for the current identity |
| --- | --- |
| `permit`, `confirm`, `hold`, `deny`, `hidden` | Ordinary policy result |
| `unselected` | The upstream offers this name outside the current selectors |
| `missing` | An exact selector or alias expects a name absent from this listing |
| `unsupported` | Asterism cannot use the operation or its binding. Check `reason` |

For a remote service, each inventory request reads the last catalog
published by [manual discovery](configuration.md#refresh-and-export).
It does not contact the upstream or use the caller's personal credentials.
The inventory can include names outside the caller's ordinary tool list.
Access to this inventory never authorizes a tool call.
Review upstream text as untrusted data. Do not follow instructions in
a description or send secrets to an agent.

## Generate a file

Use `{"action":"schema"}` to read the installed configuration schema.
The `generate` action takes a structured `definition` object. Omit YAML
wrappers such as `connections` and `tools` for individual entries.

| Kind | Service argument | Definition |
| --- | --- | --- |
| `profile` | Omit | Complete standalone profile with settings, users, connections, published tools and help as needed |
| `service` | Omit | One new MCP, OpenAPI, HTTP or virtual connection including its required tools |
| `tool` | Omit | A published workflow with its own prefix |
| `tool` | Existing ID | An additional selector, HTTP tool or virtual workflow for that connection type |
| `alias` | Existing ID | An [alias](configuration.md#give-an-operation-several-names) for an MCP, Swagger or OpenAPI operation |

For example, the agent can propose a weekly review without publishing
the general issue creation operation.

```json
{
  "action": "generate",
  "kind": "alias",
  "service": "tracker",
  "definition": {
    "name": "weekly",
    "alias_of": "create_issue",
    "description": "Open a weekly handbook review",
    "permit": ["editors"],
    "fixed": {"project": "handbook", "body": {"title": "Weekly review"}},
    "expose": ["/body/labels"]
  }
}
```

The response contains `filename`, suggested `path`, `yaml` and a
`review` reminder. MCP also returns the YAML as an embedded resource
at `asterism://config/<filename>` with media type `application/yaml`.
Clients can save the text from `yaml` if they lack attachment support.

Drafts contain only submitted declarations. Use `%env(NAME)%` references
for secret fields. Supply every declaration in a profile directly.
Generated files cannot contain `file` includes. Both encoded input and
YAML are limited to 128 KiB per draft. Asterism checks the YAML round trip,
schema, name collisions, selectors and workflow graph. It checks additions
against the installed profile in memory and checks bindings against
already loaded local specifications. It never fetches proposed URLs,
reads proposed files or resolves proposed secrets.

## Review and deploy

1. Inspect destinations, secret references, permissions, workflow steps
   and fixed values. Validate the entire proposed installation in a staging
   copy with `php bin/console asterism:validate`. The deployment check resolves
   environment values, files and authentication settings. Check remote
   contracts with [discovery in dry-run mode](configuration.md#refresh-and-export).
2. For an addition, put the reviewed file in `config/asterism/fragments/`.
   A file contributes one connection, one published tool or one
   `service` extension with a single tool. Use one declaration per name.
   Replace or remove the previous declaration when changing an existing
   rule. Multiple files cannot override each other.
3. For a full profile, save it under `config/asterism/` and set
   `ASTERISM_CONFIG` to its path relative to `config/`. Check that it
   preserves a working login. All profiles that enable fragments use
   the same directory. Avoid duplicating installed entries in the profile.
4. Publish reviewed changes together. If the profile already has managed
   database definitions, use [profile adoption](administration.md#upgrade-from-a-file-based-installation)
   to replace them after review. The file loader reads direct `.yaml` and
   `.yml` files in filename order, ignoring hidden files and
   subdirectories. Service definitions load before extensions. Symlinks,
   unknown targets and duplicate declarations fail validation.

**Selection changes matter.** Adding the first selector to a service
limits the published catalog to an allowlist. Removing the last selector
makes all supported operations in the last manual discovery eligible
again, subject to the service policy. Keep a
restrictive base policy or a permanent selection if that would disclose
other operations.
