<?php

declare(strict_types=1);

namespace App\Tests\Identity;

use App\Identity\IdentityFailure;
use App\Identity\LdapLogin;
use App\Identity\OAuthLogin;
use App\Identity\OpenId;
use App\Identity\ProviderHttp;
use App\Identity\Providers;
use Firebase\JWT\JWT;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Real signed ID tokens with an ephemeral test key and a fully local provider.
 *
 * @phpstan-type MetadataOverrides array<string, string|list<string>>
 * @phpstan-type ClaimOverrides array<string, string|list<string>|bool|int|null>
 */
final class OpenIdTest extends TestCase
{
    private const CALLBACK = 'https://gateway.example.org/return';
    private const ISSUER = 'https://login.example.org/application/test/';
    private const CONFIG = [
        'type' => 'oidc', 'issuer' => self::ISSUER, 'client_id' => 'gateway', 'client_secret' => 'fixture-only',
        'credentials' => ['weather_key'], 'trusted_origins' => ['https://identity.example.org'],
    ];
    private const METADATA = [
        'issuer' => self::ISSUER,
        'authorization_endpoint' => 'https://login.example.org/authorize',
        'token_endpoint' => 'https://login.example.org/token',
        'userinfo_endpoint' => 'https://identity.example.org/me',
        'jwks_uri' => 'https://login.example.org/keys',
    ];
    private static \OpenSSLAsymmetricKey $key;
    /** @var array{keys: list<array{kty: string, use: string, kid: string, n: string, e: string}>} */
    private static array $keys;

    private MockHandler $responses;
    private Providers $providers;

