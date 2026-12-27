<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\InvalidConfiguration;
use App\Configuration\YamlFiles;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Check workflow contracts and static dependencies without upstream discovery.
 *
 * @phpstan-type Document array{connections: list<array<string, mixed>>, tools?: list<array<string, mixed>>}
 */
final class WorkflowConfigTest extends TestCase
{
    private string $directory;
    private ConfigLoader $loader;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        (new Filesystem())->mkdir($this->directory);
        $this->loader = new ConfigLoader(new YamlFiles($this->directory, new ArrayAdapter()), 'main.yaml');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Included root tools share one synthetic service while retaining their own rules. */
    public function testPublishedAndVirtualTools(): void
    {
        file_put_contents($this->directory . '/main.yaml', <<<'YAML'
            connections:
              - id: internal
                name: Internal
                type: virtual
                prefix: int
                permit: [staff]
                tools: [{file: virtual.yaml}]
              - id: remote
                name: Remote
                type: mcp
                prefix: git
                server: https://git.example.org/mcp
                tools: [{match: 'list_*'}]
            tools:
              - file: root.yaml
              - prefix: pub
                name: inspect
                description: Inspect issues.
                permit: [developers]
                inputSchema:
                  type: object
                  properties:
                    include: {type: boolean}
                    metadata: {type: object, properties: {_request: {type: string}}}
                  additionalProperties: false
                steps:
                  - id: issues
                    tool: int_issues
                    when: {value: '{input.include}', equals: true}
                output: {items: ['{issues.result}', null]}
            YAML);
        file_put_contents($this->directory . '/virtual.yaml', "tools: [{file: nested.yaml}]");
        file_put_contents($this->directory . '/nested.yaml', <<<'YAML'
            tools:
              - name: issues
                description: Issues
                inputSchema: {type: object, properties: {_session: {type: string}}, additionalProperties: false}
                steps:
                  - {id: get, tool: git_list_issues}
                  - {id: fallback, tool: git_list_recent, when: {value: '{get.result}', equals: null}}
            YAML);
        file_put_contents(
            $this->directory . '/root.yaml',
            "tools: [{prefix: pub, name: all, description: All, steps: [{id: get, tool: pub_inspect}]}]"
        );

        $config = $this->loader->load();
        $virtual = $config->connections['internal'];
        self::assertNull($virtual->server);
        self::assertFalse($virtual->published);
        self::assertSame(['staff'], $virtual->policy->permit);
        self::assertSame('git_list_issues', $virtual->tools['int_issues']->workflow->steps[0]->tool);
        self::assertNull($virtual->tools['int_issues']->workflow->steps[1]->when->equals);

        $root = $config->connections['root-pub'];
        self::assertTrue($root->published);
        self::assertSame('Published tools (pub)', $root->name);
        self::assertSame([], $root->policy->permit);
        self::assertSame(['pub_all', 'pub_inspect'], array_keys($root->tools));
        self::assertSame(['type' => 'object', 'additionalProperties' => false], $root->tools['pub_all']->schema);
        $tool = $root->tools['pub_inspect'];
        self::assertSame(['developers'], $tool->policy->permit);
        self::assertTrue($tool->workflow->steps[0]->when->equals);
        self::assertSame(['{issues.result}', null], $tool->workflow->output->items);

        file_put_contents(
            $this->directory . '/nested.yaml',
            "tools: [{name: issues, description: Issues, steps: [{id: get, tool: git_delete}]}]"
        );
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('excluded');
        $this->loader->load();
    }

    /** The depth limit applies equally to subtrees already checked through another entry. */
    public function testMaximumDepth(): void
    {
        $root = self::base();
        $target = 'api_ping';
        foreach (range(1, 4) as $index) {
            $root['tools'][] = self::workflow('step' . $index, $target);
            $target = 'pub_step' . $index;
        }
        file_put_contents($this->directory . '/main.yaml', Yaml::dump($root));
        self::assertCount(4, $this->loader->load()->connections['root-pub']->tools);
        $root['tools'][] = self::workflow('step5', $target);
        file_put_contents($this->directory . '/main.yaml', Yaml::dump($root));
        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage('depth');
        $this->loader->load();
    }

    /**
     * No graph containing an invalid step can be activated.
     *
     * @param Document $root
     */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfig(array $root): void
    {
        file_put_contents($this->directory . '/main.yaml', Yaml::dump($root, 10));
        $this->expectException(InvalidConfiguration::class);
        $this->loader->load();
    }

