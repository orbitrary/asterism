<?php

declare(strict_types=1);

namespace App\Storage;

use PDO;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Lazy PDO connection and a shared write lock for changes spanning several tables. */
final class Database
{
    private PDO $connection;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/storage')] private readonly string $directory,
        #[Autowire(env: 'default::ASTERISM_DATABASE_DSN')] #[\SensitiveParameter] private readonly ?string $dsn = null,
        #[Autowire(env: 'default::ASTERISM_DATABASE_USER')] private readonly ?string $username = null,
        #[Autowire(env: 'default::ASTERISM_DATABASE_PASSWORD')]
        #[\SensitiveParameter] private readonly ?string $password = null,
    ) {
    }

    /** Never include connection parameters, credentials or driver errors in gateway responses. */
    public function connection(): PDO
    {
        if (isset($this->connection)) {
            return $this->connection;
        }
        $dsn = $this->dsn ?: Installation::sqlite($this->directory);
        if (!preg_match('/^(sqlite|mysql|pgsql):/', $dsn, $match)) {
            throw new StorageFailure('database_unsupported');
        }
        try {
            $pdo = new PDO($dsn, $this->username, $this->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            if ('sqlite' === $match[1]) {
                $pdo->exec('PRAGMA busy_timeout=5000');
                $pdo->exec('PRAGMA foreign_keys=ON');
            }
            Schema::install($pdo, $match[1]);
        } catch (\PDOException) {
            throw new StorageFailure('database_unavailable');
        }

        return $this->connection = $pdo;
    }

    /** @param list<mixed> $values Bind data separately from application-owned SQL. */
    public function run(string $sql, #[\SensitiveParameter] array $values = []): \PDOStatement
    {
        try {
            $statement = $this->connection()->prepare($sql);
            $statement->execute($values);

            return $statement;
        } catch (\PDOException) {
            throw new StorageFailure('database_unavailable');
        }
    }

    /** @template T
     * @param callable(): T $apply No network calls. Nested operations join the transaction.
     * @return T
     */
    public function transaction(callable $apply): mixed
    {
        $pdo = $this->connection();
        if ($pdo->inTransaction()) {
            return $apply();
        }
        try {
            $pdo->beginTransaction();
            $pdo->exec("UPDATE asterism_state SET payload = payload WHERE slot = 'schema'");
            $result = $apply();
            $pdo->commit();

            return $result;
        } catch (\Throwable $error) {
            $this->abort($pdo);
            if ($error instanceof \PDOException) {
                throw new StorageFailure('database_unavailable');
            }
            throw $error;
        }
    }

    /** A driver can already have aborted. Discard a broken handle after a failed rollback. */
    private function abort(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\PDOException) {
            unset($this->connection);
            throw new StorageFailure('database_unavailable');
        }
    }

    /** Load an opaque value. A missing row differs from an empty document. */
    public function get(string $key): ?string
    {
        $value = $this->run('SELECT payload FROM asterism_state WHERE slot = ?', [$key])->fetchColumn();

        return false === $value ? null : $value;
    }

    /** Replace a document under the same lock as its validation. */
    public function put(string $key, #[\SensitiveParameter] ?string $value): void
    {
        $this->transaction(function () use ($key, $value) {
            $this->run('DELETE FROM asterism_state WHERE slot = ?', [$key]);
            if (null !== $value) {
                $this->run('INSERT INTO asterism_state (slot,payload) VALUES (?,?)', [$key, $value]);
            }
        });
    }
}
