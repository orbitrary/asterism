<?php

declare(strict_types=1);

namespace App\Tests\Gateway;

use App\Access\Decision;
use App\Access\Policy;
use App\Catalog\Connection;
use App\Catalog\Entry;
use App\Catalog\HttpMapping;
use App\Catalog\Operation;
use App\Gateway\HttpExecutor;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Check the final wire request without relying on a live API. */
final class HttpExecutorTest extends TestCase
{
    /** A request may have path, query and JSON body parameters at the same time. */
    public function testPatch(): void
    {
        $response = new JsonMockResponse(['updated' => true]);
        $client = new MockHttpClient($response);
        $input = (object) [
            'id' => 'A + München',
            'active' => false,
            'label' => 'x+y & z=1',
            'body' => (object) ['name' => 'test', 'flags' => [1, 2]],
        ];

        $result = (new HttpExecutor($client))->execute($this->entry('PATCH'), $input);
        self::assertTrue($result['result']->updated);
        self::assertSame(1, $client->getRequestsCount());
        self::assertSame('PATCH', $response->getRequestMethod());
        self::assertSame(
            'https://api.example.org/v1/issues/A%20%2B%20M%C3%BCnchen?active=false&label=x%2By%20%26%20z%3D1',
            $response->getRequestUrl(),
        );
        $options = $response->getRequestOptions();
        self::assertSame('{"name":"test","flags":[1,2]}', $options['body']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertContains('Authorization: Bearer synthetic-token', $options['headers']);
        self::assertSame(0, $options['max_redirects']);
    }

    /** Absent optional parameters must not turn into empty body or query values. */
    #[DataProvider('methods')]
    public function testOmittedBody(string $method): void
    {
        $response = new JsonMockResponse();
        $client = new MockHttpClient($response);
        $input = (object) ['id' => 0, 'active' => true];

        (new HttpExecutor($client))->execute($this->entry($method), $input);
        self::assertSame($method, $response->getRequestMethod());
        self::assertSame('https://api.example.org/v1/issues/0?active=true', $response->getRequestUrl());
        self::assertSame('', $response->getRequestOptions()['body'] ?? '');
        self::assertNotContains('Content-Type: application/json', $response->getRequestOptions()['headers']);
    }

    /** @return iterable<array{string}> */
    public static function methods(): iterable
    {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield [$method];
        }
    }

    /** A present JSON null differs from an omitted body. */
    public function testExplicitNull(): void
    {
        $response = new JsonMockResponse();
        $client = new MockHttpClient($response);
        $input = (object) ['id' => true, 'body' => null];

        (new HttpExecutor($client))->execute($this->entry('PUT'), $input);
        self::assertSame('https://api.example.org/v1/issues/true', $response->getRequestUrl());
        self::assertSame('null', $response->getRequestOptions()['body']);
        self::assertContains('Content-Type: application/json', $response->getRequestOptions()['headers']);
    }

    /**
     * Neither malformed values nor route changes may reach an upstream.
     *
     * @param array{id?: string|int|array{}|null, label?: list<string>} $arguments
     */
    #[DataProvider('invalidArguments')]
    public function testInvalidArguments(array $arguments): void
    {
        $client = new MockHttpClient(new JsonMockResponse());
        try {
            (new HttpExecutor($client))->execute($this->entry('GET'), (object) $arguments);
            self::fail('Expected an invalid argument error.');
        } catch (ToolFailure $error) {
            self::assertSame('invalid_arguments', $error->getMessage());
        }
        self::assertSame(0, $client->getRequestsCount());
    }

    /** @return iterable<array{array{id?: string|int|array{}|null, label?: list<string>}}> */
    public static function invalidArguments(): iterable
    {
        yield [[]];
        yield [['id' => 1, 'label' => ['x']]];
        $ids = [null, [], '', '.', '..', '/', '\\', '?', '#', "\0", "\r", "\n", "\x7f",
            "\u{0085}", '%2e%2e', '%2F', '%252F'];
        foreach ($ids as $id) {
            yield [['id' => $id]];
        }
    }

    /** Model an operation after successful schema and permission checks. */
    private function entry(string $method): Entry
    {
        $policy = new Policy();
        $connection = new Connection('git', 'Git', 'gh', 'https://api.example.org/v1/', $policy, [], 'synthetic-token');
        $mapping = new HttpMapping(['id'], ['active', 'label'], in_array($method, ['POST', 'PUT', 'PATCH'], true));
        $operation = new Operation('gh_issue', 'Issue', [], $policy, 'issue', $method, '/issues/{id}', $mapping);

        return new Entry($connection, $operation, Decision::Permit);
    }
}
