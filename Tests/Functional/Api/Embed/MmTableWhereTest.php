<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Filter\ExactFilter;
use MaikSchneider\TcaApi\Filter\FilterPreResolvableInterface;
use MaikSchneider\TcaApi\Filter\MmFilter;
use MaikSchneider\TcaApi\Serializer\ResourceSerializer;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * MM relations apply the column's `MM_table_where` like core's RelationHandler::readMM(),
 * with `###THIS_UID###` standing for the record the relation is read for.
 *
 * The test_mm_table_where fixture extension drops MM rows with a `sorting` (owning side)
 * or `sorting_foreign` (opposite side) of 100 or more. Fixture (MmTableWhere/mm_table_where.csv):
 *   Article 8310 → related_colors_mm_grp: 3300, 3301 (sorting 100)
 *   Article 8311 → related_colors_mm_grp: 3300, 3301
 *   Color 3300 → articles_mm_grp (opposite): 8310, 8311 (sorting_foreign 100)
 *   Article 8310 → categories (opposite): 3300, 3301 (sorting_foreign 100; the row of another
 *     field for the same pair passes)
 *   Category 3300 → items (wildcard): article 8310, article 8311 (sorting 100); the clause
 *     also drops every item of a category with an `other_categories` row (3301)
 *
 * The colors' clause quotes the marker, the categories' clause uses it in a subquery.
 */
