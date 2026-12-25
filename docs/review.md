# Asterism review notes

The earlier preview review below predates [database administration](administration.md).
The managed installation adds PDO storage with SQLite by default. It reuses
Symfony 8.2 Mailer and Mime for synchronous verification mail, including
address validation and transport handling. The five additional MIT packages
occupy about 1.9 MiB in the local installation. No queue service is required.
Delivery is optional. Configure SMTP before enabling mail confirmation.

The [configuration guide](configuration.md) covers the working preview.
The [design](concept.md) also describes features that still need implementation.

## Package decisions

The review used PHP 8.6.1 and Composer 2.9.5. Symfony 8.2 in the reviewed lock
requires at least PHP 8.4.1. Composer resolves against that minimum to avoid
accidentally requiring PHP 8.6. The project keeps the existing Symfony skeleton
packages. The package license now matches the repository's MIT license.

| Choice | Reason and trade-off |
| --- | --- |
| [league/commonmark](https://commonmark.thephpleague.com/2.x/security/) 2.11.2, BSD-3-Clause | Renders release notes with raw HTML escaped and bounded nesting. Adds four transitive packages. The five packages use about 2.4 MiB on the development machine. |
| [mcp/sdk](https://github.com/modelcontextprotocol/php-sdk) 0.10.0, Apache-2.0 | Provides client and server transports, explicit tool registration, protocol validation and pagination types. Brings PSR and PHPDoc dependencies. Review minor updates while the API is pre-1.0. |
| Symfony Twig Bundle 8.2.1 and Translation 8.2.2, MIT | Render the browser pages with automatic escaping and load YAML messages from the release. Both use the installed Symfony branch. The two requirements add Twig Bridge and Translation Contracts (MIT) and Twig 3.32.1 (BSD-3-Clause). The five packages use about 3.2 MiB on the development machine. Symfony caches compiled templates and catalogues on disk. |
| Symfony PSR HTTP Message Bridge 8.2.2 and Nyholm PSR-7 1.8.3, MIT | Connect Symfony requests to the SDK. The Symfony MCP bundle 0.15.0 requires SDK 0.9.x. Direct integration permits 0.10.0. |
| Opis JSON Schema 2.6.3, Apache-2.0 | Also used by the SDK. Reuse it for YAML structure and selected tool inputs. |
| Symfony HttpClient 8.2.2, Cache 8.2.2, Lock 8.2.1, RateLimiter 8.2.1 and Clock 8.2.0, MIT | Limit HTTP requests, isolate file-backed state and control time in tests. No database or additional daemon. |
| League OAuth2 Server 9.5.0, Defuse PHP Encryption 2.4.0 and League URI Interfaces 7.10.1, MIT | League handles code, PKCE and refresh grants. A per-grant Defuse key and encrypted repositories support opaque access tokens. Parse raw form pairs before duplicate keys can be merged. |
| League OAuth2 Client 2.10.0, Guzzle 8.8.1 and Guzzle PSR-7 3.7.0, MIT | External authorization and token exchange use League's HTTP stack. Bound requests and disable redirects. Ordinary upstream calls still use Symfony HttpClient. |
| Firebase PHP-JWT 7.3.1, BSD-3-Clause | Verify RS256 ID tokens against the configured issuer's published keys. |
| Symfony LDAP 8.2.1, MIT | Production installations include the directory adapter and require PHP's LDAP extension. The component adds about 81 KiB of files. Its dependencies are already part of the production installation. Directory sign-in remains opt-in. |
| PHPUnit 13.5.5, BSD-3-Clause, and Symfony BrowserKit 8.2.2, MIT | Exercise PHP 8.4-compatible unit tests and HTTP requests. CSS selectors are unnecessary for these tests. |
| devizzent/cebe-php-openapi 1.1.6, MIT, development only | Independently parses generated OpenAPI 3.0 documents. The original cebe/php-openapi 1.8.0 excludes Symfony YAML 8. The fork brings a second schema validator, kept out of production. |

The locked runtime and development dependencies passed `composer audit --locked`
during setup. Review advisories and upstream support before deployment and
after each dependency update. Composer 2.9.5 itself emits a PHP 8.6
`spl_object_hash` deprecation. PHPUnit runs without that warning.

## OpenAPI import

The importer covers an [explicit subset](configuration.md#import-an-openapi-service)
of [Swagger 2.0](https://spec.openapis.org/oas/v2.0.html),
[OpenAPI 3.0](https://spec.openapis.org/oas/v3.0.4.html#operation-object)
and [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.1.html#operation-object).
It reads operation inputs and binds them to the operator's API base. Full
document validation and upstream response schema validation are outside this
preview. The generated client document still targets OpenAPI 3.0.3.

PHP JSON and Symfony YAML preserve the distinction between maps and lists.
The two readers share a bounded resolver for local references, input
validation and HTTP mappings. Swagger inputs go directly into this model.
The [offline report](openapi-inputs.md#swagger-import-checks) records
the supported operations and exclusions from twelve public documents.
The independent test parser stays in development. Its file reader can resolve
external references and its object model targets 3.0. Opis checks input
schemas and request arguments with default insertion disabled. This change
adds no production dependency.

A skipped operation contributes only its name and a reason code to the
cached listing. Use `asterism:discover --report --dry-run` with a service and
user to review compatibility before export. The report can contain descriptions
and examples of user-facing values. Treat upstream text as untrusted.

## Workflow and status page decisions

Workflow definitions are data. The runner resolves whole JSON values and
uses strict equality for optional steps. Each call goes through the gateway
and the existing validators. There is no expression evaluator, background
queue or persisted workflow state. A selector can refer to an operation
that only becomes available when the upstream responds. Such a failure
can happen after earlier steps have already run.

The status page and readiness probe share a local check. The HTML response
stays accessible when configuration fails. Only the probe changes the HTTP
status to 503. CSS, artwork and fonts are local. Space Grotesk and Nunito
Sans ship with their [license](../public/assets/fonts/LICENSE).

## Phase 9 discovery checks

A simulated MCP service exposed 1,001 tools. With `ask` and one permitted
root workflow, the full OpenAPI document listed 1,008 operations. The
compact document listed the same seven operations as MCP discovery and
made no upstream requests. The [input checks](openapi-inputs.md#offline-import-checks)
cover local copies of the authentik and Petstore specifications.

A separate PHP 8.6.1 CLI test searched eight OpenAPI services. A loopback
HTTPS server delayed each document by 225 ms and counted every request.
Each document provided one operation. These are median times over three
runs with a fresh in-memory cache for each cold search.

| Search | Median | Requests started | Tools returned | Unavailable services |
| --- | ---: | ---: | ---: | ---: |
| 10 seconds, cold | 1,898.04 ms | 8 | 8 | 0 |
| 1 second, cold | 1,001.72 ms | 5 | 4 | 4 |
| 1 second, next request | 945.90 ms | 4 | 8 | 0 |
| 1 second, warm | 0.27 ms | 0 | 8 | 0 |

The fifth request hit the shorter deadline. The other three services were
skipped. A later search reused all four complete listings. The time limit
bounds network work. TLS, local processing and scheduling affect wall time.
`DiscoveryBudgetTest` verifies the same cutoff with a simulated clock and
checks the remaining duration for every request in a paginated MCP session.

Twelve credential rotations previously grew three personal cache entries
to fifteen. The same test now keeps three, including at refresh interval
zero. A failed replacement leaves other contexts intact. A group or token
change never reuses a listing from the old context. No global cache scan
runs on a request.

Exact selector lookup uses the existing name index. Only wildcard rules
need a scan. Matching 1,001 names against 1,001 exact selectors and a
single unrelated glob took a median of 0.38 ms across three local runs,
compared with 168.70 ms when scanning all rules. This measures selection
alone. A refresh checks for overlapping selectors before publication.

## Internal review

The review followed configuration loading, authorization, catalog updates
and workflow execution across HTTP and MCP. It also covered the operator
commands, the assistant's disclosure rules and the release notice renderer.
The regression tests use local files, simulated providers and a fake clock.

| Area | Finding and change | Regression coverage |
| --- | --- | --- |
| Permissions | Empty generated includes could silently remove a selection. Reject the resulting empty selection. Preserve explicit `tools: []` on a service. | `ConfigLoaderTest` |
| Login | A damaged short-lived profile blocked renewal. Fetch current claims again. A failed renewal ends the login. | `AuthorizationTest` |
| Credentials | A vault error while starting or deleting a personal credential produced different errors on each transport. Report `credentials_unavailable` consistently. | `PersonalCredentialFlowTest` |
| Contracts | Numeric service IDs could turn a map into a list. Preserve keys in credential actions, OpenAPI and unscoped CLI exports. | `RejectedCredentialTest`, `DiscoverCommandTest` |
| Discovery | A refresh could report success after a failed cache write. Interval changes could leave an old expiry in place. Check publication and preserve the original import time when rescheduling. | `CatalogPublicationTest` |
| Workflows | A history cache exception could hide a successful write. Keep the operation result and correlate all steps with one request ID. | `WorkflowExecutionTest` |
| Logging | Route matches included raw queries and operation paths. Omit these values and verify the ID in Symfony's formatted logs and upstream MCP requests. | `RouteLoggerTest`, `RequestIdTest` |

The [contract tests](../tests/Transport/TransportContractTest.php) compare
the five default input schemas, validation errors and caller-specific
views. The [example tests](../tests/Configuration/DocumentationExamplesTest.php)
also found two missing includes in the design example. Both now ship with
the other examples.

The review kept one policy evaluator and one workflow dispatcher. The
new diagnostics report shares check results between text and JSON.
The HTTP client decorator handles request IDs for both tool transports
and the assistant. External sign-in, token exchange and update checks use
their existing clients.

The [Ansible example](examples/ansible/README.md) ran in a disposable
checkout with Ansible Core 2.20.1. Preview, apply, expanded permissions and
rollback passed. Reapplying the same selection changed no files. An empty
approval list failed without changing the active or previous profile.

The [live acceptance checks](acceptance.md) and the beta review remain
separate. No external accounts were used.

## Decisions for the next iteration

1. **Compatibility.** Review remaining unsupported operations against the
   actual tools needed during live acceptance. Keep validation consistent
   across MCP, HTTP and the generated client document.
2. **Workflow recovery.** The [workflow guide](workflows.md) describes the
   partial result and the limits shared across nested calls. A timed-out
   write can have an unknown outcome. Review idempotency support per
   upstream before considering any replay mechanism.
3. **Provider compatibility.** Run the [OIDC example](examples/oidc.yaml)
   against a test Authentik application with a dedicated account. Confirm
   the exact issuer, callback, signed key ID, UserInfo mappings and scopes.
   Remove a group and verify access changes after the configured TTL.
   Test the downstream client's DCR metadata, PKCE, resource parameter,
   refresh and revocation. Test exchange only where the provider enables it.
4. **Operations.** A malformed local configuration makes the gateway
   unavailable until corrected. This conservative behavior protects access
   decisions. A failed remote discovery affects only its service. Determine
   whether independent configuration errors need finer isolation.
5. **Maintenance.** The YAML cache versions whole files. Keep independent
   sections in separate files. The cache stores no resolved secrets.
   Retire the disposable cache with the release. A removed service or
   inactive identity can leave a manual listing until that cache is retired.

## Verification scope

Local tests use synthetic keys, mocked HTTP exchanges and a fake clock.
They include a catalog of 1,001 tools, a competing refresh, failed pagination,
credential rotation, access changes, export and reimport. The OpenAPI checks
cover local file replacements, remote redirects and stream limits, invalid
component references, held operations and nested JSON payloads. Workflow
tests cover two identities, revoked access, cycle and limit checks, skipped
and denied steps, and a failed write with exactly one attempt. A separate local
production installation was checked over HTTP with synthetic credentials.
It accepted a changed hold rule on the next request and failed closed on
invalid YAML policy. A production installation also picked up a new root
tool and its removal on the next request. Chromium checks covered mobile
and desktop layouts, keyboard refresh and the unavailable state.

The authentication tests cover signed OIDC responses, explicit OAuth
endpoints, LDAP binds, client registration, consent, refresh rotation,
revocation and group removal. Tests also cover credential ownership,
exchange refusal, secret echoes, simultaneous single-use requests and
interrupted vault writes. A production installation without development
packages served metadata, registration and consent. The vault rotation
command verified the records again with only the new key.

Assistant tests capture a simulated Chat Completions exchange, including the
optional inline response function and a plain-text fallback. They check
permission changes against cached catalogs, denied and hidden names, mapped
groups, credential echoes, prompt limits and suggestions outside the supplied
catalog. Two questions use the same catalog prefix with 1,001 tools.
Check the configured gateway's support for the example model and function
format before enabling it for users.

No real IdP, external service, ChatGPT or Aster account
was connected. The CI matrix still needs to run on GitHub.

## Local HTTPS credential acceptance

On 2026-12-21 two isolated installations tested the phase 9 changes
with Nginx 1.28.3 and PHP-FPM 8.6.1 in production mode. Both passed validation,
the vault check and `/readyz`. The gateway used the other installation
as an MCP server and an OpenAPI service. Each connection used only
personal credentials and manual catalog refresh.

| Check | Expected access and observed result |
| --- | --- |
| Missing token | MCP returned `credentials_required`. Direct HTTP returned 403. Neither call contacted the upstream. |
| Browser entry | The owner saved a token at `/credentials`. Both transports returned the intended upstream identity. |
| Isolation | The second user still needed a credential. The owner's other connection had no stored token. |
| Replacement | Both transports returned the second upstream identity without a cache reset. |
| Deletion | Both calls failed locally again. The full OpenAPI document dropped the operation. |

All checks passed for both connections. Chromium 141.0.7390.37 displayed
the form and confirmation at 1280 × 900 and 390 × 844. No raw test keys
appeared in the inspected logs or vault files. The test used disposable
accounts and a local certificate. The browser accepted the test certificate
without verifying it. The [external integration checks](acceptance.md)
still require dedicated clients and services.

Run `php bin/phpunit tests/Transport/PersonalCredentialFlowTest.php` to
repeat the automated regression check. It uses a simulated OpenAPI
upstream that changes its operations when the token changes.

## Archive upgrade and rollback

On 2026-12-21 a local rehearsal used two compatible development snapshots
and a clean extraction of each [production archive](operations.md#build-a-production-archive).
The test ran with Nginx, PHP-FPM 8.6.1 and a loopback HTTPS fixture with
HTTP Basic authentication. Verify [vault compatibility](operations.md#prepare-an-upgrade)
separately for each planned upgrade.

1. Save a URI-encoded login through the form in the initial build. Back up the vault.
2. Move the vault to the candidate while PHP is stopped. Confirm that the stored
   login works. Make the fixture reject that login with HTTP 401.
3. Check that the direct route returns `credentials_rejected` with the
   `user` action. Enter a replacement in the HTTPS form with a literal
   percent sequence, colon and plus sign. Confirm the login through MCP.
4. Return the vault to the initial build. Verify the replacement still works.
5. Restore the original backup into the isolated candidate installation.
   Configure the fixture to accept the original login and verify it again.

All four starts passed readiness, footer version, OpenAPI version, vault
verification and an authenticated call. The six expected requests reached
the fixture, including the refusal and the caller's subsequent MCP request.
No raw test keys appeared in the inspected logs or vault files.
The test covered one host. The public download page and release channels
were outside this run.

## Release rehearsal

A local production installation ran on PHP 8.6.1 with debug disabled
and CLI OPcache enabled. A loopback HTTPS fixture served 1,001 typed
MCP operations in two pages of 500 and 501. Each transport used five
new callers. Each caller made a cold request and a warm repeat with
personal caching. The table shows median client time, highest PHP heap
usage per gateway request and upstream HTTP requests per lookup.

| Request | Median | Peak heap | Upstream requests |
| --- | ---: | ---: | ---: |
| MCP `list` with limit 3, cold | 197.22 ms | 5.63 MiB | 4 |
| MCP `list` with limit 3, warm | 10.26 ms | 3.28 MiB | 0 |
| OpenAPI document, cold | 198.02 ms | 7.47 MiB | 4 |
| OpenAPI document, warm | 11.17 ms | 6.53 MiB | 0 |

Cold requests initialize the upstream, send the initialization notification
and retrieve both pages. The PHP MCP SDK discovered five gateway tools
without upstream traffic. The independent OpenAPI reader validated 1,006
operations outside the timed request. Both clients selected the same tool,
made one upstream call each and returned matching results. These numbers
describe the local fixture. No tuning or production latency target follows
from this run.

Two clean installations used production dependencies and synthetic
credentials. The test stopped and restarted the web process, restored
the vault into a second installation and recovered the original value.
A wrong key failed verification. Publishing one changed YAML file put
a service on hold and denied its direct call with HTTP 403. An unrelated
catalog snapshot kept its inode, modification time and contents. An invalid
candidate left the active configuration intact. Restoring the previous
root YAML restored access. The test applied the file operations locally
without a live Semaphore deployment.

The Composer license matches the MIT license at the repository root.
The security policy covers the development series and private reporting.
Check the [private reporting instructions](../SECURITY.md) before publication.

## Release notifications

The public status page sends the project name, numeric version and
optional channel suffix. Cached results, ETags and refresh locks
are separate for each source and `check` value. The service combines the
changelog. Asterism renders Markdown links and images as labels and shows
notes larger than 32 KiB as escaped text. The server never probes the
download page.

Tests cover conditional requests, a concurrent refresh, a failed first
request, a malformed replacement, the stable default, numeric comparison,
cross-channel releases and empty results. Chromium exercised closed and
expanded notes with keyboard and pointer input at widths from 320 to
1,440 pixels. The browser tests used sample releases and a test download URL.

With JavaScript disabled, Chromium submitted the footer button by mouse,
keyboard and touch at widths of 320, 390, 1,024 and 1,280 pixels. The
page showed the update check time. Repeated clicks within 30 seconds
showed the same time. **Check again** returned to the normal status page.

A separate release feed check returned one changelog covering four
versions and an empty project map for a build without updates.
Both requests returned HTTP 304 when repeated with their ETags.
