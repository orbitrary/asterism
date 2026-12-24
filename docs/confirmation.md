# Confirm a tool call

Use `state: confirm` for operations that a person should review before
execution. Users can approve or deny once, or remember either answer for
a tool or a connection. A decision belongs to the **user across all clients
and tokens**. A browser session and a remembered answer expire independently.

## Configure a protected operation

Configure a [public HTTPS origin](configuration.md#public-origin) and
[vault](storage.md#configure) first. Use the same keys and application
account for PHP and the console. This example asks members of `editors`
to confirm before publishing.

```yaml
settings:
  public_url: https://gateway.example.org
  confirmation:
    session_ttl: 3600
    request_ttl: 300
connections:
  - id: website
    name: Website
    type: http
    prefix: web
    server: https://website.example.org
    permit: [editors]
    tools:
      - name: publish
        description: Publish the website
        method: POST
        path: /publish
        state: confirm
```

Set `state: confirm` on a service, a selector, an alias, a declared tool or
a workflow. The caller still needs permission. A matching `deny`, failed
group check, `hidden` rule or `hold` cannot be unlocked in the browser.
Aliases inherit restrictions on selected targets. A remembered answer
applies only when the current decision is `confirm`. The catalog continues
to advertise that decision even while an answer is active.

Use `policy: confirm` only for a fallback. An explicit matching group
grant takes priority over a fallback. Use `state: confirm` to require
review even after a grant. No additional MCP tool is required.

| Setting | Default | Meaning |
| --- | --- | --- |
| `session_ttl` | 3600 seconds | Idle timeout for browser authentication, 1 to 86400 seconds |
| `request_ttl` | 300 seconds | Time to answer a pending request, 1 to 3600 seconds |

## Issue a password

The first protected call returns the user's opaque confirmation ID and
a short-lived link. The ID is derived from the issuer and immutable user
ID. It is independent of the display name or current API key. Keep each
account ID unique and never reassign it to a new owner.

On a trusted server console, use the 64-character ID from the call.
Verify the account owner before delivering the password privately.

```sh
php bin/console asterism:password:issue <id>
```

Replace `<id>` with the actual ID. The command displays the random
password once. Save it in a password manager. Only enter the password
on the configured Asterism HTTPS site. Never give it to the agent, send
it through a tool or put it in a URL. An agent with independent access
to the server console or the vault could take over the confirmation
process. Restrict that access separately.

The vault stores a salted password verifier and a random revision.
To replace a lost password or withdraw access, use the appropriate command.

```sh
php bin/console asterism:password:reset <id>
php bin/console asterism:password:revoke <id>
```

Both changes invalidate existing browser proofs and remembered answers.
A new issue after revocation creates a fresh revision.

## Review a call

1. Open the link from the agent. Its format is
   `https://gateway.example.org/confirm?id={user_id}&code={confirmation_code}`.
   Alternatively open `/confirm` directly and enter the ID and code.
   Keep query strings out of proxy and web server logs.
2. Enter the separate confirmation password. Check the service, qualified
   tool, description and effective arguments including fixed values.
   Treat descriptions and arguments from upstreams or agents as data.
3. Choose **Approve** or **Deny**. Leave **Remember my answer** unchecked
   to answer for one matching call. The browser only records the answer.
4. For a remembered answer, check the box and select **This tool** or
   **This connection**. Choose a positive whole number of minutes. The
   default is 60. The selected answer covers **all** calls requiring
   confirmation in that scope, including different arguments and requests
   from other clients signed in as the same user.

A tool choice covers the qualified name and its configured operation.
A connection choice covers all its protected tools and aliases, including
new tools at the same destination. During its lifetime a connection
answer takes priority over a narrower answer. Changing the upstream
destination invalidates the match. The duration starts when the user
answers. Further calls never extend it.

A successful sign-in remembers the confirmation ID and password revision
in a private Symfony session. The session contains no password. Each
successful authenticated visit to `/confirm` renews the idle timeout.
Agent calls do not renew it. **Sign out** ends browser authentication.
A remembered answer keeps its own deadline.

## Client behavior

`list`, `help` and `ask` identify tools requiring confirmation. Direct
OpenAPI operations carry `x-confirmation-required: true`. Published MCP
workflows use `_meta["asterism/confirmationRequired"]`.

A pending call returns HTTP 403 or an MCP tool error with
`error: confirmation_required`. Its `confirmation` object includes
`url`, `id`, `code`, `service`, `tool`, `expires_in` and `message`.
Show the link and instructions to the user. Repeating the same pending
call returns the same link without extending the deadline. After approval,
retry the original call once. A one-time answer is valid for five minutes
and consumed under a lock before execution. It covers the actual operation
and exact effective arguments. A refusal returns `confirmation_denied`.
Respect the refusal and stop.

Asterism checks the current user's access again on every call. Credentials,
configuration changes and upstream errors can still prevent execution.
If a [workflow](workflows.md) already completed steps, follow its
`workflow_failed` response. Never replay a partial workflow automatically.
