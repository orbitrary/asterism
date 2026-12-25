<?php

declare(strict_types=1);

namespace App\Admin;

use App\Configuration\ConfigLoader;
use App\Configuration\DefinitionStore;
use App\Configuration\Settings;
use App\Discovery\CatalogSlot;
use App\Storage\Database;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** Shared transactional import, optimistic editor updates and optional file publication. */
final readonly class DefinitionSync
{
    public function __construct(
        private Database $db,
        private DefinitionStore $store,
        private ConfigLoader $loader,
        private DefinitionValidator $validator,
        private ExchangeFiles $files,
        private Settings $settings,
        private SharedListings $listings,
    ) {
    }

    /** An explicit shared discovery and its optional export succeed or roll back together. */
    #[AsEventListener]
    public function published(CatalogSlot $slot): void
    {
        if ($slot->shared && '1' === $this->settings->values()['ASTERISM_AUTO_EXPORT']) {
            $this->export(false);
        }
    }

    /** Edits must not silently overwrite a newer revision or pending changes by an external writer. */
    public function change(callable $edit, ?string $expected = null): string
    {
        return $this->db->transaction(function () use ($edit, $expected) {
            $current = $this->current($expected);
            $candidate = $edit($current);
            $this->validator->check($candidate);
            $this->store->save($candidate);
            if ('1' === $this->settings->values()['ASTERISM_AUTO_EXPORT']) {
                $this->export(false);
            }

            return self::revision($candidate);
        });
    }

    /** Publish only after compilation. Manual exports explicitly replace a pending external document. */
    public function export(bool $replace = true, ?string $expected = null): string
    {
        return $this->db->transaction(function () use ($replace, $expected) {
            $path = $this->files->path($this->settings->values());
            $key = 'export.' . hash('sha256', $path);
            if (
                !$replace && file_exists($path)
                && hash('sha256', $this->files->read($path)) !== $this->db->get($key)
            ) {
                throw new \DomainException('conflict');
            }
            $current = $this->current($expected);
            $export = $this->listings->attach($current, $this->validator->check($current));
            $this->db->put($key, $this->files->write($path, $export));

            return self::revision($current);
        });
    }

    /** No database changes survive a failed parse, schema check, dependency check or store. */
    public function import(bool $changedOnly = false, ?string $expected = null): string
    {
        return $this->db->transaction(function () use ($changedOnly, $expected) {
            if (null !== $expected) {
                $this->current($expected);
            }
            $path = $this->files->path($this->settings->values());
            $raw = $this->files->read($path);
            $key = 'export.' . hash('sha256', $path);
            $digest = hash('sha256', $raw);
            if ($changedOnly && $digest === $this->db->get($key)) {
                return 'unchanged';
            }
            $candidate = ExchangeFiles::decode($raw, str_ends_with($path, '.json'));
            $this->validator->check($candidate);
            $this->store->save($candidate);
            $this->db->put($key, $digest);

            return self::revision($candidate);
        });
    }

    /** Validate a configured path before enabling automatic exports or periodic imports. */
    public function validatePath(): void
    {
        $values = $this->settings->values();
        if ($values['ASTERISM_EXPORT_DIR'] || $values['ASTERISM_AUTO_EXPORT'] || $values['ASTERISM_WATCH_SECONDS']) {
            $path = $this->files->path($values);
            if ('1' === $values['ASTERISM_AUTO_EXPORT'] && !file_exists($path)) {
                $this->export(false);
            }
        }
    }

    /** Reject a stale editor before reading or publishing a replacement. */
    private function current(?string $expected): \stdClass
    {
        $current = $this->loader->definitions();
        if (null !== $expected && $expected !== self::revision($current)) {
            throw new \DomainException('conflict');
        }

        return $current;
    }

    /** A content digest also protects against concurrent browser edits. */
    public static function revision(\stdClass $doc): string
    {
        return hash('sha256', DefinitionStore::json($doc));
    }
}
