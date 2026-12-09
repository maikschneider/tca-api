<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Serializer\ResourceSerializer;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * Inline (foreign_field) relations follow the order core's RelationHandler uses:
 * `foreign_sortby`, else `foreign_default_sortby`, else the child table's
 * `ctrl.sortby`, else its `ctrl.default_sortby`.
 *
 * Fixture (InlineSorting/inline_sorting.csv), uid order differs from every sorting:
 *   Item 8300 → children 8301 "2" (sorting 3), 8302 "9" (sorting 1), 8303 "1" (sorting 2)
 *   Workspace 1: version 8304 of 8303 moves it to sorting 0 and renames it "10".
 *
 * The item's columns `children` (foreign_sortby), `children_ctrl` (ctrl.sortby),
 * `children_title` (foreign_default_sortby `title DESC`) and `children_qualified`
 * (foreign_default_sortby `tx_testpreview_child.sorting DESC`) point to the same children.
 * Titles compare as strings, like the varchar column in SQL: "9" > "2" > "10".
 */
final class InlineSortingTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/InlineSorting/inline_sorting.csv');
        $this->registerResource('inline-sorting-items', [
            'general' => [
                'table'        => 'tx_testpreview_item',
                'resourceName' => 'inline-sorting-items',
                'resourceType' => 'InlineSortingItem',
                'operations'   => ['list', 'show'],
                'storagePid'   => 1,
                'preview'      => true,
            ],
            'columns' => [
                'title'          => ['groups' => ['list', 'show']],
                'children'       => ['groups' => ['list', 'show'], 'embed' => ['columns' => ['title']]],
                'children_ctrl'  => ['groups' => ['list', 'show'], 'embed' => ['columns' => ['title']]],
                'children_title' => ['groups' => ['list', 'show'], 'embed' => ['columns' => ['title']]],
                'children_qualified' => ['groups' => ['list', 'show'], 'embed' => ['columns' => ['title']]],
            ],
        ]);
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function columnProvider(): array
    {
        return [
            'foreign_sortby'         => ['children', [8302, 8303, 8301]],
            'ctrl.sortby'            => ['children_ctrl', [8302, 8303, 8301]],
            'foreign_default_sortby' => ['children_title', [8302, 8301, 8303]],
            'qualified field'        => ['children_qualified', [8301, 8303, 8302]],
        ];
    }

    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function previewColumnProvider(): array
    {
        return [
            'integer column'  => ['children', [8303, 8302, 8301]],
            'string column'   => ['children_title', [8302, 8301, 8303]],
            'qualified field' => ['children_qualified', [8301, 8302, 8303]],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('columnProvider')]
    public function preloadedInlineRelationFollowsTheTcaSorting(string $column, array $expected): void
    {
        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/inline-sorting-items/8300'));

        self::assertSame($expected, array_column($item[$column], 'uid'));
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('columnProvider')]
    public function directlyFetchedInlineRelationFollowsTheTcaSorting(string $column, array $expected): void
    {
        $definition = $this->getApiRegistry()->get('inline-sorting-items');
        self::assertInstanceOf(ApiDefinition::class, $definition);
        $row = $this->getConnectionPool()->getConnectionForTable($definition->table)
            ->select(['*'], $definition->table, ['uid' => 8300])->fetchAssociative();
        self::assertIsArray($row);

        // Serialized without a preload: every relation takes the per-record fetch.
        $item = $this->get(ResourceSerializer::class)->serialize(
            $row,
            $definition,
            '/_api/inline-sorting-items',
            [],
            ['__allowedResources' => ['inline-sorting-items']],
            -1,
            [],
            'show',
        );

        self::assertSame($expected, array_column($item[$column], 'uid'));
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('previewColumnProvider')]
    public function previewedInlineRelationFollowsTheSortingOfTheVersion(string $column, array $expected): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_workspace.csv');

        $request = (new InternalRequest('http://localhost/_api/inline-sorting-items/8300'))->withAddedHeader('X-TCA-API-Preview', '1');
        $item = $this->decodeResponseBody(
            $this->executeFrontendSubRequest($request, (new InternalRequestContext())->withBackendUserId(2)->withWorkspaceId(1))
        );

        self::assertSame($expected, array_column($item[$column], 'uid'));
    }
}
