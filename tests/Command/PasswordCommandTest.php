<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\PasswordCommand;
use App\Confirmation\Passwords;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/** Exercise the operator commands and the browser proof against one isolated, encrypted store. */
final class PasswordCommandTest extends TestCase
{
    private string $directory;
    private Vault $vault;
    private Passwords $passwords;
    private PasswordCommand $command;
    private string $id;

    /** Only the immutable owner identifier is needed, even for an external account. */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path('asterism-password-');
        $this->vault = new Vault($this->directory, base64_encode(random_bytes(32)));
        $this->passwords = new Passwords($this->vault);
        $this->command = new PasswordCommand($this->passwords);
        $this->id = hash('sha256', 'fixture-id');
    }

    /** Discard synthetic verifiers after every test. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Only the first issue prints a password. Subsequent reads return an independent revision. */
    public function testIssue(): void
    {
        $issue = new CommandTester($this->command->issue(...));
        $result = $issue->run(['id' => $this->id]);
        self::assertSame(Command::SUCCESS, $result->statusCode);
        $password = $this->extractPassword($result->getOutput());
        $revision = $this->passwords->verify($this->id, $password);
        self::assertNotNull($revision);
        self::assertNotSame($password, $revision);
        self::assertSame($revision, $this->passwords->current($this->id));
        self::assertNull($this->passwords->verify($this->id, bin2hex(random_bytes(16))));
        self::assertNull($this->passwords->verify(hash('sha256', 'other'), $password));
        $record = $this->vault->get('confirmation-password', $this->id);
        self::assertSame(['hash', 'revision'], array_keys($record));
        self::assertStringNotContainsString($password, serialize($record));
        self::assertTrue(sodium_crypto_pwhash_str_verify($record['hash'], $password));

        $duplicate = $issue->run(['id' => $this->id]);
        self::assertSame(Command::FAILURE, $duplicate->statusCode);
        self::assertDoesNotMatchRegularExpression('/[a-f0-9]{32}/', $duplicate->getOutput());
        self::assertSame($revision, $this->passwords->current($this->id));
    }

    /** Reset and revoke invalidate old session revisions, including after reissue. */
    public function testReplaceAndRevoke(): void
    {
        $first = $this->passwords->issue($this->id);
        $old = $this->passwords->current($this->id);
        $reset = (new CommandTester($this->command->reset(...)))->run(['id' => $this->id]);
        self::assertSame(Command::SUCCESS, $reset->statusCode);
        $second = $this->extractPassword($reset->getOutput());
        self::assertNotSame($first, $second);
        self::assertNull($this->passwords->verify($this->id, $first));
        $current = $this->passwords->verify($this->id, $second);
        self::assertNotNull($current);
        self::assertNotSame($old, $current);
        $revoke = (new CommandTester($this->command->revoke(...)))->run(['id' => $this->id]);
        self::assertSame(Command::SUCCESS, $revoke->statusCode);
        self::assertDoesNotMatchRegularExpression('/[a-f0-9]{32}/', $revoke->getOutput());
        self::assertNull($this->passwords->current($this->id));
        self::assertNull($this->passwords->verify($this->id, $second));
        $this->passwords->issue($this->id);
        self::assertNotSame($current, $this->passwords->current($this->id));
    }

    /** Reject invalid owner IDs and unintended password creation without echoing the supplied value. */
    #[TestWith(['issue', 'not-an-identifier'])]
    #[TestWith(['reset', null])]
    #[TestWith(['revoke', null])]
    public function testInvalidOperation(string $method, ?string $owner): void
    {
        $id = $owner ?? $this->id;
        $result = (new CommandTester($this->command->$method(...)))->run(['id' => $id]);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertStringNotContainsString($id, $result->getOutput());
        self::assertNull($this->passwords->current($id));
        self::assertNull($this->passwords->verify($id, bin2hex(random_bytes(16))));
    }

    /** Never issue an unrecoverable password when the operator suppressed output. */
    public function testQuietOutput(): void
    {
        $issue = new CommandTester($this->command->issue(...), verbosity: OutputInterface::VERBOSITY_QUIET);
        self::assertSame(Command::INVALID, $issue->run(['id' => $this->id])->statusCode);
        self::assertNull($this->passwords->current($this->id));
    }

    /** Only a successful vault write may disclose a new password. */
    public function testStorageFailure(): void
    {
        $command = new PasswordCommand(new Passwords(new Vault($this->directory, null)));
        $result = (new CommandTester($command->issue(...)))->run(['id' => $this->id]);
        self::assertSame(Command::FAILURE, $result->statusCode);
        self::assertDoesNotMatchRegularExpression('/[a-f0-9]{32}/', $result->getOutput());
    }

    /** A single raw line makes the password easy to copy without extra formatting. */
    private function extractPassword(string $output): string
    {
        self::assertSame(1, preg_match_all('/^[a-f0-9]{32}$/m', $output, $matches));

        return $matches[0][0];
    }
}
