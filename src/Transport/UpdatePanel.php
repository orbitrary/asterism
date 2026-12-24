<?php

declare(strict_types=1);

namespace App\Transport;

use App\Update\UpdateNotice;
use App\Update\UpdateResult;
use App\Version;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/** Render public information only. The optional download URL was validated when the feed was read. */
final class UpdatePanel
{
    /** Report the actual check time, including when visitors share a recent manual result. */
    public static function feedback(UpdateResult $result): string
    {
        if (null === $result->checkedAt) {
            return $result->notice
                ? 'Update check unavailable. Showing the last known release.'
                : 'Update check unavailable. Try again later.';
        }

        $time = gmdate('H:i:s', $result->checkedAt);

        return $result->notice ? "Checked for updates at $time UTC." : "No updates available. Checked at $time UTC.";
    }

    /** Render the combined notes once, preserving the headings supplied by the release service. */
    public static function render(UpdateNotice $update): string
    {
        $link = null === $update->download ? '' : sprintf(
            '<a href="%s" rel="noreferrer">Download <b aria-hidden="true">↗</b></a>',
            htmlspecialchars($update->download, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );

        return strtr(file_get_contents(__DIR__ . '/../../resources/update.html'), [
            '{{target}}' => htmlspecialchars($update->version),
            '{{installed}}' => htmlspecialchars(Version::current()),
            '{{download}}' => $link,
            '{{notes}}' => self::notes($update->changelog),
        ]);
    }

    /** Long or unparseable entries remain readable without expensive inline parsing. */
    private static function notes(string $text): string
    {
        if ('' === $text) {
            return '<p>No release notes provided.</p>';
        }
        if (strlen($text) <= 32768) {
            try {
                return (string) self::markdown()->convert($text);
            } catch (\Exception) {
                // A formatting error must not interrupt the local status check.
            }
        }

        return '<pre>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
    }

    /** Display link and image labels without allowing remote content to add navigation or requests. */
    private static function markdown(): MarkdownConverter
    {
        $environment = new Environment([
            'html_input' => 'escape', 'allow_unsafe_links' => false,
            'max_nesting_level' => 12, 'max_delimiters_per_line' => 128,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $labels = new class implements NodeRendererInterface {
            /** Keep release headings below the local update title. */
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string|\Stringable
            {
                $label = $childRenderer->renderNodes($node->children());

                return $node instanceof Heading ? new HtmlElement('h' . max(3, $node->getLevel()), [], $label) : $label;
            }
        };
        foreach ([Link::class, Image::class, Heading::class] as $node) {
            $environment->addRenderer($node, $labels, 10);
        }

        return new MarkdownConverter($environment);
    }
}
