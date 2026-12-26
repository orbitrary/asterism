<?php

declare(strict_types=1);

namespace App\Storage;

use PDO;

/** Versioned, idempotent installation. DDL runs outside data transactions on all drivers. */
final class Schema
{
    /** Only publish the version after all tables have been created. */
    public static function install(PDO $pdo, string $driver): void
    {
        $text = 'mysql' === $driver ? 'LONGTEXT' : 'TEXT';
        $engine = 'mysql' === $driver ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $query = "SELECT payload FROM asterism_state WHERE slot = 'schema'";
        try {
            if ('1' === $pdo->query($query)->fetchColumn()) {
                return;
            }
        } catch (\PDOException) {
            // An empty database has no version table yet.
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS asterism_state (
            slot VARCHAR(160) PRIMARY KEY, payload $text NOT NULL
        )$engine");
        $version = $pdo->query("SELECT payload FROM asterism_state WHERE slot = 'schema'")->fetchColumn();
        if (false !== $version) {
            if ('1' !== $version) {
                throw new StorageFailure('database_unknown_version');
            }

            return;
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS asterism_vault (
            slot VARCHAR(72) PRIMARY KEY, payload $text NOT NULL, expires BIGINT
        )$engine");
        $pdo->exec("CREATE TABLE IF NOT EXISTS asterism_accounts (
            id VARCHAR(32) PRIMARY KEY, email VARCHAR(254) UNIQUE NOT NULL, owner_key VARCHAR(64) UNIQUE NOT NULL,
            user_role VARCHAR(16) NOT NULL, verified INTEGER NOT NULL, must_verify INTEGER NOT NULL,
            password_hash VARCHAR(255), revision VARCHAR(32) NOT NULL, membership TEXT NOT NULL,
            external_id VARCHAR(64) UNIQUE, api_hash VARCHAR(64) UNIQUE, api_admin INTEGER NOT NULL DEFAULT 0,
            created BIGINT NOT NULL
        )$engine");
        $pdo->exec("CREATE TABLE IF NOT EXISTS asterism_proofs (
            digest VARCHAR(64) PRIMARY KEY, address VARCHAR(254) NOT NULL, purpose VARCHAR(16) NOT NULL,
            account_id VARCHAR(32), revision VARCHAR(32), external_id VARCHAR(64), expires BIGINT NOT NULL
        )$engine");
        $pdo->exec("CREATE TABLE IF NOT EXISTS asterism_events (
            id VARCHAR(48) PRIMARY KEY, recorded BIGINT NOT NULL, category VARCHAR(32) NOT NULL, payload $text NOT NULL
        )$engine");
        $insert = "INSERT INTO asterism_state (slot,payload) VALUES ('schema','1')";
        $pdo->exec(match ($driver) {
            'mysql' => $insert . ' ON DUPLICATE KEY UPDATE slot=slot',
            default => $insert . ' ON CONFLICT(slot) DO NOTHING',
        });
    }
}
