<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Serializer\ResourceSerializer;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequestContext;

/**
 * MM relations follow the sorting column of the side they are read from, like core's
 * RelationHandler: `sorting` on the owning side, `sorting_foreign` on the opposite side
 * (`MM_opposite_field`).
 *
 * Fixture (MmSorting/mm_sorting.csv), `sorting` and `sorting_foreign` disagree everywhere:
 *   Article 8100 → related_colors_mm_grp: 3100 (sorting 1), 3101 (sorting 2)
 *   Color 3100 → articles_mm_grp (opposite): 8101 (sorting_foreign 1), 8100 (sorting_foreign 2)
 *   Article 8100 → categories (opposite): 3101 (sorting_foreign 1), 3100 (sorting_foreign 2)
 *
 * The test_reverse_mm fixture extension adds the opposite group column articles_mm_grp.
 */
final class MmSortingTest extends ApiFunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['workspaces'];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_reverse_mm',
        __DIR__ . '/../../Fixtures/Extensions/test_preview',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/MmSorting/mm_sorting.csv');
    }

    /**
     * @return array<string, array{string, int, string, list<int>}>
     */
    public static function relationProvider(): array
    {
        return [
            'owning group side'   => ['mms-articles', 8100, 'related_colors_mm_grp', [3100, 3101]],
            'opposite group side' => ['mms-colors', 3100, 'articles_mm_grp', [8101, 8100]],
            'opposite category'   => ['mms-articles', 8100, 'categories', [3101, 3100]],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('relationProvider')]
    public function preloadedRelationFollowsTheSortingOfItsSide(string $resource, int $uid, string $column, array $expected): void
    {
        $this->registerResources();

        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/' . $resource . '/' . $uid));

        self::assertSame($expected, array_column($item[$column], 'uid'));
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('relationProvider')]
    public function directlyFetchedRelationFollowsTheSortingOfItsSide(string $resource, int $uid, string $column, array $expected): void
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
            ['__allowedResources' => ['mms-articles', 'mms-colors', 'mms-categories']],
            -1,
            [],
            'show',
        );

        self::assertSame($expected, array_column($item[$column], 'uid'));
    }

    /**
     * Fixture (MmSorting/mm_sorting_preview.csv), workspace 1: item 8201 has the version
     * 8202, whose MM rows replace the live ones. Item 8202 → tags: 8201 (sorting 1),
     * 8200 (sorting 2); tag 8200 → items (opposite): 8202 (sorting_foreign 1), 8200 (sorting_foreign 2).
     */
    #[Test]
    public function previewedRelationFollowsTheSortingOfItsSide(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_workspace.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/MmSorting/mm_sorting_preview.csv');
        $this->registerPreviewResources();

        $liveTag = $this->decodeResponseBody($this->executeApiRequest('/_api/mms-preview-tags/8200'));
        $tag = $this->decodeResponseBody($this->preview('/_api/mms-preview-tags/8200'));
        $item = $this->decodeResponseBody($this->preview('/_api/mms-preview-items/8201'));

        self::assertSame([8200, 8201], array_column($liveTag['items'], 'uid'));
        self::assertSame([8201, 8200], array_column($tag['items'], 'uid'));
        self::assertSame([8201, 8200], array_column($item['tags'], 'uid'));
    }

    private function preview(string $path): ResponseInterface
    {
        $request = (new InternalRequest('http://localhost' . $path))->withAddedHeader('X-TCA-API-Preview', '1');

        return $this->executeFrontendSubRequest($request, (new InternalRequestContext())->withBackendUserId(2)->withWorkspaceId(1));
    }

    private function registerPreviewResources(): void
    {
        $this->registerResource('mms-preview-items', [
            'general' => [
                'table'        => 'tx_testpreview_item',
                'resourceName' => 'mms-preview-items',
                'resourceType' => 'MmsPreviewItem',
                'operations'   => ['list', 'show'],
                'storagePid'   => 1,
                'preview'      => true,
            ],
            'columns' => [
                'title' => ['groups' => ['list', 'show']],
                'tags'  => ['groups' => ['list', 'show'], 'embed' => true],
            ],
        ]);
        $this->registerResource('mms-preview-tags', [
            'general' => [
                'table'        => 'tx_testpreview_tag',
                'resourceName' => 'mms-preview-tags',
                'resourceType' => 'MmsPreviewTag',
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

    private function registerResources(): void
    {
        $this->registerResource('mms-articles', [
            'general' => [
                'table'        => 'tx_myext_domain_model_article',
                'resourceName' => 'mms-articles',
                'resourceType' => 'Article',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'title'                 => ['groups' => ['list', 'show']],
                'related_colors_mm_grp' => ['groups' => ['list', 'show'], 'embed' => true],
                'categories'            => ['groups' => ['list', 'show'], 'embed' => true],
            ],
        ]);
        $this->registerResource('mms-colors', [
            'general' => [
                'table'        => 'tx_myext_domain_model_color',
                'resourceName' => 'mms-colors',
                'resourceType' => 'Color',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'name'            => ['groups' => ['list', 'show']],
                'articles_mm_grp' => ['groups' => ['list', 'show'], 'embed' => true],
            ],
        ]);
        $this->registerResource('mms-categories', [
            'general' => [
                'table'        => 'sys_category',
                'resourceName' => 'mms-categories',
                'resourceType' => 'Category',
                'operations'   => ['list', 'show'],
            ],
            'columns' => ['title' => ['groups' => ['list', 'show']]],
        ]);
    }
}
