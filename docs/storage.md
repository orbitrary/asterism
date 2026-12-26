# Encrypted vault

Asterism stores private records as ciphertext in the
[application database](administration.md#keep-data-across-deployments).
Protect the entire database. It also contains account details, uploaded
specifications, discovery results and logs outside the vault. Keep the
installation keys private and back them up separately. Use one operating
system account for the CLI and web server.

Before an upgrade [verify a copy](operations.md#prepare-an-upgrade) with
the target build. Follow the [file vault migration steps](administration.md#upgrade-from-a-file-based-installation)
before running console commands. Once imported, the source files in
`var/data/` no longer track changes, revocations or rotation.

## Configure

On a fresh installation, boot generates `var/private/ASTERISM_VAULT_KEYS`
if `ASTERISM_VAULT_KEYS` is absent or blank. The separate `APP_SECRET`
is the first administrator's recovery credential. Neither value can
replace the other. The key directory requires mode `0700`. Generated
key files have mode `0600`.

To manage the key ring in a secret manager, set `ASTERISM_VAULT_KEYS`
in both the web and console environments. Each key is 32 random bytes in
standard padded Base64. Generate a key once on a private terminal.

```sh
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

Never commit a key or put it in a command argument. Invalid keys prevent
access to encrypted records. Preserve the active key ring when changing
how secrets are supplied.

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

Stop requests before restoring a consistent backup. Restore the database,
ownership, permissions and matching keys. Run `asterism:vault:rotate` to verify
the records before resuming service. A backup can restore previously revoked
grants or credentials. Invalidate affected sessions and replace revoked
upstream credentials before accepting traffic. A lost key cannot be recovered
from the encrypted records.

The vault uses PHP's [libsodium XChaCha20-Poly1305 API](https://www.php.net/manual/en/function.sodium-crypto-aead-xchacha20poly1305-ietf-encrypt.php)
with a fresh nonce per write. A digest of the namespace and ID determines
the storage slot and authenticates the record's location. The value and expiry
are encrypted together. The slot, size and expiry hint for cleanup are visible
in the database. Reads always check the authenticated timestamp.

Database transactions serialize short vault operations such as single-use
grants and token rotation. Each record holds up to 256 KiB of JSON including
its expiry. Reads reject expired records immediately. A request can check
up to 16 expired records after the response. No scheduler is required.
