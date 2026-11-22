<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Serialization;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use MaikSchneider\TcaApi\Tests\Functional\Fixtures\TestStaticValueProcessor;

/**
 * A virtual property with groups appears only in those operations, also in a
 * resource in default mode (no column declares groups).
 */
final class VirtualPropertyGroupsTest extends ApiFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles.csv');

        $this->registerResource('vpg-articles', [
            'general' => [
                'table'        => 'tx_myext_domain_model_article',
                'resourceName' => 'vpg-articles',
                'resourceType' => 'Article',
            ],
            'virtualProperties' => [
                'detail' => [
                    'processor' => TestStaticValueProcessor::class,
                    'groups'    => ['show'],
                ],
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    public function testShowOnlyVirtualPropertyIsNotInTheCollection(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/vpg-articles'));

        self::assertNotEmpty($body['hydra:member']);
        self::assertArrayNotHasKey('detail', $body['hydra:member'][0]);
    }

    public function testShowOnlyVirtualPropertyIsInTheItem(): void
    {
        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/vpg-articles/1'));

        self::assertArrayHasKey('detail', $body);
    }
}
