<?php

declare(strict_types=1);

namespace App\Transport;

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
use Twig\Markup;

/** Only the local, restricted Markdown converter may produce trusted HTML for release notes. */
final class UpdatePanel
{
    /** Long or invalid entries stay readable as escaped text. */
    public static function notes(string $text): Markup
    {
        if (strlen($text) <= 32768) {
            try {
                return new Markup((string) self::markdown()->convert($text), 'UTF-8');
            } catch (\Exception) {
                // A formatting error must not interrupt the local status check.
            }
        }

        $plain = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return new Markup('<pre>' . $plain . '</pre>', 'UTF-8');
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
