<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Embed;

use MaikSchneider\TcaApi\Configuration\ApiDefinition;
use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Serializer\RelationSerializer;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * An embedded record is what the related resource itself serves to anyone for
 * the same operation: its list representation inside a collection, its show
 * representation everywhere else. A related resource that is not PUBLIC for
 * that operation, a record outside its pages, and a table without a resource
 * and without embed.columns render a reference instead.
 *
 * Fixture data:
 *   Article 50  → color_id 1 (Red, pid 1)
 *   Article 200 → related_colors [1, 2]
 *   fe_users 1 (editor)
 */
final class EmbedAccessTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';
    private const COLOR_TABLE   = 'tx_myext_domain_model_color';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_embed.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_group.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users.csv');
    }

    private function registerColors(array $security = [], array $general = [], array $columns = []): void
    {
        $this->registerResource('ea-colors', [
            'general' => array_merge([
                'table'        => self::COLOR_TABLE,
                'resourceName' => 'ea-colors',
                'resourceType' => 'Color',
                'operations'   => ['list', 'show'],
            ], $general),
            'columns'  => $columns !== [] ? $columns : ['name' => ['groups' => ['list', 'show']]],
            'security' => $security,
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    private function registerArticles(array $colorIdOverride = []): void
    {
        $this->registerResource('ea-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'ea-articles',
                'resourceType' => 'Article',
                'operations'   => ['list', 'show', 'create'],
                'storagePid'   => 1,
            ],
            'columns' => [
                'title'          => ['groups' => ['list', 'show', 'create'], 'required' => true],
                'color_id'       => $colorIdOverride + ['groups' => ['list', 'show', 'create'], 'embed' => true, 'resourceName' => 'ea-colors'],
                'related_colors' => ['groups' => ['list', 'show'], 'embed' => true, 'resourceName' => 'ea-colors'],
            ],
            'security' => [
                'create' => AccessRole::FE_USER,
            ],
            'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    private function findMember(array $body, int $uid): array
    {
        foreach ($body['hydra:member'] ?? [] as $member) {
            if (($member['uid'] ?? null) === $uid) {
                return $member;
            }
        }
        self::fail(sprintf('Article %d is not in the collection.', $uid));
    }

    // ── Control: a public related resource embeds ────────────────────────────

    public function testPublicRelatedResourceIsEmbedded(): void
    {
        $this->registerColors();
        $this->registerArticles();

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));

        self::assertSame('Red', $body['color_id']['name'] ?? null);
    }

    // ── Security role of the related resource ────────────────────────────────

    public function testDisabledRelatedResourceIsNotEmbeddedOnShow(): void
    {
        $this->registerColors(['show' => AccessRole::DISABLED, 'list' => AccessRole::DISABLED]);
        $this->registerArticles();

        self::assertSame(403, $this->executeApiRequest('/_api/ea-colors/1')->getStatusCode());

        $response = $this->executeApiRequest('/_api/ea-articles/50');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('/_api/ea-colors/1', $this->decodeResponseBody($response)['color_id']);
    }

    public function testDisabledRelatedResourceIsNotEmbeddedOnList(): void
    {
        $this->registerColors(['show' => AccessRole::DISABLED, 'list' => AccessRole::DISABLED]);
        $this->registerArticles();

        $response = $this->executeApiRequest('/_api/ea-articles');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('/_api/ea-colors/1', $this->findMember($this->decodeResponseBody($response), 50)['color_id']);
    }

    public function testDisabledRelatedResourceIsNotEmbeddedInCreateResponse(): void
    {
        $this->registerColors(['show' => AccessRole::DISABLED, 'list' => AccessRole::DISABLED]);
        $this->registerArticles();

        $response = $this->executeApiWriteRequestAs('POST', '/_api/ea-articles', 1, [
            'title'    => 'Linked Article',
            'color_id' => 2,
        ]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('/_api/ea-colors/2', $this->decodeResponseBody($response)['color_id']);
    }

    public function testNonPublicRelatedResourceIsNotEmbeddedEvenForPermittedCaller(): void
    {
        $this->registerColors(['show' => AccessRole::FE_USER]);
        $this->registerArticles();

        $anonymous = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $loggedIn  = $this->decodeResponseBody($this->executeApiRequestAs('/_api/ea-articles/50', 1));

        self::assertSame('/_api/ea-colors/1', $anonymous['color_id']);
        self::assertSame('/_api/ea-colors/1', $loggedIn['color_id']);
    }

    public function testDisabledRelatedResourceIsNotEmbeddedThroughGroupField(): void
    {
        $this->registerColors(['show' => AccessRole::DISABLED, 'list' => AccessRole::DISABLED]);
        $this->registerArticles();

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/200'));

        self::assertSame(['/_api/ea-colors/1', '/_api/ea-colors/2'], $body['related_colors']);
    }

    /**
     * A relation whose related resource doesn't embed renders what it renders
     * without embed, also for a record that wouldn't resolve: a hidden one.
     */
    public function testDisabledRelatedResourceReferencesAHiddenRecordLikeWithoutEmbed(): void
    {
        $this->getApiRegistry()->reset();
        $this->registerColors(['show' => AccessRole::DISABLED, 'list' => AccessRole::DISABLED]);
        $this->get(ConnectionPool::class)->getConnectionForTable(self::COLOR_TABLE)
            ->update(self::COLOR_TABLE, ['hidden' => 1], ['uid' => 2]);

        $bodies = [];
        foreach ([false, ['depth' => 2]] as $embed) {
            $this->registerResource('ea-articles', [
                'general' => [
                    'table'        => self::ARTICLE_TABLE,
                    'resourceName' => 'ea-articles',
                    'resourceType' => 'Article',
                    'operations'   => ['list', 'show'],
                    'storagePid'   => 1,
                ],
                'columns' => [
                    'title'         => ['groups' => ['list', 'show']],
                    'color_id'      => ['groups' => ['list', 'show'], 'embed' => $embed],
                    'related_items' => ['groups' => ['list', 'show'], 'embed' => $embed],
                ],
                'order' => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
            ]);
            $bodies[] = [
                $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/51')),
                $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/203')),
            ];
        }

        self::assertSame($bodies[0], $bodies[1]);
        self::assertSame('/_api/ea-colors/2', $bodies[1][0]['color_id']);
        self::assertSame(['/_api/ea-colors/2'], $bodies[1][1]['related_items']);
    }

    // ── The related resource's operation follows the parent's ────────────────

    public function testEmbedUsesTheRoleOfTheParentOperation(): void
    {
        $this->registerColors(['show' => AccessRole::PUBLIC, 'list' => AccessRole::DISABLED]);
        $this->registerArticles();

        $show = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame('Red', $show['color_id']['name'] ?? null);
        self::assertSame('/_api/ea-colors/1', $this->findMember($list, 50)['color_id']);
    }

    public function testCreateResponseUsesTheShowRole(): void
    {
        $this->registerColors(['show' => AccessRole::DISABLED, 'list' => AccessRole::PUBLIC]);
        $this->registerArticles();

        $response = $this->executeApiWriteRequestAs('POST', '/_api/ea-articles', 1, [
            'title'    => 'Linked Article',
            'color_id' => 1,
        ]);

        self::assertSame('/_api/ea-colors/1', $this->decodeResponseBody($response)['color_id']);
    }

    public function testEmbedUsesTheColumnsOfTheParentOperation(): void
    {
        $this->registerColors([], [], [
            'name'          => ['groups' => ['list', 'show']],
            'hex'  => ['groups' => ['show']],
        ]);
        $this->registerArticles();

        $show = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertArrayHasKey('hex', $show['color_id']);
        self::assertArrayNotHasKey('hex', $this->findMember($list, 50)['color_id']);
    }

    public function testCreateResponseEmbedsTheShowColumnsOnly(): void
    {
        $this->registerColors([], [], [
            'name'          => ['groups' => ['show']],
            'hex'  => ['groups' => ['list']],
        ]);
        $this->registerArticles();

        $response = $this->executeApiWriteRequestAs('POST', '/_api/ea-articles', 1, [
            'title'    => 'Linked Article',
            'color_id' => 1,
        ]);

        $color = $this->decodeResponseBody($response)['color_id'];
        self::assertSame('Red', $color['name'] ?? null);
        self::assertArrayNotHasKey('hex', $color);
    }

    // ── Storage-page scope of the related resource ───────────────────────────

    public function testRecordOutsideRelatedReadPidsIsNotEmbeddedOnShow(): void
    {
        $this->registerColors([], ['readStoragePids' => [99]]);
        $this->registerArticles();

        self::assertSame(0, $this->decodeResponseBody($this->executeApiRequest('/_api/ea-colors'))['hydra:totalItems']);

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));

        self::assertSame('/_api/ea-colors/1', $body['color_id']);
    }

    public function testRecordOutsideRelatedReadPidsIsNotEmbeddedOnList(): void
    {
        $this->registerColors([], ['readStoragePids' => [99]]);
        $this->registerArticles();

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame('/_api/ea-colors/1', $this->findMember($body, 50)['color_id']);
        self::assertSame(['/_api/ea-colors/1', '/_api/ea-colors/2'], $this->findMember($body, 200)['related_colors']);
    }

    // ── Tables without a resource of their own ───────────────────────────────

    public function testUnregisteredTableWithoutEmbedColumnsIsNotEmbedded(): void
    {
        $this->registerArticles(['resourceName' => 'ea-unregistered']);

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));

        self::assertSame(1, $body['color_id']);
    }

    public function testUnregisteredTableEmbedsTheListedColumnsOnly(): void
    {
        $this->registerArticles(['resourceName' => 'ea-unregistered', 'embed' => ['columns' => ['name']]]);

        $color = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'))['color_id'];

        self::assertSame('Red', $color['name'] ?? null);
        self::assertArrayNotHasKey('hex', $color);
    }

    // ── Operations the related resource offers ───────────────────────────────

    public function testWriteOnlyRelatedResourceIsNotEmbedded(): void
    {
        $this->registerColors(['create' => AccessRole::FE_USER], ['operations' => ['create']]);
        $this->registerArticles();

        $show = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame(1, $show['color_id']);
        self::assertSame(1, $this->findMember($list, 50)['color_id']);
    }

    public function testRelatedResourceWithoutListIsNotEmbeddedInCollections(): void
    {
        $this->registerColors(['show' => AccessRole::FE_USER], ['operations' => ['show']]);
        $this->registerArticles();

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame('/_api/ea-colors/1', $this->findMember($body, 50)['color_id']);
    }

    public function testRelatedResourceWithoutShowIsNotEmbeddedInItems(): void
    {
        $this->registerColors([], ['operations' => ['list']]);
        $this->registerArticles();

        $show = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame(1, $show['color_id']);
        self::assertSame('Red', $this->findMember($list, 50)['color_id']['name'] ?? null);
    }

    // ── Embed-only resources ('operations' => []) ────────────────────────────

    public function testEmbedOnlyRelatedResourceIsEmbedded(): void
    {
        $this->registerColors([], ['operations' => []]);
        $this->registerArticles();

        self::assertSame(405, $this->executeApiRequest('/_api/ea-colors/1')->getStatusCode());

        $show = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame('Red', $show['color_id']['name'] ?? null);
        self::assertArrayNotHasKey('@id', $show['color_id']);
        self::assertSame('Red', $this->findMember($list, 50)['color_id']['name'] ?? null);
        self::assertSame(['Red', 'Blue'], array_column($this->findMember($list, 200)['related_colors'], 'name'));
    }

    public function testEmbedOnlyRelatedResourceUsesItsColumns(): void
    {
        $this->registerColors([], ['operations' => []], [
            'name' => ['groups' => ['list', 'show']],
            'hex'  => ['groups' => ['show']],
        ]);
        $this->registerArticles();

        $show = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertArrayHasKey('hex', $show['color_id']);
        self::assertArrayNotHasKey('hex', $this->findMember($list, 50)['color_id']);
    }

    public function testEmbedOnlyRelatedResourceFollowsItsSecurity(): void
    {
        $this->registerColors(['show' => AccessRole::FE_USER], ['operations' => []]);
        $this->registerArticles();

        $show = $this->decodeResponseBody($this->executeApiRequestAs('/_api/ea-articles/50', 1));
        $list = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles'));

        self::assertSame(1, $show['color_id']);
        self::assertSame('Red', $this->findMember($list, 50)['color_id']['name'] ?? null);
    }

    public function testRecordOutsideEmbedOnlyResourcePidsIsNotEmbedded(): void
    {
        $this->registerColors([], ['operations' => [], 'readStoragePids' => [99]]);
        $this->registerArticles();

        $body = $this->decodeResponseBody($this->executeApiRequest('/_api/ea-articles/50'));

        self::assertSame(1, $body['color_id']);
    }

    // ── userinfo resources ───────────────────────────────────────────────────

    public function testUserInfoResourceIsNeverEmbedded(): void
    {
        $me = ApiDefinition::fromArray([
            'general' => ['type' => 'userinfo', 'table' => 'fe_users', 'resourceName' => 'ea-me', 'resourceType' => 'FeUser'],
            'columns' => ['username' => ['groups' => ['show']]],
        ]);
        $columnDef = ColumnDefinition::fromArray(['embed' => true]);

        self::assertFalse(RelationSerializer::embedsResource($me, $columnDef, 'show'));
        self::assertFalse(RelationSerializer::embedsResource($me, $columnDef, 'list'));
    }
}
