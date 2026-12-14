<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer\Processing;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;

/**
 * Resolves the typolinks (t3://…) that the RTE stores in anchor hrefs, so API
 * clients receive the same URLs the frontend renders via lib.parseFunc_RTE.
 *
 * Each href goes through TypoLinkProcessor. A link it resolves to null, e.g. a
 * page that is deleted or unavailable in the request language, is unwrapped to
 * its text like the frontend does; link types it does not resolve stay as stored.
 */
final class RichTextProcessor implements ColumnProcessorInterface
{
    private const TYPOLINK_ANCHOR = '/<a\b([^>]*?)\bhref="(t3:\/\/[^"]*)"([^>]*)>(.*?)<\/a>/is';

    public function __construct(
        private readonly TypoLinkProcessor $typoLinkProcessor,
    ) {
    }

    public function process(mixed $value, ColumnDefinition $config, array $context): mixed
    {
        if (!\is_string($value) || !str_contains($value, 't3://')) {
            return $value;
        }

        $html = preg_replace_callback(
            self::TYPOLINK_ANCHOR,
            function (array $anchor) use ($config, $context): string {
                [, $attributesBefore, $typoLink, $attributesAfter, $linkText] = $anchor;
                $url = $this->typoLinkProcessor->process(htmlspecialchars_decode($typoLink), $config, $context);

                if (!\is_string($url)) {
                    return $linkText;
                }

                return '<a' . $attributesBefore . 'href="' . htmlspecialchars($url) . '"' . $attributesAfter . '>' . $linkText . '</a>';
            },
            $value,
        );

        if ($html === null) {
            throw new \RuntimeException('Rich text links could not be resolved: ' . preg_last_error_msg(), 1765708800);
        }

        return $html;
    }
}
