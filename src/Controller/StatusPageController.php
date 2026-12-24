<?php

declare(strict_types=1);

namespace App\Controller;

use App\Gateway\Readiness;
use App\Transport\HtmlPage;
use App\Update\UpdateFeed;
use App\Version;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Render local readiness and a separate public release notice without using caller credentials. */
final readonly class StatusPageController
{
    public function __construct(
        private Readiness $readiness,
        private ClockInterface $clock,
        private UpdateFeed $updates,
        #[Autowire(env: 'default::ASTERISM_UPDATE_CHANNEL')] private ?string $channel,
    ) {
    }

    /** Skip the feed on invalid configuration. An unavailable feed never changes local readiness. */
    #[Route('/', name: 'status_page', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $config = $this->readiness->configuration();
        $ready = null !== $config;
        $manual = $request->isMethod('POST') && 'updates' === $request->request->get('check');
        $update = $config?->updates->enabled
            ? $this->updates->get($config->updates, Version::current(), $this->channel, $manual)
            : null;
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $html = HtmlPage::Status->render([
            '{{state}}' => $ready ? 'ready' : 'unavailable',
            '{{label}}' => $ready ? 'Ready' : 'Unavailable',
            '{{timestamp}}' => $now->format(DATE_ATOM),
            '{{time}}' => $now->format('H:i:s'),
        ], update: $update, manual: $manual);

        return new Response($html, headers: [
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'self'; font-src 'self'; "
                . "base-uri 'none'; frame-ancestors 'none'; form-action 'self'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
