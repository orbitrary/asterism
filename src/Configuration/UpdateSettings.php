<?php

declare(strict_types=1);

namespace App\Configuration;

/** Public release feed and refresh interval in minutes. The feed never receives gateway credentials. */
final readonly class UpdateSettings
{
    public function __construct(
        public bool $enabled = true,
        public int $interval = 480,
        public string $source = 'https://docs.aavion.dev/versions.json',
    ) {
        if (!self::validUrl($source)) {
            throw new InvalidConfiguration('Invalid update source. Use a fixed HTTPS URL.');
        }
    }

    /** Feed and download URLs may include queries. Require valid escapes to exclude environment references. */
    public static function validUrl(string $url): bool
    {
        return strlen($url) <= 2048 && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)
            && null === parse_url($url, PHP_URL_USER) && 0 !== parse_url($url, PHP_URL_PORT)
            && !strpbrk($url, "\\#<>\"") && !preg_match('/%(?![0-9a-f]{2})/i', $url);
    }

    /** JSON Schema accepts integer-valued floats. Normalize them before passing the validated options. */
    public static function fromConfig(?\stdClass $node, ?string $defaultSource = null): self
    {
        $options = (array) $node;
        if (null !== $defaultSource && '' !== $defaultSource) {
            $options['source'] ??= $defaultSource;
        }
        if (isset($options['interval'])) {
            $options['interval'] = (int) $options['interval'];
        }

        return new self(...$options);
    }
}
