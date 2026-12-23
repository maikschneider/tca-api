<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\DataAccess;

use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\DecimalType;
use Doctrine\DBAL\Types\FloatType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;
use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\StoragePidResolver;
use MaikSchneider\TcaApi\Filter\FilterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\QueryHelper;
use TYPO3\CMS\Core\Database\Query\Restriction\EndTimeRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendGroupRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\StartTimeRestriction;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class DataRepository
{
    /** @var array<string, FilterInterface>|null */
    private ?array $filterMap = null;

    /**
     * @param iterable<FilterInterface> $filterHandlers
     */
    public function __construct(
        private readonly ConnectionPool $connectionPool,
        #[AutowireIterator('tca_api.filter')]
        private readonly iterable $filterHandlers,
        private readonly PreviewOverlay $previewOverlay,
    ) {
    }

    public function findByIds(string $table, array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        $qb = $this->queryBuilder($table);
        $rows = $qb->select('*')
            ->from($table)
            ->where(
                $qb->expr()->in('uid', array_map(
                    fn (int $uid) => $qb->createNamedParameter($uid),
                    $uids,
                ))
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $indexed = [];
        foreach ($this->previewOverlay->rows($table, $rows, false) as $row) {
            $indexed[(int)$row['uid']] = $row;
        }

        return $indexed;
    }

    /**
     * Language-aware bulk fetch: fetches rows by UID and applies language overlay.
     *
     * Restricts to default-language rows (sys_language_uid IN (0, -1)) so that
     * translated rows stored under different UIDs are excluded from the base fetch,
     * then overlays the result set with translations for the requested language.
     * Returns rows indexed by their default-language UID.
     *
     * When $language is null or the table has no language support, behaves
     * identically to findByIds().
     */
    public function findByIdsWithOverlay(string $table, array $uids, ?SiteLanguage $language): array
    {
        if ($uids === []) {
            return [];
        }

        $qb = $this->queryBuilder($table);
        $qb->select('*')
            ->from($table)
            ->where(
                $qb->expr()->in('uid', array_map(
                    fn (int $uid) => $qb->createNamedParameter($uid),
                    $uids,
                ))
            );

        $this->applyLanguageConstraintForTable($qb, $table, $language);

        $rows = $this->previewOverlay->rows($table, $qb->executeQuery()->fetchAllAssociative(), false);

        if ($language !== null && $language->getLanguageId() !== 0 && $rows !== []) {
            $rows = $this->applyLanguageOverlayForTable($rows, $table, $language);
        }

        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(int)$row['uid']] = $row;
        }

        return $indexed;
    }

    /**
     * @param bool $ignoreEnableFields Also return a hidden, scheduled or group-restricted record (enable
     *                                 fields hidden, starttime, endtime, fe_group); deleted and
     *                                 workspace records stay excluded.
     *                                 Used to read a record back after a write, which may hide it.
     * @param bool $ignoreFrontendGroups Also return a record restricted to frontend user groups
     *                                   the request's user is not a member of. Used to find the
     *                                   record a write targets, whose access role decides.
     */
    public function findById(string $table, int $uid, ApiDefinition $config, ?SiteLanguage $language = null, bool $ignoreEnableFields = false, bool $ignoreFrontendGroups = false): ?array
    {
        $inWorkspace = $this->previewOverlay->workspaceId() > 0;
        $overlaid = $inWorkspace || $this->previewOverlay->isPreview();
        $qb = $this->queryBuilder($table);
        if ($ignoreEnableFields) {
            $qb->getRestrictions()
                ->removeByType(HiddenRestriction::class)
                ->removeByType(StartTimeRestriction::class)
                ->removeByType(EndTimeRestriction::class)
                ->removeByType(FrontendGroupRestriction::class);
        }
        if ($ignoreFrontendGroups) {
            $qb->getRestrictions()->removeByType(FrontendGroupRestriction::class);
        }
        $qb->select('*')
            ->from($table)
            ->where(
                $qb->expr()->eq('uid', $qb->createNamedParameter($uid))
            );

        // A version may move the record or change its type: the live row doesn't decide.
        if (!$inWorkspace) {
            $this->applyPidConstraint($qb, $config);
            $this->applyRecordTypeConstraint($qb, $config);
        }
        $this->applyLanguageConstraint($qb, $config, $language);

        $row = $qb->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }

        if ($overlaid) {
            $row = $this->previewOverlay->rows($table, [$row], false)[0] ?? null;
            // A move pointer's uid is not the record's: the overlay returns the live uid.
            if ($row === null || (int)$row['uid'] !== $uid || !$this->isInScope($row, $config)) {
                return null;
            }
        }

        return $this->applyLanguageOverlay([$row], $config, $language)[0] ?? null;
    }

    /**
     * One page of the collection and the total of matching records. Where the page is cut
     * after the overlay (see pagesAfterOverlay()), both come from one read of the matches.
     *
     * @return array{array<int, array<string, mixed>>, int}
     */
    public function findCollectionWithTotal(string $table, array $constraints, int $limit, int $offset, array $order, ApiDefinition $config, ?SiteLanguage $language = null): array
    {
        if (!$this->pagesAfterOverlay($table)) {
            $total = $this->count($table, $constraints, $config, $language);

            return [$this->findCollection($table, $constraints, $limit, $offset, $order, $config, $language), $total];
        }

        $matches = $this->findCollection($table, $constraints, 0, 0, $order, $config, $language);

        return [\array_slice($matches, $offset, $limit > 0 ? $limit : null), \count($matches)];
    }

    public function findCollection(string $table, array $constraints, int $limit, int $offset, array $order, ApiDefinition $config, ?SiteLanguage $language = null): array
    {
        $inWorkspace = $this->previewOverlay->workspaceId() > 0;
        $qb = $this->queryBuilder($table);
        $qb->select('t.*')
            ->from($table, 't');

        $this->applyPidConstraint($qb, $config, 't');
        // A version may change the record type: the overlaid row decides, see below.
        if (!$inWorkspace) {
            $this->applyRecordTypeConstraint($qb, $config, 't');
        }
        $this->applyLanguageConstraint($qb, $config, $language, 't');

        foreach ($constraints as [$filterClass, $context]) {
            $this->resolveFilter($filterClass)->apply($qb, $context);
        }
        $this->previewOverlay->restrictToReadablePages($qb, $table, 't');

        foreach ($order as $column => $direction) {
            $qb->addOrderBy($column, $direction);
        }

        if ($this->pagesAfterOverlay($table)) {
            return \array_slice($this->overlaidMatches($qb, $table, $config, $language), $offset, $limit > 0 ? $limit : null);
        }

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }
        if ($offset > 0) {
            $qb->setFirstResult($offset);
        }

        return $this->applyLanguageOverlay($qb->executeQuery()->fetchAllAssociative(), $config, $language);
    }

    public function count(string $table, array $constraints, ApiDefinition $config, ?SiteLanguage $language = null): int
    {
        if ($this->pagesAfterOverlay($table)) {
            return \count($this->findCollection($table, $constraints, 0, 0, [], $config, $language));
        }

        $qb = $this->queryBuilder($table);
        if ($this->needsStrictLanguageCount($config, $language)) {
            // Strict mode counts via applyLanguageOverlay, which needs the languageField
            // column to honour the sys_language_uid = -1 ("all languages") exemption.
            $languageField = $this->languageField($table);
            $qb->select('t.uid', $languageField !== null ? 't.' . $languageField : 't.uid');
        } else {
            $qb->count('t.uid');
        }
        $qb->from($table, 't');

        $this->applyPidConstraint($qb, $config, 't');
        $this->applyRecordTypeConstraint($qb, $config, 't');
        $this->applyLanguageConstraint($qb, $config, $language, 't');

        foreach ($constraints as [$filterClass, $context]) {
            $this->resolveFilter($filterClass)->apply($qb, $context);
        }
        $this->previewOverlay->restrictToReadablePages($qb, $table, 't');

        if ($this->needsStrictLanguageCount($config, $language)) {
            return \count($this->applyLanguageOverlay($qb->executeQuery()->fetchAllAssociative(), $config, $language));
        }

        return (int)$qb->executeQuery()->fetchOne();
    }

    /**
     * The next future starttime or endtime among the records that findCollection()
     * (or findById() when $uid is given) would return regardless of their time window,
     * including the translations overlaid in $language. Null when the table has no
     * starttime/endtime enable column or no such transition is ahead.
     */
    public function findNextTimeTransition(string $table, array $constraints, ApiDefinition $config, ?SiteLanguage $language = null, ?int $uid = null): ?int
    {
        $timeFields = array_filter([
            $GLOBALS['TCA'][$table]['ctrl']['enablecolumns']['starttime'] ?? null,
            $GLOBALS['TCA'][$table]['ctrl']['enablecolumns']['endtime'] ?? null,
        ]);
        if ($timeFields === []) {
            return null;
        }

        // The filters reference unqualified columns, so they get a query of their own: the
        // records as findCollection() selects them, minus the time window.
        $records = $this->queryBuilder($table);
        $records->getRestrictions()->removeByType(StartTimeRestriction::class)->removeByType(EndTimeRestriction::class);
        $records->select('t.uid')->from($table, 't');
        if ($uid !== null) {
            $records->andWhere($records->expr()->eq('t.uid', $records->createNamedParameter($uid, Connection::PARAM_INT)));
        }
        $this->applyPidConstraint($records, $config, 't');
        $this->applyRecordTypeConstraint($records, $config, 't');
        $this->applyLanguageConstraint($records, $config, $language, 't');
        foreach ($constraints as [$filterClass, $context]) {
            $this->resolveFilter($filterClass)->apply($records, $context);
        }

        $qb = $this->queryBuilder($table);
        $qb->getRestrictions()->removeByType(StartTimeRestriction::class)->removeByType(EndTimeRestriction::class);
        $qb->from($table, 'x')->setParameters($records->getParameters(), $records->getParameterTypes());

        $scope = $qb->expr()->in('x.uid', $records->getSQL());
        $languageField = $this->languageField($table);
        $parentField = $this->translationParentField($table);
        if ($config->languageMode !== 'ignore' && $language !== null && $language->getLanguageId() !== 0
            && $languageField !== null && $parentField !== null
        ) {
            $scope = $qb->expr()->or($scope, $qb->expr()->and(
                $qb->expr()->eq('x.' . $languageField, $language->getLanguageId()),
                $qb->expr()->in('x.' . $parentField, $records->getSQL()),
            ));
        }
        $qb->where($scope);

        // Same "now" as core's StartTimeRestriction and EndTimeRestriction.
        $now = (int)$GLOBALS['SIM_ACCESS_TIME'];
        foreach (array_values($timeFields) as $i => $field) {
            $column = $qb->quoteIdentifier('x.' . $field);
            $qb->addSelectLiteral(sprintf('MIN(CASE WHEN %1$s > %2$d THEN %1$s END) AS %3$s', $column, $now, $qb->quoteIdentifier('next_' . $i)));
        }

        $transitions = array_filter((array)$qb->executeQuery()->fetchAssociative(), static fn (mixed $value): bool => $value !== null);

        return $transitions === [] ? null : min(array_map('intval', $transitions));
    }

    /**
     * Bulk-fetch hasMany related records via an MM intermediate table.
     * Returns [parentUid => [rows]] preserving MM sorting order: `sorting` when read from
     * the owning side (parent in uid_local), `sorting_foreign` from the opposite side.
     *
     * When $language is provided, only default-language (sys_language_uid IN (0,-1)) rows
     * are fetched and language overlay is applied to the result set.
     *
     * In a workspace, relations edited there are stored against the parent's version,
     * which needs $parentTable to be found.
     *
     * $mmTableWhere is the column's TCA `MM_table_where`.
     */
    public function findHasManyByMM(
        string $foreignTable,
        array $parentUids,
        string $mmTable,
        string $mmParentKey,
        string $mmForeignKey,
        array $mmConstraints = [],
        ?SiteLanguage $language = null,
        ?string $parentTable = null,
        string $mmTableWhere = '',
    ): array {
        if ($parentUids === []) {
            return [];
        }

        // MM_table_where judges each MM row, which a join can't single out for a record
        // linked more than once: those relations read the MM rows first, as a workspace does.
        if ($this->previewOverlay->workspaceId() > 0 || $mmTableWhere !== '') {
            return $this->findHasManyByMmLinks($foreignTable, $parentUids, $mmTable, $mmParentKey, $mmForeignKey, $mmConstraints, $language, $parentTable, $mmTableWhere);
        }

        $qb = $this->queryBuilder($foreignTable);
        $qb->select('f.*', 'mm.' . $mmParentKey . ' AS __parent_uid')
            ->from($foreignTable, 'f')
            ->join(
                'f',
                $mmTable,
                'mm',
                $qb->expr()->eq('f.uid', $qb->quoteIdentifier('mm.' . $mmForeignKey)),
            )
            ->where($qb->expr()->in(
                'mm.' . $mmParentKey,
                array_map(fn (int $uid) => $qb->createNamedParameter($uid), $parentUids),
            ))
            ->addOrderBy($mmParentKey === 'uid_foreign' ? 'mm.sorting_foreign' : 'mm.sorting');

        foreach ($mmConstraints as $col => $val) {
            $qb->andWhere($qb->expr()->eq('mm.' . $col, $qb->createNamedParameter($val)));
        }

        $this->applyLanguageConstraintForTable($qb, $foreignTable, $language, 'f');

        // In a preview, records the user may not read in the backend keep their live state.
        $rows = $this->previewOverlay->rows($foreignTable, $qb->executeQuery()->fetchAllAssociative(), false);

        $grouped = [];
        foreach ($rows as $row) {
            $parentUid = (int)$row['__parent_uid'];
            unset($row['__parent_uid']);
            $grouped[$parentUid][] = $row;
        }

        // Apply language overlay per parent group to preserve grouping.
        if ($language !== null && $language->getLanguageId() !== 0) {
            foreach ($grouped as $parentUid => $parentRows) {
                $grouped[$parentUid] = $this->applyLanguageOverlayForTable($parentRows, $foreignTable, $language);
            }
        }

        return $grouped;
    }

    /**
     * Bulk-fetch reverse-side MM relations for a polymorphic `MM_oppositeUsage` column.
     *
     * Selects from the MM table directly (no JOIN) so that the heterogeneous set of
     * forward-side tables can be enumerated in a single round-trip. The caller is
     * responsible for bulk-fetching each `{table, uid}` pair via `findByIds`.
     *
     * Query shape (logically):
     *   SELECT uid_local, uid_foreign, tablenames, fieldname, sorting
     *   FROM   {mmTable}
     *   WHERE  uid_local IN (:parentUids)
     *     AND  (
     *            (tablenames = :t1 AND fieldname IN (:f1a, :f1b))
     *         OR (tablenames = :t2 AND fieldname IN (:f2a))
     *          )
     *     AND  {extraConstraints}    -- each entry rendered as `mm.col = val`
     *   ORDER BY uid_local, sorting, uid_foreign
     *
     * The parent is the owning side (uid_local), so each parent's relations come in
     * core's RelationHandler order: `sorting`, then `uid_foreign`. Empty `$parentUids` or
     * empty `$oppositeUsage` short-circuit to `[]`. The caller (typically the
     * preloader) must ensure `$oppositeUsage` is non-empty for a wildcard column;
     * the boot-time validator in `ApiDefinitionLoader` rejects the discovery path.
     *
     * @param list<int>                   $parentUids
     * @param array<string, list<string>> $oppositeUsage     tablename => [fieldnames]
     * @param array<string, scalar>       $extraConstraints  applied as `mm.col = val`
     * @param string                      $mmTableWhere      the column's TCA `MM_table_where`
     * @return array<int, list<array{table: string, uid: int}>>
     */
    public function findReverseMmRelations(
        array $parentUids,
        string $mmTable,
        array $oppositeUsage,
        array $extraConstraints = [],
        string $mmTableWhere = '',
    ): array {
        if ($parentUids === [] || $oppositeUsage === []) {
            return [];
        }

        $qb = $this->queryBuilder($mmTable);
        $qb->select('uid_local', 'uid_foreign', 'tablenames', 'fieldname', 'sorting')
            ->from($mmTable)
            ->where($qb->expr()->in(
                'uid_local',
                array_map(fn (int $uid) => $qb->createNamedParameter($uid, Connection::PARAM_INT), $parentUids),
            ));

        $disjuncts = [];
        foreach ($oppositeUsage as $table => $fields) {
            if ($fields === []) {
                continue;
            }
            $disjuncts[] = $qb->expr()->and(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter($table)),
                $qb->expr()->in(
                    'fieldname',
                    array_map(fn (string $field) => $qb->createNamedParameter($field), $fields),
                ),
            );
        }

        if ($disjuncts === []) {
            return [];
        }

        $qb->andWhere($qb->expr()->or(...$disjuncts));

        foreach ($extraConstraints as $col => $val) {
            $qb->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($val)));
        }
        if ($mmTableWhere !== '') {
            $qb->andWhere(MmTableWhere::clause($qb, $mmTableWhere, $mmTable, 'uid_local'));
        }

        $qb->addOrderBy('uid_local')
            ->addOrderBy('sorting')
            ->addOrderBy('uid_foreign');

        $rows = $qb->executeQuery()->fetchAllAssociative();

        $grouped = [];
        foreach ($parentUids as $parentUid) {
            $grouped[$parentUid] = [];
        }
        foreach ($rows as $row) {
            $parentUid = (int)$row['uid_local'];
            $grouped[$parentUid][] = [
                'table' => (string)$row['tablenames'],
                'uid'   => (int)$row['uid_foreign'],
            ];
        }

        return $grouped;
    }

    /**
     * Bulk-fetch hasMany related records via a back-pointer (foreign_field) on the child table.
     * Applies foreign_match_fields as fixed child-table constraints when provided.
     * Returns [parentUid => [rows]] in $orderBy order (TCA syntax, see InlineSorting).
     *
     * When $language is provided, only default-language (sys_language_uid IN (0,-1)) rows
     * are fetched and language overlay is applied to the result set.
     *
     * In a workspace a version may hand a record to another parent, so the parent and
     * the discriminators are read from the overlaid rows.
     */
    public function findHasManyByForeignField(
        string $foreignTable,
        string $foreignField,
        array $parentUids,
        ?string $foreignTableField = null,
        ?string $parentTable = null,
        array $foreignMatchFields = [],
        ?SiteLanguage $language = null,
        string $orderBy = '',
    ): array {
        if ($parentUids === []) {
            return [];
        }

        $matchFields = $foreignMatchFields;
        if ($foreignTableField !== null && $parentTable !== null) {
            $matchFields[$foreignTableField] = $parentTable;
        }
        $membership = static function (QueryBuilder $qb) use ($foreignField, $parentUids, $matchFields): CompositeExpression {
            $constraints = [$qb->expr()->in(
                $foreignField,
                array_map(fn (int $uid) => $qb->createNamedParameter($uid), $parentUids),
            )];
            foreach ($matchFields as $matchField => $matchValue) {
                $constraints[] = $qb->expr()->eq($matchField, $qb->createNamedParameter($matchValue));
            }

            return $qb->expr()->and(...$constraints);
        };

        $qb = $this->queryBuilder($foreignTable);
        $condition = $membership($qb);
        $movedIn = $this->previewOverlay->versionedLiveUids($foreignTable, static fn (QueryBuilder $versions) => $versions->andWhere($membership($versions)));
        if ($movedIn !== []) {
            $condition = $qb->expr()->or($condition, $qb->expr()->in('uid', $qb->createNamedParameter($movedIn, Connection::PARAM_INT_ARRAY)));
        }
        $qb->select('*')->from($foreignTable)->where($condition);
        $orderings = QueryHelper::parseOrderBy($orderBy);
        foreach ($orderings as [$field, $direction]) {
            $qb->addOrderBy((string)$field, $direction);
        }

        $this->applyLanguageConstraintForTable($qb, $foreignTable, $language);

        $rows = $this->previewOverlay->rows($foreignTable, $qb->executeQuery()->fetchAllAssociative(), true);
        if ($this->previewOverlay->workspaceId() > 0) {
            // A version may carry another sorting than its live record.
            $rows = $this->sortRows($foreignTable, $rows, $orderings);
            $rows = array_filter($rows, static function (array $row) use ($foreignField, $parentUids, $matchFields): bool {
                foreach ($matchFields as $matchField => $matchValue) {
                    if ((string)($row[$matchField] ?? '') !== (string)$matchValue) {
                        return false;
                    }
                }

                return \in_array((int)$row[$foreignField], $parentUids, true);
            });
        }

        $grouped = [];
        foreach ($rows as $row) {
            $parentUid = (int)$row[$foreignField];
            $grouped[$parentUid][] = $row;
        }

        // Apply language overlay per parent group to preserve grouping.
        if ($language !== null && $language->getLanguageId() !== 0) {
            foreach ($grouped as $parentUid => $parentRows) {
                $grouped[$parentUid] = $this->applyLanguageOverlayForTable($parentRows, $foreignTable, $language);
            }
        }

        return $grouped;
    }

    /**
     * Stable in-memory sort by parsed ORDER BY pairs, for rows the database did not sort.
     * Like SQL (MySQL/MariaDB/SQLite): NULL sorts first, integer columns compare as integers,
     * floating-point columns as floats and all others as case-insensitive strings; a field
     * qualified with the table name addresses the row's own column.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<array<mixed>> $orderings [field, direction] pairs from QueryHelper::parseOrderBy()
     * @return list<array<string, mixed>>
     */
    private function sortRows(string $table, array $rows, array $orderings): array
    {
        $rows = array_values($rows);
        $keys = [];
        foreach ($orderings as [$field, $direction]) {
            $column = (string)$field;
            if (str_starts_with($column, $table . '.')) {
                $column = substr($column, \strlen($table) + 1);
            }
            $keys[] = [$column, $this->columnKind($table, $column), strtoupper((string)$direction) === 'DESC'];
        }

        usort($rows, static function (array $a, array $b) use ($keys): int {
            foreach ($keys as [$column, $kind, $descending]) {
                $left = $a[$column] ?? null;
                $right = $b[$column] ?? null;
                $comparison = match (true) {
                    $left === null || $right === null => ($left !== null) <=> ($right !== null),
                    $kind === 'int' => (int)$left <=> (int)$right,
                    $kind === 'float' => (float)$left <=> (float)$right,
                    default => strcmp(mb_strtolower((string)$left), mb_strtolower((string)$right)) <=> 0,
                };
                if ($comparison !== 0) {
                    return $descending ? -$comparison : $comparison;
                }
            }

            return 0;
        });

        return $rows;
    }

    /**
     * The column exists: the same ORDER BY already ran in SQL.
     *
     * @return 'int'|'float'|'string'
     */
    private function columnKind(string $table, string $column): string
    {
        $type = $this->connectionPool->getConnectionForTable($table)->getSchemaInformation()
            ->getTableInfo($table)->getColumnInfo($column)->getType();

        return match (true) {
            $type instanceof IntegerType, $type instanceof SmallIntType, $type instanceof BigIntType => 'int',
            $type instanceof FloatType, $type instanceof DecimalType => 'float',
            default => 'string',
        };
    }

    /**
     * A query builder with core's frontend restrictions for the request's context,
     * see PreviewOverlay::restrictions(): records restricted to frontend user groups
     * reach only their members, as in the frontend.
     */
    private function queryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->setRestrictions($this->previewOverlay->restrictions($table));

        return $qb;
    }

    /**
     * Versions drop records (deleted, moved away, translation deleted under strict
     * fallback) and a preview checks page records one by one, so there the page is cut
     * after the overlays instead of in SQL.
     */
    private function pagesAfterOverlay(string $table): bool
    {
        return $this->previewOverlay->workspaceId() > 0 || $this->previewOverlay->checksEveryRecord($table);
    }

    /**
     * Every match of $qb with both overlays applied, in scope of the resource. A moved
     * record is selected through its move pointer at its new place.
     *
     * @return array<int, array<string, mixed>>
     */
    private function overlaidMatches(QueryBuilder $qb, string $table, ApiDefinition $config, ?SiteLanguage $language): array
    {
        return $this->applyLanguageOverlay(array_values(array_filter(
            $this->previewOverlay->rows($table, $qb->executeQuery()->fetchAllAssociative(), true),
            fn (array $row): bool => $this->isInScope($row, $config),
        )), $config, $language);
    }

    /** Whether an overlaid row lies on the resource's storage pids and has one of its record types. */
    private function isInScope(array $row, ApiDefinition $config): bool
    {
        $pids = StoragePidResolver::readPids($config);
        if ($pids !== null && $pids !== [] && !\in_array((int)$row['pid'], $pids, true)) {
            return false;
        }

        return !$config->isRecordTypeScoped() || \in_array((string)($row[$config->recordTypeField] ?? ''), $config->recordTypes, true);
    }

    /**
     * MM relations read from the MM rows, as the current workspace sees them, see
     * PreviewOverlay::mmLinks().
     *
     * @param array<int> $parentUids
     * @return array<int, list<array<string, mixed>>>
     */
    private function findHasManyByMmLinks(
        string $foreignTable,
        array $parentUids,
        string $mmTable,
        string $mmParentKey,
        string $mmForeignKey,
        array $mmConstraints,
        ?SiteLanguage $language,
        ?string $parentTable,
        string $mmTableWhere,
    ): array {
        $links = $this->previewOverlay->mmLinks($foreignTable, $parentUids, $mmTable, $mmParentKey, $mmForeignKey, $mmConstraints, $parentTable, $mmTableWhere);
        $rows = $this->findByIdsWithOverlay($foreignTable, array_values(array_unique(array_column($links, 1))), $language);

        $grouped = [];
        foreach ($links as [$parentUid, $uid]) {
            if (isset($rows[$uid])) {
                $grouped[$parentUid][] = $rows[$uid];
            }
        }

        return $grouped;
    }

    private function applyPidConstraint(QueryBuilder $qb, ApiDefinition $config, string $alias = ''): void
    {
        $pids = StoragePidResolver::readPids($config);
        if ($pids === null || $pids === []) {
            return;
        }

        $col = $alias !== '' ? $alias . '.pid' : 'pid';
        $qb->andWhere($qb->expr()->in($col, $qb->createNamedParameter($pids, Connection::PARAM_INT_ARRAY)));
    }

    private function applyRecordTypeConstraint(QueryBuilder $qb, ApiDefinition $config, string $alias = ''): void
    {
        if (!$config->isRecordTypeScoped()) {
            return;
        }

        // Bind by the column's storage type, not by the configured values: pages.doktype
        // is an int column, tx_news.type a varchar holding '0', '1', '2'. PostgreSQL
        // rejects both int = varchar and varchar = int comparisons.
        $parameter = $this->isIntegerColumn($config->table, $config->recordTypeField)
            ? $qb->createNamedParameter(array_map('intval', $config->recordTypes), Connection::PARAM_INT_ARRAY)
            : $qb->createNamedParameter($config->recordTypes, Connection::PARAM_STR_ARRAY);

        $col = $alias !== '' ? $alias . '.' . $config->recordTypeField : $config->recordTypeField;
        $qb->andWhere($qb->expr()->in($col, $parameter));
    }

    /**
     * Reads the column type from the cached schema information TYPO3 itself uses to
     * type Connection::insert() values. Unknown columns count as non-integer.
     */
    private function isIntegerColumn(string $table, string $column): bool
    {
        $tableInfo = $this->connectionPool->getConnectionForTable($table)->getSchemaInformation()->getTableInfo($table);
        if (!$tableInfo->hasColumnInfo($column)) {
            return false;
        }

        $type = $tableInfo->getColumnInfo($column)->getType();

        return $type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType;
    }

    private function applyLanguageConstraint(QueryBuilder $qb, ApiDefinition $config, ?SiteLanguage $language, string $alias = ''): void
    {
        if ($config->languageMode === 'ignore') {
            return;
        }

        $this->applyLanguageConstraintForTable($qb, $config->table, $language, $alias);
    }

    /**
     * Restricts to default-language rows (sys_language_uid IN (0, -1)), which the overlay
     * then translates. Under fallbackType free, as in the frontend, only records in the
     * requested language or in all languages: a default-language row only if a translation
     * is visible (it carries the record's uid), and records that exist in that language only.
     * Pages are overlaid like fallback.
     */
    private function applyLanguageConstraintForTable(QueryBuilder $qb, string $table, ?SiteLanguage $language, string $alias = ''): void
    {
        if ($language === null) {
            return;
        }

        $languageField = $this->languageField($table);
        if ($languageField === null) {
            return;
        }

        $col = $alias !== '' ? $alias . '.' . $languageField : $languageField;
        if (!$this->readsFreeMode($table, $language)) {
            $qb->andWhere($qb->expr()->in(
                $col,
                $qb->createNamedParameter([0, -1], Connection::PARAM_INT_ARRAY),
            ));

            return;
        }

        $languageId = $qb->createNamedParameter($language->getLanguageId(), Connection::PARAM_INT);
        $parentField = $this->translationParentField($table);
        if ($parentField === null) {
            $qb->andWhere($qb->expr()->in($col, [$languageId, -1]));

            return;
        }

        $outer = $alias !== '' ? $alias : $table;
        $ofRecord = $qb->expr()->eq('translation.' . $parentField, $qb->quoteIdentifier($outer . '.uid'));
        if ($this->previewOverlay->workspaceId() > 0 && ($GLOBALS['TCA'][$table]['ctrl']['versioningWS'] ?? false)) {
            // A record moved in the workspace is selected through its move pointer.
            $ofRecord = $qb->expr()->or($ofRecord, $qb->expr()->and(
                $qb->expr()->gt($outer . '.t3ver_oid', 0),
                $qb->expr()->eq('translation.' . $parentField, $qb->quoteIdentifier($outer . '.t3ver_oid')),
            ));
        }
        $translations = $this->connectionPool->getQueryBuilderForTable($table);
        // Same restrictions as the record itself, so a hidden translation hides it.
        $translations->setRestrictions($qb->getRestrictions());
        $translations->select('translation.uid')
            ->from($table, 'translation')
            ->where(
                $qb->expr()->eq('translation.' . $languageField, $languageId),
                $ofRecord,
            );

        $qb->andWhere($qb->expr()->or(
            $qb->expr()->eq($col, -1),
            $qb->expr()->and(
                $qb->expr()->eq($col, $languageId),
                $qb->expr()->eq($alias !== '' ? $alias . '.' . $parentField : $parentField, 0),
            ),
            $qb->expr()->and(
                $qb->expr()->eq($col, 0),
                'EXISTS (' . $translations->getSQL() . ')',
            ),
        ));
    }

    /**
     * Apply language overlay for a foreign table (without requiring an ApiDefinition).
     *
     * Used by findHasManyByMM / findHasManyByForeignField to overlay child rows
     * in the same manner as the main findById / findCollection paths.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function applyLanguageOverlayForTable(array $rows, string $table, SiteLanguage $language): array
    {
        if ($rows === []) {
            return $rows;
        }

        $languageField = $this->languageField($table);
        $parentField = $this->translationParentField($table);
        if ($languageField === null || $parentField === null) {
            return $rows;
        }

        $parentUids = array_values(array_unique(array_map(static fn (array $row): int => (int)$row['uid'], $rows)));
        $translations = $this->fetchTranslations($table, $languageField, $parentField, $language->getLanguageId(), $parentUids);
        $fallbackType = $language->getFallbackType();

        $overlaid = [];
        foreach ($rows as $row) {
            // Records flagged "all languages" (sys_language_uid = -1) are visible in every
            // language and are never translated — exempt from strict drop and overlay.
            // So are records that exist in the requested language only (fallbackType free).
            if (isset($row[$languageField]) && \in_array((int)$row[$languageField], [-1, $language->getLanguageId()], true)) {
                $overlaid[] = $row;
                continue;
            }

            $parentUid = (int)$row['uid'];
            if (isset($translations[$parentUid])) {
                $row = array_merge($row, $translations[$parentUid]);
                $row['_LOCALIZED_UID'] = (int)$translations[$parentUid]['uid'];
                $row['uid'] = $parentUid;
                $overlaid[] = $row;
                continue;
            }

            if ($fallbackType === 'strict' || $this->readsFreeMode($table, $language)) {
                continue;
            }

            $overlaid[] = $row;
        }

        return $overlaid;
    }

    private function readsFreeMode(string $table, SiteLanguage $language): bool
    {
        // Core overlays pages whatever the fallbackType is.
        return $table !== 'pages' && $language->getLanguageId() !== 0 && $language->getFallbackType() === 'free';
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function applyLanguageOverlay(array $rows, ApiDefinition $config, ?SiteLanguage $language): array
    {
        if ($config->languageMode === 'ignore' || $language === null || $language->getLanguageId() === 0) {
            return $rows;
        }

        return $this->applyLanguageOverlayForTable($rows, $config->table, $language);
    }

    /**
     * @param int[] $parentUids
     * @return array<int, array<string, mixed>>
     */
    private function fetchTranslations(string $table, string $languageField, string $parentField, int $languageId, array $parentUids): array
    {
        if ($parentUids === []) {
            return [];
        }

        $qb = $this->queryBuilder($table);
        $rows = $qb->select('*')
            ->from($table)
            ->where(
                $qb->expr()->eq($languageField, $qb->createNamedParameter($languageId, Connection::PARAM_INT)),
                $qb->expr()->in($parentField, $qb->createNamedParameter($parentUids, Connection::PARAM_INT_ARRAY)),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $translations = [];
        foreach ($this->previewOverlay->rows($table, $rows, false) as $row) {
            $translations[(int)$row[$parentField]] = $row;
        }

        return $translations;
    }

    private function needsStrictLanguageCount(ApiDefinition $config, ?SiteLanguage $language): bool
    {
        return $config->languageMode !== 'ignore'
            && $language !== null
            && $language->getLanguageId() !== 0
            && $language->getFallbackType() === 'strict'
            && $this->languageField($config->table) !== null
            && $this->translationParentField($config->table) !== null;
    }

    private function languageField(string $table): ?string
    {
        return $this->tcaCtrlField($table, 'languageField');
    }

    private function translationParentField(string $table): ?string
    {
        return $this->tcaCtrlField($table, 'transOrigPointerField');
    }

    private function tcaCtrlField(string $table, string $field): ?string
    {
        $ctrl = $GLOBALS['TCA'][$table]['ctrl'] ?? null;
        if (!\is_array($ctrl)) {
            return null;
        }

        $fieldName = $ctrl[$field] ?? null;
        if ($fieldName === null || $fieldName === '') {
            return null;
        }

        if (!\is_string($fieldName)) {
            throw new \RuntimeException(sprintf('Invalid TCA ctrl "%s" for table "%s": expected string.', $field, $table));
        }

        if (!isset($GLOBALS['TCA'][$table]['columns'][$fieldName]) || !\is_array($GLOBALS['TCA'][$table]['columns'][$fieldName])) {
            throw new \RuntimeException(sprintf('Invalid TCA for table "%s": ctrl.%s points to missing column "%s".', $table, $field, $fieldName));
        }

        return $fieldName;
    }

    private function resolveFilter(string $fqcn): FilterInterface
    {
        if ($this->filterMap === null) {
            $this->filterMap = [];
            foreach ($this->filterHandlers as $filter) {
                $this->filterMap[$filter::class] = $filter;
            }
        }

        return $this->filterMap[$fqcn] ?? throw new \InvalidArgumentException(
            sprintf('No filter registered for class "%s".', $fqcn),
        );
    }
}
