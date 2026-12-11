<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Serializer\ResourceSerializer;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use MaikSchneider\TcaApi\Utility\UidListParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * A group over several tables reads its value like core's RelationHandler: an
 * unprefixed uid belongs to the first allowed table (a negative one to the second),
 * entries of other tables are skipped, the stored order is kept.
 *
 * article.related_items allows articles, then colors. Color 3 is deleted, article 999 missing.
 *   260 unprefixed and duplicate entries
 *   261 entries of tables outside `allowed`
 *   262 negative, zero and malformed entries
 *   263 deleted and missing records
 */
final class MultiTableGroupValueTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';
    private const COLOR_TABLE   = 'tx_myext_domain_model_color';
    private const ALLOWED       = self::ARTICLE_TABLE . ',' . self::COLOR_TABLE;

    private const VALUES = [
        260 => '201,tx_myext_domain_model_color_1,tx_myext_domain_model_article_201',
        261 => 'pages_1,tx_myext_domain_model_color_2,tx_myext_domain_model_note_1,sys_category_1',
        262 => '-1,tx_myext_domain_model_article_-202,0,abc,tx_myext_domain_model_color_0,_203,tx_myext_domain_model_color_',
        263 => 'tx_myext_domain_model_color_3,tx_myext_domain_model_article_999,201',
    ];

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_multi_table_mm',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_group.csv');

        $this->getConnectionPool()->getConnectionForTable(self::COLOR_TABLE)
            ->insert(self::COLOR_TABLE, ['uid' => 3, 'pid' => 1, 'name' => 'Deleted', 'deleted' => 1]);
        $articles = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE);
        foreach (self::VALUES as $uid => $value) {
            $articles->insert(self::ARTICLE_TABLE, ['uid' => $uid, 'pid' => 1, 'title' => 'Article ' . $uid, 'related_items' => $value]);
        }
    }

    #[Test]
    public function referencesFollowTheStoredValueLikeRelationHandler(): void
    {
        $this->registerArticles(false);

        $items = $this->relatedItems();

        self::assertSame([
            260 => ['article:201', 'color:1', 'article:201'],
            261 => ['color:2'],
            262 => ['color:1', 'article:202', 'article:203'],
            // References render from the stored value, like without a preload.
            263 => ['color:3', 'article:999', 'article:201'],
        ], $items);
        foreach (self::VALUES as $uid => $value) {
            self::assertSame($this->coreItems($value, false), $items[$uid], 'core ' . $uid);
        }
    }

    #[Test]
    public function embeddedRecordsFollowRelationHandler(): void
    {
        $this->registerArticles(true);

        $items = $this->relatedItems();

        self::assertSame([
            260 => ['article:201', 'color:1', 'article:201'],
            261 => ['color:2'],
            262 => ['color:1', 'article:202', 'article:203'],
            263 => ['article:201'],
        ], $items);
        foreach (self::VALUES as $uid => $value) {
            self::assertSame($this->coreItems($value, true), $items[$uid], 'core ' . $uid);
        }
    }

    #[Test]
    public function withoutAPreloadTheSerializerReadsTheSameItems(): void
    {
        foreach ([false, true] as $embed) {
            $this->registerArticles($embed);
            $read = $this->relatedItems();

            // Write responses serialize like this: every relation takes the per-record fetch.
            foreach (array_keys(self::VALUES) as $uid) {
                $row = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)->select(['*'], self::ARTICLE_TABLE, ['uid' => $uid])->fetchAssociative();
                self::assertIsArray($row);
                $definition = $this->getApiRegistry()->get('mtg-articles');
                self::assertNotNull($definition);
                $serialized = $this->get(ResourceSerializer::class)->serialize($row, $definition, '/_api/mtg-articles', [], [], -1, [], 'show');

                self::assertSame($read[$uid], array_map($this->itemKey(...), $serialized['related_items']), ($embed ? 'embed ' : 'reference ') . $uid);
            }
        }
    }

    #[Test]
    public function anUpdateRespondsWithTheItemsOfARead(): void
    {
        $this->registerArticles(false);

        $response = $this->executeApiWriteRequest('PATCH', '/_api/mtg-articles/261', ['title' => 'Renamed']);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());

        $written = $this->decodeResponseBody($response)['related_items'];
        self::assertSame(['/_api/colors/2'], $written);
        self::assertSame($written, $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles/261'))['related_items']);
    }

    #[Test]
    public function anMmGroupDoesNotReadItsRelationCountAsAUid(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles.csv');
        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->insert(self::ARTICLE_TABLE, ['uid' => 264, 'pid' => 1, 'title' => 'Article 264', 'related_items_mm' => '1']);
        $this->getConnectionPool()->getConnectionForTable('tx_testmultitablemm_article_items_mm')
            ->insert('tx_testmultitablemm_article_items_mm', ['uid_local' => 264, 'uid_foreign' => 1, 'tablenames' => self::COLOR_TABLE, 'sorting' => 1]);

        foreach ([false, true] as $embed) {
            $this->registerResource('mtg-articles', [
                'general'  => ['table' => self::ARTICLE_TABLE, 'resourceName' => 'mtg-articles', 'resourceType' => 'MtgArticle', 'operations' => ['list', 'show']],
                'columns'  => [
                    'title'            => ['groups' => ['list', 'show']],
                    'related_items_mm' => ['groups' => ['list', 'show']] + ($embed ? ['embed' => ['columns' => ['title', 'name']]] : []),
                ],
                'security' => ['list' => AccessRole::PUBLIC, 'show' => AccessRole::PUBLIC],
            ]);

            $show       = $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles/264'))['related_items_mm'];
            $collection = $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles', ['itemsPerPage' => 50]))['hydra:member'];
            $listed     = array_values(array_filter($collection, static fn (array $member): bool => $member['uid'] === 264))[0]['related_items_mm'];
            $row        = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)->select(['*'], self::ARTICLE_TABLE, ['uid' => 264])->fetchAssociative();
            self::assertIsArray($row);
            $definition = $this->getApiRegistry()->get('mtg-articles');
            self::assertNotNull($definition);
            $unloaded   = $this->get(ResourceSerializer::class)->serialize($row, $definition, '/_api/mtg-articles', [], [], -1, [], 'show')['related_items_mm'];

            foreach (['show' => $show, 'list' => $listed, 'without preload' => $unloaded] as $operation => $items) {
                self::assertNotContains('article:1', array_map($this->itemKey(...), $items), ($embed ? 'embed ' : 'reference ') . $operation);
            }
        }
    }

    #[Test]
    public function aWildcardGroupWithoutMmReadsPrefixedEntriesOfAnyTable(): void
    {
        $value = 'tx_myext_domain_model_color_1,tx_myext_domain_model_article_201,tx_myext_domain_model_note_x,tx_myext_domain_model_color_2';
        $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->insert(self::ARTICLE_TABLE, ['uid' => 265, 'pid' => 1, 'title' => 'Article 265', 'related_any' => $value]);
        $this->registerResource('mtg-articles', [
            'general'  => ['table' => self::ARTICLE_TABLE, 'resourceName' => 'mtg-articles', 'resourceType' => 'MtgArticle', 'operations' => ['list', 'show']],
            'columns'  => [
                'title'       => ['groups' => ['list', 'show']],
                'related_any' => ['groups' => ['list', 'show']],
            ],
            'security' => ['list' => AccessRole::PUBLIC, 'show' => AccessRole::PUBLIC],
        ]);

        $show       = $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles/265'))['related_any'];
        $collection = $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles', ['itemsPerPage' => 50]))['hydra:member'];
        $listed     = array_values(array_filter($collection, static fn (array $member): bool => $member['uid'] === 265))[0]['related_any'];
        $row        = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)->select(['*'], self::ARTICLE_TABLE, ['uid' => 265])->fetchAssociative();
        self::assertIsArray($row);
        $definition = $this->getApiRegistry()->get('mtg-articles');
        self::assertNotNull($definition);
        $unloaded   = $this->get(ResourceSerializer::class)->serialize($row, $definition, '/_api/mtg-articles', [], [], -1, [], 'show')['related_any'];

        foreach (['show' => $show, 'list' => $listed, 'without preload' => $unloaded] as $operation => $items) {
            self::assertSame(['color:1', 'article:201', 'color:2'], array_map($this->itemKey(...), $items), $operation);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function groupValueProvider(): array
    {
        return [
            'prefixed'                 => ['pages_1,tt_content_2,pages_3', 'pages,tt_content'],
            'unprefixed'               => ['1,tt_content_2,3', 'pages,tt_content'],
            'negative to second table' => ['-1,pages_-2,tt_content_-3', 'pages,tt_content'],
            'outside allowed'          => ['sys_category_1,pages_2,be_users_3', 'pages,tt_content'],
            'underscored tables'       => ['tx_myext_domain_model_color_3,4,tx_myext_domain_model_article_-5', 'tx_myext_domain_model_article,tx_myext_domain_model_color'],
            'garbage'                  => ['0,pages_0,abc, 7 ,pages_,_8,0_9,8x,pages_9_,tt_content _10', 'pages,tt_content'],
            'duplicates and gaps'      => ['3,,pages_3, ,tt_content_3,3', 'pages,tt_content'],
            'unknown first table'      => ['1,-2,pages_3', 'tx_unknown,pages,tt_content'],
            'one known table'          => ['1,-2,pages_3', 'pages,tx_unknown'],
            'repeated table'           => ['1,-2,tt_content_3', 'pages,pages,tt_content'],
            'three tables'             => ['1,-2,be_users_3', 'pages,tt_content,be_users'],
            'no known table'           => ['1,-2,tx_unknown_3', 'tx_unknown,tx_other'],
            'empty'                    => ['', 'pages,tt_content'],
        ];
    }

    #[Test]
    #[DataProvider('groupValueProvider')]
    public function parsesGroupValuesLikeRelationHandler(string $list, string $allowed): void
    {
        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start($list, $allowed);
        $coreItems = array_values(array_filter(
            array_map(static fn (array $item): array => ['table' => $item['table'], 'uid' => $item['id']], $relationHandler->itemArray),
            static fn (array $item): bool => $item['uid'] > 0,
        ));

        self::assertSame($coreItems, UidListParser::parseTableUidList($list, GeneralUtility::trimExplode(',', $allowed, true)));
    }

    #[Test]
    public function aTableNameEndingInDigitsSplitsAtTheLastUnderscore(): void
    {
        $GLOBALS['TCA']['tx_foo_bar_12'] = ['ctrl' => [], 'columns' => []];
        try {
            self::assertSame(
                [['table' => 'tx_foo_bar_12', 'uid' => 5], ['table' => 'pages', 'uid' => 12]],
                UidListParser::parseTableUidList('tx_foo_bar_12_5,12,tx_foo_bar_12', ['pages', 'tx_foo_bar_12']),
            );
        } finally {
            unset($GLOBALS['TCA']['tx_foo_bar_12']);
        }
    }

    private function registerArticles(bool $embed): void
    {
        $this->registerResource('mtg-articles', [
            'general'  => ['table' => self::ARTICLE_TABLE, 'resourceName' => 'mtg-articles', 'resourceType' => 'MtgArticle', 'operations' => ['list', 'show', 'update']],
            'columns'  => [
                'title'         => ['groups' => ['list', 'show', 'update']],
                'related_items' => ['groups' => ['list', 'show']] + ($embed ? ['embed' => ['columns' => ['title', 'name']]] : []),
            ],
            'security' => ['list' => AccessRole::PUBLIC, 'show' => AccessRole::PUBLIC, 'update' => AccessRole::PUBLIC],
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    /** @return array<int, array<string>> related_items as "table:uid" by article uid, from the collection and each show request */
    private function relatedItems(): array
    {
        $members = $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles', ['itemsPerPage' => 50]))['hydra:member'];
        $items   = [];
        foreach ($members as $member) {
            if (\in_array($member['uid'], array_keys(self::VALUES), true)) {
                $items[$member['uid']] = array_map($this->itemKey(...), $member['related_items']);
            }
        }
        foreach (array_keys(self::VALUES) as $uid) {
            $show = $this->decodeResponseBody($this->executeApiRequest('/_api/mtg-articles/' . $uid))['related_items'];
            self::assertSame($items[$uid] ?? null, array_map($this->itemKey(...), $show), 'show ' . $uid);
        }

        return $items;
    }

    private function itemKey(string|array $item): string
    {
        $types = ['MtgArticle' => 'article', 'Color' => 'color'];
        if (\is_array($item)) {
            return $types[$item['@type']] . ':' . $item['uid'];
        }
        self::assertMatchesRegularExpression('#^/_api/(mtg-articles|colors)/\d+$#', $item);
        [, , $resource, $uid] = explode('/', $item);

        return ($resource === 'colors' ? 'color' : 'article') . ':' . $uid;
    }

    /** @return array<string> */
    private function coreItems(string $value, bool $resolved): array
    {
        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start($value, self::ALLOWED);
        $items = array_values($relationHandler->itemArray);
        if ($resolved) {
            $relationHandler->getFromDB();
            $items = array_map(static fn (array $item): array => ['table' => $item['table'], 'id' => $item['uid']], $relationHandler->getResolvedItemArray());
        }
        $short = [self::ARTICLE_TABLE => 'article', self::COLOR_TABLE => 'color'];

        return array_map(static fn (array $item): string => $short[$item['table']] . ':' . $item['id'], $items);
    }
}
