<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Tests\Fixtures\PortalCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Publish once as an administrator. Resolve personal credentials only when an authorized user calls a tool. */
final class CatalogAccessTest extends PortalCase
{
    private const API = <<<'YAML'
        openapi: 3.0.3
        info: {title: Reports, version: '1'}
        paths:
          /reports:
            get: {operationId: read, responses: {'200': {description: OK}}}
            post: {operationId: write, responses: {'200': {description: OK}}}
          /review:
            get: {operationId: review, responses: {'200': {description: OK}}}
          /archive:
            get: {operationId: archive, responses: {'200': {description: OK}}}
          /internal:
            get: {operationId: internal, responses: {'200': {description: OK}}}
        YAML;
    private const SERVER = 'https://reports.example.org/v1';

    /** A group change reuses the uploaded catalog but immediately changes both transports and direct calls. */
    public function testUploadedCatalogRespectsCurrentGroupsAndRestrictions(): void
    {
        $this->publish(upload: true);
        $key = $this->reader('reader@example.org');
        $this->assertVisible($key, 'rp_read');
        foreach (['rp_write', 'rp_archive', 'rp_internal'] as $name) {
            self::assertSame(['error' => 'unknown_tool'], $this->request($key, '/api/tools/' . $name, [], 404));
        }
        self::assertSame(['error' => 'tool_on_hold'], $this->request($key, '/api/tools/rp_review', [], 403));
        $reader = $this->accounts->find('email', 'reader@example.org');
        $this->action('users.assign', [
            'id' => $reader->id, 'role' => 'user', 'groups' => ['readers', 'writers', 'restricted'],
        ]);
        $this->assertVisible($key, 'rp_write');
        self::assertSame(['error' => 'unknown_tool'], $this->request($key, '/api/tools/rp_read', [], 404));
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    /** A configured discovery token must never act as a fallback for personal execution. */
    #[TestWith([null])]
    #[TestWith(['discovery-only'])]
    public function testRemoteCatalogSurvivesPersonalCredentialsAndUpstreamRefusals(?string $credential): void
    {
        $this->publish(upload: false, credential: $credential);
        $first = $this->reader('first@example.org');
        $second = $this->reader('second@example.org');
        $this->assertVisible($first, 'rp_read');
        $this->save($first, 'first-personal');
        $missing = $this->request($second, '/api/tools/rp_read', [], 403);
        self::assertSame('credentials_required', $missing['error']);
        self::assertSame('credential_start', $missing['action']);
        self::assertSame(1, $this->upstream->getRequestsCount());

        $this->save($second, 'second-personal');
        $this->upstream->setResponseFactory([
            $ok = new JsonMockResponse(['ok' => true]),
            $denied = new MockResponse('', ['http_code' => 403]),
            $expired = new MockResponse('', ['http_code' => 401]),
        ]);
        self::assertTrue($this->request($first, '/api/tools/rp_read')['result']['ok']);
        self::assertSame(['error' => 'upstream_rejected'], $this->request($second, '/api/tools/rp_read', [], 502));
        $rejected = $this->mcp($first, 'call', ['tool' => 'rp_read', 'arguments' => new \stdClass()]);
        self::assertTrue($rejected['isError']);
        self::assertSame('credentials_rejected', $rejected['structuredContent']['error']);
        self::assertSame('credential_start', $rejected['structuredContent']['action']);
        self::assertAuthorization($ok, 'first-personal');
        self::assertAuthorization($denied, 'second-personal');
        self::assertAuthorization($expired, 'first-personal');
        $this->assertVisible($second, 'rp_read');
        self::assertSame(4, $this->upstream->getRequestsCount());
    }

    /** Legacy personal scope must not bind the operation inventory to the administrator or a selected user. */
    private function publish(bool $upload, ?string $credential = null): void
    {
        $admin = $this->signIn();
        $secret = null === $credential ? [] : ['credential' => $credential];
        $this->action('connections.save', ['definition' => (object) [
            'id' => 'api', 'prefix' => 'rp', 'name' => 'Reports', 'type' => 'openapi', 'server' => self::SERVER,
            'discovery' => (object) ['scope' => 'personal'],
            'auth' => (object) ['type' => 'bearer', 'providers' => [(object) ['type' => 'personal']]],
            'tools' => [
                (object) ['name' => 'read', 'permit' => ['readers'], 'deny' => ['restricted']],
                (object) ['name' => 'write', 'permit' => ['writers']],
                (object) ['name' => 'review', 'access' => 'hold'],
                (object) ['name' => 'archive', 'access' => 'deny'],
                (object) ['name' => 'internal', 'access' => 'hidden'],
            ],
        ], 'specification' => $upload ? self::API : null] + $secret);
        if (!$upload) {
            $this->save($this->accounts->key($admin), 'administrator-personal');
        }
        $this->upstream->setResponseFactory($spec = new MockResponse(self::API));
        $this->post('/admin/connections', ['action' => 'discover', 'connection' => 'api']);
        self::assertResponseRedirects('/admin/connections', 303);
        if (!$upload) {
            self::assertSame(self::SERVER . '/openapi.json', $spec->getRequestUrl());
            $expected = null === $credential ? [] : ['Authorization: Bearer ' . $credential];
            self::assertSame($expected, $spec->getRequestOptions()['normalized_headers']['authorization'] ?? []);
        }
        $inventory = $this->action('tools.list', ['connection' => 'api'])['tools'];
        self::assertSame(['archive', 'internal', 'read', 'review', 'write'], array_column($inventory, 'name'));
        self::assertSame($upload ? 0 : 1, $this->upstream->getRequestsCount());
    }

    /** Issue a managed gateway key after publication, without a personal credential. */
    private function reader(string $email): string
    {
        $id = $this->action('users.create', ['email' => $email])['user']['id'];
        $this->action('users.assign', ['id' => $id, 'role' => 'user', 'groups' => ['readers']]);

        return $this->accounts->key($this->accounts->require($id));
    }

    /** The MCP list and direct API expose the same operations. A held tool has no OpenAPI call path. */
    private function assertVisible(string $key, string $tool): void
    {
        $args = ['service' => 'api'];
        $list = $this->request($key, '/api/list', $args);
        self::assertSame($list, $this->mcp($key, 'list', $args)['structuredContent']);
        self::assertSame(2, $list['total']);
        self::assertEquals([$tool => 'permit', 'rp_review' => 'hold'], array_column($list['items'], 'access', 'name'));
        $this->client->request('GET', self::ORIGIN . '/openapi.json', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $key,
        ]);
        self::assertResponseIsSuccessful();
        $document = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $document['x-unavailable']);
        self::assertSame(['rp_review'], array_column($document['x-held-tools'], 'name'));
        $paths = preg_grep('~^/api/tools/~', array_keys($document['paths']));
        self::assertSame(['/api/tools/' . $tool], array_values($paths));
    }

    /** Bind a personal upstream token to a specific managed account using its gateway key. */
    private function save(string $key, string $token): void
    {
        $grant = $this->request($key, '/api/user', ['service' => 'api', 'action' => 'credential_start']);
        $form = $this->get('/credentials')->filterXPath('//form')->form();
        $this->client->submit($form, [
            'service' => 'api', 'code' => $grant['code'], 'key' => $key, 'token' => $token,
        ], ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertResponseIsSuccessful();
    }

    /** Only the caller's own service token may reach the reports endpoint. */
    private static function assertAuthorization(MockResponse $response, string $token): void
    {
        self::assertSame(self::SERVER . '/reports', $response->getRequestUrl());
        $headers = $response->getRequestOptions()['normalized_headers'];
        self::assertSame(['Authorization: Bearer ' . $token], $headers['authorization']);
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function mcp(string $key, string $name, array $args): array
    {
        return $this->request($key, '/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $args],
        ])['result'];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function request(string $key, string $path, array $input = [], int $status = 200): array
    {
        $this->client->request('POST', self::ORIGIN . $path, server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $key, 'CONTENT_TYPE' => 'application/json',
        ], content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame($status);

        return json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
