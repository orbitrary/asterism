<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use cebe\openapi\Reader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** Check the offline examples without a web server or real credentials. */
final class UpstreamsTest extends TestCase
{
    /** Verify pagination, schema parsing and clock control. */
    public function testOfflineProtocols(): void
    {
        $clock = new MockClock('2026-01-01T00:00:00Z');
        $client = (new Upstreams($clock))->client();
        $spec = $client->request('GET', 'https://weather.example.org/openapi.json')->getContent();
        self::assertTrue(Reader::readFromJson($spec)->validate());
        $clock->sleep(60);
        $identity = $client->request('GET', 'https://id.example.org/userinfo')->toArray();
        self::assertSame(1767225660, $identity['updated_at']);

        $params = ['id' => 1, 'method' => 'tools/list', 'jsonrpc' => '2.0'];
        $first = $client->request('POST', 'https://git.example.org/mcp', ['json' => $params])->toArray();
        $params['params']['cursor'] = $first['result']['nextCursor'];
        $second = $client->request('POST', 'https://git.example.org/mcp', ['json' => $params])->toArray();
        self::assertSame('create_issue', $second['result']['tools'][0]['name']);
        self::assertArrayNotHasKey('nextCursor', $second['result']);
    }
}
