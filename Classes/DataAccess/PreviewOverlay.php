<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\DataAccess;

use MaikSchneider\TcaApi\Security\PreviewAspect;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\VisibilityAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendGroupRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\FrontendRestrictionContainer;
use TYPO3\CMS\Core\Domain\Access\RecordAccessVoter;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;

/**
 * Records as the request's context shows them: core's frontend restrictions, and in a
 * workspace the versions overlaid as PageRepository does in the frontend.
 *
 * A preview (see PreviewAspect) widens reads to hidden, scheduled and workspace
 * records only where the previewing backend user may read them: records of another
 * table or on another page read as live.
 */
final class PreviewOverlay
{
    public function __construct(
        private readonly Context $context,
        private readonly ConnectionPool $connectionPool,
        private readonly RecordAccessVoter $recordAccessVoter,
    ) {
    }

    public function isPreview(): bool
    {
        return $this->previewAspect() !== null;
    }

    public function workspaceId(): int
    {
        return (int)$this->context->getPropertyFromAspect('workspace', 'id', 0);
    }

    /**
     * Core's frontend restrictions for $table: deleted, workspace, hidden and the time
     * window (lifted by a preview's visibility aspect) and the frontend user groups.
     * In a workspace the groups of a versioned table are checked on the version by
     * rows(), as PageRepository does.
     */
    public function restrictions(string $table): FrontendRestrictionContainer
    {
        $restrictions = GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->context);
        if ($this->workspaceId() > 0 && $this->isWorkspaceAware($table)) {
            $restrictions->removeByType(FrontendGroupRestriction::class);
        }

