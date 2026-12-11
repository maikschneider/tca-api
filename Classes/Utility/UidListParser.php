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
        return array_column(self::parseTableUidList($list, [$table]), 'uid');
    }

    /**
     * Parse a comma-separated relation value pointing to several tables, the way
     * RelationHandler::readList() does: an entry is "tablename_uid" or a plain UID of
     * the first table, or of the second table if negative. Tables without TCA don't
     * count, entries naming any other table and anything not resolving to a positive
     * UID are dropped.
     *
     * @param list<string> $tables
     * @return list<array{table: string, uid: int}> items in stored order
     */
    public static function parseTableUidList(string $list, array $tables): array
    {
        $tables = array_values(array_unique(array_filter($tables, static fn (string $table): bool => isset($GLOBALS['TCA'][$table]))));
        $first  = $tables[0] ?? null;
        $second = $tables[1] ?? null;
        if ($first === null) {
            return [];
        }

        $items = [];
        foreach (GeneralUtility::trimExplode(',', $list, true) as $entry) {
            $pos    = strrpos($entry, '_');
            $prefix = $pos === false ? '' : trim(substr($entry, 0, $pos));
            $uid    = $pos === false ? $entry : substr($entry, $pos + 1);
            if (!MathUtility::canBeInterpretedAsInteger($uid) || (int)$uid === 0) {
                continue;
            }

            $uid = (int)$uid;
            // Core tests the prefix for truthiness, so "0_5" is a plain UID as well.
            $table = $prefix !== '' && $prefix !== '0' ? $prefix : ($second !== null && $uid < 0 ? $second : $first);
            $uid   = $second !== null ? abs($uid) : $uid;
            if ($uid > 0 && \in_array($table, $tables, true)) {
                $items[] = ['table' => $table, 'uid' => $uid];
            }
        }

        return $items;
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
