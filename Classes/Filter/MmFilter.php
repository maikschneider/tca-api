<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Filter;

use MaikSchneider\TcaApi\DataAccess\MmTableWhere;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

/**
 * Filter for MM (many-to-many) relations.
 *
 * MM config derivation happens at two lifecycle stages:
 *
 *  1. **Boot time** — {@see preResolve()} is called once by ApiDefinitionLoader.
 *     The derived MM config is baked into the cached FilterDefinition, so
 *     subsequent requests skip the TCA lookup entirely.
 *
 *  2. **Request time** — {@see deriveMmConfigFromTca()} is the fallback inside
 *     {@see apply()} when mm_table is still null on the FilterContext. This
 *     covers unit tests (where no loader ran preResolve) and manually
 *     constructed FilterContext instances without pre-resolved options.
 *
 * The two methods intentionally duplicate the TCA lookup logic:
 * preResolve() is the optimisation (resolve once, cache); deriveMmConfigFromTca()
 * is the safety net ensuring apply() is always self-contained.
 */
final class MmFilter implements FilterInterface, FilterPreResolvableInterface, MultiValueFilterInterface
{
    public function __construct(
        private readonly TcaSchemaFactory $schemaFactory,
    ) {
    }

    public function apply(QueryBuilder $qb, FilterContext $context): void
    {
        if ($context->option('mm_table') === null) {
            $context = $this->deriveMmConfigFromTca($context);
        }

        $values = ValueSet::fromContext($context);
        if ($values->isEmpty()) {
            return;
        }

        $uids = $this->toUids($values->values, $context->column);

        $mmTable      = $context->option('mm_table');
        $mmLocalKey   = $context->option('mm_local_key');
        $mmForeignKey = $context->option('mm_foreign_key');
        $matchAll     = $context->option('match') === 'all';

        $parts = [$this->relatedUidConstraint($qb, $mmLocalKey, $uids)];
        foreach ($context->option('mm_constraints', []) as $col => $val) {
            $parts[] = sprintf('%s = %s', $qb->quoteIdentifier($col), $qb->createNamedParameter($val));
        }
        $tableWhere = (string)$context->option('mm_table_where', '');
        if ($tableWhere !== '') {
            $parts[] = '(' . MmTableWhere::clause($qb, $tableWhere, $mmTable, $mmForeignKey) . ')';
        }

        $subSql = sprintf(
            'SELECT %s FROM %s WHERE %s',
            $qb->quoteIdentifier($mmForeignKey),
            $qb->quoteIdentifier($mmTable),
            implode(' AND ', $parts),
        );

        // match=all: keep only records related to every requested value, counting
        // distinct hits per record rather than intersecting one subquery per value.
        if ($matchAll && \count($uids) > 1) {
            $subSql .= sprintf(
                ' GROUP BY %s HAVING COUNT(DISTINCT %s) = %s',
                $qb->quoteIdentifier($mmForeignKey),
                $qb->quoteIdentifier($mmLocalKey),
                $qb->createNamedParameter(\count($uids), Connection::PARAM_INT),
            );
        }

        $qb->andWhere($values->negate
            ? $qb->expr()->notIn('uid', '(' . $subSql . ')')
            : $qb->expr()->in('uid', '(' . $subSql . ')'));
    }

    /**
     * Validate UIDs before casting and count equivalent forms ("1", "01") once.
     *
     * @param list<scalar> $values
     *
     * @return list<int>
     */
    private function toUids(array $values, string $column): array
    {
        $uids = [];
        foreach ($values as $value) {
            $candidate = \is_bool($value) ? '' : (string)$value;
            $canonical = ltrim($candidate, '0') ?: '0';
            // The round-trip check rejects integer overflow.
            if (!ctype_digit($candidate) || $canonical !== (string)(int)$candidate) {
                throw new FilterValueException(
                    sprintf('Filter "%s" expects numeric record identifiers.', $column),
                );
            }
            $uids[] = (int)$candidate;
        }

        return array_values(array_unique($uids));
    }

    /** @param list<int> $uids */
    private function relatedUidConstraint(QueryBuilder $qb, string $mmLocalKey, array $uids): string
    {
        if (\count($uids) === 1) {
            return sprintf(
                '%s = %s',
                $qb->quoteIdentifier($mmLocalKey),
                $qb->createNamedParameter($uids[0], Connection::PARAM_INT),
            );
        }

        return sprintf(
            '%s IN (%s)',
            $qb->quoteIdentifier($mmLocalKey),
            $qb->createNamedParameter(
                $uids,
                Connection::PARAM_INT_ARRAY,
            ),
        );
    }

    /**
     * Boot-time pre-resolution: derives MM config from TCA and stores it in the
     * FilterDefinition so it gets cached with the ApiDefinition. Returns the
     * definition unchanged when TCA context is unavailable (e.g. unit tests).
     */
    public function preResolve(FilterDefinition $definition): FilterDefinition
    {
        if ($definition->option('mm_table') !== null) {
            return $definition;
        }

        // Guard for unit-test / empty-table contexts
        if ($definition->table === '' || !$this->schemaFactory->has($definition->table)) {
            return $definition;
        }

        $schema = $this->schemaFactory->get($definition->table);
        if (!$schema->hasField($definition->column)) {
            return $definition;
        }

        $config  = $schema->getField($definition->column)->getConfiguration();
        $mmTable = $config['MM'] ?? null;
        if ($mmTable === null) {
            return $definition;
        }

        $hasOppositeField = isset($config['MM_opposite_field']);

        return $definition->withOptions([
            'mm_table'       => $mmTable,
            'mm_local_key'   => $hasOppositeField ? 'uid_local' : 'uid_foreign',
            'mm_foreign_key' => $hasOppositeField ? 'uid_foreign' : 'uid_local',
            'mm_constraints' => $config['MM_match_fields'] ?? [],
            'mm_table_where' => MmTableWhere::of($config),
        ]);
    }

    /**
     * Request-time fallback: derives MM config from TCA when preResolve() was
     * never called (unit tests, manually built contexts). Unlike preResolve(),
     * this method throws on missing fields or absent MM config since a runtime
     * call without valid TCA is an unrecoverable configuration error.
     */
    private function deriveMmConfigFromTca(FilterContext $context): FilterContext
    {
        $schema = $this->schemaFactory->get($context->table);

        if (!$schema->hasField($context->column)) {
            throw new \InvalidArgumentException(
                sprintf('Field %s.%s does not exist in TCA.', $context->table, $context->column),
            );
        }

        $config  = $schema->getField($context->column)->getConfiguration();
        $mmTable = $config['MM'] ?? null;
        if ($mmTable === null) {
            throw new \InvalidArgumentException(
                sprintf('Cannot derive MM table for %s.%s: no MM key in TCA config.', $context->table, $context->column),
            );
        }

        // MM_opposite_field is set when the MM table is owned by the related side (e.g. sys_category_record_mm).
        // In that case uid_local holds the related UID and uid_foreign holds the record UID — reversed from standard MM.
        $hasOppositeField = isset($config['MM_opposite_field']);

        return $context->withOptions([
            'mm_table'       => $mmTable,
            'mm_local_key'   => $hasOppositeField ? 'uid_local' : 'uid_foreign',
            'mm_foreign_key' => $hasOppositeField ? 'uid_foreign' : 'uid_local',
            'mm_constraints' => $config['MM_match_fields'] ?? [],
            'mm_table_where' => MmTableWhere::of($config),
        ]);
    }
}
