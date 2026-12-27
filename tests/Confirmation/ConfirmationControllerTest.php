<?php

declare(strict_types=1);

namespace App\Tests\Confirmation;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\Entry;
use App\Catalog\Operation;
use App\Configuration\ConfigLoader;
use App\Configuration\YamlFiles;
use App\Confirmation\Approvals;
use App\Confirmation\Passwords;
use App\Gateway\ToolFailure;
use App\Storage\Vault;
use App\Tests\Fixtures\BrowserPage;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise the password boundary and explicit decisions with actual Symfony browser sessions. */
final class ConfirmationControllerTest extends WebTestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private const URL = self::ORIGIN . '/confirm';

    private KernelBrowser $client;
    private MockClock $clock;
    private string $path;
    private Principal $caller;
    private string $id;
    private string $password;
    private string $code;
    private string $url;

    /** Isolate credentials, session time and pending actions between browsers. */
    protected function setUp(): void
    {
        $this->path = TemporaryDirectory::path();
        (new Filesystem())->dumpFile($this->path . '/gateway.yaml', 'settings: {}');
        $this->client = self::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $this->client->disableReboot();
        $this->clock = new MockClock();
        $vault = new Vault($this->path . '/data', base64_encode(random_bytes(32)), $this->clock);
        $yaml = new YamlFiles($this->path, new ArrayAdapter());
        $loader = new ConfigLoader($yaml, 'gateway.yaml', $vault, defaultUri: self::ORIGIN);
        self::getContainer()->set('clock', $this->clock);
        self::getContainer()->set(Vault::class, $vault);
        self::getContainer()->set(ConfigLoader::class, $loader);
        $this->caller = new Principal('alex', 'Alex', []);
        $this->id = $this->caller->key();
        $this->password = self::getContainer()->get(Passwords::class)->issue($this->id);
        $this->pending();
    }

    /** Discard all synthetic records. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->path);
        parent::tearDown();
    }

    /** A link pre-fills only the public fields. The browser must log in and see this exact call before deciding. */
    public function testOneTime(): void
    {
        $this->client->request('GET', $this->url);
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($this->client);
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame($this->id, $this->value('id'));
        self::assertSame($this->code, $this->value('code'));
        self::assertStringNotContainsString('rv_review', $this->html());
        $cookie = $this->client->getResponse()->headers->getCookies()[0];
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        $this->post('login', ['password' => $this->password]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($cookie->getValue(), $this->client->getResponse()->headers->getCookies()[0]->getValue());
        BrowserPage::assertLayout($this->client);
        self::assertStringContainsString('rv_review', $this->html());
        self::assertStringContainsString('&lt;script&gt;', $this->html());
        self::assertStringNotContainsString('<script>', $this->html());
        self::assertSame('60', $this->value('minutes'));
        self::assertCount(2, $this->client->getCrawler()->filterXPath('//input[@type="radio"]'));
        self::assertCount(0, $this->client->getCrawler()->filterXPath('//input[@name="remember" and @checked]'));
        $this->post('approve', ['scope' => 'tool', 'minutes' => '']);
        self::assertResponseIsSuccessful();
        BrowserPage::assertLayout($this->client);
        $this->authorize();
        $this->pending();
    }

    /** A login form alone cannot approve a call. A wrong password never reveals call details. */
    #[TestWith([''])]
    #[TestWith(['mistyped'])]
    public function testVerificationRequired(string $manualCode): void
    {
        $this->client->request('GET', $this->url);
        $this->post('approve');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->url);
        $this->post('login', ['password' => bin2hex(random_bytes(16))]);
        self::assertResponseStatusCodeSame(401);
        self::assertStringNotContainsString('rv_review', $this->html());
        $this->post('login', ['password' => $this->password]);
        $this->client->request('GET', self::URL . '?id=' . bin2hex(random_bytes(32)) . '&code=' . $this->code);
        self::assertStringNotContainsString('rv_review', $this->html());
        self::assertStringContainsString('name="password"', $this->html());
        $this->client->request('GET', self::URL);
        $this->post('review');
        self::assertStringContainsString('rv_review', $this->html());
        $this->post('deny');
        $this->post('logout', ['code' => $manualCode]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('name="password"', $this->html());
    }

    /** Shortening the idle lifetime in YAML immediately applies to open sessions. */
    public function testCustomTtl(): void
    {
        $this->client->request('GET', $this->url);
        $this->post('login', ['password' => $this->password]);
        file_put_contents($this->path . '/gateway.yaml', 'settings: {confirmation: {session_ttl: 15}}');
        $this->clock->sleep(15);
        $this->post('approve');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('name="password"', $this->html());
        $this->post('login', ['password' => $this->password]);
        self::assertStringContainsString('rv_review', $this->html());
    }

    /** Both decisions can persist for all arguments of one tool or the whole connection. */
    #[TestWith(['approve', 'tool'])]
    #[TestWith(['deny', 'connection'])]
    public function testRemember(string $action, string $scope): void
    {
        $this->client->request('GET', self::URL);
        $this->post('login', ['password' => $this->password]);
        self::assertResponseIsSuccessful();
        $this->post($action, ['remember' => '1', 'scope' => $scope, 'minutes' => '3']);
        self::assertResponseIsSuccessful();
        try {
            $this->authorize('different', 'connection' === $scope ? 'rv_next' : 'rv_review');
            self::assertSame('approve', $action);
        } catch (ToolFailure $error) {
            self::assertSame('deny', $action);
            self::assertSame('confirmation_denied', $error->getMessage());
        }
        $this->clock->sleep(180);
        $this->pending();
    }

    /** Opening a new link extends the idle deadline. Logout and password rotation clear proof immediately. */
    public function testSession(): void
    {
        $this->client->request('GET', $this->url);
        $this->post('login', ['password' => $this->password]);
        $session = $this->client->getRequest()->getSession();
        self::assertStringNotContainsString($this->password, serialize($session->all()));
        foreach ([3599, 3599, 3600] as $seconds) {
            $this->clock->sleep($seconds);
            $this->pending();
            $this->client->request('GET', $this->url);
            self::assertSame(3600 === $seconds, str_contains($this->html(), 'name="password"'));
        }
        $this->post('login', ['password' => $this->password]);
        $this->post('logout');
        $this->client->request('GET', $this->url);
        self::assertStringContainsString('name="password"', $this->html());
        $this->post('login', ['password' => $this->password]);
        self::getContainer()->get(Passwords::class)->reset($this->id);
        $this->client->request('GET', $this->url);
        self::assertStringContainsString('name="password"', $this->html());
    }

    /** Produce a fresh pending request using the same API as normal gateway calls. */
    private function pending(): void
    {
        try {
            $this->authorize();
            self::fail('A new review was expected.');
        } catch (ToolFailure $error) {
            self::assertSame('confirmation_required', $error->getMessage());
            $this->code = $error->payload()['confirmation']['code'];
            $this->url = $error->payload()['confirmation']['url'];
        }
    }

    /** Simulate a validated call at the authorization boundary. */
    private function authorize(string $value = '<script>', string $name = 'rv_review'): void
    {
        $rule = new Policy();
        $tool = new Operation($name, 'Review it', [], $rule, $name, 'POST', '/review');
        $service = new Connection('reviews', 'Reviews', 'rv', 'https://api.example.org', $rule, [], null);
        $entry = new Entry($service, $tool, Decision::Confirm);
        $approvals = self::getContainer()->get(Approvals::class);
        $approvals->authorize($this->caller, $entry, (object) ['title' => $value], self::ORIGIN);
    }

    /** @param array<string, string> $fields Post the current form under a real browser session. */
    private function post(string $action, array $fields = []): void
    {
        $this->client->request('POST', self::URL, $fields + [
            'csrf' => $this->value('csrf'), 'id' => $this->id, 'code' => $this->code, 'action' => $action,
        ], [], ['HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
        self::assertStringNotContainsString($this->password, $this->html());
    }

    /** Read a form value without converting empty strings to missing nodes. */
    private function value(string $name): string
    {
        return $this->client->getCrawler()->filterXPath("//input[@name='$name']")->attr('value');
    }

    /** Return the current HTML document. */
    private function html(): string
    {
        return $this->client->getResponse()->getContent();
    }
}
