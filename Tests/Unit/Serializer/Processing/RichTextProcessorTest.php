<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Unit\Serializer\Processing;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use PHPUnit\Framework\TestCase;

final class RichTextProcessorTest extends TestCase
{
    public function testHtmlStaysAsStoredWithoutRequest(): void
    {
        $globalRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        unset($GLOBALS['TYPO3_REQUEST']);
        $processor = (new \ReflectionClass(RichTextProcessor::class))->newInstanceWithoutConstructor();

        try {
            self::assertSame(
                '<a href="t3://page?uid=1">home</a>',
                $processor->process('<a href="t3://page?uid=1">home</a>', new ColumnDefinition(groups: null), []),
            );
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $globalRequest;
        }
    }
}
