<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;

/** All website languages must cover the same labels, error messages and interpolation parameters. */
final class TranslationCatalogTest extends TestCase
{
    /** A new language needs a native menu label and a complete set of browser forms. */
    public function testLanguageCatalogues(): void
    {
        $directory = dirname(__DIR__, 2) . '/translations';
        $english = self::messages($directory . '/messages.en.yaml');
        $forms = self::messages($directory . '/forms.en.yaml');
        self::assertArrayHasKey('language.name', $english);
        self::assertFileExists($directory . '/messages.de.yaml');

        $catalogues = glob($directory . '/messages.*.yaml');
        self::assertIsArray($catalogues);
        foreach ($catalogues as $file) {
            $name = basename($file);
            $formFile = 'forms.' . substr($name, strlen('messages.'));
            self::assertSame($english, self::messages($file), $name);
            self::assertSame($forms, self::messages($directory . '/' . $formFile), $formFile);
        }
    }

    /**
     * Read each source directly so translator fallbacks cannot hide missing keys.
     *
     * @return array<string, list<string>>
     */
    private static function messages(string $file): array
    {
        self::assertFileExists($file);
        [$domain, $locale] = explode('.', basename($file));
        $catalogue = (new YamlFileLoader())->load($file, $locale, $domain);
        $result = [];
        foreach ($catalogue->all($domain) as $key => $message) {
            if (!is_string($message) || '' === trim($message)) {
                self::fail("Missing text for $key in $file");
            }
            preg_match_all('/%[a-zA-Z0-9_]+%/', $message, $matches);
            $parameters = array_unique($matches[0]);
            sort($parameters);
            $result[$key] = $parameters;
        }
        ksort($result);

        return $result;
    }
}
