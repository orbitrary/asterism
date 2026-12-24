<?php

declare(strict_types=1);

namespace App\Tests\Confirmation;

use App\Confirmation\ConfirmationForm;
use App\Confirmation\ConfirmationSession;
use App\Gateway\ToolFailure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Check malformed requests independently of the password verifier and the encrypted store. */
final class ConfirmationFormTest extends TestCase
{
    private const ORIGIN = 'https://gateway.example.org';

    /** A link can carry only the user ID and a pending code. */
    #[TestWith(['password=secret'])]
    #[TestWith(['action=approve'])]
    #[TestWith(['id=invalid'])]
    #[TestWith(['code[]=invalid'])]
    public function testInvalidLinks(string $query): void
    {
        $request = Request::create(self::ORIGIN . '/confirm?' . $query);
        $this->expectException(ToolFailure::class);
        $this->expectExceptionMessage('invalid_form');
        ConfirmationForm::read($request, self::ORIGIN);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    #[TestWith([['csrf' => 'incorrect'], [], 403])]
    #[TestWith([['code' => '11111111111111111111111111111111'], [], 403])]
    #[TestWith([[], ['HTTP_ORIGIN' => 'https://other.example.org'], 403])]
    #[TestWith([[], ['HTTP_SEC_FETCH_SITE' => 'cross-site'], 403])]
    #[TestWith([[], ['HTTP_ORIGIN' => 'null'], 403])]
    #[TestWith([[], ['CONTENT_TYPE' => 'application/json'], 415])]
    #[TestWith([[], ['CONTENT_LENGTH' => '8193'], 413])]
    #[TestWith([['password' => 'unexpected'], [], 400])]
    #[TestWith([['remember' => '1', 'scope' => 'unknown', 'minutes' => '15'], [], 400])]
    #[TestWith([['remember' => '1', 'scope' => 'connection', 'minutes' => '1.5'], [], 400])]
    #[TestWith([['remember' => '1', 'scope' => 'tool', 'minutes' => '0'], [], 400])]
    public function testInvalidDecision(array $fields, array $headers, int $status): void
    {
        try {
            ConfirmationForm::duration($this->submit($fields, $headers));
            self::fail('An invalid submission was accepted.');
        } catch (ToolFailure $error) {
            self::assertSame($status, $error->status);
        }
    }

    /** Browser no-referrer policies can submit a null origin with trusted same-origin metadata. */
    public function testRememberDefaultDuration(): void
    {
        $fields = $this->submit(
            ['remember' => '1', 'scope' => 'connection'],
            ['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        self::assertSame(['connection', 60], ConfirmationForm::duration($fields));
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function submit(array $fields, array $headers): array
    {
        $session = new Session(new MockArraySessionStorage());
        $code = str_repeat('a', 32);
        $body = $fields + [
            'csrf' => ConfirmationSession::csrf($session, $code),
            'id' => str_repeat('b', 64), 'code' => $code, 'action' => 'approve',
        ];
        $request = Request::create(self::ORIGIN . '/confirm', 'POST', $body, [], [], $headers + [
            'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]);
        $request->setSession($session);

        return ConfirmationForm::read($request, self::ORIGIN);
    }
}
