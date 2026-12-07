<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Security;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\StoragePidResolver;
use MaikSchneider\TcaApi\Security\Authentication\Principal;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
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
 *
 * Related records follow the same backend read access, see PreviewAspect.
 */
final class PreviewAuthorizer
{
    /**
     * @return PreviewAspect|null the aspect to preview with, null when the principal may not preview
     */
    public function authorize(ServerRequestInterface $request, ApiDefinition $config): ?PreviewAspect
    {
        $principal = Principal::fromRequest($request);
        if ($principal->isCredential() && !Scope::grants($principal->scopes ?? [], $config->resourceName . ':' . Scope::PREVIEW)) {
            return null;
        }

        $user = $this->backendUser($principal);
        if ($user === null) {
            return null;
        }

        $aspect = new PreviewAspect($user);

        return $this->mayRead($aspect, $user, $config) ? $aspect : null;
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

    private function mayRead(PreviewAspect $aspect, BackendUserAuthentication $user, ApiDefinition $config): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (!$aspect->mayRead($config->table)) {
            return false;
        }
        $pids = StoragePidResolver::readPids($config);
        if ($pids === null || $pids === []) {
            return false;
        }
        foreach ($pids as $pid) {
            if (!$aspect->mayRead($config->table, $pid)) {
                return false;
            }
        }

        return true;
    }
}
