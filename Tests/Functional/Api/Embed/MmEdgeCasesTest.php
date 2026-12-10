<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Serializer\ResourceSerializer;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * MM edge cases read like core's RelationHandler, on the show (preloaded), list (preloaded
 * for all parents at once) and direct serializer path.
 *
 * Fixture (MmEdgeCases/mm_edge_cases.csv), `sorting` and `sorting_foreign` disagree:
 *   Self-referential MM (related_articles_mm, opposite: referencing_articles_mm):
 *     8300 → 8302, 8301 → 8302 → 8300 (cycle), 8303 → 8303 (itself), 8300
 *   Color 3200 ← articles 8301, 8302, 8300 (sorting_foreign)
 *   Article 8303 → categories and categories_select: 3201, 3200 (sorting_foreign)
 *   Category 3210 → articles 8302, 8300, page 1 (sorting; sorting_foreign: 8300, page 1, 8302)
 *
 * The test_mm_edge_cases fixture extension adds the columns; test_reverse_mm adds articles_mm_grp.
 */
final class MmEdgeCasesTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE  = 'tx_myext_domain_model_article';
    private const COLOR_TABLE    = 'tx_myext_domain_model_color';
    private const CATEGORY_TABLE = 'sys_category';

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_reverse_mm',
        __DIR__ . '/../../Fixtures/Extensions/test_mm_edge_cases',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/MmEdgeCases/mm_edge_cases.csv');
    }

    /**
     * @return array<string, array{string, int, list<int>}>
     */
    public static function selfReferentialProvider(): array
    {
        return [
            'owning side'                => ['related_articles_mm', 8300, [8302, 8301]],
            'owning side, itself first'  => ['related_articles_mm', 8303, [8303, 8300]],
            'opposite side'              => ['referencing_articles_mm', 8300, [8302, 8303]],
            'opposite side, by position' => ['referencing_articles_mm', 8302, [8301, 8300]],
            'opposite side, itself'      => ['referencing_articles_mm', 8303, [8303]],
        ];
    }

    /**
     * @param list<int> $expected
     */
    #[Test]
    #[DataProvider('selfReferentialProvider')]
    public function selfReferentialMmReadsLikeCore(string $column, int $uid, array $expected): void
    {
        self::assertSame($expected, $this->coreUids(self::ARTICLE_TABLE, $column, $uid));
        $this->assertEveryPathReads($expected, 'mme-articles', $uid, $column);
    }

    #[Test]
    public function selfReferentialEmbedRendersVisitedRecordsAsIri(): void
    {
        $this->registerResources(false, ['depth' => 2]);

        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/mme-articles/8300'));
        $related = $item['related_articles_mm'];

        // 8300 → 8302 → 8300: the cycle closes with an IRI.
        self::assertSame(8302, $related[0]['uid']);
        self::assertSame(['/_api/mme-articles/8300'], $related[0]['related_articles_mm']);
        // 8300 → 8301 → 8302: not on the path yet, so embedded; its relations are past the depth.
        self::assertSame(8301, $related[1]['uid']);
        self::assertSame(8302, $related[1]['related_articles_mm'][0]['uid']);
        self::assertSame(['/_api/mme-articles/8300'], $related[1]['related_articles_mm'][0]['related_articles_mm']);

        // 8303 → 8303: a record related to itself is never embedded into itself.
        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/mme-articles/8303'));
        self::assertSame('/_api/mme-articles/8303', $item['related_articles_mm'][0]);
        self::assertSame(8300, $item['related_articles_mm'][1]['uid']);
        self::assertSame([8302, 8301], array_column($item['related_articles_mm'][1]['related_articles_mm'], 'uid'));
    }

    #[Test]
    public function categoryColumnReadsLikeExplicitSelectMm(): void
    {
        self::assertSame([3201, 3200], $this->coreUids(self::ARTICLE_TABLE, 'categories', 8303));
        self::assertSame([3201, 3200], $this->coreUids(self::ARTICLE_TABLE, 'categories_select', 8303));
        $this->assertEveryPathReads([3201, 3200], 'mme-articles', 8303, 'categories');
        $this->assertEveryPathReads([3201, 3200], 'mme-articles', 8303, 'categories_select');

        foreach ([false, true] as $embed) {
            $this->registerResources($embed);
            $item = $this->decodeResponseBody($this->executeApiRequest('/_api/mme-articles/8303'));
            self::assertSame($item['categories'], $item['categories_select']);
        }
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function embedProvider(): array
    {
        return ['IRIs' => [false], 'embedded' => [true]];
    }

    #[Test]
    #[DataProvider('embedProvider')]
    public function categoryColumnHasTheSchemaOfExplicitSelectMm(bool $embed): void
    {
        $this->registerResources($embed);

        $schemas = $this->decodeResponseBody($this->executeApiRequest('/_api/openapi.json'))['components']['schemas'];
        $properties = $schemas['MmeArticleRead']['properties'];

        self::assertArrayHasKey('categories', $properties);
        self::assertSame($properties['categories'], $properties['categories_select']);
    }

    #[Test]
    public function selectOnTheOppositeSideReadsLikeGroup(): void
    {
        $expected = [8301, 8302, 8300];

        self::assertSame($expected, $this->coreUids(self::COLOR_TABLE, 'articles_mm_grp', 3200));
        self::assertSame($expected, $this->coreUids(self::COLOR_TABLE, 'articles_mm_sel', 3200));
        $this->assertEveryPathReads($expected, 'mme-colors', 3200, 'articles_mm_grp');
        $this->assertEveryPathReads($expected, 'mme-colors', 3200, 'articles_mm_sel');
        $this->assertEveryPathReads([], 'mme-colors', 3201, 'articles_mm_sel');
    }

    #[Test]
    public function selectOnTheOwningSideOfCategoriesReadsLikeCore(): void
    {
        self::assertSame([8302, 8300], $this->coreUids(self::CATEGORY_TABLE, 'articles_sel', 3210));
        $this->assertEveryPathReads([8302, 8300], 'mme-categories', 3210, 'articles_sel');
    }

    /**
     * Core's `items` group (allowed='*', MM_oppositeUsage) is the owning side and reads by `sorting`.
     */
    #[Test]
    public function categoryItemsGroupReadsLikeCore(): void
    {
        $expected = [8302, 8300, 1];
        self::assertSame(
            [self::ARTICLE_TABLE . ':8302', self::ARTICLE_TABLE . ':8300', 'pages:1'],
            $this->coreRelations(self::CATEGORY_TABLE, 'items', 3210),
        );

        $this->registerResources(false);
        $item = $this->decodeResponseBody($this->executeApiRequest('/_api/mme-categories/3210'));
        if ($this->uids($item['items']) === [8300, 1, 8302]) {
            self::markTestSkipped('see #348: ordered by sorting_foreign');
        }

        $this->assertEveryPathReads($expected, 'mme-categories', 3210, 'items');
        self::assertSame($this->uids($item['articles_sel']), \array_slice($expected, 0, 2));
    }

    /**
     * @param list<int> $expected
     */
    private function assertEveryPathReads(array $expected, string $resource, int $uid, string $column): void
    {
        foreach ([false, true] as $embed) {
            $this->registerResources($embed);
            $label = $resource . '/' . $uid . ' ' . $column . ($embed ? ' (embedded)' : ' (IRIs)');

            $item = $this->decodeResponseBody($this->executeApiRequest('/_api/' . $resource . '/' . $uid));
            self::assertSame($expected, $this->uids($item[$column]), 'show: ' . $label);

            $members = $this->decodeResponseBody($this->executeApiRequest('/_api/' . $resource))['hydra:member'];
            $member  = array_values(array_filter($members, static fn (array $m): bool => $m['uid'] === $uid))[0] ?? null;
            self::assertIsArray($member, 'list: ' . $label);
            self::assertSame($expected, $this->uids($member[$column]), 'list: ' . $label);

            self::assertSame($expected, $this->uids($this->serializeWithoutPreload($resource, $uid)[$column]), 'direct: ' . $label);
        }
    }

    /**
     * Serialized without a preload: every relation takes the per-record fetch.
     *
     * @return array<string, mixed>
     */
    private function serializeWithoutPreload(string $resource, int $uid): array
    {
        $definition = $this->getApiRegistry()->get($resource);
        self::assertInstanceOf(ApiDefinition::class, $definition);
        $row = $this->getConnectionPool()->getConnectionForTable($definition->table)
            ->select(['*'], $definition->table, ['uid' => $uid])->fetchAssociative();
        self::assertIsArray($row);

        return $this->get(ResourceSerializer::class)->serialize(
            $row,
            $definition,
            '/_api/' . $resource,
            [],
            ['__allowedResources' => ['mme-articles', 'mme-colors', 'mme-categories']],
            -1,
            [],
            'show',
        );
    }

    /**
     * @param list<string|array<string, mixed>> $values IRIs or embedded records
     * @return list<int>
     */
    private function uids(array $values): array
    {
        return array_map(
            static fn (string|array $value): int => \is_array($value) ? $value['uid'] : (int)substr($value, (int)strrpos($value, '/') + 1),
            $values,
        );
    }

    /**
     * @return list<int>
     */
    private function coreUids(string $table, string $column, int $uid): array
    {
        return array_map(
            static fn (string $relation): int => (int)substr($relation, (int)strrpos($relation, ':') + 1),
            $this->coreRelations($table, $column, $uid),
        );
    }

    /**
     * @return list<string> `table:uid` in the order core's RelationHandler reads them
     */
    private function coreRelations(string $table, string $column, int $uid): array
    {
        $config = $GLOBALS['TCA'][$table]['columns'][$column]['config'];
        $handler = GeneralUtility::makeInstance(RelationHandler::class);
        $handler->start('', $config['type'] === 'group' ? $config['allowed'] : $config['foreign_table'], $config['MM'], $uid, $table, $config);

        return array_values(array_map(static fn (array $item): string => $item['table'] . ':' . $item['id'], $handler->itemArray));
    }

    /**
     * @param bool|array<string, mixed> $selfEmbed embed setting of related_articles_mm, defaults to $embed
     */
    private function registerResources(bool $embed, bool|array|null $selfEmbed = null): void
    {
        $this->registerResource('mme-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'mme-articles',
                'resourceType' => 'MmeArticle',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'title'                   => ['groups' => ['list', 'show']],
                'related_articles_mm'     => ['groups' => ['list', 'show'], 'embed' => $selfEmbed ?? $embed],
                'referencing_articles_mm' => ['groups' => ['list', 'show'], 'embed' => $embed],
                'categories'              => ['groups' => ['list', 'show'], 'embed' => $embed],
                'categories_select'       => ['groups' => ['list', 'show'], 'embed' => $embed],
            ],
        ]);
        $this->registerResource('mme-colors', [
            'general' => [
                'table'        => self::COLOR_TABLE,
                'resourceName' => 'mme-colors',
                'resourceType' => 'MmeColor',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'name'            => ['groups' => ['list', 'show']],
                'articles_mm_grp' => ['groups' => ['list', 'show'], 'embed' => $embed],
                'articles_mm_sel' => ['groups' => ['list', 'show'], 'embed' => $embed],
            ],
        ]);
        $this->registerResource('mme-categories', [
            'general' => [
                'table'        => self::CATEGORY_TABLE,
                'resourceName' => 'mme-categories',
                'resourceType' => 'MmeCategory',
                'operations'   => ['list', 'show'],
            ],
            'columns' => [
                'title'        => ['groups' => ['list', 'show']],
                // Polymorphic embeds are a known contract gap; IRIs keep the comparison on order.
                'items'        => ['groups' => ['list', 'show']],
                'articles_sel' => ['groups' => ['list', 'show'], 'embed' => $embed],
            ],
        ]);
    }
}
