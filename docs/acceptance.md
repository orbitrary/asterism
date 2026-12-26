# Phase 10 integration checks

Copy this checklist for each test run. The
[phase 10 plan](implementation-plan.md#10-verify-real-integrations)
tracks completed checks.

Use a test deployment with two synthetic accounts and disposable
data. Choose one harmless read that only the reviewer may perform and one
that both the reviewer and reader may perform. Record the expected access
before testing.

## Preparation

- [ ] Configure the [HTTPS origin and vault](authentication.md#set-up-the-gateway).
  Run `php bin/console asterism:validate` and `php bin/console asterism:doctor`
  under the application account. Confirm that `GET /readyz` returns 200.
- [ ] Use [optional probes](operations.md#probe-a-configured-service-or-login-provider)
  only for the intended test endpoints. A successful provider probe checks
  connectivity and metadata. Verify the browser login separately.

## Authentik and OAuth

- [ ] Follow the [OIDC guide](identity.md#openid-connect). Register Asterism's
  exact `/login/callback` URL with Authentik. Check the issuer and confirm
  that UserInfo supplies the email and verification status. Include the
  reviewer group and an unknown group in UserInfo or the signed ID token.
  Reference the reviewer group in a tool's `permit` rule. Activate the
  pending account, sign in again and check that only the known group
  synchronized. As an administrator, run discovery once per connection.
- [ ] Use [dynamic registration](oauth-engine.md#client-registration) at
  Asterism. Approve the callback in the browser, complete PKCE with S256 and
  call `status`. Refresh the grant and verify that the new access token
  works and the previous access token fails.
- [ ] Issue a personal API key and remove the reviewer group in Authentik.
  Sign in through Authentik again. Previous browser sessions and OAuth
  grants should fail. With the same API key and a new OAuth grant, verify
  that only the common read still works. Restore the group, sign in again
  and recheck without repeating discovery.
- [ ] If the provider supports [token exchange](authentication.md#choose-a-credential-per-connection),
  test a dedicated audience with no earlier provider supplying a credential.
  Record unsupported exchange separately. [Revoke the grant](oauth-engine.md#authorization-and-rotation)
  and confirm that the client loses access.

## ChatGPT, Aster and Grav

- [ ] Connect each client to `/mcp` and record results separately. Expect
  five gateway tools, plus `ask` when enabled and any permitted root tools.
  Use `list`, `help` and `call` to read test data through an MCP upstream
  and an OpenAPI service. Include a read from a Grav test site.
- [ ] With the same account, compare [compact and full OpenAPI](configuration.md#endpoints-and-limits)
  with the MCP tool list and the service catalog respectively. Repeat the
  restricted read as the reader. Both transports must prevent execution.

## Personal credentials

- [ ] Configure an MCP connection with `auth.credentials` for discovery
  and only `personal` in `auth.providers`. Publish the catalog as an admin.
  Verify that a permitted user can see the tool before supplying a token
  and that a call returns `credentials_required`. Use [browser entry](authentication.md#manage-a-personal-credential)
  under the same external login. Confirm that only the owner sees
  `stored: true` and that the call uses the personal token.
- [ ] Have the upstream return 403 for that token. Verify that Asterism
  makes no second attempt with the service credential.
- [ ] Revoke the first token upstream. Confirm that a 401 offers `user`
  with `credential_start` for the right service. Check that the call runs
  once and that the client stays signed in to Asterism.
- [ ] Replace the credential with a second test token that reads different
  test data. Repeat the call without clearing the cache. Verify the second
  result. Run `credential_delete`, confirm `stored: false` and repeat the
  call to confirm `credentials_required`. Revoke the second token upstream.

## Luna through Open WebUI and LiteLLM

- [ ] Give two Grav test sites similar tools. Map a fictional homepage to
  one site in the [assistant context](assistant.md#control-what-leaves-asterism)
  or an external knowledge source. Ask which tool reads that homepage.
  Compare plain replies with structured replies where supported. Record
  the selected site and advice quality separately from access enforcement.
- [ ] Change only the question. Check [prompt reuse](assistant.md#prompt-caching)
  using cache metrics if available. Report missing metrics as unobserved.
  Confirm that `ask` executes no suggested tool and that a restricted
  caller still cannot run it through `call`.

## Semaphore

- [ ] Run the [Ansible example](examples/ansible/README.md) in Semaphore with
  a test inventory, one job at a time in the same disposable workspace.
  Preview and apply both configurations. Only the reviewer should gain
  `tr_create_issue`. Reapply the same selection and expect no changes.
- [ ] Try an empty approval list. Confirm the job fails without changing
  the active or previous profile. Roll back and verify read-only access
  for both users.

## Report template

Copy one row per check and client. Use **simulated** for mocked exchanges,
**local HTTPS** for a controlled loopback deployment and **live** for the
actual client or service under test. Only a live run covers that integration.
Keep tokens, codes, personal data, private URLs, prompts and catalogs out of
the report. Record only synthetic role labels and sanitized outcomes.

| Date | Asterism version and revision | Check | Environment | Client and provider versions | Role and expected access | Observed result | Pass or fail |
| --- | --- | --- | --- | --- | --- | --- | --- |
| | | | | | | | |

### Skipped integrations

| Check | Reason | Needed for a rerun |
| --- | --- | --- |
| | | |
