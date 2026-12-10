<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Serialization;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use MaikSchneider\TcaApi\Tests\Functional\QueryCounting\CountingDriverMiddleware;
use MaikSchneider\TcaApi\Tests\Functional\QueryCounting\QueryCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;

/**
 * Guards relation preloading against N+1 regressions.
 *
 * Every relation column must cost a fixed number of queries per response,
 * whether it is rendered as IRIs or embedded, and whether it belongs to the
 * requested resource or to a record embedded from it. The assertions compare
 * two responses over *disjoint* record sets of different size, so any
 * per-record query shows up as a difference.
 *
 * Fixture data (*_relations_bulk.csv), for i = 0…11:
 *
 *   article 3000+i  color_id → color 3000+i
 *                   categories (MM) → category 3000+i
 *                   related_colors (UID list) → color 3040+i
 *                   related_items (multi-table) → color 3040+i
 *                   related_colors_mm_grp (group MM) → color 3040+i
 *                   related_items_inline (foreign_field) ← color 3020+i
 *   color 3020+i    category_id → category 3020+i
 *
 *   article 3000    parent_id → article 3012, which is categorised as category 3000
 */
final class RelationQueryCountTest extends ApiFunctionalTestCase
{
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

        $GLOBALS['TCA']['sys_category']['columns']['items'] = [
            'label'  => 'Items',
            'config' => [
                'type'             => 'group',
                'allowed'          => '*',
                'MM'               => 'sys_category_record_mm',
                'MM_oppositeUsage' => [
                    'tx_myext_domain_model_article' => ['categories'],
                ],
                'size'             => 10,
                'maxitems'         => 9999,
            ],
        ];
        $this->get(TcaSchemaFactory::class)->load($GLOBALS['TCA'], true);

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_relations_bulk.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors_relations_bulk.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_categories_relations_bulk.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/sys_category_record_mm_relations_bulk.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/tx_myext_article_colors_mm_relations_bulk.csv');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function articleColumnProvider(): iterable
    {
        foreach (['categories', 'related_colors', 'related_items', 'related_colors_mm_grp', 'related_items_inline', 'color_id'] as $column) {
            yield $column . ' as IRIs' => [$column, []];
            yield $column . ' embedded' => [$column, ['embed' => true]];
        }
        yield 'related_items_inline embedded two levels' => ['related_items_inline', ['embed' => ['depth' => 2], 'resourceName' => 'qc-colors']];

        // A table without a resource of its own embeds through embed.columns.
        foreach (['categories' => 'title', 'related_colors' => 'name', 'related_colors_mm_grp' => 'name', 'related_items_inline' => 'name', 'color_id' => 'name'] as $column => $embedColumn) {
            yield $column . ' embedded with embed.columns' => [$column, ['embed' => ['columns' => [$embedColumn]], 'resourceName' => 'qc-unregistered']];
        }
    }

    #[DataProvider('articleColumnProvider')]
    public function testArticleRelationColumnDoesNotAddQueriesPerRecord(string $column, array $columnConfig): void
    {
        $this->registerCategoryResource();
        $this->registerColorResource();
        $this->registerArticleResource([$column => ['groups' => ['list', 'show']] + $columnConfig]);

        self::assertSame(0, $this->marginalQueryCost('/_api/qc-articles'));
    }

    public function testReverseMmColumnDoesNotAddQueriesPerRecord(): void
    {
        $this->registerCategoryResource();
        $this->registerArticleResource();

        self::assertSame(0, $this->marginalQueryCost('/_api/qc-categories'));
    }

    public function testReverseMmColumnOnEmbeddedRecordDoesNotAddQueriesPerRecord(): void
    {
        $this->registerCategoryResource();
        $this->registerArticleResource(['categories' => ['groups' => ['list', 'show'], 'embed' => true, 'resourceName' => 'qc-categories']]);

        self::assertSame(0, $this->marginalQueryCost('/_api/qc-articles'));
    }

    public function testReverseMmColumnStillSerializesUnderPreload(): void
    {
        $this->registerCategoryResource();
        $this->registerArticleResource();

        $members = $this->decodeResponseBody(
            $this->executeApiRequest('/_api/qc-categories', ['itemsPerPage' => 3]),
        )['hydra:member'];

        self::assertSame(['/_api/articles/3000', '/_api/articles/3012'], $members[0]['items']);
        self::assertSame(['/_api/articles/3001'], $members[1]['items']);
        self::assertSame(['/_api/articles/3002'], $members[2]['items']);
    }

