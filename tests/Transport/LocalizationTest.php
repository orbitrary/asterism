<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Version;
use PHPUnit\Framework\Attributes\BackupGlobals;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Browser language applies to HTML and never changes the gateway protocol. */
#[BackupGlobals(true)]
final class LocalizationTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';

    /** Pick the closest supported language without starting a session or persisting an automatic choice. */
    public function testLanguageNegotiation(): void
    {
        $client = $this->browser();
        $client->request('GET', '/', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-AT,en;q=0.5']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Language', 'de');
        self::assertSame('de', $client->getCrawler()->filterXPath('//html')->attr('lang'));
        self::assertSame('Bereit', $client->getCrawler()->filterXPath('//div[@role="status"]/strong')->text());
        self::assertResponseNotHasHeader('Set-Cookie');

        foreach (['/', '/?lang=invalid', '/?lang%5B%5D=de'] as $url) {
            $client->request('GET', $url, server: ['HTTP_ACCEPT_LANGUAGE' => 'zz-ZZ']);
            self::assertResponseIsSuccessful();
            self::assertSame('en', $client->getCrawler()->filterXPath('//html')->attr('lang'));
            self::assertResponseNotHasHeader('Set-Cookie');
        }
    }

    /** New catalogues must be reachable without adding another link or updating a hard-coded locale list. */
    public function testLanguageMenuListsEveryCatalogue(): void
    {
        $page = $this->browser()->request('GET', '/');
        $files = glob(dirname(__DIR__, 2) . '/translations/messages.*.yaml');
        self::assertIsArray($files);
        $languages = [];
        foreach ($files as $file) {
            [, $locale] = explode('.', basename($file));
            $languages[] = str_replace('_', '-', $locale);
        }

        $menu = $page->filterXPath('//a[@hreflang]')->extract(['hreflang']);
        self::assertEqualsCanonicalizing($languages, $menu);
        self::assertSame('Deutsch', $page->filterXPath('//a[@hreflang="de"]')->text());
        self::assertSame('English', $page->filterXPath('//a[@hreflang="en"]')->text());
    }

    /** Follow the language links and submit the real footer form with a conflicting browser preference. */
    public function testLanguageChoiceSurvivesManualUpdateCheck(): void
    {
        $client = $this->browser();
        $page = $client->request('GET', '/');
        $page = $client->click($page->filterXPath('//a[@hreflang="de"]')->link());
        self::assertResponseIsSuccessful();
        self::assertBrowserCookieValueSame('ASTERISM_LANG', 'de');
        self::assertSame('de', $client->getCrawler()->filterXPath('//html')->attr('lang'));

        $check = $page->selectButton('Asterism v' . Version::current())->form();
        self::assertSame('POST', $check->getMethod());
        $page = $client->submit($check, serverParameters: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Language', 'de');
        self::assertSame('Bereit', $client->getCrawler()->filterXPath('//div[@role="status"]/strong')->text());
        $feedback = $page->filterXPath('//p[@class="update-feedback"]')->text();
        self::assertStringContainsString('Keine Updates verfügbar', $feedback);
        self::assertStringContainsString('UTC', $feedback);

        $client->click($page->filterXPath('//a[@hreflang="en"]')->link());
        self::assertBrowserCookieValueSame('ASTERISM_LANG', 'en');
        self::assertSame('Ready', $client->getCrawler()->filterXPath('//div[@role="status"]/strong')->text());
    }

    /** A private form honors a status page choice without carrying query data across either endpoint. */
    public function testCredentialFormRespectsTheCookieAndStillRejectsQueryParameters(): void
    {
        $client = $this->browser();
        $client->request('GET', self::ORIGIN . '/?lang=de');
        $page = $client->request('GET', self::ORIGIN . '/credentials', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        self::assertSame('de', $client->getCrawler()->filterXPath('//html')->attr('lang'));
        self::assertSame('Persönliche Zugangsdaten', $page->filterXPath('//h1')->text());
        self::assertSame('Zugangsdaten speichern', $page->filterXPath('//main//form/button')->text());
        $form = $page->filterXPath('//form[@method="post" and @action="/credentials"]');
        self::assertCount(1, $form->filterXPath('//input[@name="csrf"]'));
        self::assertCount(0, $page->filterXPath('//a[contains(@href, "lang=")]'));
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');

        $client->request('GET', self::ORIGIN . '/credentials?lang=en');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('de', $client->getCrawler()->filterXPath('//html')->attr('lang'));
    }

    /** A language hint must leave the public liveness probe session-free and machine-readable. */
    public function testHealthProbeIgnoresLanguageSelection(): void
    {
        $client = self::createClient();
        $client->request('GET', '/healthz?lang=de', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('Set-Cookie');
        self::assertResponseNotHasHeader('Content-Language');
        self::assertJsonStringEqualsJsonString('{"status":"ok"}', (string) $client->getResponse()->getContent());
    }

    /** Use a synthetic HTTPS origin and in-memory services so checks stay offline. */
    private function browser(): KernelBrowser
    {
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', 'fixture-token');
        $client = self::createClient();
        $client->disableReboot();
        $files = new YamlFiles(__DIR__ . '/../Fixtures', new ArrayAdapter());
        $config = new ConfigLoader($files, 'mcp.yaml', defaultUri: self::ORIGIN);
        self::getContainer()->set(ConfigLoader::class, $config);
        self::getContainer()->set('cache.app', new ArrayAdapter());
        $empty = static fn (): JsonMockResponse => new JsonMockResponse(['schema' => 1, 'projects' => (object) []]);
        self::getContainer()->set('asterism.upstream_client', new MockHttpClient($empty));

        return $client;
    }
}
