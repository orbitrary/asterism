<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\ConfigLoader;
use App\Configuration\GatewayConfig;
use App\Configuration\YamlFiles;
use App\Discovery\OpenApi\Importer;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Parser\MarkdownParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/** Check the shipped files and copyable documentation against the gateway without network access. */
final class DocumentationExamplesTest extends TestCase
{
    private const DOCS = __DIR__ . '/../../docs';
    private const EXAMPLES = self::DOCS . '/examples';

    /**
     * The playbook has its own format. Check tool includes through the profiles that reference them.
     *
     * @return iterable<string, array{string}>
     */
    public static function examples(): iterable
    {
        $files = (new Finder())->files()->in(self::EXAMPLES)->name(['*.yaml', '*.yml'])->exclude('ansible');
        foreach ($files as $file) {
            $name = $file->getRelativePathname();
            if (!in_array($name, ['weather.yaml', 'git-tools.yaml'], true)) {
                yield $name => [$file->getContents()];
            }
        }

        $parser = new MarkdownParser((new Environment())->addExtension(new CommonMarkCoreExtension()));
        $guides = (new Finder())->files()->in(self::DOCS)->name('*.md')->append([self::DOCS . '/../README.md']);
        foreach ($guides as $guide) {
            foreach ($parser->parse($guide->getContents())->iterator() as $block) {
                if ($block instanceof FencedCode && in_array($block->getInfo(), ['yaml', 'yml'], true)) {
                    yield $guide->getRelativePathname() . ':' . $block->getStartLine() => [$block->getLiteral()];
                }
            }
        }
    }

    /** Parse specifications, compare the sample output and validate the rest in the documented context. */
    #[DataProvider('examples')]
    public function testExample(string $yaml): void
    {
        $data = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_ALIAS);
        self::assertIsArray($data);
        self::assertNotEmpty($data);
        if (isset($data['openapi'])) {
            $tools = (new Importer())->parse($yaml);
            self::assertNotEmpty($tools);
            self::assertSame([], array_column($tools, 'error'));
        } elseif (isset($data['candidates'])) {
            self::assertSame(['candidates' => [['name' => 'create_issue']], 'unsupported' => []], $data);
        } elseif (isset($data['steps'])) {
            $published = Yaml::parseFile(self::EXAMPLES . '/workflows.yaml')['tools'][0];
            self::assertSame(['steps' => $published['steps'], 'output' => $published['output']], $data);
        } else {
            $config = $this->loadProfile($this->profile($data, $yaml));
            $this->checkSelections($config);
        }
    }

    /**
     * Embed provider and credential fragments under the same keys that operators use.
     *
     * @param array<string, mixed> $data
     */
    private function profile(array $data, string $yaml): string
    {
        if (isset($data['provider'])) {
            return Yaml::dump(['settings' => ['public_url' => 'https://gateway.example.org', 'oauth' => $data]], 8);
        }
        if (isset($data['auth'])) {
            self::assertSame(['auth'], array_keys($data));
            $profile = Yaml::parseFile(self::EXAMPLES . '/oidc.yaml');
            $profile['connections'][0]['auth'] = $data['auth'];

            return Yaml::dump($profile, 8);
        }

        return $yaml;
    }

    /** Use the installed directory layout and synthetic values for every documented environment reference. */
    private function loadProfile(string $yaml): GatewayConfig
    {
        $root = TemporaryDirectory::path('asterism-examples-');
        $files = new Filesystem();
        $environment = $_ENV;
        try {
            $_ENV = [
                'ASTERISM_ALEX_HASH' => hash('sha256', 'local-example'),
                'ALEX_API_KEY_HASH' => hash('sha256', 'design-example'),
                'ASTERISM_MODEL_KEY' => 'example-model-key',
                'GIT_SERVICE_TOKEN' => 'example-service-token',
                'ASTERISM_IDP_SECRET' => 'example-client-secret',
                'ASTERISM_LDAP_PASSWORD' => 'example-bind-password',
                'SERVICE_LOGIN' => 'reader:example-password',
            ] + $_ENV;
            $files->mirror(self::EXAMPLES, $root . '/asterism');
            $files->dumpFile($root . '/profile.yaml', $yaml);
            $vault = new Vault($root . '/vault', base64_encode(random_bytes(32)));
            $loader = new ConfigLoader(new YamlFiles($root, new ArrayAdapter()), 'profile.yaml', $vault);

            return $loader->load();
        } finally {
            $_ENV = $environment;
            $files->remove($root);
        }
    }

    /** A local example must select an available operation without ambiguities or unsupported inputs. */
    private function checkSelections(GatewayConfig $config): void
    {
        foreach ($config->connections as $connection) {
            if (null === $connection->openApi?->contents) {
                continue;
            }

            $selected = [];
            $tools = (new Importer())->parse($connection->openApi->contents, $connection->secrets());
            $connection->discovery->checkListing($tools, requireBoundTools: true);
            foreach ($tools as $tool) {
                if ($connection->discovery->selectedNames($tool['name'])) {
                    self::assertArrayNotHasKey('error', $tool);
                    $selected[] = $tool['name'];
                }
            }
            self::assertNotEmpty($selected, $connection->id);
        }
    }

    /** The default playbook run stays local and previews only the tracker's read operation. */
    public function testAnsiblePreview(): void
    {
        $play = Yaml::parseFile(self::EXAMPLES . '/ansible/playbook.yaml')[0];
        self::assertSame('localhost', $play['hosts']);
        self::assertSame('local', $play['connection']);
        self::assertSame(['variables.yaml'], $play['vars_files']);
        $variables = Yaml::parseFile(self::EXAMPLES . '/ansible/variables.yaml');
        self::assertSame('preview', $variables['demo_action']);
        self::assertSame(['list_issues'], $variables['approved_tools']);
        $tools = (new Importer())->parse(file_get_contents(self::EXAMPLES . '/issues.yaml'));
        self::assertSame('GET', $tools['list_issues']['method']);
    }
}
