<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\DataAccess;

use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\QueryHelper;

/**
 * The TCA `MM_table_where` of an MM column, applied like core's RelationHandler::readMM().
 */
final class MmTableWhere
{
    /**
     * @param array<string, mixed> $fieldConfig
     */
    public static function of(array $fieldConfig): string
    {
        return \is_string($fieldConfig['MM_table_where'] ?? null) ? $fieldConfig['MM_table_where'] : '';
    }

    /**
     * The clause for a query on the MM table alone, unaliased. Core replaces `###THIS_UID###`
     * with the uid it reads the relation for, which every row it reads holds in $parentKey,
     * so the marker becomes that column and one query can read the relations of many records.
     * Qualified by the table name, it keeps meaning the read row inside a subquery of the
     * clause; a quoted marker becomes the column too, as core puts the uid into the literal.
     */
    public static function clause(QueryBuilder $qb, string $tableWhere, string $mmTable, string $parentKey): string
    {
        return QueryHelper::stripLogicalOperatorPrefix(str_replace(
            ["'###THIS_UID###'", '###THIS_UID###'],
            $qb->quoteIdentifier($mmTable . '.' . $parentKey),
            QueryHelper::quoteDatabaseIdentifiers($qb->getConnection(), $tableWhere),
        ));
    }

    /**
     * The clause for a query that joins the MM table as $alias to find which records are
     * linked: the link counts if one of its MM rows passes. It is checked in a subquery on
     * the MM table alone, so its columns resolve as in core: qualified by the MM table's
     * name, and unqualified ones the joined table has too.
     *
     * @param array<string, mixed> $matchFields MM_match_fields, so another field's row of the same pair can't pass
     */
    public static function joinedClause(
        QueryBuilder $qb,
        string $tableWhere,
        string $mmTable,
        string $alias,
        string $parentKey,
        string $foreignKey,
        array $matchFields,
    ): string {
        $conditions = [sprintf('%s = %s', $qb->quoteIdentifier($parentKey), $qb->quoteIdentifier($alias . '.' . $parentKey))];
        foreach ($matchFields as $column => $value) {
            $conditions[] = sprintf('%s = %s', $qb->quoteIdentifier($column), $qb->quote((string)$value));
        }
        $conditions[] = '(' . self::clause($qb, $tableWhere, $mmTable, $parentKey) . ')';

        return sprintf(
            '%s IN (SELECT %s FROM %s WHERE %s)',
            $qb->quoteIdentifier($alias . '.' . $foreignKey),
            $qb->quoteIdentifier($foreignKey),
            $qb->quoteIdentifier($mmTable),
            implode(' AND ', $conditions),
        );
    }
}
