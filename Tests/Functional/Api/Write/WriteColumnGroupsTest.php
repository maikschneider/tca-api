<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Write;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * In explicit mode a column is written only by the operations its groups
 * name: a create-only column is set once, an update-only one only changed.
 *
 * Fixture data:
 *   Article 50 → title "Embed Article Red", first_name ""
 */
final class WriteColumnGroupsTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_embed.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users.csv');

        $this->registerResource('wcg-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'wcg-articles',
                'resourceType' => 'Article',
                'operations'   => ['show', 'create', 'update'],
                'storagePid'   => 1,
            ],
            'columns' => [
                'title'      => ['groups' => ['show', 'create']],
                'first_name' => ['groups' => ['show', 'update']],
                'last_name'  => ['groups' => ['show', 'create', 'update']],
            ],
            'security' => ['create' => AccessRole::FE_USER, 'update' => AccessRole::FE_USER],
        ]);
    }

    /** @return array<string, mixed> */
    private function article(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable(self::ARTICLE_TABLE)
            ->select(['title', 'first_name', 'last_name'], self::ARTICLE_TABLE, ['uid' => $uid])
            ->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }

    public function testUpdateDoesNotWriteACreateOnlyColumn(): void
    {
        $response = $this->executeApiWriteRequestAs('PATCH', '/_api/wcg-articles/50', 1, [
            'title'      => 'Changed',
            'first_name' => 'First',
            'last_name'  => 'Last',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['title' => 'Embed Article Red', 'first_name' => 'First', 'last_name' => 'Last'], $this->article(50));
    }

    public function testCreateDoesNotWriteAnUpdateOnlyColumn(): void
    {
        $response = $this->executeApiWriteRequestAs('POST', '/_api/wcg-articles', 1, [
            'title'      => 'New',
            'first_name' => 'First',
            'last_name'  => 'Last',
        ]);

        self::assertSame(201, $response->getStatusCode());
        $uid = (int)$this->decodeResponseBody($response)['uid'];
        self::assertSame(['title' => 'New', 'first_name' => '', 'last_name' => 'Last'], $this->article($uid));
    }
}
