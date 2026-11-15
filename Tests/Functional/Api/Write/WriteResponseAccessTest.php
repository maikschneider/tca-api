<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Write;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * The record a create or update returns is its show representation, and only
 * for a caller who may read it there. Anyone else gets what identifies the
 * record: a write never reveals more than the caller can read.
 *
 * Fixture data:
 *   Article 50 → title "Embed Article Red", color_id 1
 *   fe_users 1 (editor)
 */
final class WriteResponseAccessTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/colors.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/articles_embed.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users.csv');
    }

    private function registerArticles(array $security, array $columns = []): void
    {
        $this->registerResource('wra-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'wra-articles',
                'resourceType' => 'Article',
                'operations'   => ['list', 'show', 'create', 'update'],
                'storagePid'   => 1,
            ],
            'columns' => $columns !== [] ? $columns : [
                'title'      => ['groups' => ['list', 'show', 'create', 'update'], 'required' => true],
                'first_name' => ['groups' => ['show', 'update']],
            ],
            'security' => $security,
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    public function testCreateResponseOfAReadableRecordIsItsShowRepresentation(): void
    {
        $this->registerArticles(['create' => AccessRole::FE_USER]);

        $response = $this->executeApiWriteRequestAs('POST', '/_api/wra-articles', 1, ['title' => 'Readable']);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Readable', $this->decodeResponseBody($response)['title'] ?? null);
    }

    public function testCreateResponseWithoutReadAccessOnlyIdentifiesTheRecord(): void
    {
        $this->registerArticles(['create' => AccessRole::FE_USER, 'show' => AccessRole::BE_ADMIN]);

        $response = $this->executeApiWriteRequestAs('POST', '/_api/wra-articles', 1, ['title' => 'Unreadable']);

        self::assertSame(201, $response->getStatusCode());
        $body = $this->decodeResponseBody($response);
        self::assertIsInt($body['uid'] ?? null);
        self::assertSame('/_api/wra-articles/' . $body['uid'], $body['@id'] ?? null);
        self::assertSame($response->getHeaderLine('Location'), $body['@id']);
        self::assertArrayNotHasKey('title', $body);
    }

    public function testUpdateResponseWithoutReadAccessOnlyIdentifiesTheRecord(): void
    {
        $this->registerArticles(['update' => AccessRole::FE_USER, 'show' => AccessRole::DISABLED]);

        $response = $this->executeApiWriteRequestAs('PATCH', '/_api/wra-articles/50', 1, []);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeResponseBody($response);
        self::assertSame(50, $body['uid'] ?? null);
        self::assertArrayNotHasKey('title', $body);
        self::assertArrayNotHasKey('first_name', $body);
    }

    public function testWriteResponseExposesTheShowColumnsOnly(): void
    {
        $this->registerArticles(['update' => AccessRole::FE_USER], [
            'title'      => ['groups' => ['show', 'update']],
            'first_name' => ['groups' => ['list']],
        ]);

        $response = $this->executeApiWriteRequestAs('PATCH', '/_api/wra-articles/50', 1, []);

        $body = $this->decodeResponseBody($response);
        self::assertSame('Embed Article Red', $body['title'] ?? null);
        self::assertArrayNotHasKey('first_name', $body);
    }
    public function testWriteResponseOfAResourceWithoutShowOnlyIdentifiesTheRecord(): void
    {
        $this->registerResource('wra-write-only', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'wra-write-only',
                'resourceType' => 'Article',
                'operations'   => ['create', 'update'],
                'storagePid'   => 1,
            ],
            'security' => ['create' => AccessRole::FE_USER, 'update' => AccessRole::FE_USER],
        ]);

        $updated = $this->decodeResponseBody($this->executeApiWriteRequestAs('PATCH', '/_api/wra-write-only/50', 1, []));
        $created = $this->decodeResponseBody($this->executeApiWriteRequestAs('POST', '/_api/wra-write-only', 1, ['title' => 'Write only']));

        self::assertSame(['@type' => 'Article', 'uid' => 50], $updated);
        self::assertSame(['@type', 'uid'], array_keys($created));
    }
}
