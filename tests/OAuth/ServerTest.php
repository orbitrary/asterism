<?php

declare(strict_types=1);

namespace App\Tests\OAuth;

use App\OAuth\OAuthFailure;
use App\OAuth\Server;
use App\Storage\Vault;
use App\Tests\Fixtures\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Exercise real League grants against local, temporary, encrypted storage.
 *
 * @phpstan-import-type TokenResponse from Server
 */
final class ServerTest extends TestCase
{
    private const RESOURCE = 'https://gateway.example.org/mcp';
    private const CALLBACK = 'https://client.example.org/callback?from=desktop';
    private const CLIENT = ['client_id' => 'client-a', 'resource' => self::RESOURCE];
    // RFC 7636 Appendix B provides the public test challenge and verifier.
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const QUERY = self::CLIENT + [
        'state' => 'example+state&x', 'scope' => 'mcp', 'response_type' => 'code',
        'redirect_uri' => self::CALLBACK, 'code_challenge_method' => 'S256',
        'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
    ];

    private string $directory;
    private string $key;
    private Vault $vault;
    private Server $server;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::path();
        $this->key = base64_encode(random_bytes(32));
        $this->vault = new Vault($this->directory, $this->key);
        foreach (['client-a', 'client-b'] as $id) {
            $this->vault->put('clients', $id, [
                'client_name' => 'Test',
                'resource' => self::RESOURCE,
                'redirect_uris' => [self::CALLBACK, 'http://127.0.0.1:8000/callback'],
            ]);
        }
        $this->server = new Server($this->vault);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** Reject invalid OAuth requests both before login and after the consent page. */
    public function testAuthorizationValidation(): void
    {
        $this->server->validate(self::QUERY, self::RESOURCE);
        foreach (
            [
                ['response_type' => 'token'],
                ['response_mode' => 'fragment'],
                ['state' => ''],
                ['scope' => 'mcp admin'],
                ['client_id' => 'missing'], ['resource' => 'https://elsewhere.example.org'],
                ['redirect_uri' => self::CALLBACK . ' '], ['redirect_uri' => 'http://127.0.0.1:8001/callback'],
                ['redirect_uri' => 'https://client.example.org/callback'], ['redirect_uri' => []],
                ['code_challenge' => 'short'], ['code_challenge_method' => 'plain'],
            ] as $change
        ) {
            $this->reject(fn () => $this->server->validate($change + self::QUERY, self::RESOURCE));
        }
        foreach (
            [
                'resource', 'client_id', 'state', 'code_challenge_method', 'code_challenge', 'redirect_uri'
            ] as $field
        ) {
            $query = self::QUERY;
            unset($query[$field]);
            $this->reject(fn () => $this->server->validate($query, self::RESOURCE));
        }
        $this->vault->delete('clients', 'client-a');
        $this->reject(fn () => $this->server->complete(self::QUERY, self::RESOURCE, 's', true));
    }

    /** Denial must preserve the state, issuer and callback query without issuing a credential. */
    public function testDenial(): void
    {
        $response = $this->redirect(false);
        self::assertSame('access_denied', $response['error']);
        self::assertArrayNotHasKey('code', $response);
    }

    /** A second registered callback or client still cannot redeem a code issued to the first one. */
    public function testExchange(): void
    {
        $form = $this->code();
        foreach (
            [
                ['code_verifier' => str_repeat('x', 43)], ['code_verifier' => ''], ['client_secret' => 'secret'],
                ['client_id' => 'client-b'], ['redirect_uri' => 'http://127.0.0.1:8000/callback'],
                ['resource' => self::RESOURCE . '/other'], ['scope' => 'admin'], ['code' => 'unknown'],
            ] as $change
        ) {
            $this->reject(fn () => $this->server->token($change + $form, self::RESOURCE));
        }
        $tokens = $this->server->token($form, self::RESOURCE);
        self::assertSame('mcp', $tokens['scope']);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertGreaterThan(0, $tokens['expires_in']);
        self::assertLessThanOrEqual(300, $tokens['expires_in']);
        self::assertStringNotContainsString('.', $tokens['access_token']);
        self::assertSame('session-id', $this->server->session($tokens['access_token'], self::RESOURCE));
        self::assertNull($this->server->session($tokens['access_token'], self::RESOURCE . '/other'));
        self::assertNull($this->server->session($tokens['refresh_token'], self::RESOURCE));
        $this->reject(fn () => $this->server->token($form, self::RESOURCE), 'invalid_grant');
        self::assertNull($this->server->session($tokens['access_token'], self::RESOURCE));
    }

