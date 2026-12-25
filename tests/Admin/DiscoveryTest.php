<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Admin\ExchangeFiles;
use App\Command\DiscoverCommand;
use App\Tests\Fixtures\PortalCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Manual publication is distinct from validation, editing and read-only inventory requests. */
final class DiscoveryTest extends PortalCase
{
    private const API = <<<'YAML'
        openapi: 3.0.3
        info: {title: Test, version: '1'}
        paths:
          /report/{id}:
            get:
              operationId: read
              summary: Find a report
              parameters:
                - {name: id, in: path, required: true, schema: {type: string}}
              responses: {'200': {description: OK}}
        YAML;
    private const SERVICE = [
        'id' => 'api', 'prefix' => 'rp', 'name' => 'Reports', 'type' => 'openapi',
        'server' => 'https://reports.example.org/v1', 'access' => 'permit',
    ];

    #[TestWith(['yaml'])]
    #[TestWith(['json'])]
    public function testUploadAndPermissionEdits(string $format): void
    {
        $owner = $this->signIn();
        $this->action('settings.update', [
            'ASTERISM_AUTO_EXPORT' => '1', 'ASTERISM_EXPORT_DIR' => '.', 'ASTERISM_EXPORT_FORMAT' => $format,
        ]);
        $path = $this->root . '/asterism.' . $format;
        $token = $this->accounts->key($owner);
        $form = $this->get('/admin/connections?edit=');
        $file = $this->root . '/spec.yaml';
        file_put_contents($file, self::API);
        $this->client->request('POST', self::ORIGIN . '/admin/connections?edit=', self::SERVICE + [
            'action' => 'connections.save', 'scope' => 'shared',
            'revision' => $this->action('definitions.show')['revision'],
            'csrf' => $form->filterXPath('//input[@name="csrf"]')->first()->attr('value'),
        ], ['specification' => new UploadedFile($file, 'uploaded.yaml', test: true)]);
        self::assertResponseRedirects('/admin/connections', 303);
        $edit = $this->get('/admin/connections?edit=api');
        self::assertCount(1, $edit->filterXPath('//input[@name="clear_specification"]'));
        self::assertSame([], $this->action('tools.list')['tools']);
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/list', ['service' => 'api'], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ]);
        self::assertResponseStatusCodeSame(503);
        self::assertStringContainsString('discovery_required', $this->client->getResponse()->getContent());
        $this->post('/admin/connections', ['action' => 'discover', 'connection' => 'api']);
        self::assertResponseRedirects('/admin/connections', 303);
        self::assertSame(0, $this->upstream->getRequestsCount());
        $this->upstream->setResponseFactory($response = new JsonMockResponse(['title' => 'Report']));
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/tools/rp_read', ['id' => 'a b'], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('https://reports.example.org/v1/report/a%20b', $response->getRequestUrl());
        $doc = ExchangeFiles::decode(file_get_contents($path));
        self::assertSame(self::API, $doc->specifications->api);
        self::assertSame('read', $doc->catalog->tools->api[0]->name);
        self::assertSame(['id'], $doc->catalog->tools->api[0]->mapping->pathParameters);
        self::assertSame('unchanged', $this->action('sync.check')['revision']);
        $this->action('sync.import');
        $this->action('permissions.set', ['connection' => 'api', 'name' => 'read', 'access' => 'hold']);
        self::assertSame('hold', $this->action('tools.list')['tools'][0]['access']);
        $doc->catalog->tools->api[0]->name = 'forged';
        $this->expectExceptionMessage('readonly_catalog');
        $this->action('definitions.replace', ['definition' => $doc]);
    }

