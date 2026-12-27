# Changelog

## [Unreleased]

### v0.2.1

#### Fixed

- The test suite now resolves the system temporary directory before creating fixtures. On macOS, `bin/phpunit` runs without a `TMPDIR` override. The vault and file export checks still reject symlinked paths.

#### Changed

- Relaxed several Composer version constraints and aligned Symfony Flex with the `^8.2` component requirements. Raised the minimum Guzzle version to 8.9 and updated the lock file.
- Clarified in the [security policy](SECURITY.md) that development builds can introduce breaking changes and should stay out of production.

### v0.2.0

#### Before upgrading

- Back up the installation. Put the original `ASTERISM_VAULT_KEYS` and `var/data/` in place **before the first web request or console command**. Asterism imports the encrypted records once and keeps the original files for rollback. See the [upgrade guide](docs/administration.md#upgrade-from-a-file-based-installation).
- Enable PDO and the driver for your database in both PHP runtimes. SQLite is the default. Set `ASTERISM_DATABASE_DSN` before first boot to use PostgreSQL or MySQL.
- Run discovery again for MCP and OpenAPI connections in Administration or with the [admin CLI](docs/administration.md#admin-api-and-command-line). The new catalog does not reuse the previous discovery cache.

#### Added

- English and German administration pages, an admin API and the `asterism:admin` command for managing accounts, settings, connections, tools and workflows.
- Automatic generation of missing application and vault keys. The first administrator signs in with an email address and `APP_SECRET`, sets a password and can reuse the secret for recovery.
- Inactive, user and admin roles and group assignments. Self-registration is off by default. New accounts require admin activation. When a mailer is configured, local registrations also require email confirmation.
- Verified email matching for OIDC and LDAP. Asterism can confirm an address by email when the provider supplies no verification. Administrators can configure SMTP and customize the email templates.
- Account pages to manage passwords, unlinked email addresses and API keys, revoke OAuth clients, restrict access to connections and tools, and withdraw remembered decisions.
- OpenAPI imports from a URL or an uploaded YAML or JSON file. Administrators can filter tools by connection and edit access levels and group rules directly in the list.
- Editors for custom HTTP tools and workflows with input fields, step mappings and advanced definitions.
- Automatic YAML or JSON export and [manual or periodic import](docs/administration.md#exchange-files-and-semaphore) with validation, conflict detection and rollback on failure.
- Model settings and a log viewer for account, administration, gateway and `ask` events. Optional debug logging stores encrypted questions and answers for up to 24 hours.

#### Changed

- Discovery runs only on an explicit request through administration, the admin API or the CLI. Each connection publishes one catalog. Asterism filters it for each caller and resolves execution credentials only when a tool is called.
- External sign-in synchronizes known groups for browser, API and MCP access. Manual assignments and roles remain independent. Personal credential entry uses the signed-in account and its verified provider profile.
- Asterism reads connections and workflows from the installed YAML profile until the first definition edit or import. The database then becomes the source for those definitions. The original files remain unchanged.
- Environment overrides lock the corresponding settings in the browser, API and CLI.
- Connecting an OAuth client and approving tool calls require a signed-in managed account. Existing static API users remain separate.

#### Fixed

- Release archives built with macOS tar no longer include AppleDouble files or extended file attributes from the build host.

### v0.1.2

#### Added

- English and German translations for the status page, update notices, sign-in, consent, tool confirmations and personal credential forms.
- A language menu on the status page. Browser pages use the visitor's preferred supported language until they select one. The site remembers that choice for one year.
- Automatic discovery of additional languages from YAML catalogues. Checks verify that translations include the same messages and placeholders.
- Optional `ASTERISM_UPDATE_URL` to set the default HTTPS release feed. An explicit `settings.updates.source` in the gateway profile takes precedence.

#### Changed

- Replaced static HTML and placeholder substitution with a shared Twig layout and automatically escaped values.
- Moved project links into the header alongside the language menu.
- Included Twig templates and translations in production archives and added syntax checks for both to CI.

### v0.1.1

#### Added

- New Asterism visual identity based on the typographic asterism symbol.
- Dedicated project logo with light and dark variants.
- Matching panoramic artwork and illustrations.
- Automatic light and dark mode support.
- Locally bundled Space Grotesk and Nunito Sans fonts.
- Orbitrary publisher attribution.

#### Changed

- Redesigned the status, authorization, credential and confirmation pages.
- Updated the appearance of release notifications and update controls.
- Improved responsive behavior and readability across screen sizes.
- Made update checks independent of catalog-specific project IDs.

#### Fixed

- Restored local readiness and the update button when the Symfony CLI sets an HTTP loopback URL in development.

### v0.1.0

#### Added

- Added JSON diagnostics, end-to-end request tracing and automated configuration and API contract checks. Improved cache consistency, credential handling and workflow reliability. Updated dependencies and expanded regression coverage.
- Updated to PHPUnit 13, adopted Symfony's quality recipes, achieved full PSR-12 compliance and resolved all PHPStan level 6 findings.
- Added discovery candidate reports, compact OpenAPI exports and automated configuration deployment with Ansible.
- Extended OpenAPI compatibility, selective caching and upstream diagnostics.
- Added credential recovery guidance after upstream 401 responses and support for user:pass input.
- Introduced static analysis, formatting checks and automated production archive builds.
- Verified concurrent multi-user access, credential isolation, upgrades and rollback on PHP 8.4–8.6.
- Added manual update checks from the status page footer, reduced the automatic check interval to eight hours, and made `DEFAULT_URI` override `settings.public_url` for public links and MCP host checks.
- Added automatic update checks with configurable release channels.
- Added expandable changelogs and download links to the public status page.
- Added configurable check intervals, ETag support and cached update results.
- Introduced `ASTERISM_UPDATE_CHANNEL` to select releases independently of the Symfony environment.
- Added `asterism:doctor` to check configuration, cache access, locks and the optional vault.
- Used the version from `composer.json` in the page footer, MCP and OpenAPI.
- Documented deployment, backup and recovery. Recorded discovery measurements for 1,001 tools.
- Added full catalog requests for `ask` by default and optional local selection with `max_candidates`.
- Placed the sorted catalog before the question to support prompt caching.
- Added a 1 MiB default budget for full requests. Oversized requests return HTTP 413.
- Added the optional ask tool for recommendations and access explanations through OpenAI-compatible endpoints.
- Added local tool ranking, approved group labels, Markdown context and optional structured replies.
- Added OAuth client registration, consent, PKCE, token refresh and revocation.
- Added external sign-in through OIDC, OAuth and LDAP.
- Added upstream credential lookup from claims and directory attributes, plus token exchange.
- Added browser entry for personal credentials, encrypted file storage and `asterism:vault:rotate`.
- Added workflows with typed argument mapping, conditional steps and partial failure reports.
- Allowed workflows to appear as top-level tools or under virtual services.
- Added a public readiness check.
- Added tool imports from local and remote OpenAPI 3.0 and 3.1 documents.
- Added nested input validation and mapping for path parameters, query arguments and JSON bodies.
- Added `asterism:discover --report` to explain skipped operations.
- Added status, list, help, call and user over Streamable HTTP with an authenticated OpenAPI document.
- Added local API keys, group permissions and YAML configuration with selective cache invalidation.
- Added cached MCP discovery, tool search and declarative HTTP calls.
- Added health probes and the `asterism:validate` and `asterism:discover` commands.
- Documented the gateway design and implementation plan.
- Added the Symfony 8.2 skeleton with web and console entry points.

## Releases
