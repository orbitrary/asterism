<?php

declare(strict_types=1);

namespace App\Transport;

use App\Version;
use Twig\Environment;

/** Render bundled browser pages. Only controllers choose template names. */
final readonly class HtmlPage
{
    public function __construct(private Environment $twig)
    {
    }

    /**
     * Share the installed version across layouts. Twig escapes user input and translated text.
     *
     * @param array<string, mixed> $context
     */
    public function render(string $template, #[\SensitiveParameter] array $context = []): string
    {
        return $this->twig->render($template, ['version' => Version::current()] + $context);
    }
}