        return $restrictions;
    }

    /**
     * Overlays rows read with restrictions() with their versions in the current
     * workspace; records deleted there drop out. With $unsetMovePointers a moved record
     * drops out at its live place, so a query that also selected its move pointer lists
     * it only at its new place, as versionOL() does. In a preview, a record of a table
     * or on a page the user may not read stays as live shows it, also when its version
     * moves it to such a page.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function rows(string $table, array $rows, bool $unsetMovePointers): array
    {
        $previewAspect = $this->previewAspect();
        $inWorkspace = $this->workspaceId() > 0;
        if ($rows === [] || ($previewAspect === null && !$inWorkspace)) {
            return array_values($rows);
        }

        $pageRepository = $inWorkspace ? GeneralUtility::makeInstance(PageRepository::class, $this->context) : null;
        $liveContext = $this->liveContext();
        $result = [];
        foreach ($rows as $row) {
            $overlaid = $row;
            if ($this->mayPreview($table, $row)) {
                $pageRepository?->versionOL($table, $overlaid);
                if (!\is_array($overlaid)) {
                    continue;
                }
            }
            if (!$this->mayPreview($table, $row) || !$this->mayPreview($table, $overlaid)) {
                if ((int)($row['t3ver_wsid'] ?? 0) === 0 && $this->recordAccessVoter->accessGranted($table, $row, $liveContext)) {
                    $result[] = $row;
                }
                continue;
            }
            if ($unsetMovePointers && (int)($row['t3ver_oid'] ?? 0) === 0 && VersionState::tryFrom((int)($overlaid['t3ver_state'] ?? 0)) === VersionState::MOVE_POINTER) {
                continue;
            }
            $result[] = $overlaid;
        }

        return $result;
    }

    /**
     * Whether rows() decides per record which ones a preview may widen, so a query must
     * not page them in SQL: page records carry their own permissions.
     */
    public function checksEveryRecord(string $table): bool
    {
        return $table === 'pages' && $this->previewAspect() !== null;
    }

    /**
     * Narrows a live-workspace preview query on $table to what rows() would keep, so it
     * can still be paged and counted in SQL: records of a table or on a page the
     * previewing user may not read only as live shows them.
     */
    public function restrictToReadablePages(QueryBuilder $qb, string $table, string $alias): void
    {
        $previewAspect = $this->previewAspect();
        if ($previewAspect === null || $this->workspaceId() > 0 || $table === 'pages') {
            return;
        }

        $pids = (clone $qb)->select($alias . '.pid')->distinct()->resetOrderBy()->executeQuery()->fetchFirstColumn();
        $readablePids = array_values(array_filter(array_map(intval(...), $pids), static fn (int $pid): bool => $previewAspect->mayRead($table, $pid)));

        $live = GeneralUtility::makeInstance(FrontendRestrictionContainer::class, $this->liveContext())
            ->buildExpression([$alias => $table], $qb->expr());
        $qb->andWhere($readablePids === [] ? $live : $qb->expr()->or(
            $qb->expr()->in($alias . '.pid', $qb->createNamedParameter($readablePids, Connection::PARAM_INT_ARRAY)),
            $live,
        ));
    }

    /**
     * Whether the previewing user, if any, may read the record in the backend: a page by
     * its own permissions, any other record by the page it is on. A move pointer's overlay
     * keeps the live page in _ORIG_pid, and both pages must be readable.
     *
     * @param array<string, mixed> $row
     */
    private function mayPreview(string $table, array $row): bool
    {
        $previewAspect = $this->previewAspect();
        if ($previewAspect === null) {
            return true;
        }
        if ($table === 'pages') {
            return $previewAspect->mayRead($table, (int)($row['t3ver_oid'] ?? 0) > 0 ? (int)$row['t3ver_oid'] : (int)($row['uid'] ?? 0));
        }

        return $previewAspect->mayRead($table, (int)($row['pid'] ?? 0))
            && $previewAspect->mayRead($table, (int)($row['_ORIG_pid'] ?? $row['pid'] ?? 0));
    }

    /**
     * MM links as the current workspace sees them, in the MM sorting of the side they are
     * read from (`sorting_foreign` when the parent is in uid_foreign). The parent key column
     * holds the parent's version uid where the parent was edited in the workspace, and
     * the other side may hold versions too; both map back to live uids, as
     * RelationHandler does.
     *
     * @param array<int>            $parentUids live uids
     * @param array<string, scalar> $mmConstraints
     * @param string                $mmTableWhere the column's TCA `MM_table_where`
     * @return list<array{int, int}> pairs of parent and related live uid
     */
    public function mmLinks(
        string $foreignTable,
        array $parentUids,
        string $mmTable,
        string $mmParentKey,
        string $mmForeignKey,
        array $mmConstraints,
        ?string $parentTable,
        string $mmTableWhere = '',
    ): array {
        $parentUids = array_values(array_unique(array_map(intval(...), $parentUids)));
        if ($parentUids === []) {
            return [];
        }
        $keys = array_combine($parentUids, $parentUids);
        if ($parentTable !== null) {
            $keys = $this->workspaceVersionUids($parentTable, $parentUids) + $keys;
        }
        $parentUidByKey = array_flip($keys);

        $qb = $this->connectionPool->getQueryBuilderForTable($mmTable);
        $qb->getRestrictions()->removeAll();
        $qb->select($mmParentKey, $mmForeignKey)
            ->from($mmTable)
            ->where($qb->expr()->in($mmParentKey, $qb->createNamedParameter(array_values($keys), Connection::PARAM_INT_ARRAY)))
            ->orderBy($mmParentKey === 'uid_foreign' ? 'sorting_foreign' : 'sorting');
        foreach ($mmConstraints as $col => $val) {
            $qb->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($val)));
        }
        if ($mmTableWhere !== '') {
            $qb->andWhere(MmTableWhere::clause($qb, $mmTableWhere, $mmTable, $mmParentKey));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();

        $liveUids = $this->liveUids($foreignTable, array_map(static fn (array $row): int => (int)$row[$mmForeignKey], $rows));
        // On the opposite side of a relation the related records own it: once one of them
        // has a version, that version's rows replace the ones stored for its live uid.
        $staleUids = $mmForeignKey === 'uid_local'
            ? array_keys($this->workspaceVersionUids($foreignTable, array_values(array_filter($liveUids))))
            : [];

        $links = [];
        foreach ($rows as $row) {
            $linkedUid = (int)$row[$mmForeignKey];
            $uid = $liveUids[$linkedUid] ?? null;
            if ($uid !== null && !($linkedUid === $uid && \in_array($uid, $staleUids, true))) {
                $links[] = [$parentUidByKey[(int)$row[$mmParentKey]], $uid];
            }
        }

        return $links;
    }

    /**
     * Live uids of the records whose version in the current workspace matches what
     * $applyConstraints adds to the query: a version may, for example, hand a record
     * to another parent.
     *
     * @param \Closure(QueryBuilder): mixed $applyConstraints
     * @return list<int>
     */
    public function versionedLiveUids(string $table, \Closure $applyConstraints): array
    {
        if (!$this->hasWorkspaceVersions($table)) {
            return [];
        }

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $qb->select('t3ver_oid')
            ->from($table)
            ->where(
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter($this->workspaceId(), Connection::PARAM_INT)),
                $qb->expr()->gt('t3ver_oid', 0),
            );
        $applyConstraints($qb);

        return array_values(array_unique(array_map(intval(...), $qb->executeQuery()->fetchFirstColumn())));
    }

    /**
     * @param list<int> $uids live records, new records or versions
     * @return array<int, int|null> uid => live uid; null for a record of another workspace
     *                              or a workspace record the previewing user may not read
     */
    public function liveUids(string $table, array $uids): array
    {
        $uids = array_values(array_unique($uids));
        if (!$this->isWorkspaceAware($table) || $uids === []) {
            return array_combine($uids, $uids);
        }

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $rows = $qb->select('uid', 'pid', 't3ver_oid', 't3ver_wsid')
            ->from($table)
            ->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
            ->executeQuery()
            ->fetchAllAssociative();
        $livePids = $this->pids($table, array_map(intval(...), array_column($rows, 't3ver_oid')));

        $live = [];
        foreach ($rows as $row) {
            $workspace = (int)$row['t3ver_wsid'];
            $liveUid = (int)$row['t3ver_oid'] > 0 ? (int)$row['t3ver_oid'] : (int)$row['uid'];
            $live[(int)$row['uid']] = match (true) {
                $workspace === 0 => (int)$row['uid'],
                $workspace !== $this->workspaceId() || !$this->mayPreview($table, ['uid' => $liveUid, 'pid' => $row['pid'], '_ORIG_pid' => $livePids[$liveUid] ?? $row['pid']]) => null,
                default => $liveUid,
            };
        }

        return $live;
    }

    /**
     * @param list<int> $liveUids
     * @return array<int, int> live uid => uid of its version in the current workspace,
     *                         for the records whose version the previewing user may read
     */
    public function workspaceVersionUids(string $table, array $liveUids): array
    {
        if ($liveUids === [] || !$this->hasWorkspaceVersions($table)) {
            return [];
        }

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $rows = $qb->select('uid', 'pid', 't3ver_oid')
            ->from($table)
            ->where(
                $qb->expr()->eq('t3ver_wsid', $qb->createNamedParameter($this->workspaceId(), Connection::PARAM_INT)),
                $qb->expr()->in('t3ver_oid', $qb->createNamedParameter($liveUids, Connection::PARAM_INT_ARRAY)),
            )
            ->executeQuery()
            ->fetchAllAssociative();
        $livePids = $this->pids($table, $liveUids);

        $versions = [];
        foreach ($rows as $row) {
            $liveUid = (int)$row['t3ver_oid'];
            // A version counts if the user may read the record on its live and its version page.
            if ($this->mayPreview($table, ['uid' => $liveUid, 'pid' => $row['pid'], '_ORIG_pid' => $livePids[$liveUid] ?? $row['pid']])) {
                $versions[$liveUid] = (int)$row['uid'];
            }
        }

        return $versions;
    }

    /**
     * @param list<int> $uids
     * @return array<int, int> uid => pid
     */
    private function pids(string $table, array $uids): array
    {
        $uids = array_values(array_unique(array_filter($uids)));
        if ($uids === []) {
            return [];
        }

        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $pids = [];
        foreach ($qb->select('uid', 'pid')->from($table)->where($qb->expr()->in('uid', $qb->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))->executeQuery()->fetchAllAssociative() as $row) {
            $pids[(int)$row['uid']] = (int)$row['pid'];
        }

        return $pids;
    }

    private function isWorkspaceAware(string $table): bool
    {
        return (bool)($GLOBALS['TCA'][$table]['ctrl']['versioningWS'] ?? false);
    }

    private function hasWorkspaceVersions(string $table): bool
    {
        return $this->workspaceId() > 0 && $this->isWorkspaceAware($table);
    }

    private function previewAspect(): ?PreviewAspect
    {
        if (!$this->context->hasAspect(PreviewAspect::NAME)) {
            return null;
        }
        $aspect = $this->context->getAspect(PreviewAspect::NAME);

        return $aspect instanceof PreviewAspect && $aspect->isActive() ? $aspect : null;
    }

    private function liveContext(): Context
    {
        $context = clone $this->context;
        $context->setAspect('visibility', new VisibilityAspect());
        $context->setAspect('workspace', new WorkspaceAspect(0));

        return $context;
    }
}