    /** @return iterable<string, array{Document}> */
    public static function invalidConfigurations(): iterable
    {
        $root = self::base();
        $valid = self::workflow();
        $tool = static fn (array $overrides) => [$root + ['tools' => [$overrides + $valid]]];
        yield 'duplicate operation' => [$root + ['tools' => [$valid, $valid]]];
        yield 'conflicting prefix' => $tool(['prefix' => 'api']);
        yield 'missing prefix' => [$root + ['tools' => [array_diff_key($valid, ['prefix' => true])]]];
        $collision = $root;
        $collision['connections'][0]['id'] = 'root-pub';
        yield 'conflicting synthetic ID' => [$collision + ['tools' => [$valid]]];
        yield 'cycle' => [$root + ['tools' => [self::workflow('one', 'pub_two'), self::workflow('two', 'pub_one')]]];
        yield 'missing target' => $tool(self::workflow(target: 'api_missing'));
        yield 'missing prefix target' => $tool(self::workflow(target: 'bad_ping'));
        yield 'self reference' => $tool(self::workflow(target: 'pub_test'));
        yield 'duplicate step ID' => $tool(['steps' => [...$valid['steps'], ...$valid['steps']]]);
        yield 'reserved step ID' => $tool(['steps' => [['id' => 'input', 'tool' => 'api_ping']]]);
        yield 'empty steps' => $tool(['steps' => []]);
        yield 'too many steps' => $tool(['steps' => array_map(
            static fn ($n) => ['id' => 's' . $n, 'tool' => 'api_ping'],
            range(1, 17)
        )]);
        yield 'null output' => $tool(['output' => null]);
        yield 'non-finite output' => $tool(['output' => ['total' => INF]]);
        yield 'reference before step' => $tool(['steps' => [[
            'id' => 'get',
            'tool' => 'api_ping',
            'arguments' => ['a' => '{get.result}']
        ]]]);
        yield 'undeclared input' => $tool(['output' => '{input.missing}']);
        yield 'literal condition' => $tool(['steps' => [[
            'id' => 'get',
            'tool' => 'api_ping',
            'when' => ['value' => 'text', 'equals' => true]
        ]]]);
        $step = $valid['steps'][0];
        yield 'non-object arguments' => $tool(['steps' => [$step + ['arguments' => ['value']]]]);
        yield 'list condition' => $tool(['steps' => [$step + ['when' => ['value' => '{input}', 'equals' => []]]]]);
        foreach (['_session', '_request'] as $name) {
            yield 'reserved ' . $name => $tool(['inputSchema' => [
                'type' => 'object', 'properties' => [$name => ['type' => 'string']], 'additionalProperties' => false,
            ]]);
        }
        $dynamic = $root;
        $dynamic['connections'][0]['type'] = 'openapi';
        $dynamic['connections'][0]['tools'] = [['name' => 'ping'], ['match' => 'p*']];
        yield 'overlapping selectors' => [$dynamic + ['tools' => [$valid]]];
        $dynamic['connections'][0]['tools'] = [['match' => '[p]ing']];
        yield 'unsupported glob' => [$dynamic + ['tools' => [$valid]]];
        $virtual = ['id' => 'local', 'type' => 'virtual', 'name' => 'Local', 'prefix' => 'loc'];
        $virtual['tools'] = [array_diff_key($valid, ['prefix' => true])];
        foreach (
            [
                'server' => 'https://other.example.org',
                'auth' => ['type' => 'bearer', 'credentials' => '%env(KEY)%']
            ] as $key => $value
        ) {
            yield 'virtual ' . $key => [['connections' => [...$root['connections'], $virtual + [$key => $value]]]];
        }
    }

    /**
     * Provide a known target so malformed definitions cannot fail on missing dependencies.
     *
     * @return array{connections: non-empty-list<array<string, mixed>>}
     */
    private static function base(): array
    {
        return ['connections' => [[
            'id' => 'api', 'prefix' => 'api', 'name' => 'API', 'type' => 'http', 'server' => 'https://api.example.org',
            'tools' => [['name' => 'ping', 'description' => 'Ping', 'method' => 'GET', 'path' => '/ping']],
        ]]];
    }

    /**
     * Build a single-step published operation.
     *
     * @return array{
     *     prefix: string, name: string, description: string, steps: array{array{id: string, tool: string}}
     * }
     */
    private static function workflow(string $name = 'test', string $target = 'api_ping'): array
    {
        return [
            'prefix' => 'pub',
            'name' => $name,
            'description' => 'Test',
            'steps' => [['id' => 'read', 'tool' => $target]]
        ];
    }
}
