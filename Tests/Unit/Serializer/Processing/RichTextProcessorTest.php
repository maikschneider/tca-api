<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Unit\Serializer\Processing;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\Processing\RichTextProcessor;
use MaikSchneider\TcaApi\Serializer\Processing\TypoLinkProcessor;
use PHPUnit\Framework\TestCase;

final class RichTextProcessorTest extends TestCase
{
    public function testFailedMatchingThrowsInsteadOfReturningNull(): void
    {
        $typoLinkProcessor = (new \ReflectionClass(TypoLinkProcessor::class))->newInstanceWithoutConstructor();
        $processor = new RichTextProcessor($typoLinkProcessor);
        $backtrackLimit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->expectExceptionCode(1765708800);
            $this->expectExceptionMessage('Backtrack limit exhausted');
            $processor->process('<a href="t3://page?uid=1">home</a>', new ColumnDefinition(groups: null), []);
        } finally {
            ini_set('pcre.backtrack_limit', (string)$backtrackLimit);
        }
    }
}
