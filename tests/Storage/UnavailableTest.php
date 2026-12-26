<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Command\ValidateCommand;
use App\Storage\Database;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Storage failures must be safe in probes, browser pages, gateway requests and the console. */
final class UnavailableTest extends WebTestCase
{
    private const MARKER = 'synthetic-unavailable-database';

    public function testInvalidDatabaseFailsClosedWithoutExposingConnectionDetails(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        self::getContainer()->set(Database::class, new Database('', 'unsupported:' . self::MARKER));
        $routes = [
            '/readyz' => 503, '/healthz' => 200, '/' => 200, '/login' => 503,
            '/openapi.json' => 503, '/.well-known/oauth-authorization-server' => 503,
        ];
        foreach ($routes as $route => $status) {
            $client->request('GET', 'https://gateway.example.org' . $route);
            self::assertResponseStatusCodeSame($status);
            self::assertStringNotContainsString(self::MARKER, $client->getResponse()->getContent());
        }
        $command = new CommandTester(self::getContainer()->get(ValidateCommand::class));
        $result = $command->run([]);
        self::assertSame(1, $result->statusCode);
        self::assertStringContainsString('storage', $result->getOutput());
        self::assertStringNotContainsString(self::MARKER, $result->getOutput());
    }
}