    /**
     * An embedded record of the requested table is not part of the requested page,
     * so its relations must not be read from the page's preload as "none".
     */
    public function testEmbeddedRecordOfSameTableKeepsItsRelations(): void
    {
        $this->registerCategoryResource();
        $this->registerArticleResource([
            'categories' => ['groups' => ['list', 'show'], 'embed' => true, 'resourceName' => 'qc-categories'],
            'parent_id'  => ['groups' => ['list', 'show'], 'embed' => true],
        ]);

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/qc-articles/3000'));

        self::assertSame(3012, $body['parent_id']['uid']);
        self::assertSame(['/_api/qc-categories/3000'], $body['parent_id']['categories']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function referenceOnlyRelationProvider(): iterable
    {
        foreach (['categories', 'related_colors', 'related_items', 'related_colors_mm_grp', 'related_items_inline', 'color_id'] as $column) {
            yield $column => ['qc-articles', $column];
        }
        yield 'items (reverse MM)' => ['qc-categories', 'items'];
    }

    /**
     * A related resource that doesn't embed renders references at any embed depth,
     * so the relation must cost what it costs without embed: no records are
     * fetched for an embed that doesn't happen, nor the relations below them.
     */
    #[DataProvider('referenceOnlyRelationProvider')]
    public function testRelationRenderingReferencesCostsTheSameAsWithoutEmbed(string $resource, string $column): void
    {
        $this->getApiRegistry()->reset();

        [$plainQueries, $plainBody]       = $this->referenceOnlyResponse($resource, $column, []);
        [$embeddedQueries, $embeddedBody] = $this->referenceOnlyResponse($resource, $column, ['embed' => ['depth' => 2]]);

        self::assertSame($plainBody, $embeddedBody);
        self::assertSame($plainQueries, $embeddedQueries);
    }

    /**
     * Requests $resource with $column, all other resources not embeddable.
     *
     * @return array{int, string} query count and body
     */
    private function referenceOnlyResponse(string $resource, string $column, array $columnConfig): array
    {
        $notEmbeddable = ['list' => AccessRole::DISABLED, 'show' => AccessRole::DISABLED];
        $columns       = [$column => ['groups' => ['list', 'show']] + $columnConfig];

        if ($resource === 'qc-categories') {
            $this->registerArticleResource([], $notEmbeddable);
            $this->registerCategoryResource(['title' => ['groups' => ['list', 'show']]] + $columns);
        } else {
            $this->registerCategoryResource([], $notEmbeddable);
            $this->registerColorResource($notEmbeddable);
            $this->registerArticleResource($columns);
        }

        $path = '/_api/' . $resource;
        $this->executeApiRequest($path, ['itemsPerPage' => 6]);

        QueryCounter::start();
        $response = $this->executeApiRequest($path, ['itemsPerPage' => 6]);
        $queries  = QueryCounter::stop();

        self::assertSame(200, $response->getStatusCode());

        return [$queries, (string)$response->getBody()];
    }

    private function registerCategoryResource(array $columns = [], array $security = []): void
    {
        $this->registerResource('qc-categories', [
            'general' => [
                'table'           => 'sys_category',
                'resourceName'    => 'qc-categories',
                'resourceType'    => 'Category',
                'operations'      => ['list', 'show'],
                'maxItemsPerPage' => 100,
            ],
            'columns'  => $columns,
            'security' => $security,
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    private function registerColorResource(array $security = []): void
    {
        $this->registerResource('qc-colors', [
            'general' => [
                'table'        => 'tx_myext_domain_model_color',
                'resourceName' => 'qc-colors',
                'resourceType' => 'Color',
                'operations'   => ['list', 'show'],
            ],
            'security' => $security,
        ]);
    }

    private function registerArticleResource(array $columns = [], array $security = []): void
    {
        $this->registerResource('qc-articles', [
            'general' => [
                'table'           => 'tx_myext_domain_model_article',
                'resourceName'    => 'qc-articles',
                'resourceType'    => 'Article',
                'operations'      => ['list', 'show'],
                'maxItemsPerPage' => 100,
            ],
            'columns'  => ['title' => ['groups' => ['list', 'show']]] + $columns,
            'security' => $security,
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    /**
     * Queries a request spends per record, measured as the difference between a
     * 2-record page and a 6-record page over records that share no relation.
     */
    private function marginalQueryCost(string $path): int
    {
        $this->executeApiRequest($path, ['itemsPerPage' => 2, 'page' => 2]);

        QueryCounter::start();
        $this->executeApiRequest($path, ['itemsPerPage' => 2, 'page' => 1]);
        $small = QueryCounter::stop();

        QueryCounter::start();
        $this->executeApiRequest($path, ['itemsPerPage' => 6, 'page' => 2]);
        $large = QueryCounter::stop();

        return intdiv($large - $small, 4);
    }
}
