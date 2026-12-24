<?php

declare(strict_types=1);

namespace App\OAuth;

use League\Uri\Exceptions\SyntaxError;
use League\Uri\QueryString;
use Symfony\Component\HttpFoundation\Request;

/** Parse the original input before PHP can merge duplicate fields or turn names into nested arrays. */
final class Parameters
{
    private const LIMIT = 32768;

    /** @return array<string, string> A single query or UTF-8 form, never a mixture. */
    public static function read(#[\SensitiveParameter] Request $request): array
    {
        if ('GET' === $request->getRealMethod()) {
            if ('' !== stream_get_contents($request->getContent(true), 1)) {
                throw new OAuthFailure('invalid_request');
            }
            $raw = $request->server->get('QUERY_STRING', '');
        } else {
            $raw = self::body($request, 'application/x-www-form-urlencoded');
        }

        return self::pairs($raw);
    }

    /** Read at most one byte past the limit, including requests without Content-Length. */
    public static function body(#[\SensitiveParameter] Request $request, string $mediaType): string
    {
        $type = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]));
        if (
            'POST' !== $request->getRealMethod()
            || $mediaType !== $type
            || '' !== $request->server->get('QUERY_STRING', '')
        ) {
            throw new OAuthFailure('invalid_request');
        }
        $body = stream_get_contents($request->getContent(true), self::LIMIT + 1);
        if (false === $body || strlen($body) > self::LIMIT) {
            throw new OAuthFailure('invalid_request');
        }

        return $body;
    }

    /** @return array<string, string> Decode form data once, preserving spaces and literal plus signs. */
    public static function pairs(#[\SensitiveParameter] string $raw): array
    {
        if ('' === $raw) {
            return [];
        }
        if (strlen($raw) > self::LIMIT || substr_count($raw, '&') >= 32 || preg_match('/%(?![0-9A-Fa-f]{2})/', $raw)) {
            throw new OAuthFailure('invalid_request');
        }
        try {
            $pairs = QueryString::parse($raw, encType: PHP_QUERY_RFC1738);
        } catch (SyntaxError) {
            throw new OAuthFailure('invalid_request');
        }
        $fields = [];
        foreach ($pairs as [$name, $value]) {
            if (
                !preg_match('/\A[A-Za-z_][A-Za-z0-9_.-]{0,127}\z/', $name) || isset($fields[$name])
                || null === $value || 0 !== preg_match('/\p{Cc}/u', $value)
            ) {
                throw new OAuthFailure('invalid_request');
            }
            $fields[$name] = $value;
        }

        return $fields;
    }
}
