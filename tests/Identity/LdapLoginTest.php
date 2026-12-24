<?php

declare(strict_types=1);

namespace App\Tests\Identity;

use App\Identity\IdentityFailure;
use App\Identity\LdapLogin;
use App\Identity\OAuthLogin;
use App\Identity\OpenId;
use App\Identity\ProviderHttp;
use App\Identity\Providers;
use GuzzleHttp\Handler\MockHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Ldap\Adapter\CollectionInterface;
use Symfony\Component\Ldap\Adapter\QueryInterface;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Exception\InvalidCredentialsException;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\Ldap\LdapInterface;

/**
 * Exercise directory login and renewal with the real LDAP escaping rules and a mock transport.
 *
 * @phpstan-import-type ConnectionOptions from LdapLogin
 */
final class LdapLoginTest extends TestCase
{
    private const CONFIG = [
        'type' => 'ldap', 'issuer' => 'office', 'host' => 'directory.example.org',
        'base_dn' => 'ou=people,dc=example,dc=org', 'bind_dn' => 'uid=reader,dc=example,dc=org',
        'bind_password' => 'fixture-reader', 'credentials' => ['weatherKey'],
    ];
    private const DN = 'uid=test,ou=people,dc=example,dc=org';
    private const ATTRIBUTES = [
        'entryuuid' => ['id-1'], 'uid' => ['test'], 'memberOf' => ['cn=editors,dc=example,dc=org'],
        'weatherKey' => ['fixture-service'], 'unrelated' => ['private'],
    ];

    private LdapInterface&MockObject $ldap;
    private Providers $providers;
    /** @var list<ConnectionOptions> */
    private array $options = [];

    protected function setUp(): void
    {
        $this->ldap = $this->createMock(LdapInterface::class);
        $http = new ProviderHttp(MockHandler::createWithMiddleware());
        // Construct the real LDAP adapter for options and escaping only. Never open a socket.
        $directory = new LdapLogin(function (string $adapter, array $options): LdapInterface {
            $this->options[] = $options;
            $real = Ldap::create($adapter, $options);
            $this->ldap->method('escape')->willReturnCallback($real->escape(...));

            return $this->ldap;
        });
        $this->providers = new Providers(new OAuthLogin($http, new OpenId($http)), $directory);
    }

    /** The password is used once. Renewal searches by stable ID even after a username change. */
    public function testVerifiedBindThenReadOnlyRefresh(): void
    {
        $binds = $queries = [];
        $this->ldap->expects(self::exactly(3))->method('bind')->willReturnCallback(
            static function ($dn, $password) use (&$binds): void {
                $binds[] = [$dn, $password];
            }
        );
        // On the second search the directory returns a rename and a group removal.
        $this->ldap->expects(self::exactly(2))->method('query')->willReturnCallback(
            function ($dn, $filter, $options) use (&$queries): QueryInterface {
                $queries[] = [$dn, $filter, $options];
                $attrs = 1 === count($queries) ? self::ATTRIBUTES : ['entryUUID' => ['id-1'], 'uid' => ['renamed']];

                return $this->results(new Entry(self::DN, $attrs));
            }
        );
        $user = $this->providers->ldap(self::CONFIG, 'literal*(uid=*)', 'fixture-user');
        self::assertSame('ldap:office', $user->issuer);
        self::assertSame('id-1', $user->id);
        self::assertSame(self::ATTRIBUTES['memberOf'], $user->groups);
        self::assertSame(['weatherKey' => 'fixture-service'], $user->claims);
        self::assertNull($user->subjectToken);
        $renewed = $this->providers->renew(self::CONFIG, $user);
        self::assertSame('renamed', $renewed->username);
        self::assertSame([], $renewed->groups);
        self::assertSame([], $renewed->claims);
        $reader = [self::CONFIG['bind_dn'], self::CONFIG['bind_password']];
        self::assertSame([$reader, [self::DN, 'fixture-user'], $reader], $binds);
        $this->assertDirectoryOptions($queries);
    }

    /**
     * TLS verification, bounded lookups, escaped filters and explicit attribute selection.
     *
     * @param list<array{string, string, array{filter: list<string>, maxItems: int, timeout: int}}> $queries
     */
    private function assertDirectoryOptions(array $queries): void
    {
        foreach ($this->options as $connection) {
            self::assertSame('ssl', $connection['encryption']);
            self::assertSame(636, $connection['port']);
            self::assertSame(LDAP_OPT_X_TLS_DEMAND, $connection['options']['x_tls_require_cert']);
        }
        self::assertSame('(uid=literal\2a\28uid=\2a\29)', $queries[0][1]);
        self::assertSame('(entryUUID=id-1)', $queries[1][1]);
        self::assertSame(2, $queries[0][2]['maxItems']);
        self::assertSame(['entryUUID', 'uid', 'memberOf', 'weatherKey'], $queries[0][2]['filter']);
    }

    /**
     * The directory cannot silently choose one account among several matches.
     *
     * @param list<Entry> $entries
     */
    #[DataProvider('badEntries')]
    public function testDirectoryRefusesAmbiguousIdentity(array $entries): void
    {
        $this->ldap->expects(self::once())->method('query')->willReturn($this->results(...$entries));
        $this->expectException(IdentityFailure::class);
        $this->providers->ldap(self::CONFIG, 'test', 'fixture-user');
    }

    /** @return iterable<string, array{list<Entry>}> */
    public static function badEntries(): iterable
    {
        $entry = new Entry(self::DN, self::ATTRIBUTES);
        yield 'no match' => [[]];
        yield 'two matches' => [[$entry, $entry]];
        yield 'missing immutable ID' => [[new Entry(self::DN, ['uid' => ['test']])]];
        yield 'multiple IDs' => [[new Entry(self::DN, ['entryuuid' => ['a', 'b']] + self::ATTRIBUTES)]];
        yield 'multiple tokens' => [[new Entry(self::DN, ['weatherKey' => ['a', 'b']] + self::ATTRIBUTES)]];
    }

    /** Reject empty credentials before a bind can become anonymous. */
    public function testBlankPassword(): void
    {
        $this->ldap->expects(self::never())->method('bind');
        $this->expectException(IdentityFailure::class);
        $this->providers->ldap(self::CONFIG, 'test', '');
    }

    /** A failed bind must not expose directory diagnostic text or release any attributes. */
    public function testWrongPassword(): void
    {
        $this->ldap->method('query')->willReturn($this->results(new Entry(self::DN, self::ATTRIBUTES)));
        $this->ldap->expects(self::exactly(2))->method('bind')->willReturnCallback(static function ($dn): void {
            if (self::DN === $dn) {
                throw new InvalidCredentialsException('private directory details');
            }
        });
        $this->expectException(IdentityFailure::class);
        $this->expectExceptionMessage('authentication_failed');
        $this->providers->ldap(self::CONFIG, 'test', 'wrong');
    }

    /** Model the LDAP collection API without a directory service. */
    private function results(Entry ...$entries): QueryInterface
    {
        $collection = $this->createStub(CollectionInterface::class);
        $collection->method('toArray')->willReturn($entries);
        $query = $this->createStub(QueryInterface::class);
        $query->method('execute')->willReturn($collection);

        return $query;
    }
}
