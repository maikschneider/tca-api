<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Security;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\StoragePidResolver;
use MaikSchneider\TcaApi\Security\Authentication\Principal;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Decides whether a request may read a resource in preview: hidden and scheduled
 * records plus the versions of the backend user's workspace.
 *
 * The principal must be a backend user who may read the records in the backend:
 * the table (tables_select) and every storage page (show permission within the
 * user's mounts). A resource without storage pids reads the whole table, so
 * only admins may preview it. A credential (e.g. an API key bound to a backend
 * user) additionally needs the `{resource}:preview` scope; a credential without
 * scopes is unrestricted for reads and writes, but not for preview.
 */
final class PreviewAuthorizer
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {
    }

    /**
     * @return int|null the workspace to preview, null when the principal may not preview
     */
    public function workspaceFor(ServerRequestInterface $request, ApiDefinition $config): ?int
    {
        $principal = Principal::fromRequest($request);
        if ($principal->isCredential() && !Scope::grants($principal->scopes ?? [], $config->resourceName . ':' . Scope::PREVIEW)) {
            return null;
        }

        $user = $this->backendUser($principal);
        if ($user === null || !$this->mayRead($user, $config)) {
            return null;
        }

        return (int)$user->workspace;
    }

    /**
     * The session user as core's authentication restored it, or for a credential
     * the bound user loaded without a session. fetchGroupData() also sets up the
     * user's workspace as core does at login, falling back to one the user may access.
     */
    private function backendUser(Principal $principal): ?BackendUserAuthentication
    {
        if (!$principal->isCredential()) {
            $user = $GLOBALS['BE_USER'] ?? null;

            return $user instanceof BackendUserAuthentication && (int)($user->user['uid'] ?? 0) === $principal->backendUserUid ? $user : null;
        }

        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($principal->backendUserUid);
        if (!\is_array($user->user) || (int)($user->user['uid'] ?? 0) !== $principal->backendUserUid) {
            return null;
        }
        $user->fetchGroupData();

        return $user;
    }

    private function mayRead(BackendUserAuthentication $user, ApiDefinition $config): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if (!$user->check('tables_select', $config->table)) {
            return false;
        }

        $pids = StoragePidResolver::readPids($config);
        if ($pids === null || $pids === []) {
            return false;
        }
        foreach ($pids as $pid) {
            $page = $this->page($pid);
            if ($page === null || !$user->doesUserHaveAccess($page, Permission::PAGE_SHOW)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private function page(int $uid): ?array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $page = $queryBuilder->select('*')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();

        return $page !== false ? $page : null;
    }
}
