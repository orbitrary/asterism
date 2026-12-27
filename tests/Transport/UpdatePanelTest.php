<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\BrowserPage;
use App\Tests\Fixtures\TemporaryDirectory;
use App\Version;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Exercise the public update panel through Symfony without connecting to a live release service. */
#[BackupGlobals(true)]
final class UpdatePanelTest extends WebTestCase
{
    private const DOWNLOAD = 'https://docs.example.org/download?a=1&b=2';
    private MockHttpClient $http;
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-releases-');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove($this->directory);
    }

    /** Probes stay local. Even in the test environment, a missing channel selects stable releases. */
    #[WithEnvironmentVariable('ASTERISM_UPDATE_CHANNEL')]
    public function testPublicPage(): void
    {
        unset($_SERVER['ASTERISM_UPDATE_CHANNEL']);
        $client = $this->browser();
        foreach (['/healthz', '/readyz'] as $probe) {
            $client->request('GET', $probe);
            self::assertResponseIsSuccessful();
        }
        self::assertSame(0, $this->http->getRequestsCount());

        $page = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($client);
        $notes = $page->filterXPath('//section[@class="updates"]//details');
        self::assertCount(1, $notes->filterXPath('//details[not(@open)]/summary'));
        self::assertSame(['91.0.0', '90.0.0'], $page->filterXPath('//details//h3')->extract(['_text']));
        self::assertSame([self::DOWNLOAD], $page->filterXPath('//section//a')->extract(['href']));
        self::assertCount(1, $page->filterXPath('//details//li/strong'));
        self::assertCount(0, $notes->filterXPath('//*[self::script or self::img or self::a or self::form]'));
        self::assertStringNotContainsString('Private beta', $page->text());
        self::assertStringContainsString('Ready', $page->text());
        self::assertStringContainsString('Asterism v' . Version::current(), $page->text());
        self::assertStringNotContainsString('internal-reference', $page->text());

        $page = $client->submit($page->selectButton('Check again')->form());
        self::assertCount(1, $page->filterXPath('//section[@class="updates"]//details'));
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** The footer rechecks the feed immediately. Regular page loads reuse the new result. */
    public function testVersionButton(): void
    {
        $_ENV['ASTERISM_UPDATE_CHANNEL'] = 'beta';
        $client = $this->browser();
        $page = $client->request('GET', '/');
        self::assertCount(1, $page->filterXPath('//section[@class="updates"]//details'));
        self::assertCount(1, $page->filterXPath('//footer//button[@title="Click to check for updates"]'));

        $this->http->setResponseFactory(new MockResponse('{"schema":1,"projects":{}}'));
        $button = $page->selectButton('Asterism v' . Version::current())->form();
        self::assertSame('POST', $button->getMethod());
        $page = $client->submit($button);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filterXPath('//section[@class="updates"]//details'));
        self::assertStringContainsString('No updates available', $page->text());
        self::assertSame(2, $this->http->getRequestsCount());

        $client->submit($button);
        $page = $client->request('GET', '/');
        self::assertStringNotContainsString('No updates available', $page->text());
        self::assertCount(0, $page->filterXPath('//section[@class="updates"]//details'));
        self::assertSame(2, $this->http->getRequestsCount());
    }

    /** A failed manual check must not imply the installation is current or expose diagnostics. */
    public function testManualFailure(): void
    {
        $_ENV['ASTERISM_UPDATE_CHANNEL'] = 'beta';
        $client = $this->browser();
        $page = $client->request('GET', '/');
        $this->http->setResponseFactory(new MockResponse('Private diagnostic', ['http_code' => 503]));
        $page = $client->submit($page->selectButton('Asterism v' . Version::current())->form());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Update check unavailable', $page->text());
        self::assertStringContainsString('Private beta', $page->text());
        self::assertStringContainsString('Ready', $page->text());
        self::assertStringNotContainsString('Private diagnostic', $page->text());
        self::assertStringNotContainsString('No updates available', $page->text());
    }

    /** A direct POST cannot override a disabled feed. */
    public function testDisabled(): void
    {
        (new Filesystem())->dumpFile($this->directory . '/disabled.yaml', 'settings: {updates: {enabled: false}}');
        $client = $this->browser($this->directory, 'disabled.yaml');
        $page = $client->request('POST', '/', ['check' => 'updates']);
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($client);
        self::assertStringContainsString('Ready', $page->text());
        self::assertCount(0, $page->filterXPath('//footer//button'));
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** A separate channel can select a release before its optional landing page exists. */
    public function testChannelOverride(): void
    {
        $_ENV['ASTERISM_UPDATE_CHANNEL'] = 'beta';
        $page = $this->browser()->request('GET', '/');
        self::assertSame(['92.0.0'], $page->filterXPath('//details//h3')->extract(['_text']));
        self::assertStringContainsString('Private beta', $page->text());
        self::assertCount(0, $page->filterXPath('//section//a'));
    }

    /** Never borrow a release from another channel. */
    public function testNoChannel(): void
    {
        $_ENV['ASTERISM_UPDATE_CHANNEL'] = 'prod';
        $page = $this->browser()->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filterXPath('//section[@class="updates"]//details'));
        self::assertSame(1, $this->http->getRequestsCount());
    }

    /** Use a known configuration, empty cache and one simulated public feed per client. */
    private function browser(string $directory = __DIR__ . '/../Fixtures', string $file = 'mcp.yaml'): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $_SERVER['TEST_ALEX_HASH'] = hash('sha256', 'fixture-token');
        $files = new YamlFiles($directory, new ArrayAdapter());
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, $file));
        self::getContainer()->set('cache.app', new FilesystemAdapter(directory: $this->directory));
        $project = ['project' => 'Asterism', 'active' => true, 'latest' => [
            'stable' => [
                'version' => '91.0.0', 'from_version' => '90.0.0', 'download' => self::DOWNLOAD,
                'commit_hash' => 'internal-reference',
                'changelog' => "### 91.0.0\n\n<script>alert(1)</script>\n\n"
                    . "![tracker](/readyz) [fake](javascript:alert(1)) "
                    . "<form></form>\n\n### 90.0.0\n\n- **Earlier** update.",
            ],
            'beta' => ['version' => '92.0.0', 'changelog' => "### 92.0.0\n\nPrivate beta"],
        ]];
        $response = new JsonMockResponse([
            'schema' => 1,
            'projects' => ['release-project' => $project],
        ]);
        self::getContainer()->set('asterism.upstream_client', $this->http = new MockHttpClient([$response]));

        return $client;
    }
}
