<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tca;

/**
 * The order of an inline (foreign_field) relation, as core's RelationHandler reads it:
 * `foreign_sortby`, else `foreign_default_sortby`, else the child table's `ctrl.sortby`,
 * else its `ctrl.default_sortby`.
 */
final class InlineSorting
{
    /**
     * @param array<string, mixed> $fieldConfig TCA config of the inline column
     * @return string ORDER BY clause in TCA syntax (e.g. "sorting" or "title DESC"), '' for none
     */
    public static function orderBy(string $foreignTable, array $fieldConfig): string
    {
        $ctrl = $GLOBALS['TCA'][$foreignTable]['ctrl'] ?? [];
        $candidates = [
            $fieldConfig['foreign_sortby'] ?? null,
            $fieldConfig['foreign_default_sortby'] ?? null,
            \is_array($ctrl) ? ($ctrl['sortby'] ?? null) : null,
            \is_array($ctrl) ? ($ctrl['default_sortby'] ?? null) : null,
        ];
        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }
}
