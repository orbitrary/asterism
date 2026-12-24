<?php

declare(strict_types=1);

namespace App\Tests\OAuth;

use App\OAuth\OAuthFailure;
use App\OAuth\Parameters;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Check the raw input used by consent, callback and OAuth token requests. */
final class ParametersTest extends TestCase
{
    /** Preserve literal plus signs and decode UTF-8 once. */
    public function testEncoding(): void
    {
        $raw = 'state=a%2Bb%2520&username=%C3%A4+Bob&code=a%26b%3Dc';
        $params = ['state' => 'a+b%20', 'username' => 'ä Bob', 'code' => 'a&b=c'];
        self::assertSame($params, Parameters::read(new Request(server: ['QUERY_STRING' => $raw])));
        self::assertSame($params, Parameters::read($this->post($raw)));
    }

    /** Do not use the already-normalized parameter bag, which loses duplicate keys. */
    public function testMalformedInput(): void
    {
        foreach (
            [
                $this->post('client_id=a&client_id=b'),
                $this->post('state=ok', 'state=other'),
                $this->post('state=%2'),
                $this->post('state=%FF'),
                $this->post('state[]=bad'),
                $this->post('state=%00'),
                $this->post(str_repeat('x', 32769)),
                $this->post(implode('&', array_map(fn ($n) => 'p' . $n . '=x', range(1, 33)))),
                new Request(server: ['QUERY_STRING' => 'state=one&%73tate=two']),
                new Request(server: ['QUERY_STRING' => 'x=1'], content: 'x=2'),
                new Request(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], content: '{}'),
            ] as $request
        ) {
            try {
                Parameters::read($request);
                self::fail('Expected invalid_request.');
            } catch (OAuthFailure $error) {
                self::assertSame('invalid_request', $error->getMessage());
            }
        }
    }

    /** Include a charset parameter just as an HTTP client may do. */
    private function post(string $body, string $query = ''): Request
    {
        return new Request(server: [
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=UTF-8',
            'QUERY_STRING' => $query,
        ], content: $body);
    }
}
