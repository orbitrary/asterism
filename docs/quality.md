# PHP quality checks

Run these commands from the project root with development packages installed.

```sh
composer install
composer quality
php bin/phpunit
```

For tests that need a temporary directory, use
[`TemporaryDirectory::path()`](../tests/Fixtures/TemporaryDirectory.php).
It resolves the system temporary directory before appending a unique name.
This keeps the vault and export path checks active even when macOS routes
`/var` through a symlink. Each test creates and removes its own directory.

[GitHub Actions](../.github/workflows/checks.yaml) runs the same checks on
PHP 8.4, 8.5 and 8.6. Both tools inspect PHP files in `bin/`, `config/`,
`public/`, `src/` and `tests/` without rewriting them. Run either check
separately to investigate a failure.

- `vendor/bin/phpstan analyse` uses [level 6](../phpstan.dist.neon) and the
  PHP version from `config.platform.php` in [composer.json](../composer.json).
  Describe iterable values with lists, maps or array shapes. Reuse shared
  shapes with `@phpstan-import-type`. The project has no error baseline.
- `vendor/bin/phpcs -s` shows the rule behind each finding. The
  [PSR-12 ruleset](../phpcs.xml.dist) warns about lines over 120 characters
  and excludes Symfony's generated `config/reference.php`.
  `vendor/bin/phpcbf` rewrites files to fix supported issues. Review the
  diff and rerun `composer quality` and `php bin/phpunit` afterwards.

PHPStan (MIT) and PHP_CodeSniffer (BSD-3-Clause) are development dependencies.
Neither adds a transitive package to the lock file. Production installations
using `composer install --no-dev` omit both tools.

## Managed installation checks

Use `php bin/phpunit tests/Account tests/Admin tests/Storage` to check the
[administration features](administration.md). The web tests use isolated
SQLite databases, synthetic identities, local test fixtures and a
capturing mail transport. The storage tests cover first boot, rollback
and migration of encrypted file records. They do not require a live
identity provider, model or SMTP account.

For manual checks, use a disposable HTTPS installation. Complete first
sign-in, configure the public URL and check both languages. Add an HTTP
tool with one required field and map it from a workflow. Export the
document, try an invalid permission and verify that the previous revision
remains active. Correct the document and check the next import. Repeat
with a personal key and confirm it cannot call the administration API.
Use [the integration checklist](acceptance.md) for external services.

## Local verification

On 2026-12-23, fresh Composer installations on PHP 8.4.29, 8.5.14 and
8.6.1 each passed all 714 tests with 3,758 assertions on PHPUnit 13.5.5.
PHPStan, PHP_CodeSniffer, the Symfony checks and gateway diagnostics
with a temporary vault key passed on all three PHP versions. The
[production archive](operations.md#build-a-production-archive) passed
extraction and vault checks under PHP 8.4 and 8.6. The
[internal review](review.md#internal-review) records the cases
covered by the new regression tests and the local Ansible run.

## Dependency review

On 2026-12-23, Composer 2.9.5 reported no matching security advisories
or abandoned packages for the dependencies reviewed that day. The results
apply to that snapshot and the metadata available on that date.

| Scope | Direct | Transitive | MIT | BSD-3-Clause | Apache-2.0 |
| --- | ---: | ---: | ---: | ---: | ---: |
| Production | 24 | 52 | 66 | 6 | 4 |
| Development only | 5 | 28 | 6 | 27 | 0 |

The table counts each package once. Composer also lists GPL options for
`nette/schema` and `nette/utils`. Both packages offer a
[BSD alternative](https://nette.org/en/license), counted above. Preserve
license files and copyright notices in release archives, including the
`NOTICE` files in `opis/json-schema` and `opis/string`.

The reviewed lock updated the direct production dependency `league/commonmark`
from 2.10.15 to 2.11.1 for
[GHSA-3jp3-hwvj-8g9p](https://github.com/thephpleague/commonmark/security/advisories/GHSA-3jp3-hwvj-8g9p).
Asterism uses the core Markdown extension. It does not enable the affected
table or table of contents extensions. The audit covers the package
version. The following SHA-256 digests identify the reviewed lock files.

| Snapshot | SHA-256 of `composer.lock` |
| --- | --- |
| Before the update | `53b6951c06e93dff76122c68db2c1f4620799ccd62468d9c1a5ce22891aa11da` |
| After the update | `04d83614e4301f9f3694793b58363368a8599826c4957a458156020d8bc0e12a` |

A separate targeted update moved `php-http/discovery` to 1.22.0,
PHPStan to 2.4.1, PHPUnit to 13.5.5 and `phpunit/php-code-coverage`
to 14.7.0. No packages were added or removed. Composer found no newer
releases for the 109 locked packages on the configured PHP platform.
The discovery plugin now requires Composer 2 plugin API 2.2 or later.

Check the support horizon for
[`defuse/php-encryption` 2.4.0](https://github.com/defuse/php-encryption#php-encryption)
before release. Its README promises support through at least 2024-01-01.
Both Asterism and `league/oauth2-server` require this package.

Repeat the review after dependency changes and before publication.
Check transitive dependencies as well as direct requirements. Preview
targeted changes with `composer update vendor/package --dry-run` and
review the platform constraints and lock diff before applying them.
The audit and version comparison need network access.

```sh
composer audit --locked --abandoned=fail
composer outdated --no-plugins --locked --all
composer licenses --locked --format=summary
composer licenses --locked --no-dev --format=summary
composer why --locked defuse/php-encryption
```
