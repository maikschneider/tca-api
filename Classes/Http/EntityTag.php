<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Http;

/**
 * Validator of a response body for conditional requests (RFC 9110, section 13).
 *
 * It is weak because web servers compress the body after the API answered.
 *
 * @internal
 */
final readonly class EntityTag implements \Stringable
{
    private function __construct(private string $opaqueTag)
    {
    }

    public static function forBody(string $body): self
    {
        return new self(hash('xxh128', $body));
    }

    public function isListedIn(string $ifNoneMatch): bool
    {
        if (trim($ifNoneMatch) === '*') {
            return true;
        }

        // Apache's mod_deflate and mod_brotli append the encoding to the tag
        // they send, so clients return it with that suffix.
        preg_match_all('/"([^"]*?)(?:-gzip|-br)?"/', $ifNoneMatch, $matches);

        return \in_array($this->opaqueTag, $matches[1], true);
    }

    public function __toString(): string
    {
        return 'W/"' . $this->opaqueTag . '"';
    }
}