final class MmTableWhereTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
        __DIR__ . '/../../Fixtures/Extensions/test_mm_table_where',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/MmTableWhere/mm_table_where.csv');
    }

    /**
     * @return array<string, array{string, int, string, list<int>}>
     */
    public static function relationProvider(): array
    {
        return [
            'owning side'                 => ['mtw-articles', 8310, 'related_colors_mm_grp', [3300]],
            'owning side, all rows match' => ['mtw-articles', 8311, 'related_colors_mm_grp', [3300, 3301]],
            'opposite side'               => ['mtw-colors', 3300, 'articles_mm_grp', [8310]],
            'opposite side, match fields' => ['mtw-articles', 8310, 'categories', [3300]],
            'wildcard opposite usage'     => ['mtw-categories', 3300, 'items', [8310]],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('relationProvider')]
    public function preloadedRelationAppliesMmTableWhere(string $resource, int $uid, string $column, array $expected): void
    {
        $this->registerResources();

        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/' . $resource . '/' . $uid));

        self::assertSame($expected, $this->uids($item[$column]));
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('relationProvider')]
    public function directlyFetchedRelationAppliesMmTableWhereLikeCore(string $resource, int $uid, string $column, array $expected): void
    {
        $this->registerResources();
        $definition = $this->getApiRegistry()->get($resource);
        self::assertInstanceOf(ApiDefinition::class, $definition);
        $row = $this->getConnectionPool()->getConnectionForTable($definition->table)
            ->select(['*'], $definition->table, ['uid' => $uid])->fetchAssociative();
        self::assertIsArray($row);

        // Serialized without a preload: every relation takes the per-record fetch.
        $item = $this->get(ResourceSerializer::class)->serialize(
            $row,
            $definition,
            '/_api/' . $resource,
            [],
            ['__allowedResources' => ['mtw-articles', 'mtw-colors', 'mtw-categories']],
            -1,
            [],
            'show',
        );

        self::assertSame($expected, $this->uids($item[$column]));

        $fieldConfig = $GLOBALS['TCA'][$definition->table]['columns'][$column]['config'];
        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start('', $fieldConfig['allowed'] ?? $fieldConfig['foreign_table'], $fieldConfig['MM'], $uid, $definition->table, $fieldConfig);
        self::assertSame($expected, array_map(intval(...), array_column($relationHandler->itemArray, 'id')));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function preResolvedProvider(): array
    {
        return [
            'resolved at boot'    => [true],
            'resolved at request' => [false],
        ];
    }

    #[Test]
    #[DataProvider('preResolvedProvider')]
    public function mmFilterAppliesMmTableWhere(bool $preResolved): void
    {
        // Boot resolves the filter's TCA options once (the production path); without it, apply() does.
        $this->registerResources(['related_colors_mm_grp' => MmFilter::class], $preResolved ? [MmFilter::class => $this->get(MmFilter::class)] : []);

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/mtw-articles', ['filters' => ['related_colors_mm_grp' => 3301]]));

        self::assertSame([8311], array_column($body['hydra:member'], 'uid'));
    }

    #[Test]
    public function relationPathFilterAppliesMmTableWhere(): void
    {
        $this->registerResources(['related_colors_mm_grp.name' => ExactFilter::class]);

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/mtw-articles', ['filters' => ['related_colors_mm_grp.name' => 'MTW Color B']]));

        self::assertSame([8311], array_column($body['hydra:member'], 'uid'));
    }

    /**
     * Fixture (MmTableWhere/mm_table_where_preview.csv), workspace 1: item 8401 has the
     * version 8402, whose MM rows replace the live ones.
     *   Item 8400 → tags: 8400, 8401 (sorting 100)
     *   Item 8401 → tags: 8401, 8400, 8400 (sorting 100); in the workspace 8400, 8401 (sorting 100)
     *   Tag 8401 → items (opposite): 8400 (sorting 100), 8401; in the workspace 8400
     *     (sorting 100), 8401 (sorting 100)
     */
    #[Test]
    public function previewedRelationAppliesMmTableWhere(): void
    {
        $this->importPreviewFixture();

        $liveItem = $this->decodeResponseBody($this->executeApiRequest('/_api/mtw-preview-items/8401'));
        $liveTag = $this->decodeResponseBody($this->executeApiRequest('/_api/mtw-preview-tags/8401'));
        $item = $this->decodeResponseBody($this->preview('/_api/mtw-preview-items/8401'));
        $tag = $this->decodeResponseBody($this->preview('/_api/mtw-preview-tags/8401'));

        self::assertSame([8401, 8400], $this->uids($liveItem['tags']));
        self::assertSame([8401], $this->uids($liveTag['items']));
        self::assertSame([8400], $this->uids($item['tags']));
        self::assertSame([], $this->uids($tag['items']));
    }

    /**
     * `tags` allows a tag more than once: item 8401 links tag 8400 a second time with
     * sorting 100, a row the clause excludes although the first link passes.
     */
    #[Test]
    public function repeatedRelationAppliesMmTableWhereLikeCore(): void
    {
        $this->importPreviewFixture();

        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/mtw-preview-items/8401'));

        self::assertSame([8401, 8400], $this->uids($item['tags']));

        $fieldConfig = $GLOBALS['TCA']['tx_testpreview_item']['columns']['tags']['config'];
        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start('', $fieldConfig['foreign_table'], $fieldConfig['MM'], 8401, 'tx_testpreview_item', $fieldConfig);
        self::assertSame([8401, 8400], array_map(intval(...), array_column($relationHandler->itemArray, 'id')));
    }

    /**
     * @return array<string, array{string, list<int>, list<int>}>
     */
    public static function previewRelationPathProvider(): array
    {
        return [
            'excluded link' => ['MTW Tag B', [8401], []],
            'kept link'     => ['MTW Tag A', [8400, 8401], [8400, 8401]],
        ];
    }

    /**
     * @param list<int> $expectedLive
     * @param list<int> $expectedPreview
     */
    #[Test]
    #[DataProvider('previewRelationPathProvider')]
    public function previewedRelationPathFilterAppliesMmTableWhere(string $title, array $expectedLive, array $expectedPreview): void
    {
        $this->importPreviewFixture();
        $query = ['filters' => ['tags.title' => $title]];

        $live = $this->decodeResponseBody($this->executeApiRequest('/_api/mtw-preview-items', $query));
        $preview = $this->decodeResponseBody($this->preview('/_api/mtw-preview-items', $query));

        self::assertSame($expectedLive, array_column($live['hydra:member'], 'uid'));
        self::assertSame($expectedPreview, array_column($preview['hydra:member'], 'uid'));
    }

    /**
     * Uids of embedded records or IRIs.
     *
     * @param list<array<string, mixed>|string> $values
     * @return list<int>
     */
    private function uids(array $values): array
    {
        return array_map(
            static fn (array|string $value): int => \is_array($value) ? (int)$value['uid'] : (int)basename($value),
            $values,
        );
    }

    private function importPreviewFixture(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_workspace.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/MmTableWhere/mm_table_where_preview.csv');
        $this->registerResource('mtw-preview-items', [
            'general' => [
                'table'        => 'tx_testpreview_item',
                'resourceName' => 'mtw-preview-items',
                'resourceType' => 'MtwPreviewItem',
                'operations'   => ['list', 'show'],
                'storagePid'   => 1,
                'preview'      => true,
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
                'tags'  => ['groups' => ['list', 'show'], 'embed' => true],
            ],
            'filters' => ['tags.title' => ExactFilter::class],
            'order'   => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
        $this->registerResource('mtw-preview-tags', [
            'general' => [
                'table'        => 'tx_testpreview_tag',
                'resourceName' => 'mtw-preview-tags',
                'resourceType' => 'MtwPreviewTag',
                'operations'   => ['list', 'show'],
                'storagePid'   => 1,
                'preview'      => true,
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
                'items' => ['groups' => ['list', 'show'], 'embed' => ['columns' => ['title']]],
            ],
        ]);
    }

    private function preview(string $path, array $queryParams = []): ResponseInterface
    {
        $query = $queryParams === [] ? '' : '?' . http_build_query($queryParams);
        $request = (new InternalRequest('http://localhost' . $path . $query))->withAddedHeader('X-TCA-API-Preview', '1');

        return $this->executeFrontendSubRequest($request, (new InternalRequestContext())->withBackendUserId(2)->withWorkspaceId(1));
    }

    /**
     * @param array<string, class-string>                      $articleFilters
     * @param array<string, FilterPreResolvableInterface>      $filterMap      filters to resolve at boot
     */
    private function registerResources(array $articleFilters = [], array $filterMap = []): void
    {
        $this->getApiRegistry()->register('mtw-articles', ApiDefinition::fromArray([
            'general' => [
                'table'        => 'tx_myext_domain_model_article',
                'resourceName' => 'mtw-articles',
                'resourceType' => 'Article',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'title'                 => ['groups' => ['list', 'show']],
                'related_colors_mm_grp' => ['groups' => ['list', 'show'], 'embed' => true],
                'categories'            => ['groups' => ['list', 'show'], 'embed' => true],
            ],
            'filters' => $articleFilters,
            'order'   => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ], $filterMap));
        $this->registerResource('mtw-colors', [
            'general' => [
                'table'        => 'tx_myext_domain_model_color',
                'resourceName' => 'mtw-colors',
                'resourceType' => 'Color',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'name'            => ['groups' => ['list', 'show']],
                'articles_mm_grp' => ['groups' => ['list', 'show'], 'embed' => true],
            ],
        ]);
        $this->registerResource('mtw-categories', [
            'general' => [
                'table'        => 'sys_category',
                'resourceName' => 'mtw-categories',
                'resourceType' => 'Category',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
                'items' => ['groups' => ['list', 'show']],
            ],
        ]);
    }
}
