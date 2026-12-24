<?php

declare(strict_types=1);

namespace App\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/** Correlate route matches without recording client-supplied query strings or operation names. */
final class RouteLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger, private readonly RequestId $requests)
    {
    }

    /** Keep the route name and method. Only fixed paths can be logged verbatim. */
    public function log(mixed $level, string|\Stringable $message, #[\SensitiveParameter] array $context = []): void
    {
        if (isset($context['request_uri'])) {
            unset($context['route_parameters']);
            if (in_array($context['route'] ?? '', ['gateway', 'direct'], true)) {
                unset($context['request_uri']);
            } else {
                $context['request_uri'] = explode('?', $context['request_uri'], 2)[0];
            }
        }
        if (null !== $id = $this->requests->current()) {
            $context['request_id'] = $id;
            $message .= ' request_id={request_id}';
        }

        $this->logger->log($level, $message, $context);
    }
}
