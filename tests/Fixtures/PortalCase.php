<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Account\Account;
use App\Account\Accounts;
use App\Account\MailDelivery;
use App\Account\SmtpDelivery;
use App\Admin\Administration;
use App\Admin\ExchangeFiles;
use App\Configuration\ConfigLoader;
use App\Configuration\DefinitionStore;
use App\Configuration\Settings;
use App\Configuration\YamlFiles;
use App\Credentials\ServiceSecrets;
use App\Identity\ProviderHttp;
use App\Storage\Database;
use App\Storage\Vault;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mime\Email;

/** Exercise the managed installation with an isolated profile, vault and database. Never send real mail. */
abstract class PortalCase extends WebTestCase implements MailDelivery
{
    protected const ORIGIN = 'https://gateway.example.org';
    protected const FOUNDER = 'owner@example.org';
    protected const PASSWORD = 'synthetic-password-value';
    protected KernelBrowser $client;
    protected Database $db;
    protected Accounts $accounts;
    protected OpenIdProvider $provider;
    protected MockHttpClient $upstream;
    protected Administration $admin;
    protected string $root;
    protected ?Email $mail = null;
    protected bool $failMail = false;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/asterism-' . bin2hex(random_bytes(6));
        (new Filesystem())->dumpFile($this->root . '/gateway.yaml', "users: []\nconnections: []\n");
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->set(Database::class, $this->db = new Database($this->root . '/database', 'sqlite::memory:'));
        $vault = new Vault($this->root . '/legacy', base64_encode(random_bytes(32)), database: $this->db);
        $container->set(Vault::class, $vault);
        $container->set(SmtpDelivery::class, $this);
        $container->set(ExchangeFiles::class, new ExchangeFiles($this->root, $this->root));
        $container->set('asterism.upstream_client', $this->upstream = new MockHttpClient());
        $this->provider = new OpenIdProvider();
        $container->set(ProviderHttp::class, $this->provider->http);
        $this->accounts = $container->get(Accounts::class);
        $files = new YamlFiles($this->root, new ArrayAdapter());
        $container->set(Settings::class, new Settings($vault, $files, 'gateway.yaml'));
        $container->set(ConfigLoader::class, new ConfigLoader(
            $files,
            'gateway.yaml',
            $vault,
            self::ORIGIN,
            settings: $container->get(Settings::class),
            definitions: $container->get(DefinitionStore::class),
            users: $this->accounts,
            secrets: $container->get(ServiceSecrets::class),
        ));
        $this->admin = $container->get(Administration::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        (new Filesystem())->remove($this->root);
    }

    public function send(Email $message): void
    {
        if ($this->failMail) {
            throw new \DomainException('Synthetic transport failure');
        }
        $this->mail = $message;
    }

    protected function proof(): string
    {
        self::assertNotNull($this->mail);
        self::assertSame(1, preg_match('~verify\?token=([0-9a-f]{64})~', $this->mail->getTextBody(), $found));
        self::assertStringContainsString(self::ORIGIN . '/verify?token=' . $found[1], $this->mail->getHtmlBody());

        return $found[1];
    }

    protected function get(string $path): Crawler
    {
        return $this->client->request('GET', self::ORIGIN . $path);
    }

    /** @param array<string,mixed> $fields Post an actual session-bound browser form. */
    protected function post(string $path, array $fields, ?string $from = null): Crawler
    {
        $page = $this->get($from ?? $path);
        self::assertResponseIsSuccessful();
        $fields['csrf'] ??= $page->filterXPath('//input[@name="csrf"]')->first()->attr('value');

        return $this->client->request('POST', self::ORIGIN . $path, $fields, server: ['HTTP_ORIGIN' => self::ORIGIN]);
    }

    /** Complete the same two-step initialization as a new deployment. */
    protected function signIn(): Account
    {
        $this->post('/login', ['email' => self::FOUNDER, 'password' => $_SERVER['APP_SECRET']]);
        self::assertResponseRedirects('/account/password', 303);
        $this->post('/account/password', ['password' => self::PASSWORD, 'repeat' => self::PASSWORD]);
        self::assertResponseRedirects('/account', 303);

        return $this->accounts->find('email', self::FOUNDER);
    }

    /** Create an editable service and tool as two separate operations. */
    protected function service(string $access = 'permit'): void
    {
        $this->action('connections.save', ['definition' => (object) [
            'id' => 'api', 'name' => 'Reports', 'prefix' => 'rp', 'type' => 'http',
            'server' => 'https://api.example.org', 'access' => $access,
        ]]);
        $this->action('tools.save', ['connection' => 'api', 'definition' => (object) [
            'name' => 'read', 'description' => 'Read a report', 'method' => 'GET', 'path' => '/report',
        ]]);
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    protected function action(string $action, array $fields = []): array
    {
        return $this->admin->run($action, (object) $fields);
    }
}
