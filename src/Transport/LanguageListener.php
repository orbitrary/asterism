<?php

declare(strict_types=1);

namespace App\Transport;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** Select a language for the browser UI without starting a session or changing API responses. */
final readonly class LanguageListener
{
    private const COOKIE = 'ASTERISM_LANG';
    private const PAGES = ['status_page', 'authorize', 'consent', 'callback', 'confirm', 'credentials'];

    /** @param list<string> $locales */
    public function __construct(
        #[Autowire('%kernel.enabled_locales%')]
        private array $locales,
    ) {
    }

    /** Leave bearer and OAuth protocol requests untouched. */
    private static function browser(?string $route): bool
    {
        return in_array($route, self::PAGES, true) || str_starts_with($route ?? '', 'portal_');
    }

    /** Run after routing and before Symfony sets the translator locale. */
    #[AsEventListener(priority: 20)]
    public function select(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !self::browser($route)) {
            return;
        }

        $choice = $request->query->all()['lang'] ?? null;
        if (
            ('status_page' === $route || str_starts_with($route, 'portal_'))
            && $request->isMethod('GET') && in_array($choice, $this->locales, true)
        ) {
            $request->attributes->set('_language_choice', $choice);
        } else {
            $choice = $request->cookies->get(self::COOKIE);
        }

        $request->attributes->set(
            '_locale',
            in_array($choice, $this->locales, true) ? $choice : $request->getPreferredLanguage($this->locales),
        );
    }

    /** Persist only an explicit selection. Never attach language headers to protocol messages or redirects. */
    #[AsEventListener(priority: -10)]
    public function remember(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $headers = $event->getResponse()->headers;
        if (
            !$event->isMainRequest() || !self::browser($request->attributes->get('_route'))
            || !str_starts_with($headers->get('Content-Type') ?? '', 'text/html')
        ) {
            return;
        }

        $headers->set('Content-Language', str_replace('_', '-', $request->getLocale()));
        $choice = $request->attributes->get('_language_choice');
        if (is_string($choice) && $choice !== $request->cookies->get(self::COOKIE)) {
            $headers->setCookie(Cookie::create(self::COOKIE, $choice, '+1 year', secure: $request->isSecure()));
        }
    }
}
