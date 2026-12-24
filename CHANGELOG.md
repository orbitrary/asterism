# Changelog

## [Unreleased]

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
