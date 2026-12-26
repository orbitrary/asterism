# Administer Asterism

## First sign-in

1. Serve `public/` at the root of an HTTPS origin. Give the PHP and console
   processes the same private, persistent `var/` directory. Enable PDO with
   `pdo_sqlite` for the default installation.
2. Run `php bin/console asterism:doctor` as the application account. The
   first kernel boot supplies independent keys when `APP_SECRET` or
   `ASTERISM_VAULT_KEYS` is missing or blank. It writes the generated values
   to `var/private/APP_SECRET` and `var/private/ASTERISM_VAULT_KEYS` with
   mode `0600`. Existing environment values always win.
3. Open `/login`. Enter your email address and the value of `APP_SECRET`
   as the password. Read a generated value on a trusted terminal with
   `cat var/private/APP_SECRET`. Keep it out of tickets, chat, shell
   arguments and deployment logs.
4. Set a personal password of at least 12 characters. The initial session
   can only set the password or sign out. Open **Administration** and
   **Settings**. Set the public HTTPS address, for example
   `https://gateway.example.org`. You can also set `DEFAULT_URI` in the
   environment before the first boot. This origin is required for email
   links, external login, client authorization and execution approvals.

The first successful secret login reserves the original administrator's
account. That account must remain an admin. To recover it, use its **current**
email and `APP_SECRET` again and set a new password. No other user can
use the installation secret. Treat anyone who can read it as an administrator.
A password or address change ends previous sessions, revokes API keys and
invalidates remembered decisions. Passwords are stored as Argon2id verifiers.

## Keep data across deployments

The default database is `var/storage/asterism.sqlite`. The application creates
its schema on first use. Choose another database with a PDO DSN in the
process environment or ignored `.env.local` before boot. Install the matching
PDO driver in both runtimes. For example, choose **one** DSN.

```dotenv
ASTERISM_DATABASE_DSN="sqlite:/srv/asterism/private/gateway.sqlite"
# ASTERISM_DATABASE_DSN="pgsql:host=localhost;port=5432;dbname=asterism"
# ASTERISM_DATABASE_DSN="mysql:host=localhost;port=3306;dbname=asterism;charset=utf8mb4"
# ASTERISM_DATABASE_USER=asterism
# ASTERISM_DATABASE_PASSWORD=...
```

Provision a private directory for a custom SQLite path or an empty database
owned by the application account. Initial setup needs table creation rights.
A DSN change selects a different store. It does not copy data between
drivers. Keep the installation keys with the deployment and back up the
database separately. The database includes email addresses, password
verifiers, group memberships, editable definitions, uploads, discovery
results, logs and encrypted vault records. Protect all backups. Browser
sessions, cache and file locks still belong to one application host.

### Upgrade from a file-based installation

Drain requests and make a backup first. Install the previous configuration,
private templates, secret environment and **original vault key ring** before
any console or web request uses the new installation. Copy the original
`var/data/` into place when upgrading a file vault. At first vault access the
application authenticates every record, imports the encrypted records in one
transaction and leaves the source available for rollback. A wrong key aborts
the import. A completed database import runs only once. An empty deployment
must not initialize the destination database before the old vault is present.

Asterism continues to load the selected `ASTERISM_CONFIG` file for profile
settings, static API users, help and advanced policies. Initially it reads
connections and workflows there as well. The first definition edit, a file
import or **Synchronization → Import installed profile** adopts the expanded
connections and workflows in the database. Adoption replaces all editable
definitions for that profile. Neither YAML files nor secrets are rewritten.
Retain referenced local specifications under `config/` or replace them with
uploads. Run manual discovery after an upgrade. Old disposable cache entries
are not published automatically.

Static API identities have no verified mailbox or browser account. They
remain separate from managed users. Create and activate managed accounts,
transfer the intended groups, issue fresh keys and reconnect clients before
retiring the old keys. Browser approvals require the managed owner. Old
personal credentials tied to another principal are never reassigned by name.
See [storage and recovery](storage.md) for rollback and key rotation.

## Accounts and identity providers

**Users** lists accounts, activation, email and linkage status, role, groups
and key capabilities. New local, manually created and external accounts start
as `inactive`. An administrator assigns `user` or `admin` separately. Only
active accounts can sign in or use a key. Changing a role revokes the key.
Changes to groups invalidate browser and client sessions. Group names in the
form are comma-separated. Quote a name containing a comma, such as
`"cn=Editors,ou=Groups,dc=example,dc=org"`. An admin role grants management
access. Tool access still follows the same group rules as for any other caller.

