<?php

declare(strict_types=1);

namespace App\Storage;

/** Encrypt bounded JSON records with libsodium. Only the first key may create new records. */
final readonly class VaultCipher
{
    private const MAX_PAYLOAD = 262_144;
    public const MAX_BYTES = self::MAX_PAYLOAD + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
        + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    /** @var list<string> */
    private array $keys;

    /** Leave storage disabled on any malformed key, including a previous key. */
    public function __construct(#[\SensitiveParameter] ?string $keys)
    {
        $decoded = [];
        foreach (explode(',', $keys ?? '') as $part) {
            $key = base64_decode(trim($part), true);
            if (
                false === $key || SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== strlen($key)
                || base64_encode($key) !== trim($part)
            ) {
                $decoded = [];
                break;
            }
            $decoded[] = $key;
        }
        $this->keys = $decoded;
    }

    /** Test availability without reading or creating files. */
    public function configured(): bool
    {
        return [] !== $this->keys;
    }

    /** Return a separate key per application purpose. Rotation changes this value. */
    public function derive(string $purpose): string
    {
        if ('' === $purpose) {
            throw new StorageFailure('storage_invalid_scope');
        }

        return sodium_crypto_generichash("Asterism/derive/v1\0" . $purpose, $this->active(), 32);
    }

    /**
     * Encode only values that round-trip as PHP arrays and JSON scalars.
     *
     * @param array<array-key, mixed> $value
     */
    public function seal(string $name, #[\SensitiveParameter] array $value, ?int $expiresAt): string
    {
        $payload = [$expiresAt, $value];
        $json = json_encode(
            $payload,
            JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            64,
        );
        if (false === $json || strlen($json) > self::MAX_PAYLOAD || json_decode($json, true, 64) !== $payload) {
            throw new StorageFailure('storage_invalid_data');
        }
        try {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $json,
                "Asterism/vault/v1\0" . $name,
                $nonce,
                $this->active(),
            );
        } catch (\SodiumException | \Random\RandomException) {
            throw new StorageFailure('storage_encryption_failed');
        }

        return $nonce . $ciphertext;
    }

    /**
     * Return the value, expiry and whether the active key authenticated the record.
     *
     * @return array{array<array-key, mixed>, ?int, bool}
     */
    public function open(string $name, string $record): array
    {
        $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (
            strlen($record) > self::MAX_BYTES
            || strlen($record) < $length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES
        ) {
            throw new StorageFailure('storage_invalid_record');
        }
        $nonce = substr($record, 0, $length);
        $ciphertext = substr($record, $length);
        foreach ($this->keys as $index => $key) {
            $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $ciphertext,
                "Asterism/vault/v1\0" . $name,
                $nonce,
                $key,
            );
            if (false === $json) {
                continue;
            }
            $payload = json_decode($json, true, 64);
            if (
                !is_array($payload) || !array_is_list($payload) || 2 !== count($payload)
                || !(null === $payload[0] || is_int($payload[0])) || !is_array($payload[1])
            ) {
                break;
            }

            return [$payload[1], $payload[0], 0 === $index];
        }

        throw new StorageFailure('storage_invalid_record');
    }

    /** Fail closed if no usable primary key was configured. */
    private function active(): string
    {
        return $this->keys[0] ?? throw new StorageFailure('storage_not_configured');
    }
}
