<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use cebe\openapi\Reader;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;

/** Compare disclosure of confirmation requirements using the actual SDK and an independent OpenAPI reader. */
final class ConfirmationDiscoveryTest extends WebTestCase
{
    private const PROFILE = <<<'YAML'
        settings:
          public_url: https://gateway.example.org
          assistant: {enabled: true, model: test, endpoint: https://assistant.example.org}
        users:
          - {id: alex, username: alex, groups: [editors], token_hash: '%env(TEST_EDITOR_HASH)%'}
        connections:
          - id: website
            prefix: web
            name: Website
            type: http
            server: https://website.example.org
            state: confirm
            tools:
              - {name: release, description: Publish, method: POST, path: /publish, permit: [editors]}
              - {name: pending, description: Pending, method: POST, path: /hold, policy: permit, state: hold}
              - {name: private, description: Private, method: POST, path: /delete, policy: hidden}
        tools:
          - name: deploy
            prefix: pub
            description: Publish the website
            policy: confirm
            steps: [{id: submit, tool: web_release}]
        YAML;

    private string $directory;
    private KernelBrowser $client;
    private MockHttpClient $http;

    /** Install a synthetic operator profile and prevent live requests to the website and assistant. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->dumpFile($this->directory . '/main.yaml', self::PROFILE);
        $key = bin2hex(random_bytes(20));
        $_SERVER['TEST_EDITOR_HASH'] = hash('sha256', $key);
        $this->client = self::createClient([], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        $this->client->disableReboot();
        $files = new YamlFiles($this->directory, new ArrayAdapter());
        $vault = new Vault($this->directory . '/vault', base64_encode(random_bytes(32)));
        self::getContainer()->set(ConfigLoader::class, new ConfigLoader($files, 'main.yaml', $vault));
        self::getContainer()->set('asterism.upstream_client', $this->http = new MockHttpClient());
    }

    /** Discard synthetic identity and configuration. */
    protected function tearDown(): void
    {
        unset($_SERVER['TEST_EDITOR_HASH']);
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    /** Discovery and help keep the published operation visible and convey its user approval requirement. */
    public function testPublication(): void
    {
        $this->client->jsonRequest('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $tools = array_column($data['result']['tools'], null, 'name');
        self::assertArrayNotHasKey('web_release', $tools);
        self::assertTrue($tools['pub_deploy']['_meta']['asterism/confirmationRequired']);
        self::assertSame('Publish the website', $tools['pub_deploy']['description']);
        $recommendation = $tools['ask']['outputSchema']['properties']['recommendations']['items'];
        self::assertContains('confirm', $recommendation['properties']['access']['enum']);
        $this->client->jsonRequest('POST', '/api/help', ['tool' => 'pub_deploy']);
        self::assertResponseIsSuccessful();
        $details = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('confirm', $details['access']);
        self::assertStringContainsString('confirmation', $details['reason']);
        self::assertEquals($tools['pub_deploy']['inputSchema'], $details['inputSchema']);
        self::assertSame(0, $this->http->getRequestsCount());
    }

    /** Removing the last confirmation rule restores the original compact document on the next request. */
    public function testDisable(): void
    {
        $profile = str_replace(['state: confirm', 'policy: confirm'], ['state: hold', 'policy: permit'], self::PROFILE);
        (new Filesystem())->dumpFile($this->directory . '/main.yaml', $profile);
        $this->client->request('GET', '/openapi.json?mode=compact');
        self::assertResponseIsSuccessful();
        $spec = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['securitySchemes'], array_keys($spec['components']));
        self::assertStringNotContainsString('confirmation', json_encode($spec['paths'], JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey(403, $spec['paths']['/api/call']['post']['responses']);
    }

    /** Full and compact discovery share one response definition even for large catalogs. */
    public function testOpenApi(): void
    {
        foreach (['compact', 'full'] as $mode) {
            $this->client->request('GET', '/openapi.json?mode=' . $mode);
            self::assertResponseIsSuccessful();
            $json = $this->client->getResponse()->getContent();
            self::assertTrue(Reader::readFromJson($json)->validate());
            $spec = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $paths = $spec['paths'];
            $response = $spec['components']['responses']['Forbidden']['content']['application/json']['schema'];
            $reference = '#/components/schemas/Confirmation';
            self::assertSame($reference, $response['properties']['confirmation']['$ref']);
            self::assertArrayHasKey('code', $spec['components']['schemas']['Confirmation']['properties']);
            self::assertTrue($paths['/api/tools/pub_deploy']['post']['x-confirmation-required']);
            foreach (['/api/call', '/api/tools/pub_deploy'] as $path) {
                $responses = $paths[$path]['post']['responses'];
                self::assertSame('#/components/responses/Forbidden', $responses[403]['$ref']);
                $progress = $responses[424]['content']['application/json']['schema']['properties'];
                self::assertSame($reference, $progress['confirmation']['$ref']);
            }
            self::assertArrayNotHasKey('/api/tools/web_private', $paths);
            self::assertArrayNotHasKey('/api/tools/web_pending', $paths);
            if ('full' === $mode) {
                self::assertTrue($paths['/api/tools/web_release']['post']['x-confirmation-required']);
                self::assertSame(['web_pending'], array_column($spec['x-held-tools'], 'name'));
            }
        }
        self::assertSame(0, $this->http->getRequestsCount());
    }
}
