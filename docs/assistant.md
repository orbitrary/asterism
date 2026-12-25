# Help clients choose a tool

An administrator can set the endpoint, model name and API key in
[Settings](administration.md#model-and-logs). Model usage appears in the
log viewer. Recording questions and answers requires the separate debug
switch. Run manual discovery for MCP and OpenAPI connections before
asking for suggestions.

Enable `ask` to let a model recommend tools and explain missing access.
Asterism exposes the same operation through MCP and `POST /api/ask`. The
model cannot invoke a tool. Clients still use `help` to inspect a contract
and `call` to request execution. Asterism checks permissions again on every call.

## Configure the model

The [standalone example](examples/assistant.yaml) uses the local account from
the [configuration guide](configuration.md#create-a-local-profile). Copy the
example and its [context file](examples/assistant.md) to `config/asterism/`.
Set `ASTERISM_CONFIG=asterism/assistant.yaml` and provide `ASTERISM_ALEX_HASH` and
`ASTERISM_MODEL_KEY` through the process environment or `.env.local`.
Replace the example endpoint and model with values for your deployment.
The weather host is a placeholder. Its static catalog works without a live weather service.

For an existing deployment, merge only the assistant settings into the active YAML.

```yaml
settings:
  assistant:
    enabled: true
    endpoint: https://model.example.org/v1/chat/completions
    model: gpt-6-luna
    reasoning_effort: none
    inline_tool: true
    api_key: '%env(ASTERISM_MODEL_KEY)%'
    group_map:
      developers: engineering
    denied_summaries:
      wt_publish: Publish a public weather warning.
    context_file: asterism/assistant.md
```

Use a fixed HTTPS endpoint that accepts OpenAI-compatible Chat Completions.
This can be a model gateway such as LiteLLM or Open WebUI with a compatible
route. The endpoint must include the complete path. Omit
`api_key` for a service that accepts requests without a bearer token. Use a
dedicated model credential when authentication is required. The model
receives no client or service authentication header.

### Open WebUI with prompt-based tool selection

Open WebUI uses [Legacy](https://docs.openwebui.com/features/extensibility/plugin/tools/)
for its own prompt-based selection step. This setting does not specify the
HTTP request fields Asterism must send. If the route accepts plain messages
only, omit the inline function. For example, use the following settings
with your [Open WebUI endpoint](https://docs.openwebui.com/reference/api-endpoints/)
and the model ID exposed by your instance.

```yaml
settings:
  assistant:
    enabled: true
    endpoint: https://webui.example.org/api/chat/completions
    model: gpt-6-luna
    reasoning_effort: none
    inline_tool: false
    api_key: '%env(ASTERISM_MODEL_KEY)%'
```

Asterism asks for suggestions in the prompt without sending any callable
functions. It does not configure Open WebUI's own tool settings. Pick one
mode for the endpoint. Asterism never retries a failed request in another mode.

### Validate and reload

Run `php bin/console asterism:validate` to check local settings without making
a model request. The next request picks up changes to the YAML and context.
Remove the section or set `enabled: false` to disable the feature. Both
discovery interfaces and default help drop `ask`. A saved HTTP URL returns 404.
Disabled configurations do not read a model key or context file.

## Ask a question

A signed-in MCP client can invoke `ask` with the same JSON object as the HTTP
client below. Use the gateway URL and local key from the configuration guide.

```sh
curl --fail -H "Authorization: Bearer $key" \
  --json '{"question":"Which tool can publish a weather warning?"}' "$base/api/ask"
```

Questions must contain 1 to 4,096 characters and include non-whitespace text.
With the standalone example, an answer about `wt_publish` could look like this.

```json
{
  "answer": "You need permission to publish a warning. Ask the weather service owner.",
  "recommendations": [
    {
      "tool": "wt_publish",
      "access": "deny",
      "reason": "You do not have permission to use this tool."
    }
  ],
  "partial": false
}
```

The model writes `answer` in its own words. Treat it as advice that can be
wrong. Asterism supplies `access` and `reason` from the current policy decision.
Only `permit` allows immediate execution. A `confirm` result requires
[user confirmation](confirmation.md). An empty list means no structured suggestions
matched the supplied tools. It does not establish that a capability is missing.

## Control what leaves Asterism

Enabling the integration sends each question to the configured endpoint.
Review the provider's data retention and any attached knowledge sources or
automations before enabling it. Give the model no tools or write access at
the provider. A provider can process the request independently of Asterism.

| Decision | Data available for local selection and model advice |
| --- | --- |
| `permit` | Qualified name, description, access and public input schema without defaults |
| `confirm` | The public contract and a note that the user must approve the call |
| `hold` | The same fields plus the reason for the hold |
| `deny` | Only an exact entry in `denied_summaries` allows the name, approved description, access and generic refusal reason |
| `hidden` | No catalog entry, even with a configured summary |

A denial notice cannot grant access or add an entry to regular list, help or
OpenAPI results. A fully restricted remote service is never probed. A notice
for that service requires an exact, unambiguous tool selector in its YAML.
Globs alone cannot establish that the tool exists. Review these declarations
when the upstream catalog changes.

Only labels mapped by `group_map` for the current caller are included. Repeated
labels are collapsed. Leave the map empty to share no group information.
The optional `context_file` is UTF-8 text or Markdown under `config/` with a
`.txt` or `.md` extension and a 32 KiB limit. It is shared across callers.
Asterism passes the text as data. It does not evaluate templates or fetch links.

Keep questions, context, descriptions, group labels and schema values free
of secrets and private information. Asterism checks for known credentials in
the projected data, but cannot recognize arbitrary sensitive text. Raw
identity claims, execution mappings, workflow steps, previous questions
and activity history are outside the projection. Activity records contain
the operation and outcome without the question or answer.

## Limits and model contract

By default, each `ask` request includes the full catalog allowed by the
[disclosure rules](#control-what-leaves-asterism). This lets the model use
knowledge from your gateway to pick a tool even if the question never
mentions the tool name. For example, if six sites use the same CMS, a
knowledge entry such as “Dominik's homepage uses the prefix dom_” can
identify the right site. You can also put that mapping in `context_file`
if all callers may see it.

| Setting | Default | Range |
| --- | --- | --- |
| `max_candidates` | `all` | `all` or an integer from 1 to 100 |
| `max_prompt_bytes` | 1,048,576 for `all`, 65,536 for a numeric limit | 4,096 to 4,194,304 |

To send fewer tools per request, set a local selection limit such as
`settings.assistant.max_candidates: 32`. A numeric limit prioritizes
exact qualified names, followed by matches in names and descriptions. This
can exclude a tool that only the model's external knowledge would identify.

The byte limit covers the complete encoded JSON request, including the
system message and escaping. In full mode, Asterism returns HTTP 413 before
contacting the model if the catalog does not fit. With a numeric limit,
Asterism skips oversized contracts and returns HTTP 413 if none fit.
`partial: true` signals unavailable discovery in either mode or a list
shortened by local selection.

### Prompt caching

The system instructions come first. The next message contains JSON with
the tools, context, mapped groups and partial flag. Asterism sorts the full
catalog by qualified name and the group labels alphabetically. The final
message contains only the question.

Asterism sends the request in full each time. [OpenAI prompt caching](https://developers.openai.com/api/docs/guides/prompt-caching)
can reuse an identical prefix. Retrieval or compression in a gateway may
change that prefix. The whole prompt still needs to fit the model's context
window. The byte limit does not measure tokens.

### Model response

The example uses [GPT-6 Luna](https://developers.openai.com/api/docs/models/gpt-6-luna)
with `reasoning_effort: none` for Chat Completions function calling. Leave
`reasoning_effort` out to use the provider default. Only select a value
supported by your model and gateway.

With `inline_tool: true`, Asterism supplies one
[Chat Completions function](https://developers.openai.com/api/docs/guides/function-calling)
named `asterism_advice`. The request uses `tools` with `type: function` and a
nested `function` definition. It selects that function with `tool_choice`
and disables parallel calls. The strict schema describes two return fields.
The arguments in `choices[0].message.tool_calls[0].function.arguments` can
contain a result like the following.

```json
{"answer":"Use wt_forecast with a city name.","recommendations":["wt_forecast"]}
```

Asterism reads these arguments as data and finishes the request. The function
has no handler. It never appears in MCP or OpenAPI discovery. No second
model call or upstream tool execution follows.

Leave `inline_tool` off for endpoints without function support. A completed
text response works in either mode. Asterism accepts JSON with suggestions,
a Markdown code block containing that JSON or ordinary prose. It preserves
the answer even when a suggested name is unknown. The structured list
contains up to five distinct names from the actual prompt. Plain text alone
yields an empty list. Asterism never treats text as an access decision.

Catalog lookup and model selection share a 30-second deadline. The
[discovery timeout](configuration.md#limit-discovery-across-services)
limits the catalog lookup within that deadline. If some services time out,
the model receives the available tools with `partial: true`. The model
request has at most 10 seconds and a 64 KiB response limit. Asterism follows no
redirects and makes no automatic retry.

| HTTP status | Error | Meaning |
| --- | --- | --- |
| 400 | `invalid_arguments` or `unsafe_assistant_input` | Invalid question or a known credential in model input |
| 413 | `assistant_prompt_too_large` | Full catalog or required data exceeds the budget, or no shortlisted contract fits |
| 502 | `assistant_unavailable` | Model transport failure or non-200 status |
| 502 | `invalid_assistant_response` | Invalid, unsafe or oversized model output |
| 504 | `assistant_timeout` | The shared deadline expired before a request could start |
