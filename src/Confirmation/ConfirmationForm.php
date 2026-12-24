<?php

declare(strict_types=1);

namespace App\Confirmation;

use App\Gateway\ToolFailure;
use Symfony\Component\HttpFoundation\Request;

/** Parse only public identifiers from links. Passwords and user decisions require a same-origin form. */
final class ConfirmationForm
{
    private const MAX_BODY = 8192;

    /** @return array<string, string> Reject unexpected fields, malformed IDs and non-scalar values. */
    public static function read(#[\SensitiveParameter] Request $request, string $origin): array
    {
        $post = 'POST' === $request->getRealMethod();
        $fields = $post ? self::submission($request, $origin) : $request->query->all();
        $allowed = ['id', 'code'];
        if ($post) {
            array_push($allowed, 'action', 'csrf', 'password', 'remember', 'scope', 'minutes');
        }
        foreach ($fields as $key => $value) {
            if (!is_string($value) || !in_array($key, $allowed, true)) {
                throw new ToolFailure('invalid_form');
            }
        }
        if (
            (isset($fields['id']) && !preg_match('/\A[a-f0-9]{64}\z/', $fields['id']))
            || (isset($fields['code']) && 'logout' !== ($fields['action'] ?? null)
                && !preg_match('/\A[a-f0-9]{32}\z/', $fields['code']))
        ) {
            throw new ToolFailure('invalid_form');
        }
        if ($post) {
            self::verify($request, $fields);
        }

        return $fields;
    }

    /** @return array<string, mixed> Apply the size limit even if the client omitted Content-Length. */
    private static function submission(#[\SensitiveParameter] Request $request, string $origin): array
    {
        $type = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]));
        if ($request->query->count() || 'application/x-www-form-urlencoded' !== $type) {
            throw new ToolFailure('expected_form', 415);
        }
        if (
            $request->headers->get('Content-Length', '0') > self::MAX_BODY
            || strlen(stream_get_contents($request->getContent(true), self::MAX_BODY + 1)) > self::MAX_BODY
        ) {
            throw new ToolFailure('request_too_large', 413);
        }
        $from = $request->headers->get('Origin');
        $site = $request->headers->get('Sec-Fetch-Site');
        if (
            (null !== $site && 'same-origin' !== $site)
            || ($from !== $origin && !('null' === $from && 'same-origin' === $site))
        ) {
            throw new ToolFailure('invalid_form_origin', 403);
        }

        return $request->request->all();
    }

    /** @param array<string, string> $fields The login form cannot authorize a decision. */
    private static function verify(Request $request, #[\SensitiveParameter] array $fields): void
    {
        $action = $fields['action'] ?? '';
        if (
            !in_array($action, ['login', 'review', 'approve', 'deny', 'logout'], true)
            || ('logout' !== $action && !isset($fields['id'], $fields['code']))
            || ('login' === $action) !== isset($fields['password'])
        ) {
            throw new ToolFailure('invalid_form');
        }
        $session = $request->getSession();
        $token = $fields['csrf'] ?? '';
        if ('logout' === $action && hash_equals(ConfirmationSession::csrf($session), $token)) {
            return;
        }
        $code = in_array($action, ['login', 'review'], true) ? '' : ($fields['code'] ?? '');
        if (!hash_equals(ConfirmationSession::csrf($session, $code), $token)) {
            throw new ToolFailure('invalid_form_token', 403);
        }
    }

    /**
     * @param array<string, string> $fields Ignore the form defaults when the checkbox is clear.
     * @return array{null|'tool'|'connection', int}
     */
    public static function duration(array $fields): array
    {
        if (!isset($fields['remember'])) {
            return [null, 60];
        }
        $minutes = filter_var($fields['minutes'] ?? '60', FILTER_VALIDATE_INT);
        $scope = $fields['scope'] ?? '';
        if (
            '1' !== $fields['remember'] || !in_array($scope, ['tool', 'connection'], true)
            || false === $minutes || $minutes < 1
        ) {
            throw new ToolFailure('invalid_duration');
        }

        return [$scope, $minutes];
    }
}
