<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiTestFailingPageRecord;

use TYPO3\CMS\Core\Domain\Event\RecordCreationEvent;

/**
 * Throws while TYPO3 creates the record of page FAILING_PAGE_UID, like a project
 * listener that needs frontend TypoScript the API context doesn't load.
 */
final class FailingPageRecordListener
{
    public const FAILING_PAGE_UID = 2;

    public function __invoke(RecordCreationEvent $event): void
    {
        $rawRecord = $event->getRawRecord();
        if ($rawRecord->getMainType() === 'pages' && $rawRecord->getUid() === self::FAILING_PAGE_UID) {
            throw new \RuntimeException('Setup array has not been initialized.', 1700841298);
        }
    }
}
