<?php

declare(strict_types=1);

namespace App\Logging;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** Share a server-generated identifier across the main request and its workflow steps. */
final readonly class RequestId
{
    private const ATTRIBUTE = '_asterism_request_id';
    public const HEADER = 'X-Request-ID';

    public function __construct(private RequestStack $requests)
    {
    }

    /** Keep state on the main request. CLI probes and later requests cannot inherit an ID. */
    public function current(): ?string
    {
        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return null;
        }
        if (!$request->attributes->has(self::ATTRIBUTE)) {
            $request->attributes->set(self::ATTRIBUTE, bin2hex(random_bytes(12)));
        }

        return $request->attributes->get(self::ATTRIBUTE);
    }

    /** Include the ID even when authentication or input validation stopped dispatch. */
    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && null !== $id = $this->current()) {
            $event->getResponse()->headers->set(self::HEADER, $id);
        }
    }
}
