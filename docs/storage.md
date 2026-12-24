# Local vault

Use the vault on one Linux host. It stores private records under `var/data/`
outside the web root. Keep this directory across deployments and cache clears.
The PHP and console processes need the same Unix account. Use a local
filesystem that supports directory locks and atomic rename. Restrict write
access to the parent directory and all ancestors to trusted accounts.
Do not place the vault behind a symlink.

Records are bound to the Asterism vault format. Before an upgrade,
[verify a copy](operations.md#prepare-an-upgrade) with the target build.
Key rotation only works on records the installed build can read.

## Configure

Set `ASTERISM_VAULT_KEYS` through the server's secret manager. Each key is 32
random bytes in standard padded Base64. Generate a key once on a private
terminal and store it separately from the vault.

```sh
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

Never commit a key or put it in a command argument. The vault stays disabled
without a complete, valid key list. Features that require storage fail closed.
Use the same settings for the console and web processes. On first access the
vault creates `var/data/` with mode `0700` under the existing `var/` directory.
Files require mode `0600`. Access fails on incompatible permissions or links.

## Manage a personal credential

The `user` tool accepts `action: credentials` to list visible services that
allow personal credentials. The result shows whether the current owner has
a stored credential. The owner can manage it while the service remains visible,
including on hold. Saving a credential never grants permission to run a tool.

1. Send `action: credential_start` with the `service` ID. A new code replaces
   any earlier code for the same owner and destination. It expires in five minutes.
2. Open the returned HTTPS URL in the browser you used to sign in, or enter
   your local Asterism API key in the form. Enter the service ID, one-time code
   and upstream credential. For [Basic authentication](authentication.md#basic-authentication)
   enter `user:pass`. Keep credentials out of tool calls, chat and URLs.
3. Use `action: credential_delete` with the same service ID to remove the stored
   credential and cancel any pending code. Revoke the upstream token separately
   at its issuer when needed.

Ownership follows the immutable principal identity. Changing a service ID,
server, authentication type or custom header selects a different destination.
Delete the old entry before changing or hiding a service if you no longer need it.

## Rotate keys

1. Stop request processing. Back up the entire vault and keep a separate
   protected copy of the original keys.
2. Set `ASTERISM_VAULT_KEYS` to a comma-separated list with the new key first
   and all previous keys after it. Use the same order everywhere.
3. Run `php bin/console asterism:vault:rotate` as the application account.
   This checks every record and rewrites those encrypted with previous keys.
   A second successful run should report zero changes.
4. Only after success, remove the previous keys from the live setting and
   restart web processes with the new configuration. Retain the old keys
   separately for as long as backups still require them.

On failure, keep every key available, fix the reported problem and rerun the
command. Each replacement is atomic. A partially rotated vault can contain
records written under both keys. Rotation preserves absolute expiry times.
Keys derived for other protocols change with the first key. Outstanding
protocol artifacts may require users to start authorization again.

## Recovery and limits

Stop requests before restoring a consistent backup. Restore the directory,
ownership, permissions and matching keys. Run `asterism:vault:rotate` to verify
the records before resuming service. A backup can restore previously revoked
grants or credentials. Invalidate affected sessions and replace revoked
upstream credentials before accepting traffic. A lost key cannot be recovered
from the encrypted files.

The vault uses PHP's [libsodium XChaCha20-Poly1305 API](https://www.php.net/manual/en/function.sodium-crypto-aead-xchacha20poly1305-ietf-encrypt.php)
with a fresh nonce per write. A digest of the namespace and ID determines
the filename and authenticates the record's location. The value and expiry
are encrypted together. Filenames, file sizes, permissions and modification
times are visible to anyone with filesystem access. Protect the host and
backups against copying, deletion and rollback.

A directory lock serializes short local operations. Only a complete, flushed
staging file replaces the old file. The next lock holder discards an abandoned
`.pending` file. A lock does not roll back earlier writes in a multi-file action.
Each record holds up to 256 KiB of JSON including its expiry. Reads reject
expired records immediately. A request can check up to 16 other expiring
records after the response. The `current/` and `next/` directories track the
cleanup pass. Busy writers take priority. No worker or scheduler is required.
