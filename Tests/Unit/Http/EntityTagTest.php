<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Unit\Http;

use MaikSchneider\TcaApi\Http\EntityTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntityTagTest extends TestCase
{
    #[DataProvider('ifNoneMatchHeaders')]
    public function testIsListedIn(string $headerPattern, bool $expected): void
    {
        $entityTag = EntityTag::forBody('{"title":"Article"}');
        $opaqueTag = trim((string)$entityTag, 'W/"');

        self::assertSame($expected, $entityTag->isListedIn(sprintf($headerPattern, $opaqueTag)));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ifNoneMatchHeaders(): iterable
    {
        yield 'no header' => ['', false];
        yield 'same tag' => ['W/"%s"', true];
        yield 'same tag, strong' => ['"%s"', true];
        yield 'one of several' => ['"other", W/"%s"', true];
        yield 'suffix of mod_deflate' => ['W/"%s-gzip"', true];
        yield 'suffix of mod_brotli' => ['W/"%s-br"', true];
        yield 'any representation' => ['*', true];
        yield 'other tag' => ['W/"other"', false];
        yield 'tag as part of another' => ['W/"x%s"', false];
    }

    public function testChangesWithTheBody(): void
    {
        self::assertNotSame((string)EntityTag::forBody('a'), (string)EntityTag::forBody('b'));
    }
}