    #[TestWith(['personal'])]
    #[TestWith(['shared'])]
    public function testCliPublicationAndPrivateScope(string $scope): void
    {
        $owner = $this->signIn();
        $this->action('settings.update', ['ASTERISM_AUTO_EXPORT' => '1', 'ASTERISM_EXPORT_DIR' => '.']);
        $this->action('connections.save', ['definition' => (object) (self::SERVICE + [
            'specs' => 'https://reports.example.org/v1/docs/spec',
            'discovery' => (object) ['scope' => $scope, 'interval' => 1],
        ])]);
        $this->upstream->setResponseFactory($response = new MockResponse(self::API));
        $this->get('/admin/tools');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->upstream->getRequestsCount());
        $command = new CommandTester(self::getContainer()->get(DiscoverCommand::class));
        $result = $command->run(['service' => 'api', '--user' => $owner->id, '--report' => true]);
        self::assertSame(0, $result->statusCode, $result->getOutput());
        self::assertSame('https://reports.example.org/v1/docs/spec', $response->getRequestUrl());
        $items = $this->action('tools.list', ['user' => $owner->id, 'connection' => 'api'])['tools'];
        self::assertSame('rp_read', $items[0]['qualified']);
        self::assertCount('shared' === $scope ? 1 : 0, $this->action('tools.list')['tools']);
        self::assertSame(1, $this->upstream->getRequestsCount());
        $file = ExchangeFiles::decode(file_get_contents($this->root . '/asterism.yaml'));
        self::assertSame('shared' === $scope, isset($file->catalog->tools->api));
    }

    /** Reuse the matching remote snapshot for validation, without rediscovering a changed definition. */
    public function testImportDoesNotPublishConflictingRemoteSelectors(): void
    {
        $this->action('connections.save', ['definition' => (object) self::SERVICE]);
        $this->upstream->setResponseFactory(new MockResponse(self::API));
        $this->action('discover', ['connection' => 'api']);
        $current = $this->action('definitions.show');
        $doc = $current['definition'];
        $doc->connections[0]->tools = [(object) ['match' => 'read*'], (object) ['name' => 'read']];
        try {
            $this->action('definitions.replace', ['definition' => $doc]);
            self::fail('Incompatible selectors must leave the published definition intact.');
        } catch (\DomainException $error) {
            self::assertSame('invalid_definition', $error->getMessage());
        }
        self::assertSame($current['revision'], $this->action('definitions.show')['revision']);
        self::assertSame('rp_read', $this->action('tools.list')['tools'][0]['qualified']);
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    public function testPersonalInventoryCanBeSelectedExplicitly(): void
    {
        $this->signIn();
        $new = $this->action('users.create', ['email' => 'reviewer@example.org'])['user'];
        $this->action('users.assign', ['id' => $new['id'], 'role' => 'user']);
        $this->action('connections.save', ['definition' => (object) (self::SERVICE + [
            'discovery' => (object) ['scope' => 'personal'],
        ]), 'specification' => self::API]);
        $this->post('/admin/connections', ['action' => 'discover', 'connection' => 'api', 'user' => $new['id']]);
        self::assertResponseRedirects('/admin/connections', 303);
        self::assertStringNotContainsString('rp_read', $this->get('/admin/tools')->text());
        $page = $this->get('/admin/tools?connection=api&user=' . $new['id']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rp_read', $page->text());
        self::assertSame($new['id'], $page->filterXPath('//select[@name="user"]/option[@selected]')->attr('value'));
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    public function testUnselectedToolRequiresAnExplicitSelection(): void
    {
        $this->signIn();
        $this->action('connections.save', ['definition' => (object) (self::SERVICE + [
            'tools' => [(object) ['match' => 'other_*']],
        ]), 'specification' => self::API]);
        $this->action('discover', ['connection' => 'api']);
        self::assertSame('unselected', $this->action('tools.list')['tools'][0]['issue']);
        $input = ['connection' => 'api', 'name' => 'read', 'access' => 'confirm'];
        try {
            $this->action('permissions.set', $input);
            self::fail('A rule changed which selectors are active.');
        } catch (\DomainException $error) {
            self::assertSame('unselected', $error->getMessage());
        }
        $this->post('/admin/tools', $input + [
            'action' => 'permissions.set', 'select' => '1', 'revision' => $this->action('definitions.show')['revision'],
        ]);
        self::assertResponseRedirects('/admin/tools', 303);
        $row = $this->action('tools.list')['tools'][0];
        self::assertNull($row['issue']);
        self::assertSame('confirm', $row['access']);
        self::assertSame(['id'], $row['parameters']);
        $options = $this->get('/admin/workflows?edit=')->filterXPath('//option[@value="rp_read"]');
        self::assertSame('["id"]', $options->attr('data-parameters'));
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    public function testBrokenSpecAndUntrustedCredentialsAreRejected(): void
    {
        $this->action('connections.save', ['definition' => (object) self::SERVICE, 'specification' => self::API]);
        $revision = $this->action('definitions.show')['revision'];
        $auth = (object) ['type' => 'bearer', 'credentials' => '%env(APP_SECRET)%'];
        foreach (
            [
            ['definition' => (object) self::SERVICE, 'specification' => 'not a specification'],
            ['definition' => (object) (self::SERVICE + ['auth' => $auth])],
            ['definition' => (object) (self::SERVICE + ['specs' => 'https://elsewhere.example.org/schema'])],
            ['definition' => (object) (self::SERVICE + ['specs' => 'private.yaml']), 'specification' => null],
            ] as $invalid
        ) {
            try {
                $this->action('connections.save', $invalid);
                self::fail('An invalid source was accepted.');
            } catch (\DomainException $error) {
                self::assertSame('invalid_definition', $error->getMessage());
                self::assertSame($revision, $this->action('definitions.show')['revision']);
            }
        }
        self::assertSame(0, $this->upstream->getRequestsCount());
    }
}
