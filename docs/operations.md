# Operate MOSAIC on one Linux host

Serve only `public/` over HTTPS. Route application requests to
`public/index.php` and forward the Authorization header. Give PHP and
the console the same application account and environment. Use a local
filesystem that supports locks and atomic renames. No database, worker
or scheduled job is required.

## Install a release

Use PHP 8.4.1 or later with LDAP and Sodium. The
[Apache and Nginx guide](web-server.md) covers both web servers.
A production archive includes its dependencies. For a source checkout,
use Composer 2 with plugin API 2.2 or later to install the versions in
`composer.lock`. Set
`APP_ENV=prod` and `APP_DEBUG=0` for both deployment and web requests.
Supply a separate random `APP_SECRET` through the process environment.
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
and `var/share/`. Restrict access to this tree. When using the vault,
keep `var/data/` and its subdirectories at `0700` and files at `0600`.
Use a real directory owned by the application account. The vault rejects
symlinks and hard-linked records.

Set `MOSAIC_CONFIG=mosaic.local.yaml` and configure a
[local account](configuration.md#create-a-local-profile) or
[external login](authentication.md#set-up-the-gateway). For OAuth,
[user confirmation](confirmation.md) or personal upstream tokens, provision [vault keys](storage.md#configure)
before validation. Keep the keys in a separate secret store.

## Project version

The footer, MCP and OpenAPI read the project version from `composer.json`.
Before a merge that changes the version, edit `version` manually. Refresh
the lock file and validate both files together.

```sh
composer update --lock --no-install --no-scripts
composer validate --strict --no-check-version
```

Review the lock file diff and commit both files together. Use a new numeric
version for every build. The development suffix in Composer is independent
of the channels that receive the build.

### Build a production archive

Run `bin/build-release` from the root of a trusted checkout on Linux
with Git, Bash, GNU tar, PHP and Composer 2. It builds the committed
`HEAD` by default. You can pass a trusted Git revision as the only
argument. The output is `var/dist/mosaic-<version>.tar.gz`. The build
refuses to overwrite a file of the same name.

The builder exports the application files, sets `APP_ENV=prod` in the
packaged `.env` and keeps the selected update channel. It verifies
the empty gateway profile and compares the installed package names and
versions against the production lock. It runs `mosaic:validate` and
`mosaic:doctor` in a separate extraction with disposable keys.
The test data, runtime files, local profiles and developer tools stay
outside the archive. The CI job builds the archive on PHP 8.4.
Building an archive does not create a tag or publish it.

Extract the archive into an empty directory on the target host.
Create a writable `var/` for the application account before starting PHP.
Follow the [installation steps](web-server.md#install-on-a-new-host).

### Publish a release

Publish one record per build in Flex. Select all approved channels on
that record. Include only changes since the preceding build in each
Markdown changelog. Keep older records so the service can combine the
changes for users who skip releases. The notes are public.

The [status page](configuration.md#release-notifications) requests
`GET /versions.json?check=MOSAIC__v{version}` for stable releases and reads
`latest.stable`. Other channels append `-{channel}` to the numeric version.
For example, a check for `MOSAIC__v0.1.3-dev` can return this schema 1
response.

```json
{
  "schema": 1,
  "projects": {
    "dbce7bc7024007af8beb11b5f7f2a4d7": {
      "project": "MOSAIC",
      "active": true,
      "latest": {
        "dev": {
          "version": "0.1.5",
          "from_version": "0.1.4",
          "changelog": "### 0.1.5\n\n- Added `ask`.\n\n### 0.1.4\n\n- Added OAuth sign-in.",
          "download": "https://www.aavion.dev/mosaic/download"
        }
      }
    }
  }
}
```

The service supplies one changelog under `latest.<channel>`, newest
release first. MOSAIC compares the target version with the installed
version. The optional HTTPS download link can come from the project
if the release omits it.

Return HTTP 200 with `{"schema":1,"projects":{}}` when no update applies.
For an unknown or unpublished channel, return HTTP 404 with
`{"schema":1,"projects":{},"error":"unknown_or_unpublished_channel"}`.
MOSAIC also accepts the earlier `unknown_channel` code in the same response.
These empty results use the normal refresh interval. All other HTTP 404
responses count as failed checks.

## Upgrade from an earlier development build

If you use `settings.public_url`, remove the old `DEFAULT_URI=http://localhost`
default from any retained environment files or server settings. A nonempty
`DEFAULT_URI` now overrides the YAML origin. Rebuild any compiled environment
file after the change.

Keep `composer.json` with the deployed application. Install from the new
lock file and rebuild the production cache in the new release directory.
Existing YAML and encrypted records need no conversion.
For new or replacement Basic credentials, type a literal `user:pass` in
the [browser form](authentication.md#basic-authentication). Configured
values keep their previous URI encoding.

Review [newly supported OpenAPI inputs](openapi-inputs.md) before switching
code. Empty tool lists and broad glob selectors can admit additional
operations under existing group rules. Run `mosaic:discover` with
`--report --dry-run` for representative local users in the candidate
release. Use explicit selectors where each new operation needs approval.

The first lookup after upgrading from 0.1.9 builds a fresh catalog, including
for services with interval zero. The new cache stores one version per service
and owner. Keep the old release's disposable cache separate and retire it
with that release. A YAML change alone needs no cache clear.

If you enabled `ask`, review the [assistant limits](assistant.md#limits-and-model-contract).
It now sends the full eligible catalog by default. Set `max_candidates: 32`
to retain the previous local selection.

## Verify the deployment

Run both commands from the release directory as the application account.

```sh
php bin/console mosaic:validate
php bin/console mosaic:doctor
```

`mosaic:validate` reports invalid YAML, references and local OpenAPI
documents. Review any skipped operations. `mosaic:doctor` checks the same
configuration, reads back a temporary cache entry and tests lock exclusion.
With `MOSAIC_VAULT_KEYS` set it also writes and consumes a temporary
encrypted record. The vault check is skipped when keys are absent.
A failed check returns a nonzero exit code. Both commands stay offline by
default. Local checks do not verify previously saved credentials.

Check `GET /readyz` for HTTP 200. Then fetch `/openapi.json` with a
test account and check for an expected tool. The default empty configuration
can pass readiness. If the catalog differs from the CLI result, check the
environment passed to PHP by the web server.

### Trace a request

MOSAIC generates a fresh `X-Request-ID` response header for each HTTP
request, including rejected requests. Incoming values are ignored.
Look for `request_id=<value>` in Symfony's info-level route and operation
logs. The same ID appears in the caller's `user` activity and in each
workflow step. A workflow with several operations shares a single ID.
This ID is independent of the MCP JSON-RPC message ID.

MOSAIC sends the ID to upstream tool services, remote catalog endpoints
and the configured assistant. A custom authentication header named
`X-Request-ID` takes precedence for that destination. Avoid that name
for credentials if the upstream logs request IDs. The update feed and
identity provider receive no tracing header from MOSAIC.

The route logger removes query strings and dynamic operation paths.
[Web server and proxy logs](web-server.md) need their own configuration.
When reporting a problem, share the request ID and the observed error
code. Keep request bodies, tokens and URLs with query strings private.

### Read diagnostics in automation

Use `php bin/console mosaic:doctor --format=json` to capture one JSON object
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
    "vault": {"status": "skip", "hint": "Vault. MOSAIC_VAULT_KEYS is unset."}
  }
}
```

Use the check IDs and status values for decisions. The optional `hint` is
for people. The top-level `status` matches the process exit code.

| Status | Exit code | Meaning |
| --- | ---: | --- |
| `ok` | 0 | All required checks passed. An unconfigured vault may be skipped. |
| `fail` | 1 | At least one check failed. |
| `invalid` | 2 | The combination of probe and user options is invalid. No checks ran. |

Each check has status `ok`, `fail` or `skip`. Only explicitly requested
probes add `connectivity`, `catalog` or `provider` to `checks`. A failed
local check marks each requested probe as `skip` and prevents network access.
If a deployment requires a vault, also check that `checks.vault.status`
equals `ok`.

### Probe a configured service or login provider

Use the following options only when you want MOSAIC to contact the
configured destinations. The probes run after the local checks pass.
The command reports each result without printing URLs, credentials,
identities, tool names or provider error messages.

```sh
php bin/console mosaic:doctor --connectivity=git --user=local-alex
php bin/console mosaic:doctor --catalog=git --user=local-alex
php bin/console mosaic:doctor --provider
```

- `--connectivity` sends one anonymous HTTPS `HEAD` to the server of a
  visible service. It checks reachability only. A redirect or a request
  for authentication can pass. No redirects are followed. A service that
  rejects `HEAD` with 405 also passes. Each probe allows five seconds.
- `--catalog` requires at least one operation visible to the local user.
  For remote discovery it resolves the user's configured upstream
  credentials and fetches a complete listing within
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

Try the [local Ansible example](examples/ansible/README.md) in a disposable
checkout. It previews candidates, checks two users' access and rolls back an
approved change using a separate configuration.

Run one Ansible deployment at a time. Render Jinja templates on the
deployment side. Use environment references for secrets and
[protect sensitive task output](https://docs.ansible.com/projects/ansible/latest/reference_appendices/logging.html#protecting-sensitive-data-with-no-log)
with `no_log: true`. Avoid debug output for these tasks.

1. Write changed includes, local specifications and context files under a
   fresh directory such as `config/mosaic/release-2/`. Keep the old files
   intact. Render a complete candidate at `config/mosaic/candidate.yaml`.
   Every reference uses a path relative to `config/`, such as
   `file: mosaic/release-2/weather.yaml`.
2. Run the following checks under the application account. Stop on failure.

   ```sh
   MOSAIC_CONFIG=mosaic/candidate.yaml php bin/console mosaic:validate
   MOSAIC_CONFIG=mosaic/candidate.yaml php bin/console mosaic:doctor
   ```

3. Save a private copy of the active root YAML. As the deployment account,
   publish the candidate with one rename on the same filesystem.

   ```sh
   mv -- config/mosaic/candidate.yaml config/mosaic.local.yaml
   ```

4. Repeat the HTTP checks. Requests pick up the new root on the next load.
   Keep the previous includes for in-flight requests and rollback. To roll
   back, check the previous policy is still safe and publish its root the
   same way. Leave the Symfony cache in place for YAML changes.

## Switch code releases

Build the new release in a separate directory and validate its configuration.
Drain requests and stop console writes. If the gateway uses a vault, back up
the live `var/data/` before moving it to the new release on the same
filesystem. The destination must be absent. Run the first vault check in
the new release after the move, since `mosaic:doctor` can create an empty
vault. Verify the records as described below.

Switch the web root to the new `public/` directory, restart PHP and
repeat the HTTP checks. Allow one active writer. To roll back, first
confirm the previous release supports the current data format. Stop traffic
and move the current vault back before switching the web root.

## Back up and restore

Pause web requests and console writes. Back up the entire `var/data/`
tree including `current/` and `next/`. Keep a protected copy of the
matching configuration and release identifier. Back up the full key ring
separately. Keep prior keys while any backup still depends on them.
Cache directories are disposable. Exclude `var/sessions/` from backups
and releases. Keep its browser session directories private to the application
account with mode `0700`. After restoring a backup, check for restored
confirmation grants and passwords before reopening access.

Restore into a clean release with traffic stopped. Restore the directory,
ownership and modes, then supply the matching keys and configuration.
Verify that the expected records are present before running the checks.
An empty vault also passes verification.

```sh
php bin/console mosaic:doctor
php bin/console mosaic:vault:rotate
```

The [rotation command](storage.md#rotate-keys) checks every record and
re-encrypts records from older keys with the first key. If verification
fails, keep traffic stopped and check the matching backup and keys.
A missing key cannot be reconstructed from the backup.

A restore can bring back revoked credentials or grants. Resolve any
revocations before reopening access. In an isolated recovery test, use
the owner's `user` action `credentials` to check the stored flag and
verify the credential with a read-only test service. Never print tokens.
