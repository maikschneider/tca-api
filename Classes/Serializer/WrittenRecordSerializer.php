<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Security\AccessController;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Domain\Access\RecordAccessVoter;

/**
 * Serializes the record a create or update returns.
 *
 * A write is authorized by the write role, which says nothing about reading.
 * The response therefore is the record's show representation only for a caller
 * the resource lets read it there (show role and scope) and who is a member of
 * the record's frontend user groups, and otherwise only what identifies the
 * record, so a write never reveals more than a read would. A resource without a
 * show operation lets nobody read it there.
 */
final readonly class WrittenRecordSerializer
{
    public function __construct(
        private ResourceSerializer $serializer,
        private AccessController $accessController,
        private RecordAccessVoter $recordAccessVoter,
        private Context $context,
    ) {
    }

    /**
     * @param list<string> $allowedResourceNames the site's allowed resources, as passed to the serializer
     */
    public function serialize(array $row, ApiDefinition $config, string $baseUrl, ServerRequestInterface $request, array $allowedResourceNames): array
    {
        $mayRead = $this->recordAccessVoter->groupAccessGranted($config->table, $row, $this->context)
            && $this->accessController->isAllowed($config->readRole('show'), $request, $row, $config)
            && $this->accessController->isOperationInScope($request, $config->resourceName, 'show');

        if (!$mayRead) {
            $uid = (int)$row['uid'];

            return ($config->isAddressable() ? ['@id' => $baseUrl . '/' . $uid] : [])
                + ['@type' => $config->resourceType, 'uid' => $uid];
        }

        return $this->serializer->serialize($row, $config, $baseUrl, [], ['__allowedResources' => $allowedResourceNames, '__request' => $request], -1, [], 'show');
    }
}
