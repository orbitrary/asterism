<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\DiscoveryOptions;
use App\Command\AdminCommand;
use App\Configuration\ConfigLoader;
use App\Tests\Fixtures\PortalCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Per-tool groups must preserve connection vetoes, existing selectors, bindings and alias targets. */
final class ToolGroupTest extends PortalCase
{
    private const API = <<<'YAML'
        openapi: 3.0.3
        info: {title: Test, version: '1'}
        paths:
          /report:
            get: {operationId: read, responses: {'200': {description: OK}}}
          /review:
            get: {operationId: review, responses: {'200': {description: OK}}}
        YAML;

    /** Browser CSV values round-trip without converting a local restriction into a connection-wide rule. */
    public function testFormAndPartialApiChanges(): void
    {
        $key = $this->accounts->key($this->signIn(), true);
        $this->service();
        $path = '/admin/tools?connection=api';
        $this->post($path, [
            'action' => 'permissions.set', 'connection' => 'api', 'name' => 'read', 'access' => 'hold',
            'permit' => 'staff, "cn=Review,dc=example"', 'deny' => 'suspended',
            'revision' => $this->action('definitions.show')['revision'],
        ]);
        self::assertResponseRedirects($path, 303);
        $page = $this->get($path);
        $permit = $page->filterXPath('//details//input[@name="permit"]');
        self::assertSame('staff, "cn=Review,dc=example"', $permit->attr('value'));
        self::assertSame('suspended', $page->filterXPath('//details//input[@name="deny"]')->attr('value'));
        $this->client->jsonRequest('POST', self::ORIGIN . '/api/admin/permissions.set', [
            'connection' => 'api', 'name' => 'read', 'access' => 'permit', 'deny' => [],
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $key]);
        self::assertResponseIsSuccessful();
        $row = $this->action('tools.list')['tools'][0];
        self::assertSame(['staff', 'cn=Review,dc=example'], $row['permit']);
        self::assertSame([], $row['deny']);
        self::assertSame('permit', $row['access']);
        self::assertSame([], $this->connection()->policy->permit);
    }

    /** Root workflows use the same permission editor while retaining their prefix and step definition. */
    public function testPublishedWorkflowViaCli(): void
    {
        $this->service();
        $this->action('tools.save', ['definition' => (object) [
            'name' => 'report', 'prefix' => 'wk', 'description' => 'Read a report',
            'steps' => [(object) ['id' => 'read', 'tool' => 'rp_read']],
        ]]);
        $file = $this->root . '/policy.yaml';
        file_put_contents($file, 'prefix: wk' . "\nname: report\naccess: permit\npermit: [staff]\ndeny: [suspended]");
        $command = new CommandTester(new AdminCommand($this->admin));
        $reply = $command->run(['action' => 'permissions.set', '--file' => $file]);
        self::assertSame(0, $reply->statusCode, $reply->getOutput());
        $workflow = $this->action('definitions.show')['definition']->tools[0];
        self::assertSame('rp_read', $workflow->steps[0]->tool);
        self::assertSame(['staff'], $workflow->permit);
        self::assertSame(['suspended'], $workflow->deny);
    }

    /** A level and group change on a single tool must not turn an open catalog into an allowlist. */
    public function testUnfilteredListing(): void
    {
        $this->catalog([]);
        $input = ['connection' => 'api', 'name' => 'read', 'access' => 'inherit'];
        $this->action('permissions.set', $input + ['permit' => ['reader'], 'deny' => ['suspended']]);
        $service = $this->connection();
        $names = self::getContainer()->get(ConfigLoader::class)->load()->knownGroups;
        self::assertContains('reader', $names);
        self::assertContains('suspended', $names);
        $reader = new Principal('test', 'test', ['reader']);
        self::assertTrue($service->discovery->visible($reader, new Policy(), Decision::Deny));
        $blocked = new Principal('test', 'test', ['reader', 'suspended']);
        self::assertFalse($service->discovery->visible($blocked, new Policy(), Decision::Deny));
        self::assertSame(Decision::Permit, $this->decision($service, 'read', ['reader']));
        self::assertSame(Decision::Deny, $this->decision($service, 'read', ['reader', 'suspended']));
        self::assertSame(Decision::Deny, $this->decision($service, 'read', ['guest']));
        self::assertSame(Decision::Permit, $this->decision($service, 'review', ['guest']));
        $this->action('permissions.set', $input + ['permit' => [], 'deny' => []]);
        self::assertSame(Decision::Permit, $this->decision($this->connection(), 'read', ['guest']));
        $node = $this->action('definitions.show')['definition']->connections[0];
        self::assertFalse(isset($node->discovery->groups));
        self::assertSame([], $node->tools);
    }

