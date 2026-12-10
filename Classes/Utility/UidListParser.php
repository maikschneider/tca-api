<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Utility;

use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MathUtility;

final class UidListParser
{
    /**
     * Parse a comma-separated relation value pointing to one table, the way
     * RelationHandler::readList() does: an entry is a plain UID or "tablename_uid".
     * Entries naming another table, and anything not resolving to a positive UID, are dropped.
     *
     * @return list<int> UIDs in stored order
     */
    public static function parse(string $list, string $table): array
    {
        $uids = [];
        foreach (GeneralUtility::trimExplode(',', $list, true) as $entry) {
            $pos    = strrpos($entry, '_');
            $prefix = $pos === false ? '' : trim(substr($entry, 0, $pos));
            $uid    = $pos === false ? $entry : substr($entry, $pos + 1);

            if (MathUtility::canBeInterpretedAsInteger($uid) && (int)$uid > 0 && ($prefix === '' || $prefix === $table)) {
                $uids[] = (int)$uid;
            }
        }

        return $uids;
    }

    /**
     * Map an ordered UID array to rows from an indexed result set, preserving order.
     * UIDs not found in $indexed are filtered out.
     *
     * @param int[]              $uids    Ordered list of UIDs
     * @param array<int, array>  $indexed Result of DataRepository::findByIds — keyed by UID
     */
    public static function mapToRows(array $uids, array $indexed): array
    {
        return array_values(array_filter(array_map(fn (int $uid) => $indexed[$uid] ?? null, $uids)));
    }
}
