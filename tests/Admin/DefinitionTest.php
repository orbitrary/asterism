<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Admin\ChangeWatcher;
use App\Admin\ExchangeFiles;
use App\Command\AdminCommand;
use App\Command\WatchCommand;
use App\Configuration\ConfigLoader;
use App\Tests\Fixtures\PortalCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** One definitions path for browser forms, service operators and external file editors. */
final class DefinitionTest extends PortalCase
{
    /** A file edit never partially applies, and the next valid file can still be imported. */
    #[TestWith(['yaml'])]
    #[TestWith(['json'])]
    public function testRoundTripAndRollback(string $format): void
    {
        $this->action('settings.update', [
            'ASTERISM_EXPORT_DIR' => 'exchange', 'ASTERISM_EXPORT_FORMAT' => $format,
            'ASTERISM_AUTO_EXPORT' => '1', 'ASTERISM_WATCH_SECONDS' => '30',
        ]);
        $path = $this->root . '/exchange/asterism.' . $format;
        $this->service();
        $revision = $this->action('tools.save', ['definition' => (object) [
            'prefix' => 'wf', 'name' => 'summary', 'description' => 'Get a summary', 'access' => 'confirm',
            'steps' => [(object) ['id' => 'read', 'tool' => 'rp_read']], 'output' => '{read.result}',
        ]])['revision'];
        $file = file_get_contents($path);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame('unchanged', $this->action('sync.check')['revision']);
        self::assertSame($revision, $this->action('sync.import')['revision']);
        self::assertSame(['rp_read', 'wf_summary'], array_column($this->action('tools.list')['tools'], 'qualified'));
        self::assertSame('rp_read', ExchangeFiles::decode($file)->tools[0]->steps[0]->tool);
        $bad = str_replace(['Read a report', 'rp_read'], ['Invalid change', 'wf_summary'], $file);
        file_put_contents($path, $bad);
        $this->reject('sync.import');
        $this->reject('permissions.set', ['connection' => 'api', 'name' => 'read', 'access' => 'hidden'], 'conflict');
        self::assertSame($bad, file_get_contents($path));
        self::assertSame($revision, $this->action('definitions.show')['revision']);
        file_put_contents($path, str_replace('Read a report', 'Updated report', $file));
        self::getContainer()->get(ChangeWatcher::class)->poll();
        $search = $this->action('tools.list', ['connection' => 'api', 'search' => 'updated']);
        self::assertSame('Updated report', $search['tools'][0]['description']);
        $this->reject('connections.delete', ['revision' => $revision, 'connection' => 'api'], 'conflict');
        $this->reject('tools.delete', ['connection' => 'api', 'name' => 'read']);
        $this->action('tools.delete', ['prefix' => 'wf', 'name' => 'summary']);
        $this->action('tools.delete', ['connection' => 'api', 'name' => 'read']);
        $this->action('connections.delete', ['connection' => 'api']);
        self::assertSame([], ExchangeFiles::decode(file_get_contents($path))->connections);
    }

    public function testWatcherSkipsUnchangedFilesAndSurvivesInvalidEdits(): void
    {
        $command = new CommandTester(self::getContainer()->get(WatchCommand::class));
        self::assertSame(0, $command->run(['--once' => true])->statusCode);
        $this->service();
        $this->action('settings.update', [
            'ASTERISM_AUTO_EXPORT' => true, 'ASTERISM_EXPORT_DIR' => 'watched', 'ASTERISM_WATCH_SECONDS' => 60,
        ]);
        $path = $this->root . '/watched/asterism.yaml';
        $original = file_get_contents($path);
        file_put_contents($path, 'tools: broken');
        self::assertSame(1, $command->run(['--once' => true])->statusCode);
        self::assertSame('Read a report', $this->action('tools.list')['tools'][0]['description']);
        $events = $this->action('logs.list', ['category' => 'sync'])['events'];
        self::assertSame('import_failed', $events[0]['event']);
        file_put_contents($path, str_replace('Read a report', 'Next revision', $original));
        self::assertSame(0, $command->run(['--once' => true])->statusCode);
        self::assertSame('Read a report', $this->action('tools.list')['tools'][0]['description']);
        $this->db->put('watch.next', '0');
        self::assertSame(0, $command->run(['--once' => true])->statusCode);
        self::assertSame('Next revision', $this->action('tools.list')['tools'][0]['description']);
        self::assertSame('unchanged', $this->action('sync.check')['revision']);
    }

