<?php

declare(strict_types=1);

namespace App\Tests\Transport;

use App\Transport\HtmlPage;
use App\Version;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** All public interfaces use the version shipped in composer.json. */
final class VersionTest extends KernelTestCase
{
    /** Render only the project name and version. Keep placeholders in client names literal. */
    public function testVersionLabel(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('orbitrary/asterism', $manifest['name']);
        self::assertMatchesRegularExpression('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $manifest['version']);
        self::assertSame($manifest['version'], Version::current());
        $html = self::getContainer()->get(HtmlPage::class)->render('consent.html.twig', [
            'name' => '{{version}} & <script>',
            'redirect' => 'https://client.example.org/callback?x=1&y=2',
            'csrf' => 'test-only',
            'ldap' => false,
        ]);
        self::assertStringContainsString('https://client.example.org/callback?x=1&amp;y=2', $html);
        self::assertStringContainsString('<pre>Asterism v' . $manifest['version'] . '</pre>', $html);
        self::assertStringContainsString('{{version}} &amp; &lt;script&gt;', $html);
    }
}
