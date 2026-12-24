<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Discovery\OpenApi\Importer;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\TestCase;

/** Keep API selectors stable and unambiguous in both document dialects. */
final class ImportedNamesTest extends TestCase
{
    /** Preserve legal names. Disambiguate normalized and shortened IDs independently of document order. */
    public function testStableNames(): void
    {
        $prefix = str_repeat('a', 63);
        $ids = [$prefix, $prefix . '1', $prefix . '2', 'find by id', 'find_by_id', '_lookup'];
        $first = $this->names($ids);
        self::assertCount(count($ids), $first);
        self::assertContains($prefix, $first);
        self::assertContains('find_by_id', $first);
        foreach ($first as $name) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $name);
        }
        self::assertSame($first, $this->names(array_reverse($ids), true));
    }

    /** Generated names can exceed the limit even when no upstream IDs exist. */
    public function testGeneratedNames(): void
    {
        $base = '/' . str_repeat('record/', 10);
        $tools = (new Importer())->parse(json_encode([
            'openapi' => '3.1.0', 'info' => ['title' => 'Demo', 'version' => '1'],
            'paths' => [
                $base . 'left' => ['get' => new \stdClass()],
                $base . 'right' => ['get' => new \stdClass()],
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertCount(2, $tools);
        foreach ($tools as $name => $tool) {
            self::assertStringStartsWith('get_record_', $name);
            self::assertLessThanOrEqual(63, strlen($name));
            self::assertSame('GET', $tool['method']);
        }
    }

    /** A literal ID can collide with a published short name. Never silently reroute an existing selector. */
    public function testCollision(): void
    {
        $id = str_repeat('record', 20);
        $short = $this->names([$id])[0];
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_upstream_catalog');
        $this->names([$short, $id]);
    }

    /** Reject credential echoes before shortening or normalizing the source identifier. */
    public function testCredentialEcho(): void
    {
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_upstream_catalog');
        $this->names([str_repeat('record', 20) . 'synthetic/token']);
    }

    /**
     * @param list<string> $ids
     * @return list<string> Published selectors in discovery order.
     */
    private function names(array $ids, bool $swagger = false): array
    {
        $paths = [];
        foreach ($ids as $i => $id) {
            $paths["/item$i"] = ['get' => ['operationId' => $id, 'responses' => new \stdClass()]];
        }
        $version = $swagger ? ['swagger' => '2.0'] : ['openapi' => '3.0.3'];
        $document = $version + ['info' => ['title' => 'Demo', 'version' => '1'], 'paths' => $paths];

        $tools = (new Importer())->parse(json_encode($document, JSON_THROW_ON_ERROR), 'synthetic/token');

        return array_column($tools, 'name');
    }
}
