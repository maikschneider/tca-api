<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Filter;

use Doctrine\DBAL\ParameterType;
use MaikSchneider\TcaApi\DataAccess\MmTableWhere;
use MaikSchneider\TcaApi\DataAccess\PreviewOverlay;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\EndTimeRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendGroupRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Resolves a dotted relation path and builds the `{uid} IN (subquery)` set that maps a
 * related record back to the holder record. Shared by {@see RelationPathFilter} (whole
 * filter) and {@see SearchFilter} (one OR-part per related column).
 *
 * The subquery is built inside-out and de-duplicating, so pagination/counts stay correct,
 * and every hop is built through a table-bound QueryBuilder so enable-field restrictions
 * (deleted, hidden, start/end time, fe_group) apply at each level. Only the resource rows'
 * own time window is left to the outer query. All leaf parameters are
 * namespaced onto the outer query builder to avoid `:dcValue*` collisions.
 */
final class RelationSubqueryBuilder
{
    /**
     * Hard cap on the number of relation hops in a single path (the leaf column is not a
     * hop). Bounds the depth of nested subqueries so a misconfigured path cannot generate
     * an unbounded query.
     */
    public const MAX_RELATION_HOPS = 3;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly RelationResolver $resolver,
        private readonly PreviewOverlay $previewOverlay,
    ) {
    }

    /**
     * Resolves and validates a dotted path into its hops, leaf table and leaf column.
     * Throws on an unknown relation segment, unknown leaf column, or too many hops — used
     * for boot-time validation via preResolve().
     *
     * @return array{0: list<RelationHop>, 1: string, 2: string}
     *
     * @throws \InvalidArgumentException
     */
    public function resolvePath(string $table, string $path): array
    {
        $segments   = explode('.', $path);
        $leafColumn = (string)array_pop($segments);
        if ($segments === [] || $leafColumn === '') {
            throw new \InvalidArgumentException(
                sprintf('Relation path "%s" must be of the form "relation.….column".', $path),
            );
        }

        if (\count($segments) > self::MAX_RELATION_HOPS) {
            throw new \InvalidArgumentException(sprintf(
                'Relation path "%s" exceeds the maximum of %d relation hops.',
                $path,
                self::MAX_RELATION_HOPS,
            ));
        }

        $hops    = [];
        $current = $table;
        foreach ($segments as $segment) {
            $hop     = $this->resolver->resolve($current, $segment);
            $hops[]  = $hop;
            $current = $hop->targetTable;
        }

        // The leaf column is compared in SQL against the resolved leaf table, so a typo
        // there would otherwise only fail at runtime. Reject it here (i.e. at boot) —
        // guarded so a leaf table without TCA columns is not falsely rejected, and the
        // universal system columns uid/pid (absent from TCA `columns`) are allowed.
        $leafColumns = $GLOBALS['TCA'][$current]['columns'] ?? null;
        if (\is_array($leafColumns)
            && $leafColumn !== 'uid'
            && $leafColumn !== 'pid'
            && !isset($leafColumns[$leafColumn])
        ) {
            throw new \InvalidArgumentException(sprintf(
                'Relation path: leaf column "%s.%s" is not a known TCA column.',
                $current,
                $leafColumn,
            ));
        }

        return [$hops, $current, $leafColumn];
    }

    /**
     * Builds the SQL selecting the holder-table UIDs for a resolved path. The leaf WHERE is
     * populated by $applyLeaf against a query builder scoped to the leaf table (alias `leaf`).
     * The returned SQL is meant to be wrapped by the caller as `{alias}.uid IN (<sql>)`.
     *
     * @param list<RelationHop>                     $hops
     * @param \Closure(QueryBuilder, string): void  $applyLeaf
     */
    public function buildUidSubquery(
        QueryBuilder $outerQb,
        array $hops,
        string $leafTable,
        string $paramPrefix,
        \Closure $applyLeaf,
    ): string {
        if ($this->previewOverlay->isPreview()) {
            return $this->buildPreviewUidSet($outerQb, $hops, $leafTable, $paramPrefix, $applyLeaf);
        }

        $leafQb = $this->queryBuilder($leafTable);
        $leafQb->select('leaf.uid')->from($leafTable, 'leaf');
        $applyLeaf($leafQb, 'leaf');

        $currentSet = $this->rebindParameters($leafQb, $outerQb, $paramPrefix);

        for ($i = \count($hops) - 1; $i >= 0; $i--) {
            $currentSet = $this->wrapHop($hops[$i], $currentSet, $i);
        }

        return $currentSet;
    }

    private function wrapHop(RelationHop $hop, string $innerSet, int $level): string
    {
        $srcAlias = 'src' . $level;
        $sub      = $this->queryBuilder($hop->sourceTable);
        if ($level === 0) {
            // The holder rows are the outer query's own rows: their time window is the outer
            // query's business, which may lift it to look ahead at scheduled records.
            $sub->getRestrictions()->removeByType(StartTimeRestriction::class)->removeByType(EndTimeRestriction::class);
        }
        $sub->select($srcAlias . '.uid')->from($hop->sourceTable, $srcAlias);

        if ($hop->kind === RelationHop::KIND_MM) {
            // Source rows linked through the MM table to a UID in the inner set.
            $mmAlias = 'mm' . $level;
            $sub->join(
                $srcAlias,
                $hop->mmTable,
                $mmAlias,
                $sub->expr()->eq($mmAlias . '.' . $hop->mmSourceKey, $sub->quoteIdentifier($srcAlias . '.uid')),
            )->where($sub->expr()->in($mmAlias . '.' . $hop->mmTargetKey, '(' . $innerSet . ')'));

            foreach ($hop->mmMatch as $col => $val) {
                $sub->andWhere($sub->expr()->eq($mmAlias . '.' . $col, $sub->quote((string)$val)));
            }
            if ($hop->mmTableWhere !== '') {
                $sub->andWhere(MmTableWhere::joinedClause($sub, $hop->mmTableWhere, (string)$hop->mmTable, $mmAlias, (string)$hop->mmSourceKey, (string)$hop->mmTargetKey, $hop->mmMatch));
            }

            return $sub->getSQL();
        }

        if ($hop->kind === RelationHop::KIND_INLINE) {
            // Source rows whose inline child (back-pointing via foreignField) is in the
            // inner set. Joining the child table restricts it too; the parent stays
            // restricted through the source table this query is built on.
            $childAlias = 'inl' . $level;
            $sub->join(
                $srcAlias,
                $hop->targetTable,
                $childAlias,
                $sub->expr()->eq($childAlias . '.' . $hop->foreignField, $sub->quoteIdentifier($srcAlias . '.uid')),
            )->where($sub->expr()->in($childAlias . '.uid', '(' . $innerSet . ')'));

            if ($hop->foreignTableField !== null) {
                $sub->andWhere($sub->expr()->eq(
                    $childAlias . '.' . $hop->foreignTableField,
                    $sub->quote($hop->sourceTable),
                ));
            }
            foreach ($hop->foreignMatchFields as $col => $val) {
                $sub->andWhere($sub->expr()->eq($childAlias . '.' . $col, $sub->quote((string)$val)));
            }

            return $sub->getSQL();
        }

        // FK hop: source rows whose fkColumn points into the inner set.
        $sub->where($sub->expr()->in($srcAlias . '.' . $hop->fkColumn, '(' . $innerSet . ')'));

        return $sub->getSQL();
    }

    /**
     * In a preview the holder uids are collected in PHP, reading each relation as the
     * embeddings read it: workspace versions change relations by uid (MM links stored
     * against a version, a child handed to another parent), which SQL on the live rows
     * can't follow, and records the previewing user may not read keep their live state.
     * The leaf condition compares the values of the live or new records.
     *
     * @param list<RelationHop>                     $hops
     * @param \Closure(QueryBuilder, string): void  $applyLeaf
     */
    private function buildPreviewUidSet(
        QueryBuilder $outerQb,
        array $hops,
        string $leafTable,
        string $paramPrefix,
        \Closure $applyLeaf,
    ): string {
        $leafQb = $this->previewQueryBuilder($leafTable);
        $leafQb->select('leaf.*')->from($leafTable, 'leaf');
        $applyLeaf($leafQb, 'leaf');
        $uids = $this->previewUids($leafTable, $leafQb->executeQuery()->fetchAllAssociative());

        for ($i = \count($hops) - 1; $i >= 0; $i--) {
            $uids = $this->previewSourceUids($hops[$i], $uids);
            // The holder rows are the outer query's own rows, deeper ones must be visible.
            if ($i > 0) {
                $uids = $this->previewUids($hops[$i]->sourceTable, $this->previewRowsByUid($hops[$i]->sourceTable, $uids));
            }
        }

        $holderTable = $hops[0]->sourceTable;
        // The outer query selects a moved holder through its move pointer, a version uid.
        $uids = [...$uids, ...array_values($this->previewOverlay->workspaceVersionUids($holderTable, $uids))];
        $set = $this->connectionPool->getQueryBuilderForTable($holderTable);
        $set->getRestrictions()->removeAll();
        $set->select('holder.uid')
            ->from($holderTable, 'holder')
            ->where($set->expr()->in('holder.uid', $set->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)));

        return $this->rebindParameters($set, $outerQb, $paramPrefix);
    }

    /**
     * Live uids of the source records whose relation, as the preview reads it, includes
     * one of the target records $uids.
     *
     * @param list<int> $uids
     * @return list<int>
     */
    private function previewSourceUids(RelationHop $hop, array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        if ($hop->kind === RelationHop::KIND_MM) {
            // Candidates hold a link to a target or its version; mmLinks() decides.
            $targetKeys = [...$uids, ...array_values($this->previewOverlay->workspaceVersionUids($hop->targetTable, $uids))];
            $mm = $this->connectionPool->getQueryBuilderForTable((string)$hop->mmTable);
            $mm->getRestrictions()->removeAll();
            $mm->select((string)$hop->mmSourceKey)
                ->from((string)$hop->mmTable)
                ->where($mm->expr()->in((string)$hop->mmTargetKey, $mm->createNamedParameter($targetKeys, Connection::PARAM_INT_ARRAY)));
            foreach ($hop->mmMatch as $col => $val) {
                $mm->andWhere($mm->expr()->eq($col, $mm->createNamedParameter($val)));
            }
            $candidates = array_values(array_filter($this->previewOverlay->liveUids(
                $hop->sourceTable,
                array_map(intval(...), $mm->executeQuery()->fetchFirstColumn()),
            )));

            $links = $this->previewOverlay->mmLinks($hop->targetTable, $candidates, (string)$hop->mmTable, (string)$hop->mmSourceKey, (string)$hop->mmTargetKey, $hop->mmMatch, $hop->sourceTable, $hop->mmTableWhere);

            return array_values(array_unique(array_column(
                array_filter($links, static fn (array $link): bool => \in_array($link[1], $uids, true)),
                0,
            )));
        }

        if ($hop->kind === RelationHop::KIND_INLINE) {
            // The children, overlaid, name their parent.
            $parents = [];
            foreach ($this->previewOverlay->rows($hop->targetTable, $this->previewRowsByUid($hop->targetTable, $uids), false) as $child) {
                $matches = $hop->foreignTableField === null || (string)($child[$hop->foreignTableField] ?? '') === $hop->sourceTable;
                foreach ($hop->foreignMatchFields as $col => $val) {
                    $matches = $matches && (string)($child[$col] ?? '') === (string)$val;
                }
                if ($matches) {
                    $parents[] = (int)$child[(string)$hop->foreignField];
                }
            }

            return array_values(array_unique($parents));
        }

        // FK: the overlaid source row points into the set; its version may point elsewhere.
        $fkColumn = (string)$hop->fkColumn;
        $pointsIntoSet = static fn (QueryBuilder $qb) => $qb->andWhere($qb->expr()->in($fkColumn, $qb->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)));
        $sources = $this->previewQueryBuilder($hop->sourceTable);
        $sources->select('uid')->from($hop->sourceTable);
        $pointsIntoSet($sources);
        $candidates = [
            ...array_map(intval(...), $sources->executeQuery()->fetchFirstColumn()),
            ...$this->previewOverlay->versionedLiveUids($hop->sourceTable, $pointsIntoSet),
        ];

        $rows = array_filter(
            $this->previewOverlay->rows($hop->sourceTable, $this->previewRowsByUid($hop->sourceTable, array_values(array_unique($candidates))), false),
            static fn (array $row): bool => \in_array((int)$row[$fkColumn], $uids, true),
        );

        return array_values(array_unique(array_map(static fn (array $row): int => (int)$row['uid'], $rows)));
    }

    /**
     * The raw rows with these uids, as a preview selects them.
     *
     * @param list<int> $uids
     * @return list<array<string, mixed>>
     */
    private function previewRowsByUid(string $table, array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        $qb = $this->previewQueryBuilder($table);

        return $qb->select('*')
            ->from($table)
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Live uids of the records the preview shows among the raw rows.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function previewUids(string $table, array $rows): array
    {
        return array_values(array_unique(array_map(
            static fn (array $row): int => (int)$row['uid'],
            $this->previewOverlay->rows($table, $rows, false),
        )));
    }

    private function previewQueryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->setRestrictions($this->previewOverlay->restrictions($table));

        return $qb;
    }

    /**
     * Core's frontend restrictions for the request's context, so the related records
     * follow the workspace and a preview's visibility like the records they filter.
     * Frontend user groups stay unchecked here, as before.
     */
    private function queryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->setRestrictions(GeneralUtility::makeInstance(FrontendRestrictionContainer::class));
        $qb->getRestrictions()->removeByType(FrontendGroupRestriction::class);

        return $qb;
    }

    /**
     * Lifts every parameter bound on $from onto $to under a unique prefix, and rewrites
     * the corresponding placeholders in $from's SQL. Returns the rewritten SQL.
     */
    private function rebindParameters(QueryBuilder $from, QueryBuilder $to, string $prefix): string
    {
        $sql    = $from->getSQL();
        $params = $from->getParameters();
        if ($params === []) {
            return $sql;
        }

        $types = $from->getParameterTypes();

        $sql = preg_replace_callback(
            '/:(\w+)/',
            static fn (array $m): string => \array_key_exists($m[1], $params) ? ':' . $prefix . $m[1] : $m[0],
            $sql,
        ) ?? $sql;

        foreach ($params as $name => $value) {
            $to->setParameter($prefix . $name, $value, $types[$name] ?? ParameterType::STRING);
        }

        return $sql;
    }
}
