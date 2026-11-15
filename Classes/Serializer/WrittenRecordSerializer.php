<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Serializer;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Security\AccessController;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serializes the record a create or update returns.
 *
 * A write is authorized by the write role, which says nothing about reading.
 * The response therefore is the record's show representation only for a caller
 * the resource lets read it there (show role and scope), and otherwise only
 * what identifies the record, so a write never reveals more than a read would.
 * A resource without a show operation lets nobody read it there.
 */
final readonly class WrittenRecordSerializer
{
    public function __construct(
        private ResourceSerializer $serializer,
        private AccessController $accessController,
    ) {
    }

    /**
     * @param list<string> $allowedResourceNames the site's allowed resources, as passed to the serializer
     */
    public function serialize(array $row, ApiDefinition $config, string $baseUrl, ServerRequestInterface $request, array $allowedResourceNames): array
    {
        $mayRead = $this->accessController->isAllowed($config->readRole('show'), $request, $row, $config)
            && $this->accessController->isOperationInScope($request, $config->resourceName, 'show');

        if (!$mayRead) {
            $uid = (int)$row['uid'];

            return ($config->isAddressable() ? ['@id' => $baseUrl . '/' . $uid] : [])
                + ['@type' => $config->resourceType, 'uid' => $uid];
        }

        return $this->serializer->serialize($row, $config, $baseUrl, [], ['__allowedResources' => $allowedResourceNames], -1, [], 'show');
    }
}
