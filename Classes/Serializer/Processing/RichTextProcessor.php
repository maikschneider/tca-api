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
 *
 * The patterns skip over quoted attribute values and use possessive quantifiers,
 * so a large field cannot exhaust the PCRE backtrack limit.
 */
final class RichTextProcessor implements ColumnProcessorInterface
{
    private const ANCHOR = '#<a(\s(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>((?:[^<]++|<(?!/a\s*+>))*+)</a\s*+>#i';

    private const ATTRIBUTE = '#\s+([^\s=/>"\']++)(?:\s*=\s*(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>"\']++)))?#';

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
            self::ANCHOR,
            function (array $anchor) use ($config, $context): string {
                [$anchorHtml, $attributes, $linkText] = $anchor;
                $href = $this->findHref($attributes);
                if ($href === null || !str_starts_with($href['value'], 't3://')) {
                    return $anchorHtml;
                }

                $url = $this->typoLinkProcessor->process(htmlspecialchars_decode($href['value']), $config, $context);
                if (!\is_string($url)) {
                    return $linkText;
                }

                // An unquoted value gets quotes, so a space in the URL cannot start a new attribute.
                $hrefValue = $href['quoted'] ? htmlspecialchars($url) : '"' . htmlspecialchars($url) . '"';

                return '<a' . substr_replace($attributes, $hrefValue, $href['offset'], \strlen($href['value'])) . '>' . $linkText . '</a>';
            },
            $value,
        );

        if ($html === null) {
            throw new \RuntimeException('Rich text links could not be resolved: ' . preg_last_error_msg(), 1765708800);
        }

        return $html;
    }

    /**
     * @return array{value: string, offset: int, quoted: bool}|null
     */
    private function findHref(string $attributes): ?array
    {
        preg_match_all(self::ATTRIBUTE, $attributes, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        foreach ($matches as $attribute) {
            if (strcasecmp((string)$attribute[1][0], 'href') !== 0) {
                continue;
            }
            foreach ([2, 3, 4] as $valueGroup) {
                if (($attribute[$valueGroup][0] ?? null) !== null) {
                    return ['value' => $attribute[$valueGroup][0], 'offset' => $attribute[$valueGroup][1], 'quoted' => $valueGroup !== 4];
                }
            }

            return null;
        }

        return null;
    }
}
