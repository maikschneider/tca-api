<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Write;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * A record created through a relation accepts the same columns as a create on
 * its own resource: the child resource's writable columns, never a password
 * column, never its ownership columns.
 */
final class WriteNestedChildColumnsTest extends ApiFunctionalTestCase
{
    private const ARTICLE_TABLE = 'tx_myext_domain_model_article';
    private const COLOR_TABLE   = 'tx_myext_domain_model_color';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users.csv');

        $this->registerResource('nwc-colors', [
            'general' => [
                'table'        => self::COLOR_TABLE,
                'resourceName' => 'nwc-colors',
                'resourceType' => 'Color',
                'operations'   => ['list', 'show', 'create'],
                'storagePid'   => 1,
            ],
            'columns' => [
                'name' => ['groups' => ['list', 'show', 'create']],
                'hex'  => ['groups' => ['list', 'show']],
            ],
            'security' => ['create' => AccessRole::FE_USER],
        ]);
        $this->registerResource('nwc-articles', [
            'general' => [
                'table'        => self::ARTICLE_TABLE,
                'resourceName' => 'nwc-articles',
                'resourceType' => 'Article',
                'operations'   => ['list', 'show', 'create'],
                'storagePid'   => 1,
            ],
            'columns' => [
                'title'    => ['groups' => ['list', 'show', 'create'], 'required' => true],
                'color_id' => ['groups' => ['list', 'show', 'create'], 'resourceName' => 'nwc-colors'],
            ],
            'security' => ['create' => AccessRole::FE_USER],
        ]);
    }

    private function createdColor(): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable(self::COLOR_TABLE)
            ->select(['*'], self::COLOR_TABLE, ['name' => 'Nested'])->fetchAssociative();
        self::assertIsArray($row, 'The nested color was not created.');

        return $row;
    }

    public function testNestedChildKeepsItsWritableColumns(): void
    {
        $response = $this->executeApiWriteRequestAs('POST', '/_api/nwc-articles', 1, [
            'title'    => 'With nested color',
            'color_id' => ['name' => 'Nested'],
        ]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, (int)$this->createdColor()['pid']);
    }

    public function testNestedChildDropsColumnsItsResourceDoesNotWrite(): void
    {
        $this->executeApiWriteRequestAs('POST', '/_api/nwc-articles', 1, [
            'title'    => 'With nested color',
            'color_id' => ['name' => 'Nested', 'hex' => '#00ff00'],
        ]);

        self::assertSame('', (string)$this->createdColor()['hex']);
    }

    public function testNestedChildDropsPasswordColumns(): void
    {
        $this->executeApiWriteRequestAs('POST', '/_api/nwc-articles', 1, [
            'title'    => 'With nested color',
            'color_id' => ['name' => 'Nested', 'secret_column' => 'chosen-password'],
        ]);

        self::assertSame('', (string)$this->createdColor()['secret_column']);
    }

    public function testNestedChildIgnoresHiddenAndDeletedFlags(): void
    {
        $this->executeApiWriteRequestAs('POST', '/_api/nwc-articles', 1, [
            'title'    => 'With nested color',
            'color_id' => ['name' => 'Nested', 'hidden' => 1],
        ]);

        self::assertSame(0, (int)$this->createdColor()['hidden']);
    }
}
