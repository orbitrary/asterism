# Asterism

Asterism is an MCP gateway published by Orbitrary. A client reaches tools from several upstream services through one connection. The gateway applies the same access rules across MCP, HTTP, workflows and the CLI.

## Start here

- Work from the repository root. Read `README.md`, `docs/concept.md` and the relevant phase in `docs/implementation-plan.md` before changing behaviour. The design describes the target. Check the code and tests for current capabilities.
- If this directory contains only planning files, work on those files. Do not initialise a replacement app or move a checkout unless requested.
- Check `git status --short` in a checkout. Preserve existing work. Use Asterism as the product name and Orbitrary as the publisher. Treat changes to configuration keys, environment variables, namespaces, routes and stored identifiers as separate compatibility decisions.
- Keep the numeric version in `composer.json` unchanged unless the maintainer explicitly approves a version change. Set the update channel separately with `ASTERISM_UPDATE_CHANNEL`.
- Check PHP and Symfony constraints in `composer.json`, resolved versions in `composer.lock` and recipes in `symfony.lock`. Verify installed packages, source and changelogs in `vendor/`. Use the [Symfony documentation](https://symfony.com/doc/) for the installed version.

## Preserve and test the gateway contracts

- Use one registry and policy evaluator across entry points. Recheck access on every call and workflow step. Discovery results and model output cannot grant access. Test `permit`, `hold`, `deny` and `hidden` on each new surface.
- Keep gateway authentication separate from upstream credentials. Never forward a client token to an upstream service or retry a refusal with higher privileges.
- Scope private data to a stable principal and service. Keep external claims short-lived. Exclude credentials, authorisation headers, raw claims and personal input from logs. Use synthetic secrets in fixtures.
- Treat files, remote schemas and model output as untrusted data. Restrict paths, destinations, redirects and process arguments. Bound recursion, request duration and payload size. Never evaluate templates as PHP.
- Preserve single-server operation without a database, worker or cron job. Keep gateway YAML reloadable at runtime. Test affected and unaffected cache entries, permission changes and concurrent refreshes.

## Change the application

- Separate configuration, catalogue, access, credentials, execution and transport. Keep controllers and commands thin. Use explicit types and constructor injection. Avoid global state, service location, generic managers and speculative extension points.
- Keep one primary type per file. Review handwritten files near 200 lines and callables near 30. Split by responsibility where useful. Avoid pass-through methods added to meet a count.
- Give handwritten types and named callables a concise PHPDoc contract. Include purpose, constraints, side effects, ownership, failure modes and array shapes where relevant. Document shared behaviour once on the interface. Explain nontrivial closures nearby. Skip redundant tags, trivial accessors and obvious callbacks.
- Check installed Symfony components first. Prefer maintained packages for protocols, validation, cryptography, caching and locking. Never implement cryptographic primitives or OAuth flows by hand. Add adapters for actual boundaries, such as storage or differing upstream contracts. Keep optional adapters out of the default installation where practical.
- Explain new production dependencies. Check compatibility, security support, update frequency, licence and runtime cost. Update the relevant lockfiles and third-party notices in `LICENSE`.

## Configure and run Symfony

- Check `config/reference.php` and `config/schema.json` when available. Use `php bin/console debug:config <key>` to verify configuration roots and defaults for this installation. Omit redundant defaults.
- Prefer attributes, autowiring and autoconfiguration. Map request data with `#[MapRequestPayload]` or `#[MapQueryString]` where appropriate. Commit defaults only in `.env`. Keep secrets in ignored `.env.local` or the Symfony vault.
- Use `php bin/console` and `php bin/phpunit` when available. For running Compose services managed through the Symfony CLI, use `symfony console` and `symfony php bin/phpunit` to pick up their environment. Start a local server with `symfony serve -d` if needed.
- Inspect `var/log/dev.log` and `/_profiler` locally when debugging. Check registered services, attributes and routes with the available `debug:autowiring`, `debug:autoconfiguration`, `debug:router`, `debug:messenger` and `debug:event-dispatcher` commands. Pass all required arguments and `--no-interaction` to makers.

## Verify and document

- Reproduce bugs in a failing test first. Cover the intended behaviour and a failure path. For public contracts, compare the MCP and OpenAPI results. Update the design, examples and tests together. Keep the README limited to runnable features.
- Use `WebTestCase` for HTTP and `KernelTestCase` for services. Use `loginUser()` to set up a session. For asynchronous work, consume queued messages and assert handler effects. Where supported, use `MessengerAssertionsTrait` with `consumeQueuedMessages()`, `#[UseRecord]` for sanitised HTTP fixtures and `ClockSensitiveTrait` to control time.
- Follow `docs/quality.md`. Run relevant tests and available `lint:container`, `lint:yaml config/` and `lint:twig templates/` checks. For releases, run `composer outdated --locked` and `composer audit --locked`. Review direct and transitive updates against supported PHP versions and prefer targeted upgrades.
- Reproduce dependency issues, measure performance problems and check upstream releases, issues and pull requests before adding a workaround. Keep it small and link the upstream issue when available. Ask before posting externally. Report vulnerabilities privately under the relevant security policy.
- Use plain, factual English in code, documentation and commits. Explain non-obvious reasons. Keep commit subjects short. Avoid promotional language, emoji, exclamation marks and em dashes. Review the diff for unrelated edits. Report what passed, what failed and what you skipped with reasons.
