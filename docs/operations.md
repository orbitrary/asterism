# Operate Asterism on one Linux host

Serve only `public/` over HTTPS. Route application requests to
`public/index.php` and forward the Authorization header. Give PHP and
the console the same application account and environment. Use a local
filesystem that supports locks and atomic renames. The default installation
uses SQLite. It requires no separate database service, worker or scheduled job.

## Install a release

Use PHP 8.4.1 or later with LDAP, OpenSSL, Sodium, PDO and the configured database driver. The
[Apache and Nginx guide](web-server.md) covers both web servers.
A production archive includes its dependencies. For a source checkout,
use Composer 2 with plugin API 2.2 or later to install the versions in
`composer.lock`. Set
`APP_ENV=prod` and `APP_DEBUG=0` for both deployment and web requests.
For an upgrade, [restore the existing keys and data](administration.md#upgrade-from-a-file-based-installation)
before boot. A fresh installation generates missing keys.
Set the [public origin](configuration.md#public-origin) in `DEFAULT_URI`
or use the YAML fallback `settings.public_url`. Choose an
[update channel](configuration.md#release-notifications) explicitly
if this installation should follow a channel other than `dev`.

```sh
export APP_ENV=prod APP_DEBUG=0
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
```

Keep code, dependencies and `config/` read-only for web requests.
Allow the application account to write `var/`, including `var/cache/`
and `var/share/`. Restrict access to this tree. Keep `var/private/` and
`var/storage/` at `0700` with files at `0600`. Persist those directories
and any external database or exchange folder across code releases.

Follow the [first sign-in steps](administration.md#first-sign-in) to configure
accounts and settings. Optionally install a separate profile with
`ASTERISM_CONFIG=asterism.local.yaml`. It must exist under `config/`.

## Project version

The footer, MCP and OpenAPI read the project version from `composer.json`.
Keep `version` numeric, for example `0.1.0`. Set the update channel separately
with `ASTERISM_UPDATE_CHANNEL` in the environment. The default `dev` channel
produces the query `Asterism__v0.1.0-dev` for that version.

Change the project version only with the maintainer's approval. After an
approved change, refresh the lock file and validate both files together.

```sh
composer update --lock --no-install --no-scripts
composer validate --strict --no-check-version
```

Review the lock file diff and commit both files together.

### Build a production archive

Run `bin/build-release` from the root of a trusted checkout on Linux
with Git, Bash, GNU tar, PHP and Composer 2. It builds the committed
`HEAD` by default. You can pass a trusted Git revision as the only
argument. The output is `var/dist/asterism-<version>.tar.gz`. The build
refuses to overwrite a file of the same name.

The builder exports the application files, sets `APP_ENV=prod` in the
packaged `.env` and keeps the selected update channel. It verifies
the empty gateway profile and compares the installed package names and
versions against the production lock. It runs `asterism:validate` and
`asterism:doctor` in a separate extraction with a clean environment. This
checks the first boot with generated private keys and the default SQLite
database. Install `pdo_sqlite` on the build host. The test data, runtime
files, local profiles and developer tools stay
outside the archive. The CI job builds the archive on PHP 8.4.
Building an archive does not create a tag or publish it.

Extract the archive into an empty directory on the target host.
Create a writable `var/` for the application account before starting PHP.
Follow the [installation steps](web-server.md#install-on-a-new-host).

### Publish a release

Publish one record per approved version in Flex. Select all approved
channels on that record. Include only changes since the preceding release in each
Markdown changelog. Keep older records so the service can combine the
changes for users who skip releases. The notes are public.

The [status page](configuration.md#release-notifications) requests
`GET /versions.json?check=Asterism__v{version}` for stable releases and reads
`latest.stable`. Other channels append `-{channel}` to the numeric version.
If the feed returns any projects, it must return exactly one with the name
`Asterism`. The project key belongs to the feed. For example, a request for
`Asterism__v0.1.0-dev` could return this sample schema 1 response.

```json
{
  "schema": 1,
  "projects": {
    "example-project-id": {
      "project": "Asterism",
      "active": true,
      "latest": {
        "dev": {
          "version": "0.1.2",
          "from_version": "0.1.1",
          "changelog": "### 0.1.2\n\n- Improved discovery diagnostics.\n\n### 0.1.1\n\n- Updated the setup guide.",
          "download": "https://releases.example.org/asterism/download"
        }
      }
    }
  }
}
```

The service supplies one changelog under `latest.<channel>`, newest
release first. Asterism compares the target version with the installed
version. The optional HTTPS download link can come from the project
if the release omits it.

Return HTTP 200 with `{"schema":1,"projects":{}}` when no update applies.
For an unknown or unpublished channel, return HTTP 404 with
`{"schema":1,"projects":{},"error":"unknown_or_unpublished_channel"}`.
Asterism also accepts the earlier `unknown_channel` code in the same response.
These empty results use the normal refresh interval. All other HTTP 404
responses count as failed checks.

## Prepare an upgrade

Keep `composer.json` with the deployed application. Install from the new
lock file and build the production cache in the new release directory.
If you use `settings.public_url`, leave `DEFAULT_URI` unset or empty.
Rebuild any compiled environment file after changing these settings.

Validate the candidate configuration. Before transferring a live vault,
verify that the candidate can read an isolated copy of the records using
the matching keys. Follow the [restore checks](#back-up-and-restore).
Stop the upgrade if any record fails verification.

Review [supported OpenAPI inputs](openapi-inputs.md) before switching
code. Empty tool lists and broad glob selectors can admit additional
operations under existing group rules. Run `asterism:discover` with
`--report --dry-run` for representative local users in the candidate
release. Use explicit selectors where each new operation needs approval.

Keep the disposable cache separate for each release. Catalogs live in the
database. After migration, [publish each reviewed catalog](configuration.md#refresh-and-export)
once per connection. Previous personal listings cannot supply the shared
catalog. Check that the discovery account can see every required operation
and that local group rules restrict access appropriately. A read never
starts discovery. Profile changes alone need no cache clear.

If you enabled `ask`, review the [assistant limits](assistant.md#limits-and-model-contract).
It sends the full eligible catalog by default. Set `max_candidates: 32`
to limit the selection to 32 candidates.

## Verify the deployment

Run both commands from the release directory as the application account.

```sh
php bin/console asterism:validate
php bin/console asterism:doctor
```

`asterism:validate` reports invalid YAML, references and local OpenAPI
documents. Review any skipped operations. `asterism:doctor` checks the same
configuration, reads back a temporary cache entry and tests lock exclusion.
The vault check writes and consumes a temporary encrypted record in the
database. Expect this check to pass on a fresh installation.
A failed check returns a nonzero exit code. Both commands stay offline by
default. Local checks do not verify previously saved credentials.

Check `GET /readyz` for HTTP 200. Then fetch `/openapi.json` with a
test account and check for an expected tool. The default empty configuration
can pass readiness. If the catalog differs from the CLI result, check the
environment passed to PHP by the web server.

### Trace a request

Asterism generates a fresh `X-Request-ID` response header for each HTTP
request, including rejected requests. Incoming values are ignored.
Look for `request_id=<value>` in Symfony's info-level route and operation
logs. The same ID appears in the caller's `user` activity and in each
workflow step. A workflow with several operations shares a single ID.
This ID is independent of the MCP JSON-RPC message ID.

Asterism sends the ID to upstream tool services, remote catalog endpoints
and the configured assistant. A custom authentication header named
`X-Request-ID` takes precedence for that destination. Avoid that name
for credentials if the upstream logs request IDs. The update feed and
identity provider receive no tracing header from Asterism.

The route logger removes query strings and dynamic operation paths.
[Web server and proxy logs](web-server.md) need their own configuration.
When reporting a problem, share the request ID and the observed error
code. Keep request bodies, tokens and URLs with query strings private.

### Read diagnostics in automation

Use `php bin/console asterism:doctor --format=json` to capture one JSON object
on standard output. Text remains the default. Keep standard error separate
when parsing the output in Ansible or Semaphore.

```json
{
  "schema": 1,
  "status": "ok",
  "checks": {
    "configuration": {"status": "ok"},
    "cache": {"status": "ok"},
    "locks": {"status": "ok"},
    "vault": {"status": "ok"}
  }
}
```

Use the check IDs and status values for decisions. The optional `hint` is
for people. The top-level `status` matches the process exit code.

| Status | Exit code | Meaning |
| --- | ---: | --- |
| `ok` | 0 | All required checks passed. |
| `fail` | 1 | At least one check failed. |
| `invalid` | 2 | The combination of probe and user options is invalid. No checks ran. |

Each check has status `ok`, `fail` or `skip`. Only explicitly requested
probes add `connectivity`, `catalog` or `provider` to `checks`. A failed
local check marks each requested probe as `skip` and prevents network access.
Also check that `checks.vault.status` equals `ok`.

### Probe a configured service or login provider

Use the following options only when you want Asterism to contact the
configured destinations. The probes run after the local checks pass.
The command reports each result without printing URLs, credentials,
identities, tool names or provider error messages.

```sh
php bin/console asterism:doctor --connectivity=git --user=local-alex
php bin/console asterism:doctor --catalog=git --user=local-alex
php bin/console asterism:doctor --provider
```

- `--connectivity` sends one anonymous HTTPS `HEAD` to the server of a
  visible service. It checks reachability only. A redirect or a request
  for authentication can pass. No redirects are followed. A service that
  rejects `HEAD` with 405 also passes. Each probe allows five seconds.
- `--catalog` requires at least one operation visible to the local user.
  For remote discovery it uses the connection's service credential or
  anonymous access and fetches a complete listing within
  `settings.discovery_timeout`. Local specifications and declared tools
  stay offline. Held operations count as visible. The check never runs
  a tool or replaces a cached catalog.
- `--provider` checks the configured [login provider](identity.md).
  OIDC checks discovery metadata and verification keys. OAuth sends
  anonymous `HEAD` requests to the authorization, token and user info
  endpoints. LDAP binds the configured reader over LDAPS without
  searching for users. A missing provider fails the check. Test a full
  login separately.

Combine the options to check several aspects of one deployment. Both
service checks require a local user ID and a configured service ID.
Unknown or inaccessible services fail without contacting that service.

## Publish configuration through Semaphore

For database-managed definitions, [exchange YAML or JSON](administration.md#exchange-files-and-semaphore)
and use `asterism:admin sync.import` or the watcher. The following
installed-profile procedure applies while that profile owns its definitions.
After adoption, publishing YAML alone cannot replace database definitions.

Try the [local Ansible example](examples/ansible/README.md) in a disposable
checkout. It previews candidates, checks two users' access and rolls back an
approved change using a separate configuration.

Run one Ansible deployment at a time. Render Jinja templates on the
deployment side. Use environment references for secrets and
[protect sensitive task output](https://docs.ansible.com/projects/ansible/latest/reference_appendices/logging.html#protecting-sensitive-data-with-no-log)
with `no_log: true`. Avoid debug output for these tasks.

1. Write changed includes, local specifications and context files under a
   fresh directory such as `config/asterism/release-2/`. Keep the old files
   intact. Render a complete candidate at `config/asterism/candidate.yaml`.
   Every reference uses a path relative to `config/`, such as
   `file: asterism/release-2/weather.yaml`.
2. Run the following checks under the application account. Stop on failure.

   ```sh
   ASTERISM_CONFIG=asterism/candidate.yaml php bin/console asterism:validate
   ASTERISM_CONFIG=asterism/candidate.yaml php bin/console asterism:doctor
   ```

3. Save a private copy of the active root YAML. As the deployment account,
   publish the candidate with one rename on the same filesystem.

   ```sh
   mv -- config/asterism/candidate.yaml config/asterism.local.yaml
   ```

4. Repeat the HTTP checks. Requests pick up the new root on the next load.
   Keep the previous includes for in-flight requests and rollback. To roll
   back, check the previous policy is still safe and publish its root the
   same way. Leave the Symfony cache in place for YAML changes.

## Switch code releases

Build the new release in a separate directory. Validate against an isolated
copy of the data. Drain requests and pause console writes and file watchers.
Back up the live data. Supply the same keys, profile, database and exchange
location to the new release. For a first migration, [copy the file vault
before boot](administration.md#upgrade-from-a-file-based-installation).

Switch the web root to the new `public/` directory, restart PHP and
repeat the HTTP checks. Allow one active installation. To roll back, first
confirm the previous release supports the current data format. Stop traffic
and restore a compatible snapshot when necessary. A previous file vault
does not reflect changes made after migration.

## Back up and restore

Pause web requests, watchers and console writes. Back up the entire
`var/storage/` directory for SQLite, or take a consistent database backup
using the external database's tools. Include the installed profile, local
specifications, custom mail template, exchange files and release identifier.
Keep a protected, separate backup of `var/private/` and the effective
environment secrets including the full vault key ring. Preserve any
original `var/data/` separately until the upgrade is verified.
Keep prior keys while any backup still depends on them.
Cache directories are disposable. Exclude `var/sessions/` from backups
and releases. Keep its browser session directories private to the application
account with mode `0700`. After restoring a backup, check for restored
confirmation grants and passwords before reopening access.

Restore into a clean release with traffic stopped. Restore the database,
ownership and modes, then supply the matching keys and configuration.
Verify that the expected records are present before running the checks.
An empty vault also passes verification.

```sh
php bin/console asterism:doctor
php bin/console asterism:vault:rotate
```

The [rotation command](storage.md#rotate-keys) checks every record and
re-encrypts records from older keys with the first key. If verification
fails, keep traffic stopped and check the matching backup and keys.
A missing key cannot be reconstructed from the backup.

A restore can bring back revoked credentials or grants. Resolve any
revocations before reopening access. In an isolated recovery test, use
the owner's `user` action `credentials` to check the stored flag and
verify the credential with a read-only test service. Never print tokens.
