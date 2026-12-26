# Asterism implementation plan

The original phases below record the flat-file preview. For the current
persistence, account and manual discovery contracts see the
[design](concept.md) and [administration guide](administration.md).
Keep the live provider and client checks in [acceptance](acceptance.md).

Follow the [design](concept.md) for behavior and the [version policy](operations.md#project-version) for releases.
Complete phases in order unless the stated dependency allows independent work.
Mark a phase complete only after its acceptance checks pass. Record the test
command and any remaining limitations in the change description.

See [the working preview](configuration.md) and [review notes](review.md).
Checked items passed local checks. The notes describe the supported subset.

## 1. Establish the development baseline

- [x] Verify PHP, Composer, installed Symfony components and recipes. Add a
  compatible test runner and CI checks for tests, configuration and container lint.
- [x] Evaluate maintained MCP, OpenAPI, JSON Schema and OAuth libraries against
  the required features. Check PHP compatibility, maintenance, licensing,
  transitive dependencies and support for file storage. Record chosen versions.
- [x] Build local fixtures for a paginated MCP server, an OpenAPI service and
  an identity provider. Use synthetic data and fake time.

**Exit check** A clean checkout runs the baseline checks offline after dependency
installation. Record any gap that prevents using a maintained protocol library.

## 2. Load configuration and resolve access

- [x] Define the YAML schema, defaults, environment references and file inclusion
  rules. Add `asterism:validate` with file and field diagnostics.
- [x] Build the qualified name registry, normalized contracts and policy evaluator.
  Implement local API-key authentication and isolated caller identities.
- [x] Version configuration sections and dependent cache entries. Validate
  changes on the next request without clearing unrelated entries.

**Exit check** Table-driven tests cover inheritance, conflicting groups,
fallbacks, forced holds and hidden entries. Reject traversal, cycles and name
collisions. Edit one shared file and verify only its consumers change. Invalid
policy must block execution even with a warm cache.

## 3. Deliver one complete MCP request path

- [x] Connect one declarative HTTP tool to Streamable HTTP. Implement
  initialization, tool discovery, schema validation and protocol errors.
- [x] Implement `status`, `list`, `help`, `call` and `user` with local profile
  and activity data. Add pagination, search, safe logs and health endpoints.
- [x] Bound network targets, redirects, timeouts, response sizes and call rates.
  Map errors without exposing credentials or upstream request bodies.

**Exit check** An authenticated test client discovers exactly five tools,
finds a fixture operation and calls it once. A denied direct call makes zero
upstream requests. Test malformed input and a failing service.

## 4. Add upstream discovery and operator tooling

- [x] Implement MCP pagination, filtering, selector files, shared and personal
  scopes, manual refresh and lazy expiry for supported input contracts.
- [x] Import OpenAPI 3.0 and 3.1 JSON/YAML, validate nested inputs and
  report unsupported operations with `--report`.
- [x] Use per-catalog locks, atomic publication and bounded stale results.
  Separate data freshness from authorization freshness.
- [x] Add `asterism:discover [service] --user=ID --format=yaml`, JSON export, `--diff`
  and a dry run. Sort output deterministically for Semaphore and redact secrets.

**Exit check** Reimport exported YAML through `asterism:validate`. Simulate two
users, concurrent cold starts, expiry, partial pagination failure and a
revoked credential. Verify zero interval and service isolation.

## 5. Expose OpenAPI and composed tools

- [x] Generate authenticated `/openapi.json` and HTTP operations from the same
  registry as MCP. Validate the output using an independent parser. This
  part was delivered with service help in phase 3.
- [x] Add virtual connections, root publication, typed step mappings, conditions,
  limits and explicit partial failure results.
- [x] Add the public introduction and readiness page at `/`. Keep its
  response free of internal data during configuration failures.

**Exit check** Compare both transports for two principals. A held tool is
documented but cannot run. A saved URL fails after revocation. Test cycles,
a denied second step and a failed mutation without automatic replay.

## 6. Complete authentication and personal credentials

- [x] Implement file persistence, encryption, key rotation, revocation and
  expiry cleanup on requests. Test recovery from interrupted writes.
- [x] Integrate OAuth metadata, DCR, authorization code with PKCE, consent,
  opaque tokens and refresh rotation. Add OIDC login, provider-specific
  identity mapping where needed and LDAP over TLS.
- [x] Implement ordered upstream credential resolution, exchange, custom
  headers, single-use credential entry and owner-only replacement or deletion.

**Exit check** Run a complete login and refresh against fixtures, then verify
interoperability with Authentik in a test deployment. Reject wrong audience,
redirect mismatch, code reuse, expired links and cross-user writes. Check that
a 403 never triggers fallback and secrets never reach logs or response bodies.

**Local verification** The simulated OIDC and LDAP flows pass. The
[authentication guide](authentication.md) describes the supported settings.

- [ ] Verify login, refresh and permission changes with a live Authentik
  test account in a separate acceptance session.

## 7. Add the optional assistant

- [x] Implement a disabled-by-default model integration with an explicit data
  allowlist, group mapping, Markdown context and a prompt size budget.
- [x] Send the full eligible catalog by default, offer local candidate search
  and validate structured recommendations.

**Exit check** Capture the outgoing request to a fake model. Distinguish a
denied tool from an unknown one. Hidden tools and secrets stay absent.
A malicious description cannot trigger a call. Disabling the feature removes
`ask` from both interfaces.

**Local verification** The [assistant example](examples/assistant.yaml)
uses a single inline response function. Tests inspect the outgoing request,
check both transports and verify that two questions share the same
1,001-tool catalog prefix. The model endpoint is simulated. The
[assistant guide](assistant.md) describes the data sent and the difference
between model advice and gateway access decisions.

## 8. Prepare the first release

- [x] Add `asterism:doctor` and document installation, file permissions, backup,
  key recovery, configuration validation and atomic deployment with Semaphore.
- [x] Run end-to-end checks with an MCP client and an OpenAPI client. Measure
  cold and warm discovery with at least 1,000 tools. Record latency, memory
  and upstream request counts before tuning.
- [x] Review security reporting links, license metadata, supported versions
  and migration notes. Replace preview instructions with tested examples.

**Exit check** A fresh single-server installation works without a database,
worker or cron job. Restart it, restore a backup and change one YAML file.
Verify credential recovery, cache isolation and updated permissions.

**Local verification** Two isolated production installations passed the
[recovery procedure](operations.md#back-up-and-restore). The
[review notes](review.md#release-rehearsal) record discovery measurements
and test boundaries. Live provider and Semaphore checks remain separate.
The development series is still pending review.

## Release notifications

- [x] Request updates for the installed version and channel. Show the
  combined changelog and optional HTTPS download link on the public page.
- [x] Cache each result by source, version and channel. Revalidate with
  ETags and keep the last valid result during outages.
- [x] Check on visits every eight hours by default. Allow an earlier check
  from the status page footer and share manual results for 30 seconds.
- [x] Test channel selection, safe changelog rendering, unavailable
  feeds and independent local probes.

**Local verification** Simulated feeds cover multiple releases, a missing
download link and the stable default. See the [release checks](review.md#release-notifications)
and [operator settings](configuration.md#release-notifications).

## 9. Review upstream changes and automate configuration

- [x] Add a read-only `asterism:discover --candidates` report for accessible
  operations outside the current selectors. Report unsupported names with
  safe reasons. Keep `--diff` for changes to selected tools. Never grant
  access, publish a catalog or modify YAML during a candidate review.
- [x] Provide a runnable Ansible playbook, Jinja template and sample
  Semaphore variables. Preview changes, validate before publishing and
  demonstrate rollback. Keep the approval of new tools explicit.
- [x] Offer an optional compact OpenAPI document containing the gateway
  operations and explicitly published root tools. Keep the full document
  available. Verify both modes with a catalog of at least 1,000 tools.
- [x] Measure cold searches across several services. Apply a shared time
  budget to discovery, preserve healthy results and report unavailable
  services. Verify bounds on elapsed time and upstream request counts.
- [x] Use reports from real specifications to prioritize additional input
  formats, parameter styles and schema composition. Test each supported
  contract through MCP, direct HTTP and generated OpenAPI.
- [x] Extend operator diagnostics with opt-in connectivity, provider and
  catalog checks. Keep default validation offline and redact credentials.
- [x] Bound storage for superseded catalogs, including manual refresh
  services. Preserve active snapshots and unrelated users' entries.

**Exit check** Add a new upstream operation while an allowlist is active.
An operator can review it without exposing it through MCP, OpenAPI or
`ask`. Deploy the reviewed change, exercise it as two users and roll back.
A failing upstream or invalid candidate must not replace a working catalog.

**Local verification** Run `php bin/phpunit --filter DiscoveryCandidatesTest`
to check CLI output, permissions, cache isolation, MCP, OpenAPI and the
catalog sent to `ask` before approval, after approval and after rollback.
The [Ansible example](examples/ansible/README.md) passed preview, apply,
repeat apply and rollback with Ansible Core 2.20.1 in a disposable checkout.
Invalid selections and specifications left the active profile unchanged.
The Semaphore test is part of phase 10.

The [discovery measurements](review.md#phase-9-discovery-checks) cover both
document sizes, eight delayed HTTPS services and the storage used after
credential rotation. The [OpenAPI input report](openapi-inputs.md#offline-import-checks)
records two OpenAPI 3 specifications. Run `php bin/phpunit` for the transport,
cache, import and diagnostic tests. The
[operator probes](operations.md#probe-a-configured-service-or-login-provider)
were verified with simulated providers and an isolated vault.

### Integration preparation

- [x] Add machine-readable diagnostics with the same checks and exit codes as the text report.
- [x] Correlate route logs, workflow steps, activity and upstream requests.
- [x] Check the documented YAML examples and transport contracts in PHPUnit.
- [x] [Review](review.md#internal-review) permission changes, credential errors,
  catalog publication and workflow failures. Cover corrections with regression tests.

### Import Swagger 2.0

- [x] Read Swagger 2.0 JSON and YAML directly on `openapi` connections.
  Reuse input validation, HTTP mappings, access rules and OpenAPI output.
- [x] Keep selectors stable for long and non-portable IDs. Ignore schema
  examples while preserving constraints and literal property names.
- [x] Exercise local and remote discovery and both transports with synthetic
  data. [Check public specs offline](openapi-inputs.md#swagger-import-checks)
  outside the repository. Live acceptance stays in phase 10.

## 10. Verify real integrations

- [ ] Complete the outstanding phase 6 Authentik test. Exercise DCR, OIDC,
  PKCE, refresh, revocation and group removal with a dedicated test user.
  Check token exchange only where the provider supports it.
- [ ] Connect ChatGPT and Aster. Verify discovery, tool selection and calls
  with a real MCP upstream and an OpenAPI service, including Grav.
- [x] Follow the personal credential flow from a missing token through
  browser entry, successful use, replacement and deletion. Two local
  instances exercised MCP and OpenAPI over HTTPS.
- [ ] Exercise `ask` through Open WebUI and LiteLLM with Luna. Compare
  plain and structured replies, check prompt reuse and select the correct
  Grav instance using the supplied context. Keep knowledge sources external.
- [ ] Run the phase 9 example in Semaphore with a test inventory. Confirm
  that invalid configurations leave the active files intact.

Use the [integration checklist](acceptance.md) for each run. The
[local credential results](review.md#local-https-credential-acceptance)
cover the browser and both transports. The four live checks remain open.

**Exit check** Record the client and provider versions, expected permissions
and observed results. Keep credentials, personal data and private catalogs
out of the report. Record skipped integrations separately.

## 11. Reuse upstream operations and track jobs

Use a Semaphore task as the first example. Keep the features available to
any upstream with equivalent operations. Start with the existing
[workflow mappings](workflows.md#map-data-between-steps) for literal
arguments and selected outputs. Keep execution on the upstream.

- [x] **[Fixed arguments](configuration.md#fix-arguments-on-a-discovered-tool).** Let the operator bind values such as project and
  template IDs in YAML. Expose only approved inputs to the caller. Reject
  attempts to override fixed fields, including nested fields. Validate the
  complete request against the upstream contract before sending it.
  Exact MCP, Swagger and OpenAPI selectors support `fixed` and `expose`.
  Run `php bin/phpunit --filter 'FixedArguments|ArgumentBinding|BoundMcp'`
  for publication, cache, export and invocation checks.
- [x] **[Tool aliases](configuration.md#give-an-operation-several-names).** Give one operation several qualified names with
  distinct descriptions, inputs and group rules. Recheck service, target
  and alias permissions on each call. Allow the operator to restrict direct
  publication and execution of the underlying operation separately. A caller
  limited to an alias must have no path to invoke the unrestricted operation.
- [x] **[Configuration drafts](configuration-authoring.md).** Allow a dedicated
  operator group to inspect the full service inventory and generate YAML
  profiles, connections, tools and aliases. Return files over MCP and HTTP.
  Keep review and installation under operator control. Load independent
  fragments on the next request. Test the review boundary with
  `php bin/phpunit --filter 'ConfigTool|ConfigDraft|ConfigInventory|FragmentLoader|Alias'`.
- [x] **[User confirmation](confirmation.md).** Keep protected tools visible.
  Require the owner to approve or deny the effective call in a browser.
  Support single-use responses and user-selected tool or connection windows
  across client and token changes. Authenticate with a console-issued
  password and a separate sliding browser session. Test with
  `php bin/phpunit --filter 'Confirmation|Approvals|PasswordCommand'`.
- [ ] **Response mapping.** Reuse the workflow output syntax to select and
  rename fields in a single call. Validate required fields and preserve JSON
  types. A missing field must never expose the raw response or trigger a
  second write.
- [ ] **Asynchronous jobs.** Map a start operation to an upstream status
  lookup and optional result retrieval. Return an opaque job ID bound to
  the caller, service and target. Recheck access on each lookup and expire
  the mapping. Distinguish pending, completed and failed tasks from an
  unknown start outcome. Never retry a start automatically. Query on demand
  without a worker, database or extra default MCP tool.

**Exit check** Exercise two aliases for the same task endpoint with two
accounts. Compare visibility and input schemas across MCP, OpenAPI and
`ask`. Verify that confirmation, hold, deny and hidden rules survive aliases.
Reject overridden fields and direct calls outside the caller's grants before
any upstream request. Start one job, check its mapped result and test
cross-user lookup, revoked access, expiry and a timeout after submission.
Repeat with a second service using different field names.

## 12. Review the beta

- [ ] Review the complete implementation, including authorization at each
  entry point, credential handling, cache isolation and partial workflow
  failures. Add a regression test for each correction.
- [x] Introduce PHPStan and a consistent formatting check. Review maintenance,
  licenses and advisories for direct and transitive dependencies.
- [x] Measure concurrent use by multiple principals across several services.
- [ ] Verify the GitHub Actions matrix on all supported PHP versions.

**Local verification** The [quality checks](quality.md) and
[concurrent tests](load-testing.md) can run before the external acceptance
tests. The [internal review](review.md#internal-review) extended the
earlier checks on catalog isolation, credentials and partial workflow
failures. The full beta review and the hosted CI run remain open.

**Exit check** Resolve release-blocking findings, record remaining limitations
and verify the candidate from a clean checkout in CI.

## 13. Publish the first stable release

- [x] Document [Apache and Nginx setup](web-server.md), common configurations,
  updates, migrations and rollback.
- [ ] Publish the documentation on the project site.
- [x] Prepare a versioned archive with production dependencies. Exclude
  local settings, credentials, caches, logs and development tools.
- [x] Automate [archive checks](operations.md#build-a-production-archive)
  and rehearse a local upgrade, rollback and backup restore.
- [ ] Automate release tagging and publication to the download page.
  Verify the Composer version and channel metadata against the same artifact.

**Local verification** The [upgrade rehearsal](review.md#archive-upgrade-and-rollback)
used isolated directories on one host. Repeat it with the release candidate
on a clean host before publication.

**Exit check** Install the archive on a clean host, validate a representative
configuration, restore a backup and test an upgrade and rollback. Verify
the download link and the combined changelog from a previous build.

## Optional extensions after the first release

- [ ] Add isolated stdio processes only on hosts that permit subprocesses.
  Test fixed command arguments, process cleanup and environment isolation.
- [ ] Add an optional database backend against the same persistence tests.
  Verify shared locks, cache and one-time actions across two instances before
  documenting multi-instance support.
- [ ] Evaluate embedding-based catalog search, richer workflow controls,
  webhooks and event triggers against demonstrated use cases.
