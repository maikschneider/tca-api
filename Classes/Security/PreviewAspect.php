<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Security;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\AspectInterface;
use TYPO3\CMS\Core\Context\Exception\AspectPropertyNotFoundException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The backend user a request previews as, set on the Context while a preview runs.
 *
 * A preview widens a read to hidden, scheduled and workspace records only where
 * this user may read them in the backend: the table (tables_select) and the page
 * (show permission within the user's mounts). Elsewhere the records read as live.
 */
final class PreviewAspect implements AspectInterface
{
    public const NAME = 'tca_api.preview';

    /** @var array<string, bool> */
    private array $tables = [];

    /** @var array<int, bool> */
    private array $pages = [];

    public function __construct(
        private readonly ?BackendUserAuthentication $backendUser = null,
    ) {
    }

    public function get(string $name): mixed
    {
        return match ($name) {
            'active' => $this->isActive(),
            'workspaceId' => $this->workspaceId(),
            default => throw new AspectPropertyNotFoundException('Property "' . $name . '" not found in aspect "' . self::NAME . '".', 1796308001),
        };
    }

    public function isActive(): bool
    {
        return $this->backendUser !== null;
    }

    /** The workspace core set up for the user, falling back to one the user may access. */
    public function workspaceId(): int
    {
        return (int)($this->backendUser->workspace ?? 0);
    }

    /** Whether the user may read records of $table, and on page $pid when given. */
    public function mayRead(string $table, ?int $pid = null): bool
    {
        if ($this->backendUser === null) {
            return false;
        }
        if ($this->backendUser->isAdmin()) {
            return true;
        }
        if (!($this->tables[$table] ??= $this->backendUser->check('tables_select', $table))) {
            return false;
        }

        return $pid === null || ($this->pages[$pid] ??= $this->mayShowPage($this->backendUser, $pid));
    }

    private function mayShowPage(BackendUserAuthentication $backendUser, int $pid): bool
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $page = $queryBuilder->select('*')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($pid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();

        return \is_array($page) && $backendUser->doesUserHaveAccess($page, Permission::PAGE_SHOW);
    }
}
