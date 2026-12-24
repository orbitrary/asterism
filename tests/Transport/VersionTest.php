<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Transport\HtmlPage;
use App\Version;
use PHPUnit\Framework\TestCase;

/** All public interfaces use the version shipped in composer.json. */
final class VersionTest extends TestCase
{
    /** Render only the project name and version. Keep placeholders in client names literal. */
    public function testVersionLabel(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('orbitrary/asterism', $manifest['name']);
        self::assertMatchesRegularExpression('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $manifest['version']);
        self::assertSame($manifest['version'], Version::current());
        $html = HtmlPage::Consent->render(['{{name}}' => '{{version}} & <script>']);
        self::assertStringContainsString('<pre>Asterism v' . $manifest['version'] . '</pre>', $html);
        self::assertStringContainsString('{{version}} &amp; &lt;script&gt;', $html);
    }
}