    /** Match the service, pattern and tool independently. An alias also requires the target's permissions. */
    public function testPatternAndAlias(): void
    {
        $this->catalog([
            (object) ['match' => 're*', 'permit' => ['staff', 'trainees'], 'deny' => ['guests']],
            (object) ['name' => 'summary', 'alias_of' => 'read', 'description' => 'Summary'],
        ]);
        $this->action('discover', ['connection' => 'api']);
        $this->action('permissions.set', [
            'connection' => 'api', 'access' => 'permit', 'permit' => ['internal'], 'deny' => ['retired'],
        ]);
        $this->action('permissions.set', [
            'connection' => 'api', 'name' => 'read', 'access' => 'hold',
            'permit' => ['reader'], 'deny' => ['suspended'],
        ]);
        $this->action('permissions.set', [
            'connection' => 'api', 'name' => 'summary', 'access' => 'permit', 'permit' => ['summaries'],
        ]);
        $service = $this->connection();
        $grants = ['internal', 'staff', 'reader'];
        self::assertSame(Decision::Hold, $this->decision($service, 'read', $grants));
        self::assertSame(Decision::Deny, $this->decision($service, 'summary', $grants));
        self::assertSame(Decision::Hold, $this->decision($service, 'summary', [...$grants, 'summaries']));
        self::assertSame(Decision::Permit, $this->decision($service, 'review', ['internal', 'trainees']));
        foreach (['retired', 'suspended', 'guests'] as $veto) {
            self::assertSame(Decision::Deny, $this->decision($service, 'summary', [...$grants, 'summaries', $veto]));
        }
        foreach ($grants as $missing) {
            self::assertSame(Decision::Deny, $this->decision($service, 'read', array_diff($grants, [$missing])));
        }
        $rows = array_column($this->action('tools.list')['tools'], null, 'qualified');
        self::assertSame(['reader'], $rows['rp_read']['permit']);
        self::assertSame(['suspended'], $rows['rp_read']['deny']);
        self::assertSame([], $rows['rp_review']['permit']);
        self::assertSame(['summaries'], $rows['rp_summary']['permit']);
    }

    /** A local grant on the selected operation cannot lift a forced state on the entire pattern. */
    public function testWildcardCaps(): void
    {
        $caller = new Principal('test', 'test', ['staff']);
        foreach ([Decision::Hidden, Decision::Deny, Decision::Hold, Decision::Confirm] as $limit) {
            $rule = DiscoveryOptions::fromConfig((object) [
                'tools' => [(object) ['match' => 're*', 'access' => $limit->value]],
                'discovery' => (object) [
                    'access' => (object) ['read' => 'permit'],
                    'groups' => (object) ['read' => (object) ['permit' => ['staff']]],
                ],
            ])->select('read');
            self::assertSame($limit, (new Policy())->decide($caller, Decision::Deny, $rule));
        }
    }

    /** A pattern in a name field cannot replace group requirements on all matching operations. */
    public function testToolEditCannotOverwriteAnEntirePattern(): void
    {
        $this->catalog([(object) ['match' => 're*', 'deny' => ['blocked']]]);
        $this->expectExceptionMessage('invalid_definition');
        $this->action('permissions.set', ['connection' => 'api', 'name' => 're*', 'access' => 'permit', 'deny' => []]);
    }

    /** A hard override must not become a matching fallback when moving it onto the exact selector. */
    public function testLegacyExactOverrideKeepsItsVeto(): void
    {
        $this->catalog([(object) ['name' => 'read', 'policy' => 'deny']]);
        $doc = $this->action('definitions.show')['definition'];
        $doc->connections[0]->discovery = (object) ['access' => (object) ['read' => 'deny']];
        $this->action('definitions.replace', ['definition' => $doc]);
        $this->action('permissions.set', [
            'connection' => 'api', 'name' => 'read', 'access' => 'deny', 'permit' => ['reader'],
        ]);
        self::assertSame(Decision::Deny, $this->decision($this->connection(), 'read', ['reader']));
    }

    /** Reject malformed group lists, stale per-user filters and the implicit selection of an excluded tool. */
    public function testInvalidUpdatesLeaveThePolicyUntouched(): void
    {
        $this->catalog([(object) ['name' => 'review', 'deny' => ['blocked']]]);
        $target = ['connection' => 'api', 'name' => 'review', 'access' => 'permit'];
        $revision = $this->action('definitions.show')['revision'];
        $invalid = [
            ['permissions.set', $target + ['deny' => 'bad']],
            ['permissions.set', $target + ['deny' => ['']]],
            ['permissions.set', $target + ['permit' => [1]]],
            ['permissions.set', $target + ['permit' => ['group', 'group']]],
            ['permissions.set', ['name' => 'read', 'permit' => ['x']] + $target],
            ['discover', ['connection' => 'api', 'user' => 'old']],
            ['tools.list', ['user' => 'old']],
        ];
        foreach ($invalid as [$action, $fields]) {
            try {
                $this->action($action, $fields);
                self::fail('An invalid update was accepted.');
            } catch (\DomainException $error) {
                self::assertContains($error->getMessage(), ['invalid_definition', 'unselected']);
            }
            self::assertSame($revision, $this->action('definitions.show')['revision']);
        }
        $this->action('permissions.set', ['name' => 'read', 'select' => true, 'permit' => ['x']] + $target);
        $this->action('permissions.set', $target + ['permit' => ['staff']]);
        $nodes = $this->action('definitions.show')['definition']->connections[0]->tools;
        self::assertSame(['staff'], $nodes[0]->permit);
        self::assertSame(['blocked'], $nodes[0]->deny);
        self::assertSame(['x'], $nodes[1]->permit);
    }

    /** @param list<\stdClass> $tools */
    private function catalog(array $tools): void
    {
        $this->action('connections.save', ['definition' => (object) [
            'id' => 'api', 'name' => 'Reports', 'type' => 'openapi', 'prefix' => 'rp',
            'server' => 'https://api.example.org', 'access' => 'permit', 'tools' => $tools,
        ], 'specification' => self::API]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(ConfigLoader::class)->load()->connections['api'];
    }

    /** @param array<array-key,string> $groups */
    private function decision(Connection $connection, string $name, array $groups): Decision
    {
        $rule = $connection->discovery->select($name);
        self::assertNotNull($rule);

        return $connection->policy->decide(new Principal('test', 'test', array_values($groups)), Decision::Deny, $rule);
    }
}
