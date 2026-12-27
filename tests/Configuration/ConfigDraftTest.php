<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Access\Decision;
use App\Configuration\ConfigDraft;
use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\YamlFiles;
use App\Gateway\ToolFailure;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/** Move generated YAML through the real loader without sharing files or credentials with the installation. */
final class ConfigDraftTest extends TestCase
{
    private const SERVICE = [
        'id' => 'reports', 'type' => 'http', 'prefix' => 're', 'name' => 'Reports',
        'server' => 'https://reports.example.org',
        'tools' => [['name' => 'one', 'description' => 'One report', 'method' => 'GET', 'path' => '/one']],
    ];

    /** A profile and independent fragments can be moved to another configuration root. */
    public function testRoundTrip(): void
    {
        $profile = $this->draft('profile', [
            'settings' => ['policy' => 'deny', 'config' => ['permit' => ['operators']]],
            'users' => [['id' => 'editor', 'username' => 'editor', 'token_hash' => '%env(TEST_DRAFT_HASH)%']],
            'help' => ["Review each request.\nUse a short title."],
        ]);
        $path = TemporaryDirectory::path();
        $files = new Filesystem();
        $files->dumpFile($path . '/' . $profile['path'], $profile['yaml']);
        $yaml = new YamlFiles($path . '/config', new ArrayAdapter());
        $file = 'asterism/' . $profile['filename'];
        $loader = new ConfigLoader($yaml, $file);
        try {
            $_ENV['TEST_DRAFT_HASH'] = hash('sha256', random_bytes(20));
            self::assertSame('editor', $loader->load()->principal('editor')->id);
            $drafts = [
                ['service', self::SERVICE, null],
                ['tool', ['name' => 'two', 'description' => 'More', 'method' => 'GET', 'path' => '/two'], 'reports'],
                ['tool', [
                    'name' => 'summary', 'prefix' => 'pub', 'description' => 'Overview',
                    'steps' => [['id' => 'first', 'tool' => 're_two']],
                ], null],
            ];
            foreach ($drafts as [$kind, $definition, $service]) {
                $draft = $this->draft($kind, $definition, $service, $yaml->read($file), $loader->load());
                self::assertStringNotContainsString('TEST_DRAFT_HASH', $draft['yaml']);
                self::assertMatchesRegularExpression('#^config/asterism/fragments/[\w.-]+\.yaml$#D', $draft['path']);
                $files->dumpFile($path . '/' . $draft['path'], $draft['yaml']);
            }
            $installed = $loader->load();
            self::assertSame(Decision::Deny, $installed->default);
            self::assertSame(['re_one', 're_two'], array_keys($installed->connections['reports']->tools));
            self::assertArrayHasKey('pub_summary', $installed->connections['root-pub']->tools);
        } finally {
            unset($_ENV['TEST_DRAFT_HASH']);
            $files->remove($path);
        }
    }

    /** Round-trip actual JSON shape. The YAML emitter must not collapse empty maps, lists or string-like numbers. */
    public function testPortableValues(): void
    {
        $fixed = ['empty' => new \stdClass(), 'names' => [], 'year' => '2025', 'text' => 'x: # literal'];
        $data = [
            'id' => 'tasks', 'name' => 'Tasks', 'type' => 'mcp', 'prefix' => 't',
            'server' => 'https://tasks.example.org/mcp',
            'auth' => ['type' => 'bearer', 'credentials' => '%env(T_KEY)%'],
            'tools' => [['name' => 'run', 'fixed' => $fixed, 'expose' => []]],
        ];
        $_ENV['T_KEY'] = 'never-copy-this';
        try {
            $draft = $this->draft('service', $data);
            self::assertStringNotContainsString($_ENV['T_KEY'], $draft['yaml']);
            self::assertStringContainsString('%env(T_KEY)%', $draft['yaml']);
            $parsed = Yaml::parse($draft['yaml'], Yaml::PARSE_OBJECT_FOR_MAP);
            self::assertEquals((object) $fixed, $parsed->connections[0]->tools[0]->fixed);
        } finally {
            unset($_ENV['T_KEY']);
        }
    }

    /** @param array<string, mixed> $definition A rejected proposal cannot smuggle an include or a second profile. */
    #[TestWith([['connections' => [['file' => 'asterism/private.yaml']]]])]
    #[TestWith([['connections' => [self::SERVICE, self::SERVICE]]])]
    #[TestWith([['connections' => [['tools' => [['file' => 'nested.yml']]] + self::SERVICE]]])]
    #[TestWith([['users' => [['id' => 'a', 'username' => 'a', 'token_hash' => 'plain']]]])]
    #[TestWith([['users' => [['id' => 'a', 'username' => 'a', 'token_hash' => '%env(HTTP_DRAFT)%']]]])]
    #[TestWith([['settings' => ['config' => ['permit' => []]]]])]
    #[TestWith([['settings' => ['config' => ['directory' => 'elsewhere']]]])]
    #[TestWith([['connections' => [['auth' => ['type' => 'bearer', 'credentials' => 'plain']] + self::SERVICE]]])]
    public function testInvalidProfile(array $definition): void
    {
        $this->expectException(ToolFailure::class);
        $this->draft('profile', $definition);
    }

    /** Limit artifact size independently from HTTP framing and YAML escaping. */
    public function testLargeDocument(): void
    {
        $this->expectExceptionMessage('config_draft_too_large');
        $this->draft('profile', ['help' => [str_repeat('x', 131072)]]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{filename: string, path: string, yaml: string, review: string}
     */
    private function draft(
        string $kind,
        array $data,
        ?string $service = null,
        ?\stdClass $root = null,
        ?GatewayConfig $config = null,
    ): array {
        return ConfigDraft::generate(
            $kind,
            json_decode(json_encode($data, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR),
            $service,
            $root ?? (object) ['connections' => [], 'tools' => []],
            $config ?? new GatewayConfig([], [], Decision::Deny, []),
        );
    }
}