    /** Generate a signing key without storing test secrets in the repository. */
    public static function setUpBeforeClass(): void
    {
        self::$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $public = openssl_pkey_get_details(self::$key)['rsa'];
        self::$keys = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'kid' => 'current',
            'n' => JWT::urlsafeB64Encode($public['n']), 'e' => JWT::urlsafeB64Encode($public['e']),
        ]]];
    }

    protected function setUp(): void
    {
        $http = new ProviderHttp(HandlerStack::create($this->responses = new MockHandler()));
        $this->providers = new Providers(new OAuthLogin($http, new OpenId($http)), new LdapLogin());
    }

    /** The doctor checks discovery and signing keys without credentials, redirects or login state. */
    public function testMetadataProbe(): void
    {
        $this->responses->append(self::json(self::METADATA), self::json(self::$keys));
        $oidc = new OpenId(new ProviderHttp(HandlerStack::create($this->responses)));
        $oidc->checkMetadata(self::CONFIG);
        $request = $this->responses->getLastRequest();
        self::assertSame(self::METADATA['jwks_uri'], (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertCount(0, $this->responses);
    }

    /** Discovery honors the issuer path. A fresh profile replaces every prior mutable field. */
    public function testLoginAndRenewal(): void
    {
        $this->responses->append(self::json(self::METADATA));
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
        self::assertSame(
            self::ISSUER . '.well-known/openid-configuration',
            (string) $this->responses->getLastRequest()->getUri(),
        );
        parse_str(parse_url($begin['url'], PHP_URL_QUERY), $params);
        self::assertSame('openid profile', $params['scope']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertSame($params['nonce'], $begin['context']['nonce']);
        $this->exchange($params['nonce']);
        $identity = $this->providers->finish(self::CONFIG, self::CALLBACK, 'code', $begin['context']);
        self::assertSame(self::ISSUER, $identity->issuer);
        self::assertSame('same-user', $identity->id);
        self::assertSame(['editor'], $identity->groups);
        self::assertSame(['weather_key' => 'one'], $identity->claims);
        self::assertSame('Bearer provider-token', $this->responses->getLastRequest()->getHeaderLine('Authorization'));

        $this->responses->append(
            self::json(self::METADATA),
            self::json(['sub' => 'same-user', 'groups' => ['reader']])
        );
        $fresh = $this->providers->renew(self::CONFIG, $identity);
        self::assertSame($identity->key(), $fresh->key());
        self::assertSame(['reader'], $fresh->groups);
        self::assertSame([], $fresh->claims);
    }

    /** @param array<string,mixed> $userInfo */
    #[TestWith([['email' => 'user@example.org'], true])]
    #[TestWith([['email' => 'other@example.org'], false])]
    #[TestWith([['email' => 'user@example.org', 'email_verified' => false], false])]
    public function testVerificationFromASignedTokenIsBoundToOneAddress(array $userInfo, bool $verified): void
    {
        $this->responses->append(self::json(self::METADATA));
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
        $this->exchange($begin['context']['nonce'], [
            'email' => 'user@example.org', 'email_verified' => true,
        ], userInfo: $userInfo);
        $identity = $this->providers->finish(self::CONFIG, self::CALLBACK, 'code', $begin['context']);
        self::assertSame($userInfo['email'], $identity->email);
        self::assertSame($verified, $identity->verified);
    }

    /**
     * Only the selected claim from this login may fill a missing UserInfo field.
     *
     * @param array<string,list<string>> $userInfo
     * @param list<string> $expected
     */
    #[TestWith(['groups', [], ['old-group']])]
    #[TestWith(['roles', ['groups' => ['unrelated']], ['signed']])]
    #[TestWith(['groups', ['groups' => []], []])]
    #[TestWith(['roles', ['roles' => ['reader']], ['reader']])]
    #[TestWith(['missing', [], []])]
    public function testGroupsAtSignInAndRenewal(string $claim, array $userInfo, array $expected): void
    {
        $config = self::CONFIG + ['groups' => $claim];
        $this->responses->append(self::json(self::METADATA));
        $begin = $this->providers->begin($config, self::CALLBACK, 'state');
        $this->exchange($begin['context']['nonce'], ['roles' => ['signed']], userInfo: $userInfo);
        $identity = $this->providers->finish($config, self::CALLBACK, 'code', $begin['context']);
        self::assertSame($expected, $identity->groups);

        $this->responses->append(self::json(self::METADATA), self::json(['sub' => 'same-user']));
        self::assertSame([], $this->providers->renew($config, $identity)->groups);
    }

    /**
     * Invalid or null group values must not silently become an empty list or trigger a fallback.
     *
     * @param ClaimOverrides $token
     * @param array<string,mixed> $userInfo
     */
    #[TestWith([['groups' => 'staff'], []])]
    #[TestWith([['groups' => null], []])]
    #[TestWith([['groups' => ['staff', '']], []])]
    #[TestWith([[], ['groups' => null]])]
    #[TestWith([[], ['groups' => [false]]])]
    public function testMalformedGroupClaimIsRejected(array $token, array $userInfo): void
    {
        $this->responses->append(self::json(self::METADATA));
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
        $this->exchange($begin['context']['nonce'], $token, userInfo: $userInfo);
        $this->expectException(IdentityFailure::class);
        $this->providers->finish(self::CONFIG, self::CALLBACK, 'code', $begin['context']);
    }

    /**
     * No authorization redirect is possible with invalid or untrusted provider metadata.
     *
     * @param MetadataOverrides $override
     */
    #[DataProvider('badMetadata')]
    public function testBadDiscovery(array $override): void
    {
        $this->responses->append(self::json($override + self::METADATA));
        $this->expectException(IdentityFailure::class);
        $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
    }

    /** @return iterable<string, array{MetadataOverrides}> */
    public static function badMetadata(): iterable
    {
        yield 'issuer mismatch' => [['issuer' => rtrim(self::ISSUER, '/')]];
        yield 'wrong port' => [['token_endpoint' => 'https://login.example.org:8443/token']];
        yield 'untrusted origin' => [['userinfo_endpoint' => 'https://other.example.org/profile']];
        yield 'plain HTTP' => [['jwks_uri' => 'http://login.example.org/keys']];
        yield 'user information' => [['authorization_endpoint' => 'https://user@login.example.org/authorize']];
        yield 'PKCE downgrade' => [['code_challenge_methods_supported' => ['plain']]];
    }

    /**
     * No stale, malformed or unrelated identity can pass as the active subject.
     *
     * @param ClaimOverrides $override
     */
    #[DataProvider('badTokens')]
    public function testBadIdentity(array $override, bool $differentSigner = false): void
    {
        $this->responses->append(self::json(self::METADATA));
        $begin = $this->providers->begin(self::CONFIG, self::CALLBACK, 'state');
        $this->exchange($begin['context']['nonce'], $override, $differentSigner);
        $this->expectException(IdentityFailure::class);
        $this->expectExceptionMessage('authentication_failed');
        $this->providers->finish(self::CONFIG, self::CALLBACK, 'code', $begin['context']);
    }

    /** @return iterable<string, array{ClaimOverrides, 1?: bool}> */
    public static function badTokens(): iterable
    {
        yield 'another signing key' => [[], true];
        yield 'issuer' => [['iss' => 'https://other.example.org']];
        yield 'audience' => [['aud' => 'elsewhere']];
        yield 'extra untrusted audience' => [['aud' => ['gateway', 'other']]];
        yield 'authorized party' => [['azp' => 'other']];
        yield 'nonce' => [['nonce' => 'wrong-login']];
        yield 'access token hash' => [['at_hash' => 'wrong-token']];
        yield 'expired' => [['exp' => time() - 10]];
        yield 'no expiry' => [['exp' => null]];
        yield 'future issue' => [['iat' => time() + 3600]];
        yield 'wrong UserInfo subject' => [['sub' => 'different-user']];
    }

    /**
     * Queue the callback's discovery, code exchange, key lookup and identity read.
     *
     * @param ClaimOverrides $override
     * @param array<string,mixed> $userInfo
     */
    private function exchange(
        string $nonce,
        array $override = [],
        bool $differentSigner = false,
        array $userInfo = ['groups' => ['editor']],
    ): void {
        $claims = $override + [
            'sub' => 'same-user', 'iss' => self::ISSUER, 'aud' => ['gateway'], 'azp' => 'gateway',
            'iat' => time() - 1, 'exp' => time() + 300, 'nonce' => $nonce, 'groups' => ['old-group'],
        ];
        $key = $differentSigner ? openssl_pkey_new(['private_key_bits' => 2048]) : self::$key;
        $token = JWT::encode($claims, $key, 'RS256', 'current');
        $this->responses->append(
            self::json(self::METADATA),
            self::json([
                'access_token' => 'provider-token',
                'token_type' => 'Bearer',
                'id_token' => $token,
                'expires_in' => 300,
            ]),
            self::json(self::$keys),
            self::json($userInfo + [
                'sub' => 'same-user',
                'preferred_username' => 'test',
                'weather_key' => 'one',
            ]),
        );
    }

    /**
     * Return a JSON response without using external network access.
     *
     * @param array<string, mixed> $fields
     */
    private static function json(array $fields): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($fields, JSON_THROW_ON_ERROR));
    }
}
