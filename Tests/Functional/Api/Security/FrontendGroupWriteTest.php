<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApi\Tests\Functional\Api\Security;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApi\Tests\Functional\ApiFunctionalTestCase;

/**
 * Whether a caller may update or delete a record restricted to frontend user
 * groups (TCA enablecolumns fe_group) is decided by the operation's access role,
 * not by the record's groups. Reads stay restricted to the members, so a write
 * response shows the record only to a member and only identifies it otherwise.
 *
 * Records (tt_content, pid 1):
 *   790 → no restriction
 *   791 → fe_group 1 (Editors)
 *   792 → fe_group 1, hidden
 *   793 → fe_group 1, deleted
 * fe_users 20 is in group 1, fe_users 21 in group 2; be_users 2 is an admin.
 */
final class FrontendGroupWriteTest extends ApiFunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'tca_api',
        __DIR__ . '/../../Fixtures/Extensions/test_record_type_relation',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_groups.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/fe_users_with_groups.csv');
        $this->importCSVDataSet(__DIR__ . '/../../Fixtures/be_users.csv');

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        foreach ([790 => ['', 0, 0], 791 => ['1', 0, 0], 792 => ['1', 1, 0], 793 => ['1', 0, 1]] as $uid => [$feGroup, $hidden, $deleted]) {
            $connection->insert('tt_content', [
                'uid' => $uid, 'pid' => 1, 'CType' => 'header', 'header' => 'Element ' . $uid,
                'fe_group' => $feGroup, 'hidden' => $hidden, 'deleted' => $deleted, 'sorting' => $uid,
            ]);
        }
    }

    private function registerContent(mixed $writeRole, bool $cached = false, array $columns = []): void
    {
        $this->registerResource('fg-write', [
            'general' => [
                'table'        => 'tt_content',
                'resourceName' => 'fg-write',
                'resourceType' => 'Content',
                'operations'   => ['list', 'show', 'create', 'update', 'delete'],
                'storagePid'   => 1,
            ],
            'columns' => [
                'header'   => ['groups' => ['list', 'show', 'create', 'update']],
                'CType'    => ['groups' => ['create']],
                'fe_group' => ['groups' => ['create']],
            ] + $columns,
            'security' => ['create' => $writeRole, 'update' => $writeRole, 'delete' => $writeRole],
            'cache'    => ['enabled' => $cached],
            'order'    => ['allowed' => ['uid'], 'default' => ['uid' => 'asc']],
        ]);
    }

    private function fetchRecord(int $uid): array
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable('tt_content');
        $qb->getRestrictions()->removeAll();

        return $qb->select('header', 'deleted')->from('tt_content')
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
            ->executeQuery()->fetchAssociative() ?: [];
    }

    private static function identifierOnly(int $uid): array
    {
        return ['@id' => '/_api/fg-write/' . $uid, '@type' => 'Content', 'uid' => $uid];
    }

    public function testBackendUserUpdatesARestrictedRecordAndGetsOnlyItsIdentifier(): void
    {
        $this->registerContent(AccessRole::BE_USER);

        $response = $this->executeApiWriteRequestAsBackendUser('PATCH', '/_api/fg-write/791', 2, ['header' => 'Updated']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Updated', $this->fetchRecord(791)['header']);
        self::assertSame(self::identifierOnly(791), $this->decodeResponseBody($response));
    }

    public function testBackendUserDeletesARestrictedRecord(): void
    {
        $this->registerContent(AccessRole::BE_USER);

        self::assertSame(204, $this->executeApiWriteRequestAsBackendUser('DELETE', '/_api/fg-write/791', 2)->getStatusCode());
        self::assertSame(1, (int)$this->fetchRecord(791)['deleted']);
    }

    public function testMemberOfAnotherGroupUpdatesARestrictedRecordAndGetsOnlyItsIdentifier(): void
    {
        $this->registerContent(AccessRole::FE_USER);

        $response = $this->executeApiWriteRequestAs('PATCH', '/_api/fg-write/791', 21, ['header' => 'By group 2']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('By group 2', $this->fetchRecord(791)['header']);
        self::assertSame(self::identifierOnly(791), $this->decodeResponseBody($response));
        self::assertSame(404, $this->executeApiRequestAs('/_api/fg-write/791', 21)->getStatusCode());
    }

    public function testMemberOfAnotherGroupDeletesARestrictedRecord(): void
    {
        $this->registerContent(AccessRole::FE_USER);

        self::assertSame(204, $this->executeApiWriteRequestAs('DELETE', '/_api/fg-write/791', 21)->getStatusCode());
        self::assertSame(1, (int)$this->fetchRecord(791)['deleted']);
    }

    public function testMemberUpdatesARestrictedRecordAndGetsItsShowRepresentation(): void
    {
        $this->registerContent(AccessRole::FE_USER);

        $response = $this->executeApiWriteRequestAs('PATCH', '/_api/fg-write/791', 20, ['header' => 'By group 1']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('By group 1', $this->decodeResponseBody($response)['header'] ?? null);
    }

    public function testCreateOfARecordRestrictedToAnotherGroupReturnsOnlyItsIdentifier(): void
    {
        $this->registerContent(AccessRole::FE_USER);

        $response = $this->executeApiWriteRequestAs('POST', '/_api/fg-write', 21, ['CType' => 'header', 'header' => 'For group 1', 'fe_group' => '1']);

        self::assertSame(201, $response->getStatusCode());
        $body = $this->decodeResponseBody($response);
        self::assertSame(self::identifierOnly((int)$body['uid']), $body);
        self::assertSame('For group 1', $this->fetchRecord((int)$body['uid'])['header']);
    }

    public function testCreateOfARecordRestrictedToTheCallersGroupReturnsItsShowRepresentation(): void
    {
        $this->registerContent(AccessRole::FE_USER);

        $response = $this->executeApiWriteRequestAs('POST', '/_api/fg-write', 20, ['CType' => 'header', 'header' => 'For group 1', 'fe_group' => '1']);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('For group 1', $this->decodeResponseBody($response)['header'] ?? null);
    }

    public function testWriteResponseEmbedsOnlyRelatedRecordsTheCallerMayRead(): void
    {
        $this->registerContent(AccessRole::FE_USER, columns: [
            'tx_related_content' => ['groups' => ['show', 'update'], 'resourceName' => 'fg-write', 'embed' => true],
        ]);

        $member = $this->decodeResponseBody($this->executeApiWriteRequestAs('PATCH', '/_api/fg-write/790', 20, ['tx_related_content' => 791]));
        self::assertSame('Element 791', $member['tx_related_content']['header'] ?? null);

        $other = $this->decodeResponseBody($this->executeApiWriteRequestAs('PATCH', '/_api/fg-write/790', 21, ['header' => 'By group 2']));
        self::assertSame('By group 2', $other['header'] ?? null);
        self::assertIsNotArray($other['tx_related_content']);
        self::assertSame($this->decodeResponseBody($this->executeApiRequestAs('/_api/fg-write/790', 21))['tx_related_content'], $other['tx_related_content']);
    }

    public function testHiddenAndDeletedRestrictedRecordsStayNotFound(): void
    {
        $this->registerContent(AccessRole::BE_USER);

        self::assertSame(404, $this->executeApiWriteRequestAsBackendUser('PATCH', '/_api/fg-write/792', 2, ['header' => 'Hidden'])->getStatusCode());
        self::assertSame(404, $this->executeApiWriteRequestAsBackendUser('DELETE', '/_api/fg-write/792', 2)->getStatusCode());
        self::assertSame(404, $this->executeApiWriteRequestAsBackendUser('PATCH', '/_api/fg-write/793', 2, ['header' => 'Deleted'])->getStatusCode());
        self::assertSame('Element 792', $this->fetchRecord(792)['header']);
    }

    public function testWriteOfARestrictedRecordCachesNothing(): void
    {
        $this->registerContent(AccessRole::BE_USER, cached: true);

        self::assertSame(200, $this->executeApiWriteRequestAsBackendUser('PATCH', '/_api/fg-write/791', 2, ['header' => 'Uncached'])->getStatusCode());
        self::assertSame(0, $this->cacheEntries());

        self::assertSame(200, $this->executeApiRequest('/_api/fg-write')->getStatusCode());
        self::assertSame(1, $this->cacheEntries());
    }

    private function cacheEntries(): int
    {
        return $this->getConnectionPool()->getConnectionForTable('cache_tca_api')->count('*', 'cache_tca_api', []);
    }
}
