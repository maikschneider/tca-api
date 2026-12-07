<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Preview;

use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use MaikSchneider\TcaApi\Tests\Functional\QueryCounting\CountingDriverMiddleware;
use MaikSchneider\TcaApi\Tests\Functional\QueryCounting\QueryCounter;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * A workspace preview pages its collection in PHP after the overlay: the matches are
 * read and overlaid once for both the page and the total (fixture Preview/preview.csv).
 */
final class PreviewQueryCountTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
    ];

    protected array $configurationToUseInTestInstance = [
        'DB' => [
            'Connections' => [
                'Default' => [
                    'driverMiddlewares' => [
                        'tca-api/query-counter' => ['target' => CountingDriverMiddleware::class],
                    ],
                ],
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_workspace.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/Preview/preview.csv');

        $this->registerResource('preview-items', [
            'general' => [
                'table'        => 'tx_testpreview_item',
                'resourceName' => 'preview-items',
                'resourceType' => 'PreviewItem',
                'operations'   => ['list'],
                'storagePid'   => 1,
                'preview'      => true,
            ],
            'columns' => [
                'title' => ['groups' => ['list']],
            ],
            'order' => [
                'default' => ['uid' => 'asc'],
            ],
        ]);
    }

    public function testWorkspacePreviewReadsTheMatchesOnce(): void
    {
        $request = (new InternalRequest('http://localhost/_api/preview-items?itemsPerPage=2'))->withAddedHeader('X-TCA-API-Preview', '1');
        $context = (new InternalRequestContext())->withBackendUserId(2)->withWorkspaceId(1);

        QueryCounter::start();
        $body = $this->decodeResponseBody($this->executeFrontendSubRequest($request, $context));
        $statements = QueryCounter::stop() > 0 ? QueryCounter::statements() : [];

        self::assertSame(2, \count($body['hydra:member']));
        self::assertGreaterThan(2, $body['hydra:totalItems']);
        $collectionReads = array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'FROM `tx_testpreview_item` `t`'));
        self::assertCount(1, $collectionReads, implode("\n", $collectionReads));
    }
}
