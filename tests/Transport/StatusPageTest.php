<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\BrowserPage;
use App\Version;
use PHPUnit\Framework\Attributes\BackupGlobals;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The public page must report only local readiness, even during configuration errors. */
final class StatusPageTest extends WebTestCase
{
    /** A plain HTML form checks the current configuration without credentials or discovery. */
    #[BackupGlobals(true)]
    public function testPublicCheckAndRefresh(): void
    {
        $_ENV['ASTERISM_UPDATE_CHANNEL'] = 'rc1';
        $client = self::createClient();
        $client->disableReboot();
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'mcp.yaml'));
        self::getContainer()->set('cache.app', new ArrayAdapter());
        $feed = new MockResponse('Unavailable', ['http_code' => 503]);
        self::getContainer()->set('asterism.upstream_client', $upstream = new MockHttpClient([$feed]));
        self::getContainer()->set('clock', $clock = new MockClock('2026-01-02T10:20:30+01:00'));
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', 'fixture-token');

        try {
            $page = $client->request('GET', '/');
            self::assertResponseIsSuccessful();
            self::assertSafePage($client, 'Ready', '09:20:30');
            $version = Version::current();
            self::assertSame(
                "https://docs.aavion.dev/versions.json?check=Asterism__v$version-rc1",
                $feed->getRequestUrl(),
            );
            self::assertCount(0, $page->filterXPath('//section[@class="updates"]//details'));
            self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
            self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');

            $_SERVER['TEST_ALEX_HASH'] = 'invalid-secret';
            $clock->sleep(86405);
            $client->submit($page->selectButton('Check again')->form());
            self::assertResponseIsSuccessful();
            self::assertSafePage($client, 'Unavailable', '09:20:35');
            self::assertCount(0, $client->getCrawler()->filterXPath('//footer//button'));
            $client->request('GET', '/readyz');
            self::assertResponseStatusCodeSame(503);
            self::assertSame(1, $upstream->getRequestsCount());
        } finally {
            unset($_SERVER['TEST_ALEX_HASH']);
        }
    }

    /** No private input, raw exception or template marker belongs in the response. */
    private static function assertSafePage(KernelBrowser $client, string $status, string $time): void
    {
        BrowserPage::assertLayout($client);
        $html = $client->getResponse()->getContent();
        self::assertStringContainsString('>' . $status . '<', $html);
        self::assertStringContainsString($time . ' UTC', $html);
        $privateValues = ['alex', 'git.example.org', 'mcp.yaml', 'TEST_ALEX_HASH', $_SERVER['TEST_ALEX_HASH'], '{{'];
        foreach ($privateValues as $private) {
            self::assertStringNotContainsString($private, $html);
        }
    }
}