    /** A stolen old refresh cannot outlive rotation or be used to mint another pair. */
    public function testRefreshReplay(): void
    {
        $tokens = $this->server->token($this->code(), self::RESOURCE);
        $form = $this->refresh($tokens);
        foreach (['client_id' => 'client-b', 'resource' => 'other', 'scope' => 'admin'] as $field => $value) {
            $this->reject(fn () => $this->server->token([$field => $value] + $form, self::RESOURCE));
        }
        $next = (new Server($this->vault))->token($form, self::RESOURCE);
        self::assertNotSame($next['refresh_token'], $tokens['refresh_token']);
        self::assertNull($this->server->session($tokens['access_token'], self::RESOURCE));
        self::assertSame('session-id', $this->server->session($next['access_token'], self::RESOURCE));
        $this->reject(fn () => $this->server->token($form, self::RESOURCE), 'invalid_grant');
        self::assertNull($this->server->session($next['access_token'], self::RESOURCE));
        $this->reject(fn () => $this->server->token($this->refresh($next), self::RESOURCE), 'invalid_grant');
    }

    /** Either member of an active pair revokes the grant, but only for its registered client. */
    public function testRevocation(): void
    {
        foreach (['access_token', 'refresh_token'] as $key) {
            $this->vault->put('login', 'session-id', ['subject_token' => 'provider-only']);
            $tokens = $this->server->token($this->code(), self::RESOURCE);
            $this->server->revoke($tokens[$key], 'client-b');
            self::assertNotNull($this->vault->get('login', 'session-id'));
            self::assertSame('session-id', $this->server->session($tokens['access_token'], self::RESOURCE));
            $this->server->revoke($tokens[$key], 'client-a');
            $this->server->revoke($tokens[$key], 'client-a');
            self::assertNull($this->server->session($tokens['access_token'], self::RESOURCE));
            self::assertNull($this->vault->get('login', 'session-id'));
            $this->reject(fn () => $this->server->token($this->refresh($tokens), self::RESOURCE));
        }
    }

    /** Existing codes and tokens survive re-encryption while retaining their separate expiry times. */
    public function testExpiryAndMasterKeyRotation(): void
    {
        $pending = $this->code();
        $tokens = $this->server->token($this->code(), self::RESOURCE);
        $new = base64_encode(random_bytes(32));
        (new Vault($this->directory, $new . ',' . $this->key))->rotate();
        $clock = new MockClock();
        $server = new Server(new Vault($this->directory, $new, $clock));
        $rotated = $server->token($this->refresh($tokens), self::RESOURCE);
        self::assertSame('session-id', $server->session($rotated['access_token'], self::RESOURCE));
        $clock->sleep(301);
        $this->reject(fn () => $server->token($pending, self::RESOURCE), 'invalid_grant');
        self::assertNull($server->session($rotated['access_token'], self::RESOURCE));
        $clock->sleep(28800);
        $this->reject(fn () => $server->token($this->refresh($rotated), self::RESOURCE), 'invalid_grant');
    }

    /**
     * Verify both success and error callback parameters.
     *
     * @return array<string, string>
     */
    private function redirect(bool $approved): array
    {
        $issuer = 'https://gateway.example.org';
        $redirect = $this->server->complete(self::QUERY, self::RESOURCE, 'session-id', $approved, $issuer);
        self::assertStringStartsWith(self::CALLBACK . '&', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $params);
        self::assertSame(self::QUERY['state'], $params['state']);
        self::assertSame($issuer, $params['iss']);

        return $params;
    }

    /**
     * Build the form for a new consented code.
     *
     * @return array<string, string>
     */
    private function code(): array
    {
        return self::CLIENT + [
            'grant_type' => 'authorization_code', 'redirect_uri' => self::CALLBACK,
            'code' => $this->redirect(true)['code'], 'code_verifier' => self::VERIFIER,
        ];
    }

    /**
     * Build a public client's refresh form.
     *
     * @param TokenResponse $tokens
     * @return array<string, string>
     */
    private function refresh(array $tokens): array
    {
        return self::CLIENT + ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];
    }

    /** Ensure only a protocol error code survives a failed grant. */
    private function reject(\Closure $request, ?string $expected = null): void
    {
        try {
            $request();
            self::fail('Expected an OAuth failure.');
        } catch (OAuthFailure $error) {
            self::assertMatchesRegularExpression('/^(invalid|unsupported)_[a-z_]+$/D', $error->getMessage());
            if (null !== $expected) {
                self::assertSame($expected, $error->getMessage());
            }
        }
    }
}
