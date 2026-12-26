# Compose tools in YAML

Use [the workflow editor](administration.md#connections-tools-and-workflows)
at `/admin/workflows` to create the same definitions in the browser.

A workflow calls existing tools in order. Each step runs with the caller's
permissions. A workflow can pass part of a result to the next service and
return a smaller response to the client.

The [project report example](examples/workflows.yaml) looks up a project in
a directory, counts open issues in a tracker and optionally saves a summary.
The directory and tracker use reserved domains. You can validate the example
and inspect its contracts offline.

## Try the example

Use the [local key setup](configuration.md#create-a-local-profile) and the
same `ASTERISM_ALEX_HASH` verifier. Copy the files into an unused location.

```sh
mkdir -p config/asterism
cp -n docs/examples/workflows.yaml config/asterism/workflows.yaml
cp -n docs/examples/issues.yaml config/asterism/issues.yaml
ASTERISM_CONFIG=asterism/workflows.yaml php bin/console asterism:validate
```

Set `ASTERISM_CONFIG=asterism/workflows.yaml` in the web server environment
to activate this profile. For actual calls, configure compatible HTTPS
endpoints. The directory lookup must return a JSON object with a string
`key`. The tracker must return an integer `total` for the matching issues.

| Where a tool is declared | How a permitted caller finds it |
| --- | --- |
| `connections` entry with `type: virtual` | `list`, `help`, `call` and the authenticated OpenAPI document |
| Top-level `tools` list | The same interfaces plus direct MCP discovery and invocation |

Virtual connections have a name, an ID and a prefix. Each root tool declares
its own prefix. Asterism groups root tools with a common prefix under the
service ID `root-<prefix>`. Reserve both that prefix and the ID. Both lists
accept `file` entries pointing to YAML files with a `tools` list. Ansible
can render either form. Only the upstream connections need destinations
and credentials.

The following MCP calls use the two workflows from the example.

```text
call       {"tool":"rpt_summary","arguments":{"name":"Asterism"}}
pub_report {"name":"Asterism","archive":false}
```

An HTTP client sends the second argument object directly to
`POST /api/tools/pub_report`. A successful response might look like this.

```json
{
  "result": {"project": "asterism", "open": 7},
  "completed": ["report"],
  "skipped": ["save"]
}
```

## Map data between steps

The published report runs the virtual summary first. Saving the result
requires an explicit boolean `true` and membership in the `writers` group.

```yaml
steps:
  - id: report
    tool: rpt_summary
    arguments: {name: '{input.name}'}
  - id: save
    tool: dir_archive
    when: {value: '{input.archive}', equals: true}
    arguments: {project: '{report.result.project}', open: '{report.result.open}'}
output: '{report.result}'
```

- Declare the caller's `inputSchema` using the [shared input rules](configuration.md#input-contracts-and-skipped-operations).
  Without a schema, a workflow accepts only an empty object. The MCP SDK
  reserves `_request` and `_session` as top-level fields on published tools.
- Give every step a unique ID starting with a letter. Use letters, digits
  and underscores, up to 32 characters. The ID `input` is reserved. Targets
  are fixed qualified tool names. Omit `arguments` for an empty object.
- Quote references in YAML. Write `'{input}'` for the entire input or
  `'{lookup.result.items.0.id}'` for an earlier result's first item ID.
  Dots separate fields and zero-based indexes. Field segments accept ASCII
  letters, digits, underscores and hyphens. A reference occupies a whole
  value and preserves its JSON type. Literal objects and arrays can contain
  references at several levels. Braces are reserved for references.
- Use `when.value` with a reference and `when.equals` with a scalar or
  null. Equality requires the same type and value. Missing references
  in conditions skip the step. Missing data in arguments or output stops
  the workflow. Earlier results stay local to their workflow.
- Use `output` to select the result. Omit it to return the last completed
  result, or null if every step was skipped. Treat step IDs as public.
  Never put credentials into mappings.

Configuration validation checks references, step order, cycles, static
targets and discovery selectors. A discovered target's availability and
the mapped arguments are checked at execution time. Each step uses the
same authorization and schema validation as a direct call. A held workflow
can be inspected but cannot run. A held dependency stops the workflow
only if its step is reached.

## Handle failures

With the example profile, Alex belongs to `developers`. Setting
`archive` to true reaches a restricted second step. HTTP returns 424.
MCP sets `isError` and exposes the same data in text and structured content.

```json
{
  "error": "workflow_failed",
  "cause": "unknown_tool",
  "failed_step": "save",
  "completed": ["report"],
  "skipped": [],
  "retryable": false
}
```

A missing tool and a tool hidden by access rules both yield `unknown_tool`.
Failures inside another workflow carry a `nested` diagnostic. A null
`failed_step` indicates a failure outside a step, such as a missing output
field. Diagnostics omit arguments and intermediate results.

A [confirmation](confirmation.md) on the workflow checks its inputs
before the first step. Each step still needs its own permissions.
A pending first step can return `confirmation_required` directly. If
prior steps completed, the workflow reports the pending step and its
`confirmation` link in a non-retryable failure. A browser response
does not resume or replay a workflow. Check what already ran before
deciding how to finish the remaining work.

**Check prior effects before retrying.** Asterism stops at the first failure.
Completed steps remain in effect. An upstream can apply a write even when
its response times out. Asterism never retries a failed workflow or rolls
back earlier steps.

| Limit | Scope |
| --- | --- |
| 16 declared steps | Each workflow |
| 4 nested workflow levels | Including the outer workflow |
| 32 evaluated steps | Shared across all levels, including skipped steps |
| 30 seconds | Shared deadline for execution and catalog lookups |
| 16 mapping levels | Each configured template |
| 256 KiB | JSON arguments per step |
| 2 MiB | Cumulative intermediate JSON results across levels |
| 1 MiB | JSON workflow response before transport wrapping |