The editable groups are manual assignments. **From SSO** shows memberships
matched at the last successful external sign-in. Only exact group names
already used by Asterism can match. See [group synchronization](identity.md#group-synchronization)
for the effect on API keys and existing OAuth clients. The admin API returns
these lists as `groups` and `externalGroups` respectively.

**Settings** shows which fields the environment controls. They are disabled
and the server rejects attempts to modify them through any management entry
point. Secrets are write-only. Leave a masked field blank to retain its value
or use the clear control. The database stores these settings in the encrypted
vault. Restoring a YAML default is possible by sending JSON `null` to
`settings.update` for that key. Use `settings.show` to inspect available
fields, choices, defaults and locks. Flags accept `"0"`, `"1"` or JSON
booleans. Use strings for environment variables.

| Area | Settings |
| --- | --- |
| Gateway | `DEFAULT_URI`, `ASTERISM_REGISTRATION` (off), `ASTERISM_POLICY` (deny), `ASTERISM_REDIRECT_HOSTS` (comma-separated hostnames), `ASTERISM_UPDATE_URL` |
| Email | `MAILER_DSN`, `MAILER_FROM` |
| Sign-in | `ASTERISM_LOGIN`, one of `profile` (installed YAML), `local`, `oidc` or `ldap` |
| OIDC | `OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`, `OIDC_GROUPS_CLAIM` (groups), `OIDC_GROUPS_SCOPE` (optional) |
| LDAPS | `LDAP_HOST`, `LDAP_PORT` (636), `LDAP_BASE_DN`, `LDAP_BIND_DN`, `LDAP_BIND_PASSWORD`, `LDAP_USERNAME` (uid), `LDAP_SUBJECT` (entryUUID), `LDAP_GROUPS` (memberOf), `LDAP_MAIL` (mail), `LDAP_VERIFIED` |
| Ask | `ASTERISM_ASK_ENABLED`, `ASTERISM_ASK_URL`, `ASTERISM_ASK_MODEL`, `ASTERISM_ASK_API_KEY`, `ASTERISM_ASK_DEBUG` |
| Synchronization | `ASTERISM_EXPORT_DIR`, `ASTERISM_EXPORT_FORMAT`, `ASTERISM_AUTO_EXPORT`, `ASTERISM_WATCH_SECONDS` |

### Verify email addresses

Public registration at `/register` is off by default. After setup you can
enable it independently of external login. Configure an SMTP or SMTPS DSN
and an optional sender address. Encode special characters in the DSN username
and password. For example, a local relay could use `smtp://mail.example.org:587`.
The default sender is `noreply@` followed by the configured public host.

A local registration with mail enabled needs both administrator activation
and a single-use email confirmation. Either can happen first. A link expires
after 30 minutes. Opening it does not change anything until the recipient
submits the form. Pending users can enter their credentials at login to request
another message. Admins can also resend a pending confirmation from **Users**.
Without a mailer a local registration still needs admin activation. Only the
provider can change a linked address.
A local address change requires the current password and, when enabled,
confirmation of the new address. The previous address remains active until
confirmation. An account subject to verification cannot bypass it by
disabling the transport.

Copy [the email template](../resources/mail-template.html.sample) to
`mail-template.html` at the project root. Optional localized overrides such
as `mail-template.de.html` take precedence. Supported placeholders are
`{{language}}`, `{{subject}}`, `{{message}}`, `{{email}}`, `{{action}}`,
`{{url}}`, `{{expiry}}` and `{{ignore}}`. Values are HTML escaped. A plain
text alternative carries the link even when HTML is disabled.

### External login

For OIDC, register `https://gateway.example.org/login/callback` at the
provider. Use the exact issuer URL. The client requests `openid`, `email`
and `profile`. If your provider requires an extra scope to return group
memberships, enter it in `OIDC_GROUPS_SCOPE`. Set `OIDC_GROUPS_CLAIM` to
the field containing the list of group names. For LDAP choose the
corresponding multi-valued attribute in `LDAP_GROUPS`.

For OIDC the application validates state, PKCE, nonce, issuer,
audience, signature and the matching UserInfo subject. An email verification
claim must be the boolean `true`. If UserInfo omits the verification flag,
the signed ID token can prove the exact same UserInfo address. An explicit
`false` from UserInfo takes precedence. For LDAP use a trusted read-only bind,
a stable unique subject attribute and LDAPS with certificate verification.
Set `LDAP_VERIFIED` only to a trusted verification attribute whose value
is `TRUE`, `true` or `1`. A populated `mail` attribute alone is insufficient.

The first match uses the normalized email address. A verified mailbox is
required before a new external account can be created or an existing one
linked or updated. When provider proof is absent, a configured mailer sends
a confirmation. After confirmation sign in again. Without either proof
Asterism makes no change. Subsequent matches require the same provider and
subject. A changed address needs fresh proof. A different linked subject
cannot take over an address. Linking a previously unverified ordinary
account removes any unproven password. Local login remains available for
users with a password.

## Account self-service

At `/account` create or rotate an API key. The clear value appears once.
Only admins may opt into admin access. A normal admin user's key has no
management scope. Send keys as `Authorization: Bearer …` over HTTPS.
The same page lists active OAuth clients. Revoking a client invalidates its
existing logins, codes and tokens. A new consent is needed to reconnect.

Use `/account/password` to change a password. At `/account/access`,
search and filter available tools by connection, block or restore access and
withdraw remembered approval decisions. A personal restriction cannot add
permissions. Asterism reevaluates the underlying rules on every call.
Sign in before connecting a new client or reviewing a `/confirm` link.
A browser approval never executes the tool. The client retries the approved
operation explicitly.

## Connections, tools and workflows

1. Add a connection with a stable ID and a unique one-to-four-character
   lowercase letter or digit prefix. Choose MCP, OpenAPI, HTTP or virtual.
   MCP and OpenAPI use manual discovery. HTTP and virtual connections can
   start empty and receive tools through the editors.
2. For OpenAPI, omit the specification path to try `/openapi.json`. Supply
   a path relative to the API base, an HTTPS URL below that base, or upload
   a JSON or YAML document up to 2 MiB. An upload is stored with the
   definition. Asterism ignores its original filename. For a document on
   another host use an upload. Service credentials stay on the configured
   target. Reviewed local files remain available from the installed profile.
3. Select **Discover tools** or use the admin CLI. Each connection has one
   catalog containing all operations returned by the service or specification.
   Remote discovery uses the configured service credential or anonymous access.
   Choose a credential that can list every operation you intend to offer.
   [Execution providers](authentication.md) can require a personal credential
   and exclude the discovery credential from tool calls. The upstream service
   makes its own authorization decision on every call.
4. Filter **Tools** by connection or search by name and description. Open
   **Groups** to set permitted and denied groups for an individual tool.
   Use the same comma-separated format as in **Users**. Save the row.
   The UI shows **Inherit**, **Allow**,
   **Ask first**, **Hold**, **Deny** and **Hide**. Their API and file values
   are `inherit`, `permit`, `confirm`, `hold`, `deny` and `hidden` respectively.
   **Include** explicitly adds an unselected operation to an existing
   allowlist. Unsupported operations cannot be made callable by a permission.
   Denied groups and hidden parents still veto access. Exact overrides for
   wildcard selections live under `discovery.access` and `discovery.groups`.
   They cannot remove a required wildcard group. Changing a rule takes
   effect on the next request without running discovery again.
5. For a custom HTTP tool choose its connection, method, path and optional
   input schema. **Add field** supports text, number, integer and boolean
   values. Enter a name, optional description and whether the field is
   required. Use the schema editor for nested properties, arrays, YAML or
   validation constraints. The form keeps advanced declarations intact.
6. For a workflow select a virtual connection or publish under a root
   prefix. Add steps and select tools. For example, add a workflow input
   named `location`, choose a tool with a `city` parameter and map it to
   `{input.location}`. The mapping controls offer unused parameters, input
   fields and earlier results. They append to an empty or JSON argument
   object. Use the text fields for nested references, conditions, YAML
   arguments and the output mapping. See [workflows](workflows.md) for
   a complete example. A reference cycle or unresolved local step prevents
   saving the entire change.

The service credential field accepts Bearer, Token, Basic and custom header
values. Use separately URL-encoded components for `user:password`. A stored
value is encrypted and bound to the ID, server, method of authentication and
header. Changing the destination requires a new value or removing the plan.
Exports carry an environment reference instead of the credential. Advanced
plans can reference operator-supplied `%env(ASTERISM_UPSTREAM_NAME)%`
values. Keep credentials and other sensitive information out of tool
descriptions, examples, workflow literals and uploaded specifications.

## Admin API and command line

Run `php bin/console asterism:admin` to list actions. The console is a
trusted administration boundary. Restrict shell access accordingly. Supply
one YAML or JSON object using `--file=/private/input.yaml` or `--file=-`
for standard input. Avoid secrets in shell history and process arguments.

```sh
php bin/console asterism:admin users.list
php bin/console asterism:admin connections.save --file=- <<'YAML'
definition:
  id: reports
  name: Reports
  prefix: rp
  type: openapi
  server: https://reports.example.org/v1
  access: hold
YAML
php bin/console asterism:admin discover --file=- <<'JSON'
{"connection":"reports"}
JSON
```

Replace the example host with one you operate before discovery. Send the
same action to `POST /api/admin/{action}` with an explicitly admin-enabled
key, `Content-Type: application/json` and a JSON object. Use `{}` for
actions without parameters. The API accepts no browser session or OAuth
token in place of this key.

```sh
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $ASTERISM_ADMIN_KEY" \
  -H "Content-Type: application/json" \
  --data '{"connection":"reports"}' \
  https://gateway.example.org/api/admin/tools.list
```

| Action | Input |
| --- | --- |
| `users.list`, `settings.show`, `definitions.show` | `{}` |
| `users.create` | `email` and optional initial `password`. The role is always inactive. |
| `users.assign` | `id`, `role` and optional `groups` array |
| `users.resend` | `id` to resend a pending email confirmation |
| `users.revoke` | `id` to revoke a user's current API key |
| `settings.update` | Object of setting names and new values |
| `connections.save` | `definition` with a connection object, optional `specification` string or `null` to clear it, optional write-only `credential` |
| `connections.delete` | `connection` ID |
| `tools.save` | `definition` with a tool or workflow object, `connection` for nested definitions. Omit `connection` for a published workflow with a `prefix`. |
| `tools.delete` | `name` and either `connection` or a root `prefix` |
| `permissions.set` | `access` and `connection`, add `name` for a tool. For root workflows use `prefix` and `name`. Optional `permit` and `deny` arrays replace the corresponding group lists. Pass `[]` to clear one. Add `select: true` to include an unselected tool. |
| `tools.list` | Optional `connection` and `search` filters |
| `discover` | `connection` ID. Publishes one catalog for all users. |
| `definitions.replace` | `definition` containing the complete document below |
| `definitions.adopt` | Reload the installed profile and replace editable database definitions |
| `sync.export`, `sync.import`, `sync.check` | Write, import unconditionally or import only a changed document |
| `logs.list` | Optional `category` filter |

Use the exact field names. Unknown action fields and ambiguous targets
are rejected. In particular, use `name` for a tool. Omitting `name` from
`permissions.set` changes the entire connection.

Use the `revision` from `definitions.show` as a top-level field for
definition edits and manual transfers. Stale revisions return HTTP 409.
Invalid input returns 422, insufficient API authentication returns 401.
The browser passes a revision automatically. Saving a tool replaces the
entire declaration with the same owner, prefix and name. The API is separate
from the MCP `config` tool, which can only propose changes.

## Exchange files and Semaphore

Choose a directory below `ASTERISM_SYNC_ROOT`. The default root is
`var/exchange/`. To share another location, provision a private directory
outside `public/` and set `ASTERISM_SYNC_ROOT` to its canonical absolute
path. Set `ASTERISM_EXPORT_DIR` to `.` for that root or to a subdirectory.
Choose `yaml` or `json`. Asterism uses `asterism.yaml` or `asterism.json`.
Give the external tool controlled access as the same application account.
Write changes via an atomic rename in the same directory. Symlinks and
hard-linked exchange files are rejected.

Enable automatic export to publish edits and manual discoveries.
A pre-existing external file is never overwritten automatically until it has
been imported or explicitly exported. A pending external change blocks a
conflicting edit. A manual export explicitly overwrites the file. A file
contains `connections`, root `tools`, and a `specifications` map keyed by
connection ID. The optional generated `catalog` section contains the last
matching contracts. Edit selection and permissions in `connections`.
The application verifies the catalog digest to catch accidental edits and
ignores the generated data at runtime. Remove the section when copying
only declarations. User records, runtime settings and stored credentials stay out of exports.

A manual import validates a complete document of up to 16 MiB, checks
schema, source restrictions, mappings and the workflow graph, then replaces
the definitions in one transaction. File includes and unrelated top-level
keys are rejected. An error preserves the previous database revision and
leaves the external file for correction. No import starts discovery.

Set the polling interval to `1` through `86400` seconds. Requests check
after the response when due. On a quiet server run
`php bin/console asterism:watch` under a supervisor. The command exits
when polling is off. Use `--once` to check once if the interval is due.
All watchers share the database interval lock. Alternatively schedule
`php bin/console asterism:admin sync.check` using the deployment's own
scheduler. It checks immediately, independent of the interval. Use `0`
for manual imports only and stop any separate scheduler.

## Model and logs

Configure an HTTPS chat completions URL, model name and optional API key.
Enable `ask` to offer advice through the gateway. The [assistant guide](assistant.md)
describes the data sent to the model. The log viewer shows the latest 200
matching events within 30 days. It records administrative changes, account
events, gateway outcomes, model use and file imports. Routine records do not
include questions, answers, bearer tokens or raw request bodies.

The optional debug switch stores accepted questions and answers encrypted
for up to 24 hours. Admins with log access can read this content. Turning it
off prevents new captures. Existing captures retain their expiry. Use this
only where recording the submitted content is appropriate.
