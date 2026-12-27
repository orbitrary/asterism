<?php

declare(strict_types=1);

namespace App\Tests\Credentials;

use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Credentials\CredentialPlan;
use App\Credentials\PersonalTokens;
use App\Gateway\ToolFailure;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** Verify owner, target and lifecycle checks independently of browser authentication. */
final class PersonalTokensTest extends TestCase
{
    private PersonalTokens $tokens;
    private Principal $owner;
    private MockClock $clock;
    private string $path;

    protected function setUp(): void
    {
        $this->path = TemporaryDirectory::path();
        $this->clock = new MockClock('@1700000000');
        $vault = new Vault($this->path, base64_encode(random_bytes(32)), $this->clock);
        $this->tokens = new PersonalTokens($vault, $this->clock);
        $this->owner = new Principal('subject', 'owner', ['staff']);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->path);
    }

    /** The same username, subject at another issuer or retargeted connection cannot access this credential. */
    public function testOwnerAndDestination(): void
    {
        $target = self::service(header: 'X-API-Key');
        $code = $this->tokens->start($this->owner, $target);
        $other = new Principal('other', 'owner', []);
        $this->reject($other, $target, $code);
        $this->reject($this->owner, self::service(header: 'X-Other'), $code);
        $this->tokens->save($this->owner, $target, $code, 'private');
        self::assertNull($this->tokens->get($other, $target));
        self::assertNull($this->tokens->get(new Principal('subject', 'owner', [], 'another-issuer'), $target));
        self::assertSame('private', $this->tokens->get(new Principal('subject', 'new-name', []), $target));
        self::assertNull($this->tokens->get($this->owner, self::service(header: 'X-Other')));
        self::assertNull($this->tokens->get($this->owner, self::service()));
        self::assertNull($this->tokens->get($this->owner, self::service('other', header: 'X-API-Key')));
        self::assertNull($this->tokens->get(
            $this->owner,
            self::service(server: 'https://other.example', header: 'X-API-Key')
        ));
    }

    /** Cancellation, replacement, exact expiry and single consumption all apply to the current owner. */
    public function testCodeLifecycle(): void
    {
        $target = self::service();
        $old = $this->tokens->start($this->owner, $target);
        $new = $this->tokens->start($this->owner, $target);
        $this->reject($this->owner, $target, $old);
        $this->tokens->save($this->owner, $target, $new, 'stored');
        $this->reject($this->owner, $target, $new);
        $expired = $this->tokens->start($this->owner, $target);
        $this->clock->sleep(300);
        $this->reject($this->owner, $target, $expired);
        self::assertSame('stored', $this->tokens->get($this->owner, $target));
        $replace = $this->tokens->start($this->owner, $target);
        $this->tokens->save($this->owner, $target, $replace, 'replacement');
        self::assertSame('replacement', $this->tokens->get($this->owner, $target));
        $pending = $this->tokens->start($this->owner, $target);
        $this->tokens->delete($this->owner, $target);
        self::assertNull($this->tokens->get($this->owner, $target));
        $this->reject($this->owner, $target, $pending);
    }

    /** A malformed token cannot replace the previous value or burn a valid code. */
    public function testInvalidCredential(): void
    {
        $target = self::service();
        $code = $this->tokens->start($this->owner, $target);
        try {
            $this->tokens->save($this->owner, $target, $code, "synthetic\r\ninvalid");
            self::fail('An invalid header was accepted.');
        } catch (ToolFailure $error) {
            self::assertSame('invalid_upstream_credential', $error->getMessage());
        }
        self::assertNull($this->tokens->get($this->owner, $target));
        $this->tokens->save($this->owner, $target, $code, 'correct');
        self::assertSame('correct', $this->tokens->get($this->owner, $target));
    }

    /** Invalid Basic input leaves the browser code valid and stored credentials unchanged. */
    public function testBasicForm(): void
    {
        $auth = new CredentialPlan('basic', [(object) ['type' => 'personal']]);
        $target = new Connection('git', 'Git', 'git', 'https://git.example', new Policy(), [], null, auth: $auth);
        $code = $this->tokens->start($this->owner, $target);
        $this->tokens->save($this->owner, $target, $code, 'user:pass');
        $code = $this->tokens->start($this->owner, $target);
        foreach (['missing', ':pass', 'user:', "user:pass\r\n"] as $invalid) {
            try {
                $this->tokens->save($this->owner, $target, $code, $invalid);
                self::fail('Invalid Basic input accepted.');
            } catch (ToolFailure $error) {
                self::assertSame('invalid_upstream_credential', $error->getMessage());
            }
            self::assertSame('user:pass', $this->tokens->get($this->owner, $target));
        }
        $this->tokens->save($this->owner, $target, $code, 'new:pass:word');
        self::assertSame('new:pass:word', $this->tokens->get($this->owner, $target));
    }

    /** Reject tokens submitted against another owner, service or expired challenge. */
    private function reject(Principal $owner, Connection $target, string $code): void
    {
        try {
            $this->tokens->save($owner, $target, $code, 'invalid');
            self::fail('An invalid code was accepted.');
        } catch (ToolFailure $error) {
            self::assertSame('invalid_credential_code', $error->getMessage());
        }
    }

    /** Build targets that differ only in the fields under test. */
    private static function service(
        string $id = 'git',
        string $server = 'https://api.example',
        ?string $header = null
    ): Connection {
        $auth = new CredentialPlan($header ? 'custom' : 'bearer', [(object) ['type' => 'personal']], $header);

        return new Connection($id, 'Example', 'git', $server, new Policy(), [], null, auth: $auth);
    }
}