    public function testCliAndBrowserShareEditsAndPermissions(): void
    {
        $this->signIn();
        $file = $this->root . '/new.yaml';
        file_put_contents($file, <<<'YAML'
            definition:
              id: api
              prefix: rp
              name: Reports
              type: http
              server: https://api.example.org
              access: permit
            YAML);
        $command = new CommandTester(new AdminCommand($this->admin));
        $result = $command->run(['action' => 'connections.save', '--file' => $file]);
        self::assertSame(0, $result->statusCode, $result->getOutput());
        $revision = json_decode($result->getOutput(), flags: JSON_THROW_ON_ERROR)->revision;
        $this->post('/admin/tools?edit=', [
            'action' => 'tools.save', 'kind' => 'http', 'name' => 'read', 'description' => 'Read a report',
            'connection' => 'api', 'access' => 'permit', 'method' => 'GET', 'path' => '/read', 'revision' => $revision,
        ]);
        self::assertResponseRedirects('/admin/tools', 303);
        $page = $this->get('/admin/tools?connection=api');
        self::assertStringContainsString('rp_read', $page->text());
        $this->post('/admin/tools?connection=api', [
            'action' => 'permissions.set', 'name' => 'read', 'connection' => 'api', 'access' => 'hold',
            'revision' => $this->action('definitions.show')['revision'],
        ]);
        self::assertResponseRedirects('/admin/tools?connection=api', 303);
        self::assertSame('hold', $this->action('tools.list')['tools'][0]['access']);
        $this->reject('permissions.set', ['name' => 'read', 'connection' => 'api', 'access' => 'root']);
        $this->reject('definitions.replace', ['definition' => (object) ['users' => []]]);
        $this->reject('settings.update', ['ASTERISM_EXPORT_DIR' => '../outside'], 'sync_failed');
        self::assertFalse(is_dir($this->root . '/outside'));
        self::assertSame('', $this->action('settings.show')['fields']['ASTERISM_EXPORT_DIR']['value']);
    }

    public function testPermissionWithdrawalAppliesToCallsAndSchema(): void
    {
        $owner = $this->signIn();
        $token = $this->accounts->key($owner);
        $this->service();
        $this->upstream->setResponseFactory(new JsonMockResponse(['ok' => true]));
        foreach (['tool:rp_read', 'connection:api'] as $item) {
            $this->post('/account/access', ['action' => 'block', 'item' => $item]);
            self::assertResponseRedirects('/account/access', 303);
            $this->client->request('GET', self::ORIGIN . '/openapi.json', server: [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('rp_read', $this->client->getResponse()->getContent());
            $this->client->jsonRequest('POST', self::ORIGIN . '/api/call', [
                'tool' => 'rp_read', 'arguments' => new \stdClass(),
            ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            self::assertResponseStatusCodeSame(404);
            $this->post('/account/access', ['action' => 'restore', 'item' => $item]);
        }
        self::assertSame(0, $this->upstream->getRequestsCount());
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/call', [
            'tool' => 'rp_read', 'arguments' => new \stdClass(),
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->upstream->getRequestsCount());
    }

    public function testProfileCanBeAdoptedWithoutModifyingTheOriginal(): void
    {
        $file = $this->root . '/gateway.yaml';
        $profile = <<<'YAML'
            connections:
              - {id: cloud, name: Cloud, type: mcp, prefix: cl, server: 'https://api.example.org/mcp'}
            YAML;
        file_put_contents($file, $profile);
        $this->action('definitions.adopt');
        $this->action('permissions.set', ['connection' => 'cloud', 'access' => 'hold']);
        self::assertSame($profile, file_get_contents($file));
        $loader = self::getContainer()->get(ConfigLoader::class);
        self::assertSame('hold', $loader->load()->connections['cloud']->policy->access->value);
        $this->action('definitions.adopt');
        self::assertNull($loader->load()->connections['cloud']->policy->access);
    }

    /** @param array<string,mixed> $input */
    private function reject(string $action, array $input = [], string $reason = 'invalid_definition'): void
    {
        try {
            $this->action($action, $input);
            self::fail('Accepted an invalid update.');
        } catch (\DomainException $error) {
            self::assertSame($reason, $error->getMessage());
        }
    }
}
