<?php

declare(strict_types=1);

namespace App\Tests\Confirmation;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\Connection;
use App\Catalog\Entry;
use App\Catalog\Operation;
use App\Confirmation\Approvals;
use App\Confirmation\Passwords;
use App\Gateway\ToolFailure;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/** A browser decision follows the immutable user identity across clients and token changes. */
final class ApprovalsTest extends TestCase
{
    private const ORIGIN = 'https://gateway.example.org';
    private Approvals $approvals;
    private Passwords $passwords;
    private MockClock $clock;
    private Principal $caller;
    private string $directory;
    private string $id;
    private string $revision;

    /** Use the real locked storage with a shared adjustable clock. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $this->clock = new MockClock();
        $vault = new Vault($this->directory, base64_encode(random_bytes(32)), $this->clock);
        $this->passwords = new Passwords($vault);
        $this->approvals = new Approvals($vault, $this->passwords, $this->clock);
        $this->caller = new Principal('alex', 'Alex', [], 'idp', subjectToken: 'first');
        $this->id = $this->caller->key();
        $this->passwords->issue($this->id);
        $this->revision = $this->passwords->current($this->id);
    }

    /** Discard synthetic passwords and outstanding calls. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Repeated requests present the same code. The receipt is bound to the exact effective arguments. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOneAnswer(bool $allow): void
    {
        $args = ['x' => 3, 'y' => ['a', 'b']];
        $request = $this->pending($args);
        $code = $request['code'];
        self::assertSame($this->id, $request['id']);
        self::assertSame(self::ORIGIN . '/confirm?id=' . $this->id . '&code=' . $code, $request['url']);
        self::assertSame($code, $this->pending(array_reverse($args, true))['code']);
        $details = $this->approvals->details($this->id, $code, $this->revision);
        self::assertEquals($args, json_decode($details['arguments'], true, flags: JSON_THROW_ON_ERROR));
        $this->approvals->decide($this->id, $code, $this->revision, $allow);
        self::assertNotSame($code, $this->pending(['x' => 3, 'y' => ['b', 'a']])['code']);
        self::assertNotSame($code, $this->pending($args, host: 'backup.example.org')['code']);
        $this->caller = new Principal('alex', 'Changed', ['new'], 'idp', subjectToken: 'second');
        $this->check($allow, $args);
        self::assertNotSame($code, $this->pending($args)['code']);
        $this->expectException(ToolFailure::class);
        $this->approvals->decide($this->id, $code, $this->revision, !$allow);
    }

    /** Remembering either answer covers changed inputs. Other users and destinations get their own question. */
    #[TestWith(['tool', true])]
    #[TestWith(['connection', true])]
    #[TestWith(['tool', false])]
    #[TestWith(['connection', false])]
    public function testRemember(string $scope, bool $allow): void
    {
        $code = $this->pending()['code'];
        $this->approvals->decide($this->id, $code, $this->revision, $allow, $scope, 2);
        $this->clock->sleep(119);
        $this->check($allow, ['number' => 123]);
        if ('connection' === $scope) {
            $this->check($allow, [], 'api_write');
        } else {
            $this->pending([], 'api_write');
        }
        $this->pending(host: 'other.example.org');
        $this->caller = new Principal('alex', 'Alex', [], 'other');
        $this->pending();
        $this->caller = new Principal('alex', 'Alex', [], 'idp');
        $this->clock->sleep(1);
        $this->pending();
    }

    /** A later connection-wide answer resolves open tabs for other calls in that connection. */
    public function testStaleTab(): void
    {
        $first = $this->pending()['code'];
        $second = $this->pending(['batch' => 2])['code'];
        $this->approvals->decide($this->id, $first, $this->revision, false, 'connection');
        $this->check(false, ['batch' => 2]);
        $this->expectExceptionMessage('invalid_confirmation');
        $this->approvals->decide($this->id, $second, $this->revision, true, 'connection');
    }

    /** Reissuing a password invalidates remembered decisions for the same user. */
    public function testRevoke(): void
    {
        $code = $this->pending()['code'];
        $this->approvals->decide($this->id, $code, $this->revision, true, 'tool');
        $this->passwords->revoke($this->id);
        $this->passwords->issue($this->id);
        $this->pending();
    }

    /** Swapping identity, expired codes and invalid answers cannot create permission. */
    #[TestWith(['wrong_user'])]
    #[TestWith(['expired'])]
    #[TestWith(['invalid_scope'])]
    #[TestWith(['zero_duration'])]
    #[TestWith(['password_reset'])]
    public function testInvalidAnswer(string $case): void
    {
        $code = $this->pending()['code'];
        if ('expired' === $case) {
            $this->clock->sleep(300);
        }
        if ('password_reset' === $case) {
            $this->passwords->reset($this->id);
        }
        $this->expectException(ToolFailure::class);
        $this->approvals->decide(
            'wrong_user' === $case ? str_repeat('c', 64) : $this->id,
            $code,
            $this->revision,
            true,
            'invalid_scope' === $case ? 'all' : 'tool',
            'zero_duration' === $case ? 0 : 60,
        );
    }

    /** @param array<string, mixed> $args */
    private function check(bool $allow, array $args, string $tool = 'api_run'): void
    {
        try {
            $this->invoke($args, $tool);
            self::assertTrue($allow);
        } catch (ToolFailure $error) {
            self::assertFalse($allow);
            self::assertSame('confirmation_denied', $error->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array{id: string, url: string, code: string}
     */
    private function pending(array $args = [], string $tool = 'api_run', string $host = 'api.example.org'): array
    {
        try {
            $this->invoke($args, $tool, $host);
            self::fail('Expected a pending question.');
        } catch (ToolFailure $error) {
            self::assertSame('confirmation_required', $error->getMessage());

            return $error->payload()['confirmation'];
        }
    }

    /** @param array<string, mixed> $args */
    private function invoke(array $args, string $tool, string $host = 'api.example.org'): void
    {
        $service = new Connection('api', 'API', 'api', 'https://' . $host, new Policy(), [], 'secret');
        $op = new Operation($tool, 'Run', [], new Policy(), 'run', 'POST', '/run');
        $entry = new Entry($service, $op, Decision::Confirm);
        $this->approvals->authorize($this->caller, $entry, (object) $args, self::ORIGIN);
    }
}
