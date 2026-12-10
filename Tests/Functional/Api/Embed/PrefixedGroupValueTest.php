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
 * A single-table type=group value may carry the table name ("tablename_uid"),
 * which RelationHandler reads like the plain uid.
 *
 * Articles (related_colors, group over colors): 230 prefixed, 231 plain, 232 mixed with invalid entries.
 * Items (target_page, manyToOne group over pages): 710 "pages_500", 711 "tt_content_500", 712 "pages_0".
 * fe_user 240 (usergroup, a select storing a UID list): "fe_groups_2,1".
 */
final class PrefixedGroupValueTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';
    private const COLOR_TABLE   = 'tx_myext_domain_model_color';

    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_record_types',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages_record_types.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');

        $articles = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE);
        $article  = ['pid' => 1, 'tstamp' => 1704067200, 'crdate' => 1704067200];
        $articles->insert(self::ARTICLE_TABLE, $article + ['uid' => 230, 'title' => 'Prefixed', 'related_colors' => 'tx_myext_domain_model_color_1,tx_myext_domain_model_color_2']);
        $articles->insert(self::ARTICLE_TABLE, $article + ['uid' => 231, 'title' => 'Plain', 'related_colors' => '1,2']);
        $articles->insert(self::ARTICLE_TABLE, $article + ['uid' => 232, 'title' => 'Mixed', 'related_colors' => 'tx_myext_domain_model_article_1, tx_myext_domain_model_color_0,0,abc,tx_myext_domain_model_color_,tx_myext_domain_model_color_2, 1']);

        $items = $this->getConnectionPool()->getConnectionForTable('tx_testrecordtypes_item');
        $item  = ['pid' => 1, 'item_type' => 'article', 'title' => 'Item'];
        $items->insert('tx_testrecordtypes_item', $item + ['uid' => 710, 'target_page' => 'pages_500']);
        $items->insert('tx_testrecordtypes_item', $item + ['uid' => 711, 'target_page' => 'tt_content_500']);
        $items->insert('tx_testrecordtypes_item', $item + ['uid' => 712, 'target_page' => 'pages_0']);

        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_groups.csv');
        $this->getConnectionPool()->getConnectionForTable('fe_users')
            ->insert('fe_users', ['uid' => 240, 'pid' => 1, 'username' => 'prefixed', 'usergroup' => 'fe_groups_2,1']);

        $this->registerResource('pgv-colors', [
            'general' => ['table' => self::COLOR_TABLE, 'resourceName' => 'pgv-colors', 'resourceType' => 'Color', 'operations' => ['list', 'show']],
            'columns' => ['name' => ['groups' => ['list', 'show']]],
        ]);
        $this->registerResource('pgv-pages', [
            'general'  => ['table' => 'pages', 'resourceName' => 'pgv-pages', 'resourceType' => 'Page'],
            'security' => ['list' => AccessRole::PUBLIC, 'show' => AccessRole::PUBLIC],
        ]);
    }

    private function registerArticles(bool $embed): void
    {
        $this->registerResource('pgv-articles', [
            'general' => ['table' => self::ARTICLE_TABLE, 'resourceName' => 'pgv-articles', 'resourceType' => 'Article', 'operations' => ['list', 'show']],
            'columns' => [
                'title'          => ['groups' => ['list', 'show']],
                'related_colors' => ['groups' => ['list', 'show'], 'embed' => $embed, 'resourceName' => 'pgv-colors'],
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    private function registerItems(bool $embed): void
    {
        $this->registerResource('pgv-items', [
            'general'  => ['table' => 'tx_testrecordtypes_item', 'resourceName' => 'pgv-items', 'resourceType' => 'Item'],
            'columns'  => ['target_page' => ['groups' => ['list', 'show'], 'embed' => $embed, 'resourceName' => 'pgv-pages']],
            'security' => ['list' => AccessRole::PUBLIC, 'show' => AccessRole::PUBLIC],
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    /** @return array<int, mixed> related_colors by article uid, from the collection and from each show request */
    private function relatedColors(): array
    {
        $members = array_column($this->decodeResponseBody($this->executeApiRequest('/_api/pgv-articles'))['hydra:member'], 'related_colors', 'uid');
        foreach ([230, 231, 232] as $uid) {
            self::assertSame($members[$uid], $this->decodeResponseBody($this->executeApiRequest('/_api/pgv-articles/' . $uid))['related_colors'], 'show ' . $uid);
        }

        return $members;
    }

    #[Test]
    public function prefixedGroupValuesAreReferencedLikePlainUids(): void
    {
        $this->registerArticles(false);

        $colors = $this->relatedColors();

        self::assertSame(['/_api/pgv-colors/1', '/_api/pgv-colors/2'], $colors[231]);
        self::assertSame($colors[231], $colors[230]);
        self::assertSame(['/_api/pgv-colors/2', '/_api/pgv-colors/1'], $colors[232]);
    }

    #[Test]
    public function prefixedGroupValuesAreEmbeddedLikePlainUids(): void
    {
        $this->registerArticles(true);

        $colors = $this->relatedColors();

        self::assertSame(['Red', 'Blue'], array_column($colors[231], 'name'));
        self::assertSame($colors[231], $colors[230]);
        self::assertSame(['Blue', 'Red'], array_column($colors[232], 'name'));
    }

    #[Test]
    public function aPrefixedSingleGroupValueIsReferenced(): void
    {
        $this->registerItems(false);

        $targets = array_column($this->decodeResponseBody($this->executeApiRequest('/_api/pgv-items'))['hydra:member'], 'target_page', 'uid');

        self::assertSame([710 => '/_api/pgv-pages/500', 711 => null, 712 => null], $targets);
    }

    #[Test]
    public function aPrefixedSingleGroupValueIsEmbedded(): void
    {
        $this->registerItems(true);

        $members = array_column($this->decodeResponseBody($this->executeApiRequest('/_api/pgv-items'))['hydra:member'], 'target_page', 'uid');
        $show    = $this->decodeResponseBody($this->executeApiRequest('/_api/pgv-items/710'))['target_page'];

        self::assertSame(['/_api/pgv-pages/500', 500], [$members[710]['@id'], $members[710]['uid']]);
        self::assertSame($members[710], $show);
        self::assertNull($members[711]);
        self::assertNull($members[712]);
    }

    #[Test]
    public function withoutAPreloadTheSerializerReadsPrefixedValues(): void
    {
        $this->registerArticles(true);
        $this->registerItems(true);
        $this->registerResource('pgv-fe-users', [
            'general' => ['table' => 'fe_users', 'resourceName' => 'pgv-fe-users', 'resourceType' => 'FeUser', 'operations' => ['show']],
            'columns' => ['usergroup' => ['groups' => ['show']]],
        ]);

        // Write responses serialize like this: every relation takes the per-record fetch.
        $serialize = function (string $resource, string $table, int $uid, string $column): mixed {
            $row = $this->getConnectionPool()->getConnectionForTable($table)->select(['*'], $table, ['uid' => $uid])->fetchAssociative();
            self::assertIsArray($row);
            $definition = $this->getApiRegistry()->get($resource);
            self::assertNotNull($definition);

            return $this->get(ResourceSerializer::class)->serialize($row, $definition, '/_api/' . $resource, [], [], -1, [], 'show')[$column];
        };

        self::assertSame([1, 2], array_column($serialize('pgv-articles', self::ARTICLE_TABLE, 230, 'related_colors'), 'uid'));
        self::assertSame([2, 1], array_column($serialize('pgv-articles', self::ARTICLE_TABLE, 232, 'related_colors'), 'uid'));
        self::assertSame(500, $serialize('pgv-items', 'tx_testrecordtypes_item', 710, 'target_page')['uid']);
        self::assertSame([2, 1], $serialize('pgv-fe-users', 'fe_users', 240, 'usergroup'));
    }

    /** @return array<string, array{string, string}> */
    public static function uidListProvider(): array
    {
        return [
            'plain'               => ['1,2', 'pages'],
            'prefixed'            => ['pages_1,pages_2', 'pages'],
            'other table'         => ['tt_content_1,pages_2', 'pages'],
            'underscored table'   => ['tx_myext_domain_model_color_3,4', 'tx_myext_domain_model_color'],
            'shorter prefix'      => ['model_color_3,color_4', 'tx_myext_domain_model_color'],
            'zero and negatives'  => ['0,pages_0,-3,pages_-4,5', 'pages'],
            'garbage'             => ['abc, 7 ,pages_,_8,8x,pages_9_', 'pages'],
            'duplicates and gaps' => ['3,,pages_3, ,3', 'pages'],
            'empty'               => ['', 'pages'],
        ];
    }

    #[Test]
    #[DataProvider('uidListProvider')]
    public function parsesUidListsLikeRelationHandler(string $list, string $table): void
    {
        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start($list, $table);
        $coreUids = array_values(array_filter(
            array_map(static fn (array $item): int => $item['id'], $relationHandler->itemArray),
            static fn (int $uid): bool => $uid > 0,
        ));

        self::assertSame($coreUids, UidListParser::parse($list, $table));
    }
}
