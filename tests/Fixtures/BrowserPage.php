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
        Assert::assertSame(['MOSAIC'], $page->filterXPath('//title')->extract(['_text']));
        Assert::assertSame(['/assets/style.css'], $page->filterXPath('//link[@rel="stylesheet"]')->extract(['href']));
        Assert::assertCount(1, $page->filterXPath('//link[@rel="icon" and @href="/assets/mark.png"]'));
        Assert::assertCount(1, $page->filterXPath('//img[@src="/assets/mark.png"]'));
        Assert::assertCount(
            1,
            $page->filterXPath('//header[normalize-space(.)="MOSAIC"]//img[@src="/assets/mark.png"]'),
        );
        Assert::assertCount(1, $page->filterXPath('//img[@src="/assets/landscape.webp"]'));
        Assert::assertSame(['MOSAIC v' . Version::current()], $page->filterXPath('//footer/pre')->extract(['_text']));
        Assert::assertStringContainsString(
            "img-src 'self'",
            $client->getResponse()->headers->get('Content-Security-Policy'),
        );
    }
}
