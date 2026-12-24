<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Version;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Check the shared page shell on the actual HTTP response. */
final class BrowserPage
{
    /** Each browser page shares the title, stylesheet, favicon, branded header and landscape. */
    public static function assertLayout(KernelBrowser $client): void
    {
        $page = $client->getCrawler();
        Assert::assertSame(['Asterism'], $page->filterXPath('//title')->extract(['_text']));
        Assert::assertSame(['/assets/style.css'], $page->filterXPath('//link[@rel="stylesheet"]')->extract(['href']));
        Assert::assertCount(1, $page->filterXPath('//link[@rel="icon" and @href="/assets/mark.png"]'));
        Assert::assertCount(1, $page->filterXPath('//link[@rel="icon" and @href="/assets/favicon.svg"]'));
        Assert::assertSame(
            ['/assets/asterism-dark.svg', '/assets/landscape-dark.webp', '/assets/orbitrary-dark.svg'],
            $page->filterXPath('//picture/source[contains(@media, "prefers-color-scheme: dark")]')->extract(['srcset']),
        );
        Assert::assertCount(
            1,
            $page->filterXPath('//footer/picture/img[@alt="Orbitrary" and @src="/assets/orbitrary-light.svg"]'),
        );
        Assert::assertCount(1, $page->filterXPath('//footer[normalize-space(.)=normalize-space(pre)]'));
        Assert::assertCount(
            1,
            $page->filterXPath('//header//img[@alt="Asterism" and @src="/assets/asterism-light.svg"]'),
        );
        Assert::assertCount(1, $page->filterXPath('//img[@src="/assets/landscape.webp"]'));
        Assert::assertSame(['Asterism v' . Version::current()], $page->filterXPath('//footer/pre')->extract(['_text']));
        Assert::assertStringContainsString(
            "img-src 'self'",
            $client->getResponse()->headers->get('Content-Security-Policy'),
        );
    }
}
