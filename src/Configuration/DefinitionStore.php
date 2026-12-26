<?php

declare(strict_types=1);

namespace App\Configuration;

use App\Credentials\ServiceSecrets;
use App\Storage\Database;
use App\Storage\StorageFailure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Keep one coherent revision per installed profile. Until adoption, continue to read the expanded YAML. */
final readonly class DefinitionStore
{
    private string $slot;

    public function __construct(
        private Database $db,
        #[Autowire('%env(ASTERISM_CONFIG)%')] string $file,
        private ?ServiceSecrets $secrets = null,
    ) {
        $this->slot = 'definitions.' . hash('sha256', $file);
    }

    /** The service and root workflow lists change together. Uploaded specs are keyed by service ID. */
    public function read(): ?\stdClass
    {
        $raw = $this->db->get($this->slot);

        if (null === $raw) {
            return null;
        }
        $definition = json_decode($raw);
        if (
            !is_array($definition->connections ?? null) || !is_array($definition->tools ?? null)
            || !($definition->specifications ?? null) instanceof \stdClass
        ) {
            throw new StorageFailure('storage_invalid_record');
        }

        return $definition;
    }

    /** Caller holds the transaction lock and has checked the complete candidate. */
    public function save(\stdClass $definitions): void
    {
        $this->secrets?->discardUnused($this->read(), $definitions);
        $this->db->put($this->slot, self::json($definitions));
    }

    /** Stable representation for optimistic concurrency and storage. */
    public static function json(\stdClass $definitions): string
    {
        return json_encode(
            $definitions,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
