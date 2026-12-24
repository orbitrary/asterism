<?php

declare(strict_types=1);

namespace App\Access;

use App\Configuration\SecuritySettings;
use App\OAuth\OAuthFailure;
use App\Storage\Vault;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Bind a single-use consent form or IdP state to the initiating browser and configuration.
 *
 * @phpstan-type Callback array{query: array<string, string>, context: array<string, string>}
 */
final readonly class BrowserFlow
{
    public const CONSENT = '__Host-asterism-consent';
    public const CALLBACK = '__Host-asterism-state';

    public function __construct(private Vault $vault, private ClockInterface $clock)
    {
    }

    /**
     * Keep request fields server-side. The cookie and form field alone are each insufficient.
     *
     * @param ($name is self::CALLBACK ? Callback : array<string, string>) $data
     */
    public function start(
        string $name,
        string $nonce,
        SecuritySettings $settings,
        #[\SensitiveParameter] array $data,
    ): Cookie {
        $id = bin2hex(random_bytes(32));
        $end = $this->clock->now()->getTimestamp() + 300;
        $this->vault->put('flow', $this->key($name, $id, $nonce, $settings), $data, $end);

        return self::cookie($name, $id);
    }

    /**
     * No state survives successful consumption, including on an unsuccessful provider login.
     *
     * @return ($name is self::CALLBACK ? Callback : array<string, string>)
     */
    public function consume(Request $request, string $name, string $nonce, SecuritySettings $settings): array
    {
        $id = $request->cookies->get($name, '');
        if (!preg_match('/\A[a-f0-9]{64}\z/', $id) || !preg_match('/\A[a-f0-9]{64}\z/', $nonce)) {
            throw new OAuthFailure('invalid_request');
        }

        return $this->vault->pull('flow', $this->key($name, $id, $nonce, $settings))
            ?? throw new OAuthFailure('invalid_request');
    }

    /** Host-only cookies permit a cross-site top-level GET from the external identity provider. */
    public static function cookie(string $name, #[\SensitiveParameter] ?string $value): Cookie
    {
        return Cookie::create($name, $value, path: '/', secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_LAX);
    }

    /** Expire in-flight forms if the provider or gateway origin changes. */
    private function key(string $name, string $id, string $nonce, SecuritySettings $settings): string
    {
        return hash('sha256', $name . $id . $nonce . $settings->version());
    }
}
